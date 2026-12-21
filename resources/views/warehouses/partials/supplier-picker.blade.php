{{-- The shop an SN batch was bought at (Toko asal): one of the list, or a new one typed here. Every unit keeps it,
     even once installed, so a faulty one goes back to the right shop. Needs $suppliers; $selected preselects a shop id; $old says whether to
     refill the previous input (the form it belongs to was the one sent). --}}
@php($refill = $old ?? true)
<div x-data="{ supplier: @js((string) ($refill ? old('supplier', $selected ?? '') : ($selected ?? ''))) }">
    <label class="label" for="{{ $id ?? 'supplier' }}">{{ $label ?? 'Toko asal' }}</label>
    <select id="{{ $id ?? 'supplier' }}" name="supplier" x-model="supplier" class="input" :required="{{ $requiredWhen ?? 'true' }}" :disabled="! ({{ $requiredWhen ?? 'true' }})">
        <option value="">Pilih toko tempat beli...</option>
        @foreach ($suppliers as $supplier)
            <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
        @endforeach
        <option value="baru">+ Toko baru...</option>
    </select>
    <input x-show="supplier === 'baru'" x-cloak name="supplier_name" value="{{ $refill ? old('supplier_name') : '' }}" class="input mt-2" maxlength="100"
        :required="supplier === 'baru'" :disabled="supplier !== 'baru'" placeholder="Nama toko, mis. Toko Sinar Jaya">
    @if ($hint ?? true)
        <p class="mt-1 text-xs text-slate-500">Tersimpan di setiap SN batch ini, juga setelah dipasang ke pelanggan, untuk retur ke toko.</p>
    @endif
    @if ($refill)
        <x-field-error name="supplier" />
        <x-field-error name="supplier_name" />
    @endif
</div>
