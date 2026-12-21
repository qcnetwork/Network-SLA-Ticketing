<x-layouts.app title="Pengaturan">
    <div class="mx-auto max-w-2xl space-y-6">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Pengaturan</h1>
            <p class="text-sm text-slate-500">Pilihan tiket, integrasi bot Telegram, dan nomor CS.</p>
        </div>

        <div class="card divide-y divide-slate-100">
            <h2 class="flex items-center gap-2 p-6 pb-4 font-semibold"><i data-lucide="clipboard-list" class="h-4 w-4 text-indigo-600"></i>Pilihan Tiket</h2>
            @foreach ([
                ['route' => 'categories.index', 'icon' => 'tag', 'title' => 'Kategori Kendala', 'description' => 'Pilihan kategori saat membuat tiket dan mengubah kategori.', 'count' => $categoryCount],
                ['route' => 'repair-actions.index', 'icon' => 'wrench', 'title' => 'Tindakan Perbaikan', 'description' => 'Pilihan tindakan teknisi di laporan perbaikan, beserta material yang otomatis terisi.', 'count' => $repairActionCount],
                ['route' => 'modems.index', 'icon' => 'router', 'title' => 'Jenis Modem / ONT', 'description' => 'Saran tipe modem saat Helpdesk mencatat perangkat pelanggan.', 'count' => $modemCount],
                ['route' => 'packages.index', 'icon' => 'package', 'title' => 'Paket Layanan', 'description' => 'Pilihan paket saat CS membuat tiket Pasang Baru (PSB).', 'count' => $packageCount],
            ] as $link)
                <a href="{{ route($link['route']) }}" class="flex items-center gap-3 px-6 py-4 transition hover:bg-slate-50">
                    <i data-lucide="{{ $link['icon'] }}" class="h-5 w-5 shrink-0 text-slate-400"></i>
                    <div class="min-w-0 flex-1">
                        <div class="font-medium text-slate-800">{{ $link['title'] }}</div>
                        <div class="text-sm text-slate-500">{{ $link['description'] }}</div>
                    </div>
                    <span class="shrink-0 text-xs text-slate-500">{{ $link['count'] }} aktif</span>
                    <i data-lucide="chevron-right" class="h-4 w-4 shrink-0 text-slate-300"></i>
                </a>
            @endforeach
        </div>

        <form method="POST" action="{{ route('settings.update') }}" class="card space-y-4 p-6">
            @csrf
            @method('PUT')
            <h2 class="flex items-center gap-2 font-semibold"><i data-lucide="send" class="h-4 w-4 text-sky-600"></i>Bot Telegram</h2>
            <p class="text-sm text-slate-500">Kosongkan token atau Chat ID untuk memakai mode simulator. Pesan hanya tampil di Feed Telegram dan tidak dikirim ke Telegram.</p>

            <div>
                <label class="label" for="bot_token">Bot Token</label>
                {{-- The stored token is never sent back to the browser; a blank field keeps it. --}}
                <input id="bot_token" name="bot_token" type="password" class="input font-mono" autocomplete="off"
                       placeholder="{{ filled($settings['bot_token']) ? '•••••••• tersimpan · isi untuk mengganti' : '123456789:ABCdef...' }}">
                <x-field-error name="bot_token" />
                @if (filled($settings['bot_token']))
                    <label class="mt-2 flex items-center gap-2 text-sm text-slate-600">
                        <input type="checkbox" name="clear_bot_token" value="1" class="rounded border-slate-300">
                        Hapus token (kembali ke mode simulator)
                    </label>
                @endif
            </div>
            <div>
                <label class="label" for="chat_id">Group Chat ID</label>
                <input id="chat_id" name="chat_id" value="{{ old('chat_id', $settings['chat_id']) }}" class="input font-mono" placeholder="-1001234567890">
                <x-field-error name="chat_id" />
            </div>
            <div class="rounded-lg bg-slate-50 p-4">
                <p class="mb-3 text-sm text-slate-600">Untuk grup dengan topic: isi ID topic, yaitu angka terakhir di link topic (klik kanan topic, pilih Copy Link: <span class="font-mono text-xs">t.me/c/123456/<b>7</b></span>).</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="label" for="log_topic_id">Topic Progress / Log</label>
                        <input id="log_topic_id" name="log_topic_id" value="{{ old('log_topic_id', $settings['log_topic_id']) }}" class="input font-mono" inputmode="numeric" placeholder="Kosong = chat umum">
                        <p class="mt-1 text-xs text-slate-500">Notifikasi tiket baru, perpindahan node, dan update lain.</p>
                        <x-field-error name="log_topic_id" />
                    </div>
                    <div>
                        <label class="label" for="list_topic_id">Topic ListTicket</label>
                        <input id="list_topic_id" name="list_topic_id" value="{{ old('list_topic_id', $settings['list_topic_id']) }}" class="input font-mono" inputmode="numeric" placeholder="Kosong = list nonaktif">
                        <p class="mt-1 text-xs text-slate-500">Satu master list per hari yang otomatis diperbarui.</p>
                        <x-field-error name="list_topic_id" />
                    </div>
                </div>
            </div>
            <div class="space-y-2">
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="notify_on_new_ticket" value="1" @checked($settings['notify_on_new_ticket'] === '1') class="rounded border-slate-300 text-indigo-600">
                    Kirim notifikasi saat tiket baru dibuat
                </label>
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="notify_on_status_change" value="1" @checked($settings['notify_on_status_change'] === '1') class="rounded border-slate-300 text-indigo-600">
                    Kirim notifikasi saat status tiket berubah
                </label>
            </div>

            <h2 class="flex items-center gap-2 pt-2 font-semibold"><i data-lucide="phone" class="h-4 w-4 text-emerald-600"></i>Customer Service</h2>
            <div>
                <label class="label" for="cs_phone">No. WhatsApp CS</label>
                <input id="cs_phone" name="cs_phone" value="{{ old('cs_phone', $settings['cs_phone']) }}" class="input" inputmode="tel">
                <x-field-error name="cs_phone" />
            </div>

            <div class="flex justify-end pt-2">
                <button class="btn-primary"><i data-lucide="save" class="h-4 w-4"></i>Simpan Pengaturan</button>
            </div>
        </form>

        <form method="POST" action="{{ route('settings.test') }}" class="card flex flex-col gap-3 p-6 sm:flex-row sm:items-center sm:justify-between">
            @csrf
            <div>
                <h2 class="font-semibold">Uji Koneksi Telegram</h2>
                <p class="text-sm text-slate-500">Kirim pesan uji coba memakai pengaturan yang tersimpan.</p>
            </div>
            <button class="btn-secondary"><i data-lucide="send" class="h-4 w-4"></i>Kirim Pesan Uji</button>
        </form>

        <form method="POST" action="{{ route('settings.commands') }}" class="card flex flex-col gap-3 p-6 sm:flex-row sm:items-center sm:justify-between">
            @csrf
            <div class="min-w-0">
                <h2 class="font-semibold">Perintah Bot</h2>
                <p class="text-sm text-slate-500">
                    <span class="font-mono text-xs">/detailtiket TCK-…</span> mengirim detail tiket ke DM anggota grup yang memintanya.
                    @if (filled($settings['webhook_url']))
                        <span class="mt-1 block text-emerald-700">Aktif di <span class="font-mono text-xs break-all">{{ $settings['webhook_url'] }}</span></span>
                        @if ($settings['webhook_url'] !== route('telegram.webhook'))
                            <span class="mt-1 block text-amber-700">Alamat aplikasi berbeda dari yang terdaftar. Aktifkan ulang dari domain ini.</span>
                        @endif
                    @else
                        <span class="mt-1 block">Belum aktif. Aktifkan dari domain HTTPS aplikasi, dan aktifkan ulang setelah mengganti Bot Token.</span>
                    @endif
                </p>
            </div>
            <button class="btn-secondary shrink-0"><i data-lucide="zap" class="h-4 w-4"></i>{{ filled($settings['webhook_url']) ? 'Aktifkan Ulang' : 'Aktifkan' }}</button>
        </form>

        {{-- Every stock in/out is mirrored to a Google Sheet through a small Apps Script web app. --}}
        <section class="card space-y-4 p-6">
            <div>
                <h2 class="flex items-center gap-2 font-semibold"><i data-lucide="file-spreadsheet" class="h-4 w-4 text-emerald-600"></i>Google Spreadsheet Gudang</h2>
                <p class="mt-1 text-sm text-slate-500">Setiap barang masuk, kirim, retur, pakai, jual, dan koreksi otomatis ditulis ke tab <b>Mutasi</b>, dan stok terkini per gudang ke tab <b>Stok</b>. Kalau internet putus, yang tertunda dikirim ulang otomatis tiap 5 menit.</p>
            </div>
            <form method="POST" action="{{ route('settings.sheets') }}" class="space-y-3">
                @csrf
                @method('PUT')
                <div>
                    <label class="label" for="sheets_url">URL Web App (Apps Script)</label>
                    <input id="sheets_url" name="sheets_url" value="{{ old('sheets_url', $settings['sheets_url']) }}" class="input font-mono text-sm" maxlength="255"
                        placeholder="https://script.google.com/macros/s/.../exec">
                    <x-field-error name="sheets_url" />
                </div>
                @if (filled($settings['sheets_secret']))
                    <div>
                        <span class="label">Kode rahasia (salin ke <span class="font-mono">SECRET</span> di Apps Script)</span>
                        <input readonly value="{{ $settings['sheets_secret'] }}" class="input bg-slate-50 font-mono text-xs" x-data @focus="$el.select()">
                    </div>
                @endif
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="text-xs text-slate-500">
                        @if (filled($settings['sheets_url']))
                            {{ $sheetsPending ? "{$sheetsPending} mutasi belum terkirim" : 'Semua mutasi sudah terkirim' }}
                        @else
                            Panduan pemasangan: <span class="font-mono">docs/google-sheets-gudang.gs</span>
                        @endif
                    </span>
                    <button class="btn-primary"><i data-lucide="save" class="h-4 w-4"></i>Simpan</button>
                </div>
            </form>
            @if (filled($settings['sheets_url']))
                <form method="POST" action="{{ route('settings.sheets-sync') }}" data-confirm="Tes koneksi lalu tulis ulang tab Stok dan kirim semua mutasi yang tertunda?" class="flex flex-col gap-2 border-t border-slate-100 pt-4 sm:flex-row sm:items-center sm:justify-between">
                    @csrf
                    <p class="text-sm text-slate-500">Tes koneksi, tulis ulang tab Stok dari stok sekarang, lalu kirim semua mutasi yang tertunda.</p>
                    <button class="btn-secondary shrink-0"><i data-lucide="refresh-cw" class="h-4 w-4"></i>Tes & Sinkron Penuh</button>
                </form>
            @endif
        </section>

        {{-- A backup of every modem SN in a Google Sheet of its own: one tab per shop it was bought at. --}}
        <section class="card space-y-4 p-6">
            <div>
                <h2 class="flex items-center gap-2 font-semibold"><i data-lucide="file-spreadsheet" class="h-4 w-4 text-violet-600"></i>Spreadsheet Modem</h2>
                <p class="mt-1 text-sm text-slate-500">Spreadsheet <b>terpisah</b> dari gudang: satu tab per <b>toko asal</b>, satu baris per SN modem. Barisnya ikut diperbarui saat modem dikirim ke teknisi, dipasang di pelanggan, atau diretur, jadi toko asalnya selalu kelihatan saat mau retur ke toko.</p>
            </div>
            <form method="POST" action="{{ route('settings.modem-sheets') }}" class="space-y-3">
                @csrf
                @method('PUT')
                <div>
                    <label class="label" for="modem_sheets_url">URL Web App (Apps Script)</label>
                    <input id="modem_sheets_url" name="modem_sheets_url" value="{{ old('modem_sheets_url', $settings['modem_sheets_url']) }}" class="input font-mono text-sm" maxlength="255"
                        placeholder="https://script.google.com/macros/s/.../exec">
                    <x-field-error name="modem_sheets_url" />
                </div>
                @if (filled($settings['modem_sheets_secret']))
                    <div>
                        <span class="label">Kode rahasia (salin ke <span class="font-mono">SECRET</span> di Apps Script)</span>
                        <input readonly value="{{ $settings['modem_sheets_secret'] }}" class="input bg-slate-50 font-mono text-xs" x-data @focus="$el.select()">
                    </div>
                @endif
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="text-xs text-slate-500">
                        @if (filled($settings['modem_sheets_url']))
                            {{ $modemSheetsPending ? "{$modemSheetsPending} modem belum terkirim" : 'Semua modem sudah terkirim' }}
                        @else
                            Panduan pemasangan: <span class="font-mono">docs/google-sheets-modem.gs</span>
                        @endif
                    </span>
                    <button class="btn-primary"><i data-lucide="save" class="h-4 w-4"></i>Simpan</button>
                </div>
            </form>
            @if (filled($settings['modem_sheets_url']))
                <form method="POST" action="{{ route('settings.modem-sheets-sync') }}" data-confirm="Tes koneksi lalu kirim ulang semua SN modem ke Spreadsheet Modem?" class="flex flex-col gap-2 border-t border-slate-100 pt-4 sm:flex-row sm:items-center sm:justify-between">
                    @csrf
                    <p class="text-sm text-slate-500">Tes koneksi, lalu kirim ulang semua modem. Baris yang sudah ada diperbarui, yang belum ditambahkan.</p>
                    <button class="btn-secondary shrink-0"><i data-lucide="refresh-cw" class="h-4 w-4"></i>Tes & Kirim Semua Modem</button>
                </form>
            @endif
        </section>

        <form method="POST" action="{{ route('settings.backup') }}" class="card space-y-4 p-6">
            @csrf
            <div>
                <h2 class="flex items-center gap-2 font-semibold"><i data-lucide="database" class="h-4 w-4 text-emerald-600"></i>Backup Database</h2>
                <p class="mt-1 text-sm text-slate-500">Unduh salinan lengkap database: tiket, riwayat, pengguna, dan pengaturan. Aman diunduh saat aplikasi sedang dipakai. Foto/video dokumentasi tidak ikut, karena tersimpan terpisah di <span class="font-mono text-xs">storage/app/private</span>.</p>
            </div>
            <p class="flex items-start gap-2 rounded-lg bg-amber-50 p-3 text-xs text-amber-800">
                <i data-lucide="alert-triangle" class="mt-0.5 h-3.5 w-3.5 shrink-0"></i>
                File ini berisi data pelanggan, password akun (terenkripsi), dan token bot Telegram. Simpan di tempat aman dan jangan dibagikan.
            </p>
            @if (count($backupFormats) > 1)
                <fieldset>
                    <legend class="label">Format file</legend>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <label class="flex cursor-pointer items-start gap-2 rounded-lg border border-slate-200 p-3 text-sm has-checked:border-emerald-500 has-checked:bg-emerald-50">
                            <input type="radio" name="format" value="sqlite" class="mt-0.5" @checked(old('format', 'sqlite') === 'sqlite')>
                            <span><span class="font-medium">{{ $backupFormats['sqlite'] }}</span><span class="block text-xs text-slate-500">Satu file database utuh. Bisa langsung dipakai aplikasi atau dibuka dengan DB Browser for SQLite.</span></span>
                        </label>
                        <label class="flex cursor-pointer items-start gap-2 rounded-lg border border-slate-200 p-3 text-sm has-checked:border-emerald-500 has-checked:bg-emerald-50">
                            <input type="radio" name="format" value="sql" class="mt-0.5" @checked(old('format') === 'sql')>
                            <span><span class="font-medium">{{ $backupFormats['sql'] }}</span><span class="block text-xs text-slate-500">Untuk restore ke MySQL lewat perintah mysql atau phpMyAdmin.</span></span>
                        </label>
                    </div>
                    <x-field-error name="format" />
                </fieldset>
            @endif
            <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                <div class="flex-1">
                    <label class="label" for="backup_password">Konfirmasi password Anda</label>
                    <input id="backup_password" name="password" type="password" class="input" required autocomplete="current-password">
                    <x-field-error name="password" />
                </div>
                <button class="btn-success"><i data-lucide="download" class="h-4 w-4"></i>Download Backup</button>
            </div>
        </form>
    </div>
</x-layouts.app>
