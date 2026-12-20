<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithPages;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerMaterial;
use App\Models\SerialUnit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The SN-tracked devices at customers (modems / ONTs from Gudang Pelanggan), read-only: which SN sits at which
 * customer, and which customer an SN belongs to. A device taken off keeps its row with removed_at, so another
 * application can follow the changes with ?updated_since= and ?status=all.
 */
class DeviceController extends Controller
{
    use RespondsWithPages;

    /**
     * Devices at customers, page by page. ?q= searches SN, MAC and customer ID; ?status= installed (default),
     * removed or all.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'customer_id' => ['nullable', 'string', 'max:50'],
            'item' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'in:installed,removed,all'],
            'updated_since' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $search = trim((string) ($data['q'] ?? ''));

        $devices = $this->devices($data['status'] ?? 'installed')
            ->when($search !== '', fn (Builder $query) => $this->matching($query, $search))
            ->when($data['customer_id'] ?? null, fn (Builder $query, string $code) => $query->ofCustomer($code))
            ->when($data['item'] ?? null, fn (Builder $query, string $code) => $query->whereHas('item', fn ($q) => $q->where('code', $code)))
            ->when($data['updated_since'] ?? null, fn (Builder $query, string $since) => $query->where('updated_at', '>', Carbon::parse($since)))
            ->orderBy('id')
            ->paginate($data['per_page'] ?? 100)
            ->withQueryString();
        $names = $this->customerNames(collect($devices->items())->pluck('customer_code'));

        return $this->page($devices, fn (CustomerMaterial $device) => $this->present($device, $names));
    }

    /**
     * Who holds this SN: the customer it is installed at now, or else the last one it was taken off.
     */
    public function show(string $serial): JsonResponse
    {
        $device = $this->devices('all')
            ->where('serial_number', SerialUnit::normalizeSerial($serial))
            ->orderByRaw('case when removed_at is null then 0 else 1 end')->orderByDesc('removed_at')->orderByDesc('id')
            ->first();
        abort_unless($device, 404, 'SN tidak ditemukan di pelanggan mana pun');

        return response()->json(['data' => $this->present($device, $this->customerNames(collect([$device->customer_code])))]);
    }

    /**
     * One customer's devices: installed now, or with ?include_removed=1 also the ones taken off.
     */
    public function ofCustomer(Request $request, string $code): JsonResponse
    {
        $request->validate(['include_removed' => ['nullable', 'boolean']]);
        $customer = Customer::query()->withCode($code)->first();
        $devices = $this->devices($request->boolean('include_removed') ? 'all' : 'installed')->ofCustomer($code)
            ->orderByRaw('case when removed_at is null then 0 else 1 end')->orderByDesc('installed_at')->orderByDesc('id')->get();
        abort_if(! $customer && ! CustomerMaterial::query()->ofCustomer($code)->exists(), 404, 'Pelanggan tidak ditemukan');

        $names = $customer ? collect([mb_strtolower($customer->code) => $customer->name]) : collect();

        return response()->json([
            'customer' => ['id' => $customer?->code ?? $devices->first()?->customer_code ?? $code, 'name' => $customer?->name],
            'data' => $devices->map(fn (CustomerMaterial $device) => $this->present($device, $names))->values(),
        ]);
    }

    private function devices(string $status): Builder
    {
        return CustomerMaterial::query()
            ->with(['item:id,code,name', 'ticket:id,ticket_number'])
            ->whereNotNull('serial_number')->where('serial_number', '!=', '')
            ->when($status === 'installed', fn (Builder $query) => $query->installed())
            ->when($status === 'removed', fn (Builder $query) => $query->whereNotNull('removed_at'));
    }

    private function matching(Builder $query, string $search): Builder
    {
        $sn = SerialUnit::normalizeSerial($search);
        $mac = preg_replace('/[^0-9A-F]/', '', strtoupper($search));

        return $query->where(fn (Builder $w) => $w->where('serial_number', 'like', "%{$sn}%")
            ->orWhere(DB::raw('lower(customer_code)'), mb_strtolower($search))
            ->when(strlen($mac) >= 4, fn (Builder $w) => $w->orWhere('mac', 'like', "%{$mac}%")));
    }

    /**
     * @param  Collection<int, string>  $codes
     * @return Collection<string, string> names keyed by lower-case customer ID
     */
    private function customerNames(Collection $codes): Collection
    {
        return Customer::query()->whereIn(DB::raw('lower(code)'), $codes->map(fn ($code) => mb_strtolower($code))->unique()->values())
            ->pluck('name', 'code')->mapWithKeys(fn ($name, $code) => [mb_strtolower($code) => $name]);
    }

    /**
     * @param  Collection<string, string>  $names
     * @return array<string, mixed>
     */
    private function present(CustomerMaterial $device, Collection $names): array
    {
        return [
            'serial_number' => $device->serial_number,
            'mac' => $device->formattedMac(),
            'item' => ['code' => $device->item?->code, 'name' => $device->item_name],
            'customer' => ['id' => $device->customer_code, 'name' => $names->get(mb_strtolower($device->customer_code))],
            'is_installed' => $device->isInstalled(),
            'installed_at' => $device->installed_at?->toDateString(),
            'technician' => $device->technician,
            'ticket_number' => $device->ticket?->ticket_number,
            'removed_at' => $device->removed_at?->toIso8601String(),
            'removed_reason' => $device->removed_reason,
            'updated_at' => $device->updated_at?->toIso8601String(),
        ];
    }
}
