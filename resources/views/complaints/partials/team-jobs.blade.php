{{-- The jobs in one column of the team board; $column is the Alpine expression of its id (0 = not divided yet). --}}
<ul class="min-h-24 space-y-2 rounded-lg border-2 border-dashed p-2 transition" :class="over === {{ $column }} ? 'border-indigo-400 bg-indigo-50' : 'border-slate-200 bg-slate-50'"
    @dragover.prevent="over = {{ $column }}" @drop.prevent="drop({{ $column }})">
    <template x-for="key in keysIn({{ $column }})" :key="key">
        <li draggable="true" @dragstart="startDrag($event, key)" @dragend="dragged = []; over = null"
            class="flex cursor-grab items-start gap-2 rounded-lg border bg-white p-2.5 text-sm shadow-sm active:cursor-grabbing"
            :class="[ticked.includes(key) ? 'border-indigo-400 ring-1 ring-indigo-300' : 'border-slate-200', dragged.includes(key) ? 'opacity-40' : '']">
            <input type="checkbox" :checked="ticked.includes(key)" @change="toggle(key)" :aria-label="'Pilih ' + title(key)" class="mt-0.5 rounded border-slate-300 text-indigo-600">
            <div class="min-w-0 flex-1 break-words">
                <span x-show="jobs[key].started" class="mr-1 rounded bg-orange-100 px-1.5 text-xs font-semibold text-orange-800">PROSES</span><span class="font-medium text-slate-800" x-text="title(key)"></span>
                <div x-show="details(key)" x-text="details(key)" class="mt-0.5 text-xs whitespace-pre-line text-slate-500"></div>
            </div>
            <a :href="jobs[key].url" target="_blank" draggable="false" class="shrink-0 text-xs font-medium text-indigo-600 hover:underline">Buka</a>
        </li>
    </template>
    <li x-show="keysIn({{ $column }}).length === 0" class="py-5 text-center text-xs text-slate-400">Geser tiket ke sini</li>
</ul>
