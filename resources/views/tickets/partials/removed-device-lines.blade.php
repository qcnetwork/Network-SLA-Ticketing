{{-- Repair resume: was anything taken off the customer? Must be answered. Each device is picked from the warehouse's
     Master Barang (or "Lainnya" and typed by hand); an item tracked by SN asks for its SN (and MAC when the warehouse
     scans one), and up to 3 photos go along. Posts removed_any and
     removed_devices[n][item, name, serial, mac, quantity, condition, notes, photos[]].
     A repair action that swaps a device (Ganti modem) asks for the old one here: it answers "Ya", adds a device limited
     to the action's category (or its one item), and takes it back off when the action is untapped. --}}
@php
    $blank = ['item' => '', 'name' => '', 'serial' => '', 'mac' => '', 'quantity' => 1, 'condition' => 'TIDAK_TAHU', 'notes' => '', 'category' => null, 'fromAction' => null];
    $oldDevices = collect(array_values(old('removed_devices', [])) ?: [$blank])
        ->map(fn ($device, $index) => array_merge($blank, $device, ['uid' => $index]))->all();
    // Cable is left out: it is not taken back.
    $removableItems = App\Models\Item::query()->with('category:id,name')->where('active', true)
        ->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', '!=', App\Enums\ItemKind::KABEL->value))
        ->orderBy('name')->get(['id', 'item_category_id', 'code', 'name', 'tracks_serial', 'scans_mac']);
    $itemFlags = $removableItems->mapWithKeys(fn ($item) => [$item->code => ['serial' => (bool) $item->tracks_serial, 'mac' => (bool) $item->scans_mac]]);
    $catalog = $removableItems->sortBy(fn ($item) => [$item->category?->name ?? 'Tanpa kategori', $item->name])->values()
        ->map(fn ($item) => ['code' => $item->code, 'name' => $item->name, 'category' => $item->item_category_id, 'group' => $item->category?->name ?? 'Tanpa kategori']);
    $removedError = collect($errors->get('removed_devices.*'))->flatten()->first();
@endphp
<div x-data="{
        answer: @js((string) old('removed_any', '')), devices: @js($oldDevices), blank: @js($blank), items: @js((object) $itemFlags->all()), catalog: @js($catalog), next: 100,
        options(device) { return device.category ? this.catalog.filter((item) => String(item.category) === String(device.category)) : this.catalog },
        groupsOf(device) { return [...new Set(this.options(device).map((item) => item.group))] },
        add(detail) {
            const spec = detail.spec || {};
            const device = { ...this.blank, uid: this.next++, fromAction: detail.action, notes: detail.name };
            if (spec.type === 'category') {
                device.category = spec.ref;
                const only = this.options(device);
                if (only.length === 1) device.item = only[0].code;
            } else if (spec.type === 'item' && this.catalog.some((item) => item.code === spec.ref)) {
                device.item = spec.ref;
            }
            const untouched = this.devices.length === 1 && ! this.devices[0].item && ! this.devices[0].name && ! this.devices[0].serial;
            this.devices = untouched ? [device] : [...this.devices, device];
            this.answer = 'ya';
        },
        drop(detail) {
            const left = this.devices.filter((device) => device.fromAction !== detail.action);
            if (left.length === this.devices.length) return;
            this.devices = left.length ? left : [{ ...this.blank, uid: this.next++ }];
            if (! left.length) this.answer = '';
        },
    }" @repair-device-add.window="add($event.detail)" @repair-device-drop.window="drop($event.detail)" class="rounded-lg border border-slate-200 p-3">
    <p class="text-sm font-semibold text-slate-800">Ada alat yang dicabut dari pelanggan? <span class="text-rose-600">*</span></p>
    <p class="mb-2 text-xs text-slate-500">Mis. modem / router lama yang diganti. Alat cabutan wajib diserahkan ke Gudang paling lambat {{ App\Models\RemovedDevice::DAYS_TO_RETURN }} hari.</p>
    <div class="flex gap-2 text-sm">
        <label class="flex flex-1 cursor-pointer items-center justify-center gap-2 rounded-lg border px-3 py-2 font-medium" :class="answer === 'tidak' ? 'border-indigo-600 bg-indigo-50 text-indigo-700' : 'border-slate-200 text-slate-600'">
            <input type="radio" name="removed_any" value="tidak" x-model="answer" class="sr-only" required>Tidak ada
        </label>
        <label class="flex flex-1 cursor-pointer items-center justify-center gap-2 rounded-lg border px-3 py-2 font-medium" :class="answer === 'ya' ? 'border-amber-500 bg-amber-50 text-amber-800' : 'border-slate-200 text-slate-600'">
            <input type="radio" name="removed_any" value="ya" x-model="answer" class="sr-only">Ya, ada
        </label>
    </div>
    <x-field-error name="removed_any" />

    <template x-if="answer === 'ya'">
        <div class="mt-3 space-y-3">
            <template x-for="(device, index) in devices" :key="device.uid">
                <div class="space-y-2 rounded-lg bg-slate-50 p-2.5">
                    <div class="flex items-center gap-2">
                        <select :name="`removed_devices[${index}][item]`" x-model="device.item" class="input flex-1">
                            <option value="">Lainnya (tidak ada di daftar)</option>
                            <template x-for="group in groupsOf(device)" :key="group">
                                <optgroup :label="group">
                                    <template x-for="item in options(device).filter((option) => option.group === group)" :key="item.code">
                                        <option :value="item.code" :selected="item.code === device.item" x-text="`${item.name} (${item.code})`"></option>
                                    </template>
                                </optgroup>
                            </template>
                        </select>
                        <button type="button" x-show="devices.length > 1" @click="devices.splice(index, 1)" class="shrink-0 text-xs font-semibold text-slate-400 hover:text-rose-600">Hapus</button>
                    </div>
                    <input x-show="! device.item" :name="`removed_devices[${index}][name]`" x-model="device.name" :required="! device.item" :disabled="!! device.item"
                        class="input" maxlength="150" placeholder="Nama alat, mis. Router TP-Link, Adaptor 12V">

                    {{-- An item tracked by SN needs its SN; anything else may still have one. --}}
                    <div class="grid gap-2" :class="items[device.item]?.mac || ! device.item ? 'grid-cols-2' : 'grid-cols-1'">
                        <input :name="`removed_devices[${index}][serial]`" x-model="device.serial" :required="!! items[device.item]?.serial" class="input font-mono" maxlength="100"
                            :placeholder="items[device.item]?.serial ? 'SN (wajib)' : 'SN (jika ada)'">
                        <input x-show="items[device.item]?.mac || ! device.item" :name="`removed_devices[${index}][mac]`" x-model="device.mac" class="input font-mono" maxlength="30" placeholder="MAC (opsional)">
                    </div>
                    <div class="grid gap-2" :class="items[device.item]?.serial ? 'grid-cols-1' : 'grid-cols-3'">
                        <select :name="`removed_devices[${index}][condition]`" x-model="device.condition" class="input" :class="items[device.item]?.serial ? '' : 'col-span-2'">
                            @foreach (App\Models\RemovedDevice::FIELD_CONDITIONS as $value => $label)
                                <option value="{{ $value }}">Kondisi: {{ $label }}</option>
                            @endforeach
                        </select>
                        <input x-show="! items[device.item]?.serial" type="number" min="1" max="1000" :name="`removed_devices[${index}][quantity]`" x-model="device.quantity" class="input" title="Jumlah">
                    </div>
                    <input :name="`removed_devices[${index}][notes]`" x-model="device.notes" class="input" maxlength="255" placeholder="Catatan (opsional), mis. adaptor ikut dicabut">
                    <label class="block text-xs text-slate-500">
                        Foto alat (opsional, maks. 3), mis. label SN atau kondisi fisik
                        <input type="file" :name="`removed_devices[${index}][photos][]`" accept="image/*" multiple
                            @change="if ($event.target.files.length > 3) { alert('Maksimal 3 foto per alat'); $event.target.value = '' }"
                            class="mt-1 block w-full text-xs file:mr-2 file:rounded-md file:border-0 file:bg-indigo-50 file:px-3 file:py-1.5 file:font-semibold file:text-indigo-700">
                    </label>
                </div>
            </template>
            <button type="button" x-show="devices.length < 10" @click="devices.push({ ...blank, uid: next++ })" class="btn-secondary w-full text-sm">
                + Tambah alat lain
            </button>
        </div>
    </template>
    <x-field-error name="removed_devices" />
    @if ($removedError)
        <p class="mt-1 text-xs text-rose-600">{{ $removedError }}</p>
    @endif
</div>
