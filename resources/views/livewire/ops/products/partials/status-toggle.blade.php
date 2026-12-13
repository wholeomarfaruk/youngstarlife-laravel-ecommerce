{{-- catalog status switch: Active ⇄ Inactive (draft); archived products show a badge, no switch --}}
@if ($p->status === 'archived')
    <x-ops.badge map="product_status" :status="$p->status" />
@else
    @php($on = $p->status === 'active')
    <button type="button" role="switch" aria-checked="{{ $on ? 'true' : 'false' }}" aria-label="{{ $p->name }} active"
        wire:click="toggleActive({{ $p->id }})" wire:loading.attr="disabled" wire:target="toggleActive({{ $p->id }})"
        title="{{ $on ? 'Active — click to make inactive' : 'Inactive — click to make active' }}"
        class="inline-flex items-center gap-2 disabled:opacity-50">
        <span @class(['relative inline-flex h-5 w-9 flex-none rounded-full transition-colors', 'bg-ok' => $on, 'bg-line-2' => ! $on])>
            <span @class(['absolute top-0.5 h-4 w-4 rounded-full bg-white shadow transition-all', 'left-[18px]' => $on, 'left-0.5' => ! $on])></span>
        </span>
        <span @class(['text-xs font-medium', 'text-ok' => $on, 'text-ink-muted' => ! $on])>{{ $on ? 'Active' : 'Inactive' }}</span>
    </button>
@endif
