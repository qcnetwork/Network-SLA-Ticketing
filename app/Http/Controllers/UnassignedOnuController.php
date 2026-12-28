<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\CustomerMaterial;
use App\Models\SerialUnit;
use App\Models\UnassignedOnu;
use App\Services\CustomerMaterialService;
use App\Services\CustomerNameMatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * SN Terpakai Tanpa Pelanggan: SNs in use on the OLTs whose customer is not known, each with the customers whose
 * names come closest, to be paired by hand a few at a time. Pairing records the SN in Gudang Pelanggan.
 */
class UnassignedOnuController extends Controller
{
    private const CANDIDATES = 4;

    public function index(Request $request): View
    {
        $this->authorizeStaff($request);
        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'olt' => (string) $request->query('olt', ''),
            'status' => in_array($request->query('status'), ['online', 'offline'], true) ? $request->query('status') : '',
            'ignored' => $request->boolean('ignored'),
        ];
        $sn = SerialUnit::normalizeSerial($filters['q']);

        $onus = UnassignedOnu::query()->waiting()
            ->when($filters['ignored'], fn (Builder $query) => $query->whereNotNull('ignored_at'), fn (Builder $query) => $query->whereNull('ignored_at'))
            ->when($filters['q'] !== '', fn (Builder $query) => $query->where(fn (Builder $w) => $w->where('name', 'like', "%{$filters['q']}%")->orWhere('serial_number', 'like', "%{$sn}%")))
            ->when($filters['olt'] !== '', fn (Builder $query) => $query->where('olt', $filters['olt']))
            ->when($filters['status'] !== '', fn (Builder $query) => $query->where('online', $filters['status'] === 'online'))
            // The ones in use now first, and of those the ones that already have a likely customer.
            ->orderByDesc('online')->orderByRaw('case when suggested_code is null then 1 else 0 end')->orderBy('name')->orderBy('id')
            ->paginate(15)->withQueryString();

        $open = UnassignedOnu::query()->waiting()->whereNull('ignored_at');

