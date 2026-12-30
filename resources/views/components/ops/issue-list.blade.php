{{-- Issues as compact rows; the code opens the issue (Issues\Manager). <x-ops.issue-list :issues="$issues" :subject="false" empty="No open issues" /> --}}
@props(['issues', 'subject' => true, 'empty' => 'No issues.'])
<div {{ $attributes->class('flex flex-col') }}>
    @forelse ($issues as $i)
        <div wire:key="iss{{ $i->id }}" class="flex flex-col gap-0.5 border-t border-soft px-3.5 py-2 text-sm first:border-0">
            <div class="flex flex-wrap items-center gap-1.5">
                <button type="button" x-on:click="$dispatch('issue-open', { id: {{ $i->id }} })" class="mono font-semibold text-brand hover:underline">{{ $i->code }}</button>
                <x-ops.badge map="issue_status" :status="$i->status" />
                @if ($i->priority !== 'normal')<x-ops.badge map="issue_priority" :status="$i->priority" />@endif
                <span class="min-w-0 font-medium">{{ $i->title }}</span>
            </div>
            <div class="text-xs text-ink-muted">{{ $i->title !== $i->type_label ? $i->type_label.' · ' : '' }}@if ($subject)on {{ \App\Models\Ops\Issue::SUBJECT_LABELS[$i->subject_key] ?? '' }} <span class="mono">{{ $i->subject_label }}</span> · @endif{{ $i->reporter?->name ?? 'System' }} · {{ $i->created_at->diffForHumans() }}</div>
            @if ($i->description)<div class="text-xs text-ink-3">{{ \Illuminate\Support\Str::limit($i->description, 180) }}</div>@endif
        </div>
    @empty
        <div class="px-3.5 py-3 text-sm text-ink-muted">{{ $empty }}</div>
    @endforelse
</div>
