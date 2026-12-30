<div class="flex flex-col gap-3">
    @php($c = $this->counts)
    @php($sc = $this->stageCounts)

    {{-- stage --}}
    <div class="flex flex-wrap gap-1.5">
        @foreach (\App\Livewire\Ops\Orders\Parcels::STAGES as $k => $l)
            <button type="button" wire:click="$set('stage', '{{ $k }}')" @class(['chip', 'chip-on' => $stage === $k])>{{ $l }} <b>{{ number_format($sc[$k] ?? 0) }}</b></button>
        @endforeach
        <button type="button" wire:click="$toggle('attention')" @class(['chip', 'chip-on' => $attention])>⚠ Needs attention <b>{{ $this->attentionCount }}</b></button>
    </div>

    {{-- courier status counts in this stage (click = filter) --}}
    <x-ops.kpis>@foreach (config('ops.courier_status') as $k => [$l, $t])@if (($c[$k] ?? 0) || $status === $k)<button wire:click="$set('status','{{ $status === $k ? 'all' : $k }}')" @class(['kpi text-left', 'ring-2 ring-ink' => $status === $k])><span class="text-xs text-ink-muted">{{ $l }}</span><span class="text-xl font-semibold text-{{ $t }}">{{ number_format($c[$k] ?? 0) }}</span></button>@endif @endforeach</x-ops.kpis>

    <section class="card">
        <x-ops.toolbar>
            <x-ops.search placeholder="Parcel, CID, tracking, order, phone, name…" />
            <select wire:model.live="courier" class="input w-auto"><option value="">All couriers</option>@foreach ($couriers as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select>
            <select wire:model.live="status" class="input w-auto"><option value="all">All statuses</option>@foreach (config('ops.courier_status') as $k => [$l])<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
            <x-ops.date-range />
            <label class="flex items-center gap-1.5 text-sm text-ink-3"><input type="checkbox" wire:model.live="replaced" class="h-4 w-4 accent-ink"> Show replaced</label>
            <button type="button" wire:click="export" class="btn-secondary btn-sm ml-auto">Export CSV</button>
        </x-ops.toolbar>

        <x-ops.bulk-bar :count="count($selected)">
            <button wire:click="printSelected" class="btn-sm rounded bg-white text-ink">Print labels</button>
            <button wire:click="syncSelected" wire:loading.attr="disabled" class="btn-sm rounded bg-side-hover"><span wire:loading.remove wire:target="syncSelected">Sync from courier</span><span wire:loading wire:target="syncSelected">Syncing…</span></button>
            <button wire:click="handOverSelected" wire:confirm="Mark the selected packed parcels as handed over to the courier?" class="btn-sm rounded bg-side-hover">Handed over</button>
            <span class="flex items-center gap-1">
                <select wire:model="bulkStatus" class="input input-sm w-auto py-0.5 text-ink"><option value="">Set status…</option>@foreach (config('ops.courier_status') as $k => [$l])<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
                <button wire:click="setStatusSelected" wire:confirm="Change the courier status of the selected parcels? Orders follow (delivered, returning…)." class="btn-sm rounded bg-side-hover">Apply</button>
            </span>
            <button wire:click="export" class="btn-sm rounded bg-side-hover">Export CSV</button>
        </x-ops.bulk-bar>
        @error('bulkStatus')<div class="mx-3.5 mt-2 rounded-md bg-bad-bg px-3 py-2 text-sm text-bad">{{ $message }}</div>@enderror

        <x-ops.table min-width="1040px">
            <x-slot:head><th class="th w-8"><input type="checkbox" class="h-4 w-4 accent-ink" aria-label="Select this page" x-on:change="$wire.set('selected', $event.target.checked ? @js($this->parcels->pluck('id')->map(fn ($i) => (string) $i)->all()) : [])"></th><th class="th">Parcel</th><th class="th">Order · customer</th><th class="th">Courier · CID / tracking</th><th class="th text-right">COD</th><th class="th">Status</th><th class="th">Packed · handed over</th><th class="th">Last update</th><th class="th"></th></x-slot:head>
            @forelse ($this->parcels as $p)
                <tr class="tr-hover" wire:key="p{{ $p->id }}">
                    <td class="td"><input type="checkbox" value="{{ $p->id }}" wire:model.live="selected" class="h-4 w-4 accent-ink"></td>
                    <td class="td"><button type="button" wire:click="open({{ $p->id }})" class="mono font-semibold text-brand">{{ $p->code }}</button>
                        @if ($p->isSuperseded())<div><x-ops.badge tone="mute">Replaced</x-ops.badge></div>@endif
                        @foreach ($p->attentionReasons() as $why)<div class="text-xs text-bad">{{ $why }}</div>@endforeach</td>
                    <td class="td"><a href="{{ route('ops.orders.show', $p->order_id) }}" wire:navigate class="mono">{{ $p->order->number }}</a> · {{ $p->order->ship_name ?: $p->order->customer?->name }}
                        <div class="mono text-xs text-ink-muted">{{ $p->order->ship_phone }}@if ($p->order->customer?->area) · <span class="font-sans">{{ $p->order->customer->area }}</span>@endif</div></td>
                    <td class="td">{{ $p->courier->name }}<x-ops.parcel-ref :s="$p" class="text-xs text-ink-muted" copy />
                        @if (! $p->booked_at && $p->booking_error)<div class="text-xs text-bad" title="{{ $p->booking_error }}">Booking failed</div>@endif</td>
                    <td class="td text-right font-semibold">{{ tk($p->cod_amount) }}@if ($p->charge)<div class="text-xs font-normal text-ink-muted">charge {{ tk($p->charge) }}</div>@endif</td>
                    <td class="td"><x-ops.parcel-status :s="$p" /></td>
                    <td class="td text-xs text-ink-muted">{{ $p->packed_at?->format('d M, H:i') ?? '—' }}<div @class(['text-warn' => ! $p->handed_over_at])>{{ $p->handed_over_at ? '→ '.$p->handed_over_at->format('d M, H:i') : 'Not handed over' }}</div></td>
                    <td @class(['td text-sm', 'text-bad' => $p->isStuck(), 'text-ink-muted' => ! $p->isStuck()])>{{ ($p->status_updated_at ?? $p->updated_at)?->diffForHumans() }}</td>
                    <td class="td"><x-ops.row-menu>
                        <button type="button" wire:click="open({{ $p->id }})" class="rounded px-2 py-1.5 text-left hover:bg-soft">Details &amp; edit</button>
                        <x-ops.menu-item x-on:click="$dispatch('issue-create', { type: 'parcel', id: {{ $p->id }} })">Create issue… @if ($p->issueCountCache)<span class="text-xs text-bad">{{ $p->issueCountCache }} open</span>@endif</x-ops.menu-item>
                        <a href="{{ route('ops.orders.parcel-labels', ['ids' => $p->order_id]) }}" target="_blank" class="rounded px-2 py-1.5 text-ink hover:bg-soft">Print label</a>
                        @if ($p->booked_at && ! $p->isFinal())<button type="button" wire:click="sync({{ $p->id }})" class="rounded px-2 py-1.5 text-left hover:bg-soft">Sync from {{ $p->courier->name }}</button>@endif
                        @if (! $p->handed_over_at && ! $p->isSuperseded() && $p->order->status === 'packed')<button type="button" wire:click="handOver({{ $p->id }})" class="rounded px-2 py-1.5 text-left hover:bg-soft">Mark handed over</button>@endif
                        @if ($p->isLost())<button type="button" wire:click="found({{ $p->id }})" wire:confirm="{{ $p->code }} was found? It goes back to Returning." class="rounded px-2 py-1.5 text-left hover:bg-soft">Found — returning again</button>@endif
                        @if ($p->returnStage() === 'returning')<a href="{{ route('ops.returns.receive', ['parcel' => $p->code]) }}" wire:navigate class="rounded px-2 py-1.5 text-ink hover:bg-soft">Receive return</a>@endif
                        @if ($p->tracking_url)<a href="{{ $p->tracking_url }}" target="_blank" class="rounded px-2 py-1.5 text-ink hover:bg-soft">Track on courier site ↗</a>@endif
                        <a href="{{ route('ops.orders.show', $p->order_id) }}" wire:navigate class="rounded px-2 py-1.5 text-ink hover:bg-soft">Open order</a>
                    </x-ops.row-menu></td>
                </tr>
            @empty <x-ops.empty colspan="9" /> @endforelse
        </x-ops.table>
        <x-ops.pagination :paginator="$this->parcels" />
    </section>

    {{-- one parcel: what is inside, timeline, and manual edits --}}
    <x-ops.modal name="parcel" :title="$this->current ? 'Parcel '.$this->current->code : 'Parcel'" width="max-w-2xl">
        @if ($s = $this->current)
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="flex flex-col gap-1 text-sm">
                    <div><a href="{{ route('ops.orders.show', $s->order_id) }}" wire:navigate class="mono font-semibold">{{ $s->order->number }}</a> · <x-ops.badge map="order_status" :status="$s->order->status" /></div>
                    <div class="font-semibold">{{ $s->order->ship_name }} · <span class="mono">{{ $s->order->ship_phone }}</span></div>
                    <div class="text-ink-muted">{{ $s->order->ship_address }}</div>
                    <div class="mt-1"><x-ops.parcel-status :s="$s" />@foreach ($s->courier_status === 'lost' ? [] : $s->returns as $r) <span class="text-xs text-ink-muted"><span class="mono">{{ $r->code }}</span> · {{ ($r->received_at ?? $r->created_at)?->format('d M, H:i') }}</span>@endforeach</div>
                    <div class="mt-1">{{ $s->courier->name }} · COD <b>{{ tk($s->cod_amount) }}</b>@if ($s->charge) · charge {{ tk($s->charge) }}@endif</div>
                    <div class="text-xs text-ink-muted">Packed {{ $s->packed_at?->format('d M y, H:i') ?? '—' }}@if ($s->packer) by {{ $s->packer->name }}@endif · Booked {{ $s->booked_at?->format('d M, H:i') ?? '—' }} · Handed over {{ $s->handed_over_at?->format('d M, H:i') ?? '—' }}</div>
                    @if (! $s->booked_at && $s->booking_error)<div class="rounded bg-bad-bg px-2 py-1 text-xs text-bad">Booking failed: {{ $s->booking_error }}</div>@endif
                </div>
                <div>
                    <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-ink-muted">Inside</div>
                    @foreach ($s->contents() as $it)
                        <div class="flex items-center justify-between gap-2 border-b border-soft py-1 text-sm last:border-0"><span>{{ $it['label'] }}</span><b>×{{ $it['qty'] }}</b></div>
                    @endforeach
                </div>
            </div>

            <div class="mt-4 grid gap-2 sm:grid-cols-3">
                <x-ops.field label="CID (consignment ID)" :error="$errors->first('edit.consignment_id')"><input wire:model="edit.consignment_id" class="input mono"></x-ops.field>
                <x-ops.field label="Tracking code" :error="$errors->first('edit.tracking')"><input wire:model="edit.tracking" class="input mono"></x-ops.field>
                <x-ops.field label="Courier status" :error="$errors->first('edit.status')"><select wire:model="edit.status" class="input">@foreach (config('ops.courier_status') as $k => [$l])<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></x-ops.field>
                <x-ops.field label="Complaint with courier (empty = none / closed)" class="sm:col-span-3" :error="$errors->first('edit.complaint')"><textarea wire:model="edit.complaint" rows="2" class="input" placeholder="Parcel stuck in transit for 5 days, rider never called…"></textarea></x-ops.field>
            </div>

            <div class="mt-4">
                <div class="mb-1 flex items-center justify-between text-xs font-semibold uppercase tracking-wide text-ink-muted"><span>Issues · parcel &amp; order</span>
                    <button type="button" x-on:click="$dispatch('issue-create', { type: 'parcel', id: {{ $s->id }} })" class="normal-case tracking-normal text-brand">+ Create issue</button></div>
                <x-ops.issue-list :issues="$this->currentIssues" :subject="true" empty="No issues on this parcel or its order." class="rounded-md border border-line" />
            </div>

            <div class="mt-4">
                <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-ink-muted">Timeline</div>
                @forelse ($s->events as $e)
                    <div class="flex gap-3 border-b border-soft py-1.5 text-sm last:border-0">
                        <span class="w-28 shrink-0 text-xs text-ink-muted">{{ $e->created_at?->format('d M, H:i') }}<br>{{ $e->source }}</span>
                        <span>@if ($e->status)<x-ops.badge map="courier_status" :status="$e->status" /> @endif{{ $e->raw_status && $e->raw_status !== $e->status ? $e->raw_status.' · ' : '' }}{{ $e->message }}</span>
                    </div>
                @empty <div class="text-sm text-ink-muted">No courier updates yet.</div> @endforelse
            </div>
        @endif
        <x-slot:footer>
            @if ($this->current)<a href="{{ route('ops.orders.parcel-labels', ['ids' => $this->current->order_id]) }}" target="_blank" class="btn-secondary mr-auto">Print label</a>@endif
            <button x-on:click="$dispatch('close-modal')" class="btn-secondary">Close</button>
            <button wire:click="save" class="btn-primary">Save</button>
        </x-slot:footer>
    </x-ops.modal>
</div>
