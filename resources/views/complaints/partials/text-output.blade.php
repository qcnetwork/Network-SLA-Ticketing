{{-- Ready-to-send text with copy and share buttons, for a component that spreads copyText (copy-text.js). --}}
<section class="card space-y-3 self-start p-5 lg:sticky lg:top-20">
    <div>
        <label for="output_text" class="font-semibold">Teks siap kirim</label>
        <p class="text-xs text-slate-500">Boleh diedit dulu. Editan tidak disimpan dan ditulis ulang kalau pilihan diubah.</p>
    </div>
    <textarea id="output_text" x-ref="text" x-model="text" rows="22" class="input"></textarea>
    <div class="flex flex-wrap gap-2">
        <button type="button" @click="copy()" :disabled="selected.length === 0" class="btn-primary flex-1">
            <i data-lucide="clipboard-check" class="h-4 w-4"></i><span x-text="copied ? 'Tersalin' : 'Salin List'">Salin List</span>
        </button>
        <button type="button" x-show="canShare" x-cloak @click="share()" :disabled="selected.length === 0" class="btn-secondary flex-1">
            <i data-lucide="share-2" class="h-4 w-4"></i>Bagikan
        </button>
    </div>
    <p x-show="failed" x-cloak class="text-xs text-rose-600">Gagal menyalin otomatis. Teksnya sudah diblok, tekan Ctrl+C.</p>
</section>
