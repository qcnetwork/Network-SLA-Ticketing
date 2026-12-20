{{-- Who the cable goes to on the Kabel Roll page: the technician, and who picks it up for them. --}}
<div class="grid gap-2 sm:grid-cols-2">
    <div>
        <label class="label">Untuk teknisi</label>
        <select name="technician_id" class="input" required>
            <option value="">Pilih teknisi</option>
            @foreach ($technicians as $technician)
                <option value="{{ $technician->id }}" @selected($mine && (string) old('technician_id') === (string) $technician->id)>{{ $technician->name }}</option>
            @endforeach
        </select>
        @if ($mine)
            <x-field-error name="technician_id" />
        @endif
    </div>
    <div>
        <label class="label">Diambil oleh (opsional)</label>
        <select name="taken_by" class="input">
            <option value="">Teknisi itu sendiri</option>
            @foreach ($technicians as $technician)
                <option value="{{ $technician->id }}" @selected($mine && (string) old('taken_by') === (string) $technician->id)>{{ $technician->name }}</option>
            @endforeach
        </select>
        @if ($mine)
            <x-field-error name="taken_by" />
        @endif
    </div>
</div>
