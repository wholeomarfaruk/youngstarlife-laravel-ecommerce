<div>
    @php($list = $this->issues) @php($open = $list->whereIn('status', \App\Models\Ops\Issue::OPEN)->count())
    <x-ops.card :title="'Issues'.($open ? ' · '.$open.' open' : '')" flush>
        <x-slot:actions><button type="button" x-on:click="$dispatch('issue-create', { type: '{{ $type }}', id: {{ $subjectId }} })" class="text-sm text-brand">+ Create issue</button></x-slot:actions>
        <x-ops.issue-list :issues="$list" :subject="$type === 'order'" :empty="$all ? 'No issues.' : 'No open issues.'" />
        @if ($this->closedCount)
            <button type="button" wire:click="$toggle('all')" class="w-full border-t border-soft px-3.5 py-1.5 text-left text-xs text-ink-muted hover:text-ink">{{ $all ? 'Hide resolved / closed' : 'Show '.$this->closedCount.' resolved / closed' }}</button>
        @endif
    </x-ops.card>
</div>
