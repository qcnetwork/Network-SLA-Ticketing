<?php

namespace App\Http\Controllers;

use App\Enums\ItemKind;
use App\Enums\Role;
use App\Models\CableRoll;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\SerialUnit;
use App\Models\Stock;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Kabel Roll: fiber cable bought by the roll (dropcore, ADSS, figure-8). Whole rolls are counted, stacked; a roll
 * the warehouse opens to cut from is tracked by its meters, and what each roll gave to whom.
 */
class CableRollController extends Controller
{
    public function __construct(private InventoryService $inventory) {}

    public function index(): View
    {
        $main = Warehouse::main();
        $held = fn (int $itemId) => (int) Stock::query()->where('warehouse_id', $main->id)->where('item_id', $itemId)->value('quantity');
        $types = Item::query()->cableRolls()->where('active', true)->with(['sendAs', 'category'])->orderBy('name')->get()
            ->map(fn (Item $roll) => [
                'roll' => $roll,
                'meter' => $roll->sendAs,
                'whole' => $held($roll->id),
                // Whole rolls by SN, oldest first (the one to open next), and those counted without one.
                'units' => $roll->tracks_serial ? SerialUnit::query()->where('item_id', $roll->id)->where('warehouse_id', $main->id)->orderBy('id')->get(['id', 'serial_number', 'length', 'created_at']) : collect(),
                'loose' => $roll->tracks_serial ? $this->inventory->looseAvailable($main, $roll) : $held($roll->id),
                'opened' => $held($roll->send_as_item_id),
                'rolls' => CableRoll::query()->where('remaining', '!=', 0)
                    ->where(fn ($q) => $q->where('roll_item_id', $roll->id)->orWhere(fn ($q) => $q->where('meter_item_id', $roll->send_as_item_id)->where('is_pool', true)))->with('opener:id,name')->withCount('pieces')->takingOrder()->get(),
                'finished' => CableRoll::query()->where('roll_item_id', $roll->id)->where('is_pool', false)->where('remaining', 0)->count(),
            ]);

        return view('warehouses.cable-rolls', [
            'types' => $types,
            'technicians' => User::stockHolders()->get(),
            'categories' => ItemCategory::query()->ordered()->get(['id', 'name']),
            'suppliers' => Supplier::query()->active()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function show(CableRoll $cableRoll): View
    {
        return view('warehouses.cable-roll', [
            'roll' => $cableRoll->load(['rollItem', 'meterItem', 'opener']),
            'pieces' => $cableRoll->pieces()->with(['movement.toWarehouse.user', 'movement.fromWarehouse', 'movement.ticket', 'movement.takenBy', 'user'])->latest('id')->paginate(50),
        ]);
    }

    public function update(Request $request, CableRoll $cableRoll): RedirectResponse
    {
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:255']]);
        $cableRoll->update(['notes' => $data['notes'] ?? null]);

        return back()->with('success', "Keterangan roll {$cableRoll->code} disimpan");
    }

    public function receive(Request $request): RedirectResponse
    {
        $roll = $this->roll((int) $request->input('roll'));
        // A roll with its own SN keeps the shop it was bought at, like any SN unit.
        [$supplierRules, $supplierMessages] = $roll->tracks_serial ? Supplier::rules() : [[], []];
        $data = $request->validate([
            'count' => [$roll->tracks_serial ? 'nullable' : 'required', 'integer', 'min:1', 'max:10000'],
            'serials' => [$roll->tracks_serial ? 'required' : 'nullable', 'string', 'max:20000'],
            'length' => ['required', 'integer', 'min:1', 'max:100000'],
            'notes' => ['nullable', 'string', 'max:200'],
            ...$supplierRules,
        ], ['serials.required' => 'Scan SN tiap roll, satu per baris', ...$supplierMessages], ['count' => 'jumlah roll', 'length' => 'panjang per roll']);
        // One SN per line (a scanner ends each with Enter), commas also accepted.
        $serials = array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', (string) ($data['serials'] ?? '')))));
        $supplier = $roll->tracks_serial ? Supplier::picked($data) : null;
        $count = $this->inventory->receiveRolls($roll, (int) ($data['count'] ?? 0), $data['length'], $request->user(), $data['notes'] ?? null, $serials, $supplier);

        return back()->with('success', "{$count} roll {$roll->name} masuk Gudang Utama ({$data['length']} {$roll->sendAs->unit} per roll)");
    }

    public function open(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'roll' => ['required', 'integer'],
            'sn' => ['nullable', 'string', 'max:100'],
            'length' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $roll = $this->roll($data['roll']);
        // A roll with SNs is opened by scanning it; without an SN scanned, one counted before SNs is opened.
        $unit = filled($data['sn'] ?? null) ? $this->wholeRoll($roll, $data['sn']) : null;
        $cable = $this->inventory->openRoll($roll, $unit, $data['length'] ?? null, $request->user(), $data['notes'] ?? null);

        return back()->with('success', "Roll {$cable->code} dibuka, {$cable->length} {$cable->meterItem->unit} masuk stok bukaan");
    }

    public function cut(Request $request): RedirectResponse
    {
        $holder = fn () => Rule::exists('users', 'id')->whereIn('role', array_map(fn (Role $role) => $role->value, Role::stockHolders()))->where('active', true);
        $data = $request->validate([
            'roll' => ['required', 'integer'],
            'meters' => ['required', 'integer', 'min:1', 'max:100000'],
            'source' => ['nullable', 'string'],
            'sn' => ['nullable', 'string', 'max:100'],
            'open_length' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'open_notes' => ['nullable', 'string', 'max:255'],
            'technician_id' => ['required', $holder()],
            'taken_by' => ['nullable', 'integer', $holder()],
            'notes' => ['nullable', 'string', 'max:200'],
        ], ['technician_id.required' => 'Pilih teknisi penerima'], ['meters' => 'panjang potongan']);
        $roll = $this->roll($data['roll']);
        // The roll scanned: an opened one to cut from, or a whole one opened for it. Without a scan: a roll
        // counted before SNs ("baru"), or an opened roll picked from the list (cable without SNs).
        $source = (string) ($data['source'] ?? '');
        $from = null;
        $unit = null;
        if (filled($data['sn'] ?? null)) {
            $from = $this->openedRoll($roll, $data['sn']);
            $unit = $from ? null : $this->wholeRoll($roll, $data['sn']);
        } elseif (ctype_digit($source)) {
            $from = CableRoll::query()->findOrFail((int) $source);
        } elseif ($source !== 'baru') {
            throw ValidationException::withMessages(['sn' => 'Scan SN roll yang dipotong']);
        }
        $open = $from ? null : ['unit' => $unit, 'length' => $data['open_length'] ?? null, 'notes' => $data['open_notes'] ?? null];
        $technician = User::query()->findOrFail($data['technician_id']);
        $takenBy = ($data['taken_by'] ?? null) ? User::query()->find($data['taken_by']) : null;
        $this->inventory->cutCable($roll, $data['meters'], $from, $open, $technician, $request->user(), $data['notes'] ?? null, $takenBy);

        return back()->with('success', "{$data['meters']} {$roll->sendAs->unit} {$roll->sendAs->name} dipotong untuk {$technician->name}");
    }

    /**
     * A new kind of cable in one go: its roll item and its meter item, linked.
     */
    public function storeType(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'roll_code' => ['required', 'string', 'max:30', 'different:meter_code', Rule::unique('items', 'code')],
            'meter_code' => ['required', 'string', 'max:30', Rule::unique('items', 'code')],
            'length' => ['required', 'integer', 'min:1', 'max:100000'],
            'category_id' => ['nullable', Rule::exists('item_categories', 'id')],
        ], [], ['roll_code' => 'kode roll', 'meter_code' => 'kode meter', 'length' => 'panjang per roll']);
        $name = mb_strtoupper(trim($data['name']));
        $roll = DB::transaction(function () use ($data, $name) {
            $common = ['item_category_id' => $data['category_id'] ?? null, 'kind' => ItemKind::KABEL, 'active' => true, 'tracks_serial' => false];
            $meter = Item::query()->create(['code' => mb_strtoupper(trim($data['meter_code'])), 'name' => "{$name} (METER)", 'unit' => 'meter'] + $common);

            // Every roll carries its own SN.
            return Item::query()->create(['code' => mb_strtoupper(trim($data['roll_code'])), 'name' => "{$name} (ROLL)", 'unit' => 'roll',
                'send_as_item_id' => $meter->id, 'send_ratio' => $data['length']] + ['tracks_serial' => true] + $common);
        });

        return back()->with('success', "Kabel {$name} ditambahkan: {$roll->code} (roll) dikirim ke teknisi sebagai {$roll->sendAs->code} (meter)");
    }

    /**
     * Whole rolls to a technician, scanned: each arrives as its own length in meters.
     */
    public function send(Request $request): RedirectResponse
    {
        $holder = fn () => Rule::exists('users', 'id')->whereIn('role', array_map(fn (Role $role) => $role->value, Role::stockHolders()))->where('active', true);
        $data = $request->validate([
            'roll' => ['required', 'integer'],
            'serials' => ['required', 'string', 'max:20000'],
            'technician_id' => ['required', $holder()],
            'taken_by' => ['nullable', 'integer', $holder()],
            'notes' => ['nullable', 'string', 'max:200'],
        ], ['serials.required' => 'Scan SN roll yang dikirim', 'technician_id.required' => 'Pilih teknisi penerima']);
        $roll = $this->roll($data['roll']);
        $serials = array_values(array_unique(array_filter(array_map(fn ($sn) => SerialUnit::normalizeSerial($sn), preg_split('/[\r\n,;]+/', $data['serials'])))));
        $other = SerialUnit::query()->whereIn('serial_number', $serials)->where('item_id', '!=', $roll->id)->value('serial_number');
        if ($other) {
            throw ValidationException::withMessages(['serials' => "SN {$other} bukan roll {$roll->code}"]);
        }
        $technician = User::query()->findOrFail($data['technician_id']);
        $takenBy = ($data['taken_by'] ?? null) ? User::query()->find($data['taken_by']) : null;
        try {
            $count = $this->inventory->sendSerials($serials, $technician, $request->user(), $data['notes'] ?? null, $takenBy);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['serials' => collect($e->errors())->flatten()->first()]);
        }

        return back()->with('success', "{$count} roll {$roll->sendAs->name} dikirim utuh ke {$technician->name}");
    }

