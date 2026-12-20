<?php

namespace App\Http\Controllers;

use App\Enums\IncidentAction;
use App\Enums\IncidentStatus;
use App\Enums\Menu;
use App\Enums\Role;
use App\Enums\TicketAction;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\Incident;
use App\Models\MaterialRequestLine;
use App\Models\ModemType;
use App\Models\RemovedDevice;
use App\Models\RepairAction;
use App\Models\SerialUnit;
use App\Models\ServicePackage;
use App\Models\Stock;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketCategory;
use App\Models\TicketShare;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DocumentationPhotoStore;
use App\Services\IncidentWorkflowService;
use App\Services\InventoryService;
use App\Services\TicketWorkflowService;
use App\Services\WhatsAppTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TicketController extends Controller
{
    /**
     * Material lines of a repair resume, or of material sent again after the warehouse rejected it.
     */
    private const MATERIAL_RULES = [
        'materials' => ['nullable', 'array', 'max:30'],
        'materials.*.technician_id' => ['nullable', 'integer'],
        'materials.*.code' => ['nullable', 'string', 'max:200'],
        'materials.*.quantity' => ['nullable', 'integer', 'min:1', 'max:10000'],
        'materials.*.serial' => ['nullable', 'string', 'max:100'],
        'materials.*.notes' => ['nullable', 'string', 'max:255'],
    ];

    public function __construct(private TicketWorkflowService $workflow, private InventoryService $inventory) {}

    public function create(Request $request): View
    {
        $this->authorize('create', Ticket::class);
        // ?customer=ID, from the customer list: start the form filled with that customer.
        $customer = $request->filled('customer')
            ? Customer::query()->withCode((string) $request->query('customer'))->withCount('tickets')->first()
            : null;

        return view('tickets.create', [
            'customer' => $customer ? [
                'code' => $customer->code,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'address' => $customer->ticketAddress(),
                'tickets' => $customer->tickets_count,
                'open_ticket' => null,
            ] : null,
            'categories' => TicketCategory::activeNames(),
            'priorities' => TicketPriority::cases(),
            'openIncidents' => Incident::query()->open()->latest()->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Ticket::class);

        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:150'],
            'customer_phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{8,}$/'],
            'customer_id' => ['nullable', 'string', 'max:50'],
            'customer_address' => ['nullable', 'string', 'max:255'],
            'category' => ['required', Rule::in(TicketCategory::activeNames())],
            'priority' => ['required', Rule::enum(TicketPriority::class)],
            'complaint' => ['required', 'string', 'max:2000'],
            'incident_id' => ['nullable', Rule::exists('incidents', 'id')->whereIn('status', array_map(fn (IncidentStatus $status) => $status->value, IncidentStatus::open()))],
        ], [
            'incident_id.exists' => 'Gamas yang dipilih sudah selesai atau tidak ditemukan',
            'customer_phone.regex' => 'Nomor WhatsApp tidak valid',
        ], [
            'customer_name' => 'nama pelanggan',
            'customer_phone' => 'nomor WhatsApp',
            'complaint' => 'kendala',
        ]);

        $incident = isset($data['incident_id']) ? Incident::find($data['incident_id']) : null;
        $ticket = $this->workflow->create($data, $request->user(), $incident);

        return redirect()->route('tickets.show', $ticket)->with('success', $incident
            ? "Tiket {$ticket->ticket_number} berhasil dibuat dan ditautkan ke gamas {$incident->incident_number}"
            : "Tiket {$ticket->ticket_number} berhasil dibuat. Teruskan ke Helpdesk setelah koordinasi dengan pelanggan selesai");
    }

    public function show(Ticket $ticket): View
    {
        $this->authorize('view', $ticket);

        $ticket->load(['creator', 'helpdesk', 'technicians', 'incident', 'histories.user', 'histories.attachments', 'materialRequests.lines.item', 'materialRequests.lines.warehouse', 'materialRequests.lines.serialUnit', 'materialRequests.requester', 'materialRequests.reviewer', 'removedDevices.technician']);
        $user = request()->user();
        if ($ticket->isInstallation()) {
            return $this->showInstallation($ticket, $user);
        }
        $isCrew = $ticket->status === TicketStatus::PERBAIKAN && $ticket->isAssignedTo($user);

        return view('tickets.show', [
            'shares' => $user->can('share', $ticket)
                ? $ticket->shares()->active()->with(['user', 'sharedBy'])->orderBy('expires_at')->get() : collect(),
            // Set when a technician opened the ticket through the archive rather than as its crew.
            'myShare' => $user->role === Role::TEKNISI && ! $isCrew
                ? $ticket->shares()->active()->where('user_id', $user->id)->first() : null,
            'shareDurations' => TicketShare::DURATIONS,
            'ticket' => $ticket,
            'technicians' => User::technicians()->get(),
            // What every technician carries, offered in the repair resume's material list.
            ...($ticket->status === TicketStatus::PERBAIKAN || $user->can('resubmitMaterial', $ticket)
                ? $this->technicianStock($ticket) : ['crewStock' => [], 'stockHolders' => []]),
            // Offered on the repair resume, those meant for this ticket's category first.
            'repairActions' => $ticket->status === TicketStatus::PERBAIKAN ? RepairAction::forResume($ticket->category) : [],
            'flow' => [
                TicketStatus::PROSES_CS,
                TicketStatus::ANTRIAN_HELPDESK,
                TicketStatus::HELPDESK_CEK,
                TicketStatus::PERBAIKAN,
                TicketStatus::MENUNGGU_KONFIRMASI,
                TicketStatus::TUTUP,
            ],
            'urgencyLevels' => TicketWorkflowService::URGENCY_LEVELS,
            'modemSuggestions' => ModemType::activeNames(),
            'categories' => TicketCategory::activeNames(),
            'waTypes' => WhatsAppTemplateService::TYPES,
            'openIncidents' => Incident::query()->open()->latest()->get(),
            // A ticket whose earlier gamas ended may join another; GAMAS itself is not linkable.
            'canJoinIncident' => in_array($ticket->status, IncidentWorkflowService::LINKABLE_STATUSES, true)
                && request()->user()->hasRole(...IncidentAction::TIKET_DITAUTKAN->allowedRoles()),
        ]);
    }

    /**
     * A new installation order (PSB) has its own flow and page.
     */
    private function showInstallation(Ticket $ticket, User $user): View
    {
        return view('installations.show', [
            'ticket' => $ticket,
            'technicians' => User::technicians()->get(),
            ...($ticket->status === TicketStatus::PSB_PEMASANGAN || $user->can('resubmitMaterial', $ticket)
                ? $this->technicianStock($ticket) : ['crewStock' => [], 'stockHolders' => []]),
            'flow' => [
                TicketStatus::PSB_CEK_LOKASI,
                TicketStatus::PSB_SURVEY,
                TicketStatus::PSB_PEMASANGAN,
                TicketStatus::PSB_KONFIRMASI,
                TicketStatus::PSB_SELESAI,
            ],
            'urgencyLevels' => TicketWorkflowService::URGENCY_LEVELS,
            'modemSuggestions' => ModemType::activeNames(),
            'packages' => ServicePackage::activeNames(),
        ]);
    }

    /**
     * What each technician carries, keyed by their user id, and the technicians to pick from (the ticket's
     * crew first). A modem's SNs are fetched once its technician is picked (see materialUnits). Material may come from any technician's stock, e.g.
     * a teammate who handed over a modem on site. Quantities stay out of the page: the resume only names
     * what was used. Stock already claimed by a resume still waiting for the warehouse is left out.
     *
     * @return array{crewStock: array<int, list<array{code: string, name: string, serial: bool, category: int|null}>>, stockHolders: list<array{id: int, name: string}>}
     */
    private function technicianStock(Ticket $ticket): array
    {
        $technicianWarehouse = fn ($q) => $q->whereHas('user', fn ($user) => $user->whereIn('role', Role::stockHolders()));
        $claimed = MaterialRequestLine::query()->pending()->whereHas('warehouse', $technicianWarehouse)->get()
            ->groupBy(fn (MaterialRequestLine $line) => "{$line->warehouse_id}:{$line->item_id}")->map->sum('quantity');

        // A counted item the technician has held stays pickable at zero or below: they may still have leftovers
        // of their own the warehouse never recorded, and the resume may report more than the system knows of.
        $stock = Stock::query()->with(['item', 'warehouse.user'])->whereHas('warehouse', $technicianWarehouse)
            ->where(fn ($q) => $q->where('quantity', '>', 0)->orWhereHas('item', fn ($item) => $item->where('tracks_serial', false)->where('active', true)))
            ->get()
            ->each(fn (Stock $stock) => $stock->quantity -= $claimed["{$stock->warehouse_id}:{$stock->item_id}"] ?? 0)
            ->filter(fn (Stock $stock) => $stock->quantity > 0 || ! $stock->item->tracks_serial)
            ->sortBy('item.code')
            ->groupBy(fn (Stock $stock) => $stock->warehouse->user_id);
        $holders = $ticket->technicians
            ->concat($stock->map(fn ($stocks) => $stocks->first()->warehouse->user)->sortBy('name'))
            ->unique('id')->filter(fn (User $technician) => $stock->has($technician->id))
            ->map(fn (User $technician) => ['id' => $technician->id, 'name' => $technician->name
                .($technician->role === Role::HELPDESK ? ' · Helpdesk' : '')
                .($ticket->isAssignedTo($technician) ? ' · ditugaskan' : '')])
            ->values()->all();

        // Stock an SN item kept from before it switched to SN is reported by quantity, as "(TANPA SN)".
        return ['stockHolders' => $holders, 'crewStock' => $stock
            ->map(fn ($stocks) => $this->inventory->withLooseRows($stocks->map(fn (Stock $stock) => [
                'code' => $stock->item->code,
                'name' => $stock->item->name,
                'serial' => $stock->item->tracks_serial,
                // A repair action may add "any item of this category" for the technician to pick.
                'category' => $stock->item->item_category_id,
            ])->values()->all(), $stocks->first()->warehouse))
            ->all()];
    }

    /**
     * The SNs one technician holds, by item code, for the material form of this ticket. SNs already on a
     * resume waiting for the warehouse are left out.
     */
    public function materialUnits(Request $request, Ticket $ticket): JsonResponse
    {
        $user = $request->user();
        abort_unless(
            ($ticket->status === TicketStatus::PERBAIKAN && $user->can('perform', [$ticket, TicketAction::LAPOR_PERBAIKAN_SELESAI]))
                || ($ticket->status === TicketStatus::PSB_PEMASANGAN && $user->can('perform', [$ticket, TicketAction::PSB_PASANG_SELESAI]))
                || $user->can('resubmitMaterial', $ticket),
            403,
        );
        $technician = User::query()->whereIn('role', Role::stockHolders())->findOrFail((int) $request->query('technician'));
        $warehouse = Warehouse::query()->where('user_id', $technician->id)->first();
        if (! $warehouse) {
            return response()->json((object) []);
        }

        return response()->json((object) SerialUnit::query()->with('item:id,code')
            ->where('warehouse_id', $warehouse->id)
            ->whereNotIn('id', MaterialRequestLine::query()->pending()->whereNotNull('serial_unit_id')->select('serial_unit_id'))
            ->orderBy('serial_number')->get(['id', 'item_id', 'serial_number', 'mac'])
            ->groupBy('item.code')
            ->map(fn ($units) => $units->map(fn (SerialUnit $unit) => ['sn' => $unit->serial_number, 'mac' => $unit->formattedMac()])->values())
            ->all());
    }

    public function perform(Request $request, Ticket $ticket, string $action): RedirectResponse
    {
        $action = TicketAction::tryFrom($action);
        abort_if($action === null || ! $action->isPerformable(), 404);
        $this->authorize('perform', [$ticket, $action]);

        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
            'visit_reason' => ['nullable', 'string', 'max:255'],
            'technician_ids' => ['nullable', 'array'],
            'technician_ids.*' => ['nullable', 'integer'],
            'modem' => ['nullable', 'string', 'max:100'],
            'urgency_level' => ['nullable', Rule::in(TicketWorkflowService::URGENCY_LEVELS)],
            'upgrade_priority' => ['nullable', 'boolean'],
            'category' => ['nullable', Rule::in(TicketCategory::activeNames())],
            'odp' => ['nullable', 'string', 'max:100'],
            'odp_location' => ['nullable', 'string', 'max:255'],
            'odp_distance' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'customer_code' => ['nullable', 'string', 'max:50'],
            ...self::MATERIAL_RULES,
            // The repair resume must say whether anything was taken off the customer; what it was is typed by hand.
            'removed_any' => [Rule::requiredIf($action === TicketAction::LAPOR_PERBAIKAN_SELESAI), 'nullable', Rule::in(['ya', 'tidak'])],
            'removed_devices' => ['nullable', 'array', 'max:10'],
            'removed_devices.*.item' => ['nullable', 'string', 'max:200'],
            'removed_devices.*.name' => ['nullable', 'string', 'max:150'],
            'removed_devices.*.photos' => ['nullable', 'array', 'max:3'],
            'removed_devices.*.photos.*' => DocumentationPhotoStore::rules()['photos.*'],
            'removed_devices.*.serial' => ['nullable', 'string', 'max:100'],
            'removed_devices.*.mac' => ['nullable', 'string', 'max:30'],
            'removed_devices.*.quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'removed_devices.*.condition' => ['nullable', Rule::in(array_keys(RemovedDevice::FIELD_CONDITIONS))],
            'removed_devices.*.notes' => ['nullable', 'string', 'max:255'],
            // What was done on the visit, picked from the Supervisor's list.
            'repair_actions' => ['nullable', 'array', 'max:20'],
            'repair_actions.*' => ['string', Rule::in(RepairAction::activeNames())],
            ...DocumentationPhotoStore::rules(),
        ], ['removed_any.required' => 'Jawab dulu: ada alat yang dicabut dari pelanggan?'] + DocumentationPhotoStore::MESSAGES);

        $ticket = $this->workflow->transition($ticket, $action, $request->user(), $data);

        // Technicians lose access once the ticket leaves the field visit.
        if ($request->user()->cannot('view', $ticket)) {
            return redirect()->route($ticket->isInstallation() && $request->user()->canAccess(Menu::PSB) ? 'installations.index' : 'complaints.index')
                ->with('success', "Tiket {$ticket->ticket_number}: {$action->label()} berhasil");
        }

        return redirect()->route('tickets.show', $ticket)->with('success', "{$action->label()} berhasil disimpan");
    }

    public function updateCustomer(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorize('perform', [$ticket, TicketAction::UBAH_DATA_PELANGGAN]);

        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:150'],
            'customer_phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{8,}$/'],
            'customer_id' => ['nullable', 'string', 'max:50'],
            'customer_address' => ['nullable', 'string', 'max:255'],
        ], [
            'customer_phone.regex' => 'Nomor WhatsApp tidak valid',
        ], [
            'customer_name' => 'nama pelanggan',
            'customer_phone' => 'nomor WhatsApp',
        ]);

        $ticket = $this->workflow->updateCustomer($ticket, $data, $request->user());

        return redirect()->route('tickets.show', $ticket)->with('success', $ticket->hasLocation()
            ? 'Data pelanggan berhasil diperbarui. Titik lokasi tersimpan.'
            : 'Data pelanggan berhasil diperbarui');
    }

    public function resubmitMaterial(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorize('resubmitMaterial', $ticket);
        $data = $request->validate(self::MATERIAL_RULES);
        $this->inventory->resubmitForTicket($ticket, $data['materials'] ?? [], $request->user());
        $message = "Material tiket {$ticket->ticket_number} diajukan ulang, menunggu ACC Gudang";

        // A technician only had the ticket open to fix the material, so they go back to their stock.
        return $request->user()->role === Role::TEKNISI
            ? redirect()->route('warehouses.index')->with('success', $message)
            : back()->with('success', $message);
    }

    public function updateHandling(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorize('perform', [$ticket, TicketAction::UBAH_PENANGANAN]);

        $data = $request->validate([
            'modem' => ['nullable', 'string', 'max:100'],
            'remote_resolution_notes' => ['nullable', 'string', 'max:2000'],
            'technician_notes' => ['nullable', 'string', 'max:2000'],
        ], [], [
            'remote_resolution_notes' => 'solusi remote',
            'technician_notes' => 'laporan teknisi',
        ]);

        $ticket = $this->workflow->updateHandling($ticket, $data, $request->user());

        return redirect()->route('tickets.show', $ticket)->with('success', 'Data penanganan berhasil diperbarui');
    }

    public function attachment(Ticket $ticket, TicketAttachment $attachment): BinaryFileResponse
    {
        $this->authorize('view', $ticket);

        return $attachment->inlineResponse();
    }

    public function whatsapp(Request $request, Ticket $ticket, WhatsAppTemplateService $templates): RedirectResponse
    {
        $this->authorize('contactCustomer', $ticket);

        $type = $request->query('type', 'konfirmasi');
        abort_unless(array_key_exists($type, WhatsAppTemplateService::TYPES), 404);

        return redirect()->away($templates->build($ticket->loadMissing('technicians'), $type)['url']);
    }

    public function destroy(Ticket $ticket): RedirectResponse
    {
        $this->authorize('delete', $ticket);

        // History, attachment rows and technician assignments are removed by cascading foreign keys.
        $photoPaths = $ticket->attachments()->pluck('path')->all();
        $ticket->delete();
        Storage::disk(TicketAttachment::DISK)->delete($photoPaths);

        return redirect()->route($ticket->isInstallation() ? 'installations.index' : 'complaints.index')->with('success', "Tiket {$ticket->ticket_number} berhasil dihapus");
    }
}
