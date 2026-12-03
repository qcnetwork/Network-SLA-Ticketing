{{-- Why the technician has to go on site (a ticket or a gamas), saved for the technician and other applications (API).
     $prefix keeps the ids apart when two forms carry it; $value is the reason saved so far. --}}
<div class="rounded-lg border border-orange-200 bg-orange-50/60 p-3">
    <label class="label" for="{{ $prefix }}_visit_reason">Kenapa perlu kunjungan teknisi <span class="text-rose-500">*</span></label>
    <input id="{{ $prefix }}_visit_reason" name="visit_reason" value="{{ old('visit_reason', $value) }}" class="input" required maxlength="255"
        placeholder="{{ $placeholder ?? 'Contoh: Redaman -31 dBm dari OLT, tidak bisa diperbaiki remote' }}">
    <x-field-error name="visit_reason" />
</div>