        return view('unassigned-onus.index', [
            'filters' => $filters,
            'onus' => $onus,
            'candidates' => $this->candidates(collect($onus->items())),
            'olts' => UnassignedOnu::query()->whereNotNull('olt')->distinct()->orderBy('olt')->pluck('olt'),
            'stats' => [
                'online' => (clone $open)->where('online', true)->count(),
                'offline' => (clone $open)->where('online', false)->count(),
                'suggested' => (clone $open)->whereNotNull('suggested_code')->count(),
                'ignored' => UnassignedOnu::query()->waiting()->whereNotNull('ignored_at')->count(),
            ],
        ]);
    }

    /**
     * Any customer, for when none of the candidates is right: by ID, name or phone, with the SN they have already.
     */
    public function search(Request $request): JsonResponse
    {
        $this->authorizeStaff($request);
        $term = trim((string) $request->query('q', ''));
        if (mb_strlen($term) < 2) {
            return response()->json([]);
        }
        $customers = Customer::query()->search($term)
            ->orderByRaw('case when lower(code) = ? then 0 else 1 end', [mb_strtolower($term)])
            ->orderBy('name')->limit(8)->get(['code', 'name', 'address']);
        $serials = $this->serialsOf($customers->pluck('code'));

        return response()->json($customers->map(fn (Customer $customer) => [
            'code' => $customer->code,
            'name' => $customer->name,
            'address' => $customer->address,
            'serials' => $serials->get(mb_strtolower($customer->code), ''),
        ]));
    }

    /**
     * Record the SN at the customer. A customer who has an SN already is only given another when the page showed
     * that and the user went on (allow_second).
     */
    public function pair(Request $request, UnassignedOnu $unassignedOnu, CustomerMaterialService $materials): RedirectResponse
    {
        $this->authorizeStaff($request);
        $data = $request->validate(['customer_code' => ['required', 'string', 'max:50'], 'allow_second' => ['nullable', 'boolean']]);

        $customer = DB::transaction(function () use ($request, $unassignedOnu, $materials, $data) {
            // Two people pairing the same SN: the second waits here, then finds it taken.
            $onu = UnassignedOnu::query()->lockForUpdate()->findOrFail($unassignedOnu->id);
            $fail = fn (string $message) => throw ValidationException::withMessages(['customer_code' => $message]);

            $customer = Customer::query()->withCode($data['customer_code'])->first() ?? $fail("ID Pelanggan {$data['customer_code']} tidak ditemukan");
            $holder = CustomerMaterial::query()->installed()->where('serial_number', $onu->serial_number)->value('customer_code');
            if ($holder !== null) {
                $fail("SN {$onu->serial_number} sudah tercatat di ".$materials->customerLabel($holder));
            }
            $unit = SerialUnit::query()->with('item')->where('serial_number', $onu->serial_number)->first();
            if ($unit?->warehouse_id !== null) {
                $fail("SN {$onu->serial_number} masih tercatat di stok gudang / teknisi");
            }
            $has = $this->serialsOf(collect([$customer->code]))->first();
            if ($has && ! $request->boolean('allow_second')) {
                $fail("{$customer->name} sudah punya SN {$has}. Pilih lagi kalau memang modem kedua.");
            }
            $materials->recordFromOlt($customer, $onu->serial_number, trim("Modem / ONT {$onu->brand}"), $onu->port(), $unit, today(), $request->user());

            return $customer;
        });

        return back()->with('success', "SN {$unassignedOnu->serial_number} dipasangkan ke {$customer->name} ({$customer->code})");
    }

    /**
     * Set an SN aside (not a customer's, or nobody knows), or bring it back to the list.
     */
    public function ignore(Request $request, UnassignedOnu $unassignedOnu): RedirectResponse
    {
        $this->authorizeStaff($request);
        $ignore = $unassignedOnu->ignored_at === null;
        $unassignedOnu->update(['ignored_at' => $ignore ? now() : null, 'ignored_by' => $ignore ? $request->user()->id : null]);

        return back()->with('success', "SN {$unassignedOnu->serial_number} ".($ignore ? 'dilewati' : 'dikembalikan ke daftar'));
    }

    private function authorizeStaff(Request $request): void
    {
        abort_if($request->user()->role === Role::TEKNISI, 403);
    }

    /**
     * For each SN: the customer the matching pointed at, those having all its words, then the closest names.
     *
     * @param  Collection<int, UnassignedOnu>  $onus
     * @return array<int, list<array{customer: Customer, score: ?int, suggested: bool, serials: string}>>
     */
    private function candidates(Collection $onus): array
    {
        if ($onus->isEmpty()) {
            return [];
        }
        $directory = Customer::query()->get(['id', 'code', 'name', 'address']);
        $matcher = new CustomerNameMatcher($directory);
        $byCode = $directory->keyBy('code');

        $found = [];
        foreach ($onus as $onu) {
            $closest = $matcher->closest($onu->name, self::CANDIDATES);
            $scores = collect($closest)->mapWithKeys(fn ($candidate) => [$candidate[1]->id => $candidate[0]]);
            $suggested = $onu->suggested_code !== null ? $byCode->get($onu->suggested_code) : null;
            $found[$onu->id] = collect([$suggested, ...array_slice($matcher->withSameWords($onu->name), 0, 2), ...array_column($closest, 1)])
                ->filter()->unique('id')->take(self::CANDIDATES)
                ->map(fn (Customer $customer) => ['customer' => $customer, 'score' => $scores->get($customer->id), 'suggested' => $suggested !== null && $customer->is($suggested)])
                ->values()->all();
        }
        $serials = $this->serialsOf(collect($found)->flatten(1)->map(fn ($candidate) => $candidate['customer']->code)->unique());

        return array_map(fn ($list) => array_map(fn ($candidate) => $candidate + ['serials' => $serials->get(mb_strtolower($candidate['customer']->code), '')], $list), $found);
    }

    /**
     * @param  Collection<int, string>  $codes
     * @return Collection<string, string> the SNs installed at each customer, by lower-case ID
     */
    private function serialsOf(Collection $codes): Collection
    {
        return CustomerMaterial::query()->installed()->whereNotNull('serial_number')
            ->whereIn(DB::raw('lower(customer_code)'), $codes->map(fn ($code) => mb_strtolower($code))->values())
            ->get(['customer_code', 'serial_number'])
            ->groupBy(fn ($material) => mb_strtolower($material->customer_code))
            ->map(fn ($materials) => $materials->pluck('serial_number')->implode(', '));
    }
}