    /** An opened roll of this cable by its code (the roll's SN). */
    private function openedRoll(Item $roll, string $sn): ?CableRoll
    {
        $roll = CableRoll::query()->where('meter_item_id', $roll->send_as_item_id)->where('is_pool', false)
            ->where('code', SerialUnit::normalizeSerial($sn))->first();
        if ($roll && $roll->remaining < 1) {
            throw ValidationException::withMessages(['sn' => "Roll {$roll->code} sudah habis"]);
        }

        return $roll;
    }

    /** A whole roll of this cable by its SN. */
    private function wholeRoll(Item $roll, string $sn): SerialUnit
    {
        $number = SerialUnit::normalizeSerial($sn);
        $unit = SerialUnit::query()->where('serial_number', $number)->first();
        if (! $unit || $unit->item_id !== $roll->id) {
            throw ValidationException::withMessages(['sn' => "SN {$number} bukan roll {$roll->code}"]);
        }
        if ($unit->warehouse_id !== Warehouse::main()->id) {
            throw ValidationException::withMessages(['sn' => "Roll {$number} tidak ada di Gudang Utama (posisi: {$unit->location()})"]);
        }

        return $unit;
    }

    private function roll(int $id): Item
    {
        return Item::query()->cableRolls()->with('sendAs')->findOrFail($id);
    }
}
