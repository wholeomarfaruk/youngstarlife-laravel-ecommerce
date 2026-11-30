@php($rows = $this->reviews)
@php($c = $this->counts)
<div class="card">
    <div class="card-head"><span class="card-title">Customer reviews</span><a href="{{ route('reviews') }}" target="_blank" class="text-sm">View on website ↗</a></div>

    <div class="flex flex-wrap items-center gap-3 border-b border-soft px-3.5 py-3">
        <label class="btn-primary cursor-pointer">
            <span wire:loading.remove wire:target="uploads">+ Upload screenshots</span><span wire:loading wire:target="uploads">Uploading…</span>
            <input type="file" wire:model="uploads" accept="image/png,image/jpeg,image/webp" multiple class="sr-only">
        </label>
        <span class="text-sm text-ink-muted">{{ $c['on'] }} shown · {{ $c['all'] }} total. Newest first on Home, product pages and the Reviews page.</span>
        @if ($selected)
            <button type="button" wire:click="deleteSelected" wire:confirm="Delete {{ count($selected) }} selected review(s)?" class="btn-secondary btn-sm ml-auto text-bad">Delete selected ({{ count($selected) }})</button>
        @endif
    </div>
    @error('uploads.*')<div class="mx-3.5 mt-3 rounded-md bg-bad-bg px-3 py-2.5 text-bad">{{ $message }}</div>@enderror

    <div class="p-3.5">
        @if ($rows->isEmpty())
            <div class="rounded-lg border border-dashed border-line-2 p-6 text-center text-ink-muted">No review screenshots yet — upload some above.</div>
        @else
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-6">
                @foreach ($rows as $r)
                    <div wire:key="rv-{{ $r->id }}" @class(['overflow-hidden rounded-md border border-line', 'opacity-50' => ! $r->status])>
                        <a href="{{ asset('storage/images/slides/'.$r->image) }}" target="_blank" class="block aspect-[3/4] bg-zebra">
                            <img src="{{ asset('storage/images/slides/thumbnails/'.$r->image) }}" alt="" loading="lazy" class="h-full w-full object-cover">
                        </a>
                        <div class="flex items-center gap-2 px-2 py-1.5 text-sm">
                            <input type="checkbox" wire:model.live="selected" value="{{ $r->id }}" class="h-4 w-4 accent-brand" title="Select">
                            <button type="button" wire:click="toggle({{ $r->id }})" title="Show / hide on the website"><x-ops.badge :tone="$r->status ? 'ok' : 'mute'">{{ $r->status ? 'Shown' : 'Hidden' }}</x-ops.badge></button>
                            <button type="button" wire:click="delete({{ $r->id }})" wire:confirm="Delete this review?" class="ml-auto text-ink-muted hover:text-bad" title="Delete">✕</button>
                        </div>
                    </div>
                @endforeach
            </div>
            <div class="mt-3">{{ $rows->links() }}</div>
        @endif
    </div>
</div>
