<?php

namespace App\Http\Controllers;

use App\Models\SerialUnit;
use App\Models\Supplier;
use App\Services\ModemSheetSync;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The shops SN-tracked stock is bought at (Toko asal), with how many units each one supplied.
 */
class SupplierController extends Controller
{
    public function index(): View
    {
        return view('suppliers.index', [
            'suppliers' => Supplier::query()
                ->withCount(['serialUnits', 'serialUnits as idle_count' => fn (Builder $query) => $query->whereNotNull('warehouse_id')])
                ->orderByDesc('active')->orderBy('name')->get(),
            'withoutSupplier' => SerialUnit::query()->whereNull('supplier_id')->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $supplier = Supplier::query()->create($this->validated($request) + ['active' => true]);

        return back()->with('success', "Toko {$supplier->name} ditambahkan");
    }

    public function update(Request $request, Supplier $supplier): RedirectResponse
    {
        $data = $this->validated($request, $supplier) + ['active' => $request->boolean('active')];
        $renamed = $data['name'] !== $supplier->name;
        $supplier->update($data);
        // The modem sheet names a tab after the shop: its rows move to the new name on the next push.
        if ($renamed) {
            $supplier->serialUnits()->update(['modem_sheet_synced_at' => null]);
            app(ModemSheetSync::class)->queue();
        }

        return back()->with('success', "Toko {$supplier->name} diperbarui");
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Supplier $supplier = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('suppliers', 'name')->ignore($supplier)],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], ['name.unique' => 'Toko ini sudah ada'], ['name' => 'nama toko', 'phone' => 'nomor WA', 'address' => 'alamat']);
        $data['name'] = preg_replace('/\s+/', ' ', trim($data['name']));
        // The same shop typed in another case is still the same shop.
        if (Supplier::query()->when($supplier, fn (Builder $query) => $query->whereKeyNot($supplier->id))->whereRaw('lower(name) = ?', [mb_strtolower($data['name'])])->exists()) {
            throw ValidationException::withMessages(['name' => 'Toko ini sudah ada']);
        }

        return $data;
    }
}
