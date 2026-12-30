<div>
    {{-- ── create ─────────────────────────────────────────────────────────────── --}}
    <x-ops.modal name="issue-form" title="Create issue" width="max-w-xl">
        @php($s = $this->subject)
        <div class="flex flex-col gap-3">
            @if (! $s)
                <form wire:submit="find" class="flex flex-col gap-1">
                    <span class="text-xs text-ink-muted">What is the issue about?</span>
                    <div class="flex gap-2"><input wire:model="code" inputmode="search" autocomplete="off" class="input mono min-h-[44px] min-w-0 flex-1" placeholder="P1009 · tracking · #102 · B014 · SKU" autofocus><button class="btn-secondary min-h-[44px] px-4">Find</button></div>
                    @error('code')<span class="text-xs text-bad">{{ $message }}</span>@enderror
                </form>
            @else
                <div class="flex flex-wrap items-center gap-2 rounded-md border border-line bg-zebra px-3 py-2 text-sm">
                    <span class="text-ink-muted">{{ \App\Models\Ops\Issue::SUBJECT_LABELS[$subjectKey] }}</span>
                    <span class="mono font-semibold">{{ match ($subjectKey) { 'parcel', 'batch', 'return' => $s->code, 'order', 'purchase' => $s->number, 'variant' => $s->label, default => $s->name } }}</span>
                    @if ($subjectKey === 'parcel')<span class="text-ink-muted">· order <span class="mono">{{ $s->order?->number }}</span> · {{ $s->order?->ship_name }}</span>@endif
                    @if ($subjectKey === 'order')<span class="text-ink-muted">· {{ $s->ship_name }} · <span class="mono">{{ $s->ship_phone }}</span></span>@endif
                    <button type="button" wire:click="clearSubject" class="ml-auto text-xs text-ink-muted hover:text-ink">Change</button>
                </div>
                @if ($subjectKey === 'parcel' && $s->order)
                    <div class="flex flex-wrap gap-1.5">
                        <button type="button" wire:click="$set('scope', 'self')" @class(['chip min-h-[36px]', 'chip-on' => $scope === 'self'])>This parcel only ({{ $s->code }})</button>
                        <button type="button" wire:click="$set('scope', 'order')" @class(['chip min-h-[36px]', 'chip-on' => $scope === 'order'])>Whole order ({{ $s->order->number }})</button>
                    </div>
                @endif
                @if ($this->existing->isNotEmpty())
                    <div class="rounded-md border border-warn bg-warn-bg">
                        <div class="px-3.5 pt-2 text-xs font-semibold text-warn">Already open here</div>
                        <x-ops.issue-list :issues="$this->existing" :subject="false" />
                    </div>
                @endif
            @endif

            <div class="grid gap-3 sm:grid-cols-2">
                <div class="flex flex-col gap-1.5 sm:col-span-2"><span class="text-xs text-ink-muted">Reason — pick one or more</span>
                    <div class="flex flex-wrap gap-1.5">@foreach (config('ops.issue_types') as $k => $l)<label class="chip min-h-[36px]" wire:key="it-{{ $k }}"><input type="checkbox" value="{{ $k }}" wire:model="f.types" class="h-4 w-4 accent-brand"> {{ $l }}</label>@endforeach</div>
                    @error('f.types')<span class="text-xs text-bad">{{ $message }}</span>@enderror</div>
                <x-ops.field label="What is the problem?" class="sm:col-span-2" :error="$errors->first('f.description')"><textarea wire:model="f.description" rows="3" class="input" placeholder="What happened, what to check, what the customer / courier said…"></textarea></x-ops.field>
                <x-ops.field label="Priority" :error="$errors->first('f.priority')"><select wire:model="f.priority" class="input">@foreach (config('ops.issue_priority') as $k => [$l])<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></x-ops.field>
                <x-ops.field label="Assign to" :error="$errors->first('f.assigned_to')"><select wire:model="f.assigned_to" class="input"><option value="">Nobody</option>@foreach ($this->staff as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></x-ops.field>
                <label class="flex min-h-[56px] cursor-pointer sm:col-span-2 flex-col items-center justify-center gap-1 rounded-md border border-dashed border-line-2 p-2 text-sm text-ink-muted hover:bg-zebra">📸 Photos ({{ count($photos) }})<input type="file" wire:model="photos" accept="image/*" capture="environment" multiple class="sr-only"><span wire:loading wire:target="photos" class="text-xs">Uploading…</span>@error('photos.*')<span class="text-xs text-bad">{{ $message }}</span>@enderror</label>
            </div>
            <p x-cloak x-show="($wire.f.types ?? []).includes('lost')" class="rounded-md bg-warn-bg px-3 py-2 text-sm text-warn">Raised by an admin, this marks the parcel as <b>Lost</b> (after a partial delivery: only the part coming back). From other staff it is a report — the status stays as it is.</p>
            @if (in_array($subjectKey, ['parcel', 'order']))
                <label class="flex cursor-pointer items-start gap-2 rounded-md border border-line px-3 py-2 text-sm">
                    <input type="checkbox" wire:model="f.check_on_receive" class="mt-0.5 h-5 w-5 flex-none accent-brand">
                    <span><span class="font-medium">Check when the parcel comes back</span><span class="block text-xs text-ink-muted">Return receive and courier entry sessions show this issue when the parcel is scanned, and staff choose Receive or Deny receive.</span></span>
                </label>
            @endif
        </div>
        <x-slot:footer>
            <button type="button" x-on:click="$dispatch('close-modal', 'issue-form')" class="btn-secondary min-h-[44px] flex-1 min-[480px]:min-h-0 min-[480px]:flex-none">Cancel</button>
            <button type="button" wire:click="save" wire:loading.attr="disabled" @disabled(! $s) class="btn-primary min-h-[44px] flex-1 min-[480px]:min-h-0 min-[480px]:flex-none">Create issue</button>
        </x-slot:footer>
    </x-ops.modal>

    {{-- ── view one ───────────────────────────────────────────────────────────── --}}
    <x-ops.modal name="issue-view" :title="$this->current ? 'Issue '.$this->current->code : 'Issue'" width="max-w-2xl">
        @if ($i = $this->current)
            <div class="flex flex-col gap-3">
                <div class="flex flex-wrap items-center gap-1.5">
                    <x-ops.badge map="issue_status" :status="$i->status" /><x-ops.badge map="issue_priority" :status="$i->priority" />
                    @if ($i->title !== $i->type_label)<span class="text-sm text-ink-muted">{{ $i->type_label }}</span>@endif
                    <span class="w-full text-xs text-ink-muted min-[480px]:ml-auto min-[480px]:w-auto">Opened {{ $i->created_at->format('d M y, H:i') }} by {{ $i->reporter?->name ?? 'System' }}</span>
                </div>
                <div class="text-lg font-semibold">{{ $i->title }}</div>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                    <span>On {{ \App\Models\Ops\Issue::SUBJECT_LABELS[$i->subject_key] ?? '' }} @if ($i->subject_url)<a href="{{ $i->subject_url }}" wire:navigate class="mono font-semibold">{{ $i->subject_label }}</a>@else<span class="mono">{{ $i->subject_label }}</span>@endif</span>
                    @if ($i->order && $i->subject_key !== 'order')<span class="text-ink-muted">order <a href="{{ route('ops.orders.show', $i->order_id) }}" wire:navigate class="mono">{{ $i->order->number }}</a></span>@endif
                    @if (in_array($i->subject_key, ['parcel', 'order']))
                        <button type="button" wire:click="toggleReceiveCheck" @class(['rounded border px-2 py-0.5 text-xs', 'border-warn bg-warn-bg text-warn' => $i->check_on_receive, 'border-line text-ink-muted' => ! $i->check_on_receive])>{{ $i->check_on_receive ? '⚠ Checked when the parcel comes back' : 'Not checked at return' }}</button>
                    @endif
                </div>
                @if ($i->description)<div class="whitespace-pre-line rounded-md bg-zebra px-3 py-2 text-sm">{{ $i->description }}</div>@endif
                @if ($i->photos)<div class="flex flex-wrap gap-2">@foreach ($i->photos as $ph)<a href="{{ \Illuminate\Support\Facades\Storage::url($ph) }}" target="_blank"><img src="{{ \Illuminate\Support\Facades\Storage::url($ph) }}" alt="" class="h-20 w-20 rounded object-cover"></a>@endforeach</div>@endif
                @if ($i->resolution)<div class="rounded-md bg-ok-bg px-3 py-2 text-sm text-ok"><b>Solution:</b> {{ $i->resolution }}@if ($i->resolver) <span class="text-xs">· {{ $i->resolver->name }} {{ $i->resolved_at?->format('d M H:i') }}</span>@endif</div>@endif

                <div class="grid gap-2 sm:grid-cols-[1fr_200px]">
                    <x-ops.field label="Assigned to"><select x-on:change="$wire.assign($event.target.value)" class="input"><option value="">Nobody</option>@foreach ($this->staff as $id => $n)<option value="{{ $id }}" @selected($i->assigned_to == $id)>{{ $n }}</option>@endforeach</select></x-ops.field>
                    <div class="label"><span>Status</span>
                        <div class="flex flex-wrap gap-1.5">@foreach (config('ops.issue_status') as $k => [$l]) @continue($k === $i->status)<button type="button" wire:click="setStatus('{{ $k }}')" class="btn-secondary btn-sm min-h-[40px] flex-1 min-[480px]:min-h-0 min-[480px]:flex-none">{{ $k === 'open' && ! $i->isOpen() ? 'Reopen' : $l }}</button>@endforeach</div>
                    </div>
                </div>
                @if ($i->isOpen())
                    <x-ops.field label="Solution (needed to resolve)" :error="$errors->first('resolution')"><input wire:model="resolution" class="input" placeholder="e.g. Courier paid the claim · sent a replacement · customer accepted"></x-ops.field>
                @endif

                <div>
                    <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-ink-muted">Timeline</div>
                    <form wire:submit="addNote" class="mb-2 flex gap-2"><input wire:model="noteText" class="input min-h-[44px] min-w-0 flex-1 min-[480px]:min-h-0" placeholder="Add a note…"><button class="btn-secondary min-h-[44px] px-4 min-[480px]:min-h-0">Add</button></form>
                    @error('noteText')<div class="mb-1 text-xs text-bad">{{ $message }}</div>@enderror
                    @foreach ($i->notes as $n)
                        @php([$kl, $kt] = \App\Models\Ops\IssueNote::KINDS[$n->kind] ?? ['Note', 'mute'])
                        <div class="flex flex-col gap-0.5 border-b border-soft py-1.5 text-sm last:border-0 min-[480px]:flex-row min-[480px]:gap-3">
                            <span class="shrink-0 text-xs text-ink-muted min-[480px]:w-24">{{ $n->created_at?->format('d M, H:i') }}<br class="max-[479px]:hidden"><span class="min-[480px]:hidden"> · </span>{{ $n->user?->name ?? 'System' }}</span>
                            <span><x-ops.badge :tone="$kt">{{ $kl }}</x-ops.badge> {{ $n->body }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
        <x-slot:footer>
            <button type="button" x-on:click="$dispatch('close-modal', 'issue-view')" class="btn-secondary min-h-[44px] flex-1 min-[480px]:min-h-0 min-[480px]:flex-none">Close</button>
        </x-slot:footer>
    </x-ops.modal>
</div>
