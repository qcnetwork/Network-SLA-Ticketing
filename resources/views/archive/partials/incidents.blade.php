<p class="mb-3 text-sm text-slate-500">{{ $incidents->total() }} gamas ditemukan</p>

{{-- Phones: one card per gamas. --}}
<div class="space-y-3 md:hidden">
    @forelse ($incidents as $incident)
        <a href="{{ route('incidents.show', $incident) }}" class="card block p-4 transition hover:shadow-md">
            <div class="mb-1 flex items-center justify-between gap-2">
                <span class="font-mono text-xs font-semibold text-indigo-700">{{ $incident->incident_number }}</span>
                <span class="badge {{ $incident->status->badgeClasses() }}">{{ $incident->status->label() }}</span>
            </div>
            <div class="font-semibold text-slate-800">{{ $incident->title }}</div>
            <div class="flex items-center gap-1 text-xs text-slate-500"><i data-lucide="map-pin" class="h-3 w-3"></i>{{ $incident->area }}</div>
            <div class="mt-2 flex items-center justify-between gap-2 text-xs text-slate-500">
                <span>{{ $incident->tickets_count }} pelanggan</span>
                <span>Selesai {{ $incident->resolved_at?->format('d/m/Y') ?? '-' }}</span>
            </div>
        </a>
    @empty
        <p class="card p-8 text-center text-sm text-slate-400">Tidak ada gamas yang cocok.</p>
    @endforelse
</div>

{{-- Larger screens: a table. --}}
<div class="card hidden overflow-x-auto md:block">
    <table class="min-w-full divide-y divide-slate-200 text-sm">
        <thead class="bg-slate-50 text-left text-xs font-semibold tracking-wide text-slate-500 uppercase">
            <tr>
                <th class="px-4 py-3">No. Gamas</th>
                <th class="px-4 py-3">Gangguan</th>
                <th class="px-4 py-3">Area</th>
                <th class="px-4 py-3">Pelanggan</th>
                <th class="px-4 py-3">Teknisi</th>
                <th class="px-4 py-3">Durasi</th>
                <th class="px-4 py-3">Dibuat</th>
                <th class="px-4 py-3">Selesai</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            @forelse ($incidents as $incident)
                <tr class="hover:bg-slate-50">
                    <td class="px-4 py-3"><a href="{{ route('incidents.show', $incident) }}" class="font-mono text-xs font-semibold text-indigo-700 hover:underline">{{ $incident->incident_number }}</a></td>
                    <td class="px-4 py-3 font-medium">{{ $incident->title }}</td>
                    <td class="px-4 py-3 text-slate-600">{{ $incident->area }}</td>
                    <td class="px-4 py-3">{{ $incident->tickets_count }}</td>
                    <td class="px-4 py-3 text-slate-600">{{ $incident->technicianNames() ?: '-' }}</td>
                    <td class="px-4 py-3 text-slate-600">{{ $incident->resolved_at ? $incident->created_at->diffForHumans($incident->resolved_at, true) : '-' }}</td>
                    <td class="px-4 py-3 text-xs whitespace-nowrap text-slate-500">{{ $incident->created_at->format('d/m/Y H:i') }}</td>
                    <td class="px-4 py-3 text-xs whitespace-nowrap text-slate-500">{{ $incident->resolved_at?->format('d/m/Y H:i') ?? '-' }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="px-4 py-10 text-center text-slate-400">Tidak ada gamas yang cocok.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="mt-4">{{ $incidents->links() }}</div>
