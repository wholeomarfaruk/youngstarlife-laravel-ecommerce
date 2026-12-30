<div class="flex flex-col gap-3">
    @php($c = $this->counts)
    {{-- phones: chips scroll sideways, "New issue" full width on top --}}
    <div class="flex flex-col gap-2 min-[480px]:flex-row-reverse min-[480px]:items-center">
        <button type="button" x-on:click="$dispatch('issue-create', {})" class="btn-primary min-h-[44px] min-[480px]:ml-auto min-[480px]:min-h-0">+ New issue</button>
        <div class="-mx-2.5 flex gap-1.5 overflow-x-auto px-2.5 pb-1 [scrollbar-width:none] min-[480px]:mx-0 min-[480px]:flex-wrap min-[480px]:overflow-visible min-[480px]:px-0 min-[480px]:pb-0">
            @foreach (\App\Livewire\Ops\Issues\Index::VIEWS as $k => $l)
                <button type="button" wire:click="$set('view', '{{ $k }}')" @class(['chip flex-none whitespace-nowrap', 'chip-on' => $view === $k])>{{ $l }} <b>{{ number_format($c[$k] ?? 0) }}</b></button>
            @endforeach
        </div>
    </div>

    <section class="card">
        @php($activeFilters = (int) (bool) $kind + (int) (bool) $type + (int) (bool) $priority + (int) (bool) ($from || $to))
        <x-ops.toolbar x-data="{ more: false }">
            <x-ops.search placeholder="Issue, title, parcel, tracking, order, phone…" />
            <button type="button" @click="more = ! more" class="btn-secondary btn-sm min-h-[40px] min-[480px]:hidden">Filters @if ($activeFilters)<b class="rounded-full bg-ink px-1.5 text-2xs text-white">{{ $activeFilters }}</b>@endif</button>
            <div :class="more ? 'flex' : 'hidden'" class="w-full flex-col gap-2 min-[480px]:!flex min-[480px]:w-auto min-[480px]:flex-row min-[480px]:flex-wrap min-[480px]:items-center">
            <select wire:model.live="kind" class="input w-full min-[480px]:w-auto"><option value="">Everything</option>@foreach (\App\Models\Ops\Issue::SUBJECT_LABELS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
            <select wire:model.live="type" class="input w-full min-[480px]:w-auto"><option value="">All types</option>@foreach (config('ops.issue_types') as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
            <select wire:model.live="priority" class="input w-full min-[480px]:w-auto"><option value="">Any priority</option>@foreach (config('ops.issue_priority') as $k => [$l])<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
            <x-ops.date-range />
            </div>
        </x-ops.toolbar>

        <x-ops.bulk-bar :count="count($selected)">
            <button wire:click="setStatusSelected('in_progress')" class="btn-sm rounded bg-side-hover">In progress</button>
            <span class="flex items-center gap-1"><input wire:model="bulkSolution" class="input input-sm w-40 py-0.5 text-ink min-[480px]:w-56" placeholder="Solution…"><button wire:click="setStatusSelected('resolved')" class="btn-sm rounded bg-white text-ink">Resolve</button></span>
            <button wire:click="setStatusSelected('closed')" wire:confirm="Close the selected issues?" class="btn-sm rounded bg-side-hover">Close</button>
            <button wire:click="setStatusSelected('open')" class="btn-sm rounded bg-side-hover">Reopen</button>
        </x-ops.bulk-bar>

        {{-- tablets / desktop: table --}}
        <div class="max-[479px]:hidden">
        <x-ops.table min-width="980px">
            <x-slot:head><th class="th w-8"><input type="checkbox" class="h-4 w-4 accent-ink" aria-label="Select this page" x-on:change="$wire.set('selected', $event.target.checked ? @js($this->rows->pluck('id')->map(fn ($i) => (string) $i)->all()) : [])"></th><th class="th">Issue</th><th class="th">About</th><th class="th">Priority</th><th class="th">Status</th><th class="th">Assigned</th><th class="th">Opened</th><th class="th">Last update</th><th class="th"></th></x-slot:head>
            @forelse ($this->rows as $i)
                <tr class="tr-hover" wire:key="i{{ $i->id }}">
                    <td class="td"><input type="checkbox" value="{{ $i->id }}" wire:model.live="selected" class="h-4 w-4 accent-ink"></td>
                    <td class="td max-w-[360px]"><button type="button" x-on:click="$dispatch('issue-open', { id: {{ $i->id }} })" class="mono font-semibold text-brand">{{ $i->code }}</button> <span class="font-medium">{{ $i->title }}</span>
                        <div class="text-xs text-ink-muted">{{ $i->title !== $i->type_label ? $i->type_label.' · ' : '' }}@if ($i->check_on_receive && $i->isOpen())<span class="text-warn">⚠ checked at return</span>@endif</div>
                        @if ($i->description)<div class="truncate text-xs text-ink-3">{{ $i->description }}</div>@endif</td>
                    <td class="td"><span class="text-xs text-ink-muted">{{ \App\Models\Ops\Issue::SUBJECT_LABELS[$i->subject_key] ?? '' }}</span>
                        <div>@if ($i->subject_url)<a href="{{ $i->subject_url }}" wire:navigate class="mono font-medium">{{ $i->subject_label }}</a>@else<span class="mono">{{ $i->subject_label }}</span>@endif
                            @if ($i->order && $i->subject_key !== 'order')<span class="mono text-xs text-ink-muted"> · {{ $i->order->number }}</span>@endif</div></td>
                    <td class="td"><x-ops.badge map="issue_priority" :status="$i->priority" /></td>
                    <td class="td"><x-ops.badge map="issue_status" :status="$i->status" /></td>
                    <td class="td text-sm">{{ $i->assignee?->name ?? '—' }}</td>
                    <td class="td text-xs text-ink-muted">{{ $i->created_at->format('d M, H:i') }}<div>{{ $i->reporter?->name ?? 'System' }}</div></td>
                    <td class="td text-sm text-ink-muted">{{ $i->updated_at->diffForHumans() }}</td>
                    <td class="td"><x-ops.row-menu>
                        <x-ops.menu-item x-on:click="$dispatch('issue-open', { id: {{ $i->id }} })">Open <span class="text-xs text-ink-muted">↵</span></x-ops.menu-item>
                        @if ($i->subject_url)<a href="{{ $i->subject_url }}" wire:navigate class="rounded px-2 py-1.5 text-ink hover:bg-soft">Go to {{ mb_strtolower(\App\Models\Ops\Issue::SUBJECT_LABELS[$i->subject_key] ?? 'record') }}</a>@endif
                        @if ($i->order_id && $i->subject_key !== 'order')<a href="{{ route('ops.orders.show', $i->order_id) }}" wire:navigate class="rounded px-2 py-1.5 text-ink hover:bg-soft">Open order</a>@endif
                        @if ($i->subject_key === 'parcel' || $i->subject_key === 'order')<x-ops.menu-item x-on:click="$dispatch('issue-create', { type: '{{ $i->subject_key }}', id: {{ $i->subject_id }} })">Another issue here…</x-ops.menu-item>@endif
                    </x-ops.row-menu></td>
                </tr>
            @empty <x-ops.empty colspan="9" :title="$view === 'open' ? 'No open issues' : 'Nothing found'" hint="Raise one from a parcel, order, batch or product ⋯ menu, or with “New issue”." /> @endforelse
        </x-ops.table>
        </div>

        {{-- phones: one card per issue — tap to open --}}
        <div class="min-[480px]:hidden">
            @forelse ($this->rows as $i)
                <div wire:key="mi{{ $i->id }}" @class(['flex gap-2.5 border-b border-soft p-3', 'bg-brand-tint' => in_array((string) $i->id, $selected)])>
                    <input type="checkbox" value="{{ $i->id }}" wire:model.live="selected" class="mt-1 h-5 w-5 flex-none accent-ink" aria-label="Select {{ $i->code }}">
                    <button type="button" x-on:click="$dispatch('issue-open', { id: {{ $i->id }} })" class="flex min-w-0 flex-1 flex-col gap-1 text-left">
                        <span class="flex flex-wrap items-center gap-1.5"><span class="mono font-semibold text-brand">{{ $i->code }}</span><x-ops.badge map="issue_status" :status="$i->status" />@if ($i->priority !== 'normal')<x-ops.badge map="issue_priority" :status="$i->priority" />@endif</span>
                        <span class="font-semibold leading-snug text-ink">{{ $i->title }}</span>
                        <span class="text-xs text-ink-muted">{{ \App\Models\Ops\Issue::SUBJECT_LABELS[$i->subject_key] ?? '' }} <span class="mono text-ink-3">{{ $i->subject_label }}</span>@if ($i->order && $i->subject_key !== 'order') · <span class="mono">{{ $i->order->number }}</span>@endif{{ $i->title !== $i->type_label ? ' · '.$i->type_label : '' }}</span>
                        @if ($i->check_on_receive && $i->isOpen())<span class="text-xs text-warn">⚠ checked at return</span>@endif
                        <span class="text-xs text-ink-muted">{{ $i->reporter?->name ?? 'System' }} · {{ $i->created_at->diffForHumans() }}@if ($i->assignee) · → {{ $i->assignee->name }}@endif</span>
                    </button>
                </div>
            @empty
                <div class="px-3 py-8 text-center text-ink-muted"><div class="font-semibold text-ink">{{ $view === 'open' ? 'No open issues' : 'Nothing found' }}</div><div class="text-sm">Raise one from a parcel, order, batch or product ⋯ menu.</div></div>
            @endforelse
        </div>
        <x-ops.pagination :paginator="$this->rows" />
    </section>

    @if ($openOnLoad)<div x-init="setTimeout(() => $dispatch('issue-open', { id: {{ $openOnLoad }} }), 150)"></div>@endif
</div>
