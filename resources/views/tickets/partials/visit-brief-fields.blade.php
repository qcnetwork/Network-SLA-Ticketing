{{-- Helpdesk's brief for a site visit, saved on the ticket and shown to the technician on site. $prefix keeps the ids apart when two forms carry it. --}}
<div class="space-y-3 rounded-lg border border-orange-200 bg-orange-50/60 p-3">
    <p class="flex items-center gap-1.5 text-xs font-semibold tracking-wide text-orange-800 uppercase"><i data-lucide="clipboard-list" class="h-3.5 w-3.5"></i>Brief Kunjungan Teknisi</p>
    <div>
        <label class="label" for="{{ $prefix }}_visit_reason">Kenapa perlu kunjungan <span class="text-rose-500">*</span></label>
        <input id="{{ $prefix }}_visit_reason" name="visit_reason" value="{{ old('visit_reason', $ticket->visit_reason) }}" class="input" required maxlength="255"
            placeholder="Contoh: Redaman -31 dBm dari OLT, tidak bisa diperbaiki remote">
        <x-field-error name="visit_reason" />
    </div>
    <div>
        <label class="label" for="{{ $prefix }}_visit_action">Yang harus dikerjakan teknisi di lokasi <span class="text-rose-500">*</span></label>
        <textarea id="{{ $prefix }}_visit_action" name="visit_action" rows="3" class="input" required maxlength="2000"
            placeholder="Contoh: Cek konektor di ODP tiang 14, ukur redaman di rumah pelanggan, ganti patchcord bila rusak">{{ old('visit_action', $ticket->visit_action) }}</textarea>
        <x-field-error name="visit_action" />
    </div>
</div>
