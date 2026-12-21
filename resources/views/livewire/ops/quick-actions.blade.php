{{-- tap = open · drag up / down = move it out of the way (remembered on this device) --}}
<div x-data="{ open: false, y: Number(localStorage.getItem('opsQuickY')) || 50, drag: null, moved: false,
        down(e) { this.drag = { from: e.clientY, y: this.y }; this.moved = false; e.currentTarget.setPointerCapture?.(e.pointerId) },
        move(e) { if (!this.drag) return; const dy = e.clientY - this.drag.from; if (Math.abs(dy) > 6) this.moved = true; if (this.moved) this.y = Math.min(85, Math.max(12, this.drag.y + dy / innerHeight * 100)) },
        up() { if (!this.drag) return; this.drag = null; if (this.moved) localStorage.setItem('opsQuickY', Math.round(this.y)) } }"
     @keydown.escape.window="open = false" x-on:quick-actions.window="open = true" class="print:hidden">
    {{-- right-edge tab, vertical text (under the mobile menu drawer and modals) --}}
    <button type="button" x-show="!open" aria-label="Quick actions" title="Quick actions — drag to move"
            @pointerdown="down($event)" @pointermove="move($event)" @pointerup="up()" @pointercancel="up()" @click="moved ? (moved = false) : (open = true)"
            :style="{ top: y + '%' }"
            class="fixed right-0 z-[45] flex -translate-y-1/2 cursor-pointer touch-none select-none flex-col items-center gap-1.5 rounded-l-lg bg-ink px-1.5 py-3 text-white shadow-pop hover:bg-side-hover max-lg:py-4">
        <x-heroicon-s-bolt class="h-4 w-4 text-warn-bar" />
        <span class="rotate-180 text-xs font-semibold tracking-wide [writing-mode:vertical-rl]">Quick actions</span>
    </button>

    {{-- drawer --}}
    <div x-cloak x-show="open" x-transition.opacity @click="open = false" class="fixed inset-0 z-[85] bg-ink/45"></div>
    <aside x-cloak x-show="open" x-transition:enter="transition duration-200" x-transition:enter-start="translate-x-full" x-transition:leave="transition duration-150" x-transition:leave-end="translate-x-full"
           class="fixed inset-y-0 right-0 z-[86] flex w-[320px] max-w-[88vw] flex-col bg-white shadow-pop" role="dialog" aria-label="Quick actions">
        <header class="flex items-center gap-2 border-b border-soft px-4 py-3">
            @if ($flow)<button type="button" wire:click="back" class="-ml-1 grid h-9 w-9 place-items-center rounded-md text-ink-3 hover:bg-soft" aria-label="Back">←</button>@endif
            <span class="flex-1 text-lg font-semibold">{{ match ($flow) { 'sent' => 'Pickup to which courier?', 'returned' => 'Receive from which courier?', default => 'Quick actions' } }}</span>
            <button type="button" @click="open = false" class="grid h-9 w-9 place-items-center rounded-md text-ink-muted hover:bg-soft" aria-label="Close">✕</button>
        </header>

        <div class="flex flex-1 flex-col gap-2 overflow-y-auto p-3 pb-[calc(12px+env(safe-area-inset-bottom))]">
            @if (! $flow)
                @php($item = 'flex min-h-[60px] w-full items-center gap-3 rounded-lg border border-line px-3 py-2.5 text-left text-ink hover:border-ink-faint hover:bg-zebra')
                @if ($this->canCouriers())
                    <button type="button" wire:click="pick('sent')" class="{{ $item }}">
                        <span class="grid h-10 w-10 flex-none place-items-center rounded-full bg-info-bg text-info"><x-heroicon-o-truck class="h-5 w-5" /></span>
                        <span class="flex flex-col"><span class="font-semibold">Parcel pickup to courier</span><span class="text-xs text-ink-muted">Scan parcels the rider takes</span></span>
                    </button>
                    <button type="button" wire:click="pick('returned')" class="{{ $item }}">
                        <span class="grid h-10 w-10 flex-none place-items-center rounded-full bg-ok-bg text-ok"><x-heroicon-o-arrow-uturn-left class="h-5 w-5" /></span>
                        <span class="flex flex-col"><span class="font-semibold">Parcel receive from courier</span><span class="text-xs text-ink-muted">Returns back · issues are checked</span></span>
                    </button>
                @endif
                @if ($this->canOrders())
                    <a href="{{ route('ops.packing.scan') }}" wire:navigate @click="open = false" class="{{ $item }}">
                        <span class="grid h-10 w-10 flex-none place-items-center rounded-full bg-soft text-ink-3"><x-heroicon-o-qr-code class="h-5 w-5" /></span>
                        <span class="flex flex-col"><span class="font-semibold">Pack &amp; scan</span><span class="text-xs text-ink-muted">Pack an order into a parcel</span></span>
                    </a>
                    <a href="{{ route('ops.returns.receive') }}" wire:navigate @click="open = false" class="{{ $item }}">
                        <span class="grid h-10 w-10 flex-none place-items-center rounded-full bg-soft text-ink-3"><x-heroicon-o-clipboard-document-check class="h-5 w-5" /></span>
                        <span class="flex flex-col"><span class="font-semibold">Return receive · check items</span><span class="text-xs text-ink-muted">Item by item, restock / damaged</span></span>
                    </a>
                @endif
                <button type="button" @click="open = false; $dispatch('issue-create', {})" class="{{ $item }}">
                    <span class="grid h-10 w-10 flex-none place-items-center rounded-full bg-bad-bg text-bad"><x-heroicon-o-exclamation-triangle class="h-5 w-5" /></span>
                    <span class="flex flex-col"><span class="font-semibold">Create issue</span><span class="text-xs text-ink-muted">On a parcel, order, batch, product…</span></span>
                </button>
                <a href="{{ route('ops.trace') }}" wire:navigate @click="open = false" class="{{ $item }}">
                    <span class="grid h-10 w-10 flex-none place-items-center rounded-full bg-soft text-ink-3"><x-heroicon-o-magnifying-glass class="h-5 w-5" /></span>
                    <span class="flex flex-col"><span class="font-semibold">Trace anything</span><span class="text-xs text-ink-muted">Parcel, order, batch, return…</span></span>
                </a>
            @else
                <p class="px-1 text-xs text-ink-muted">{{ $flow === 'sent' ? 'Parcels packed and waiting for the rider.' : 'Parcels the courier has to bring back.' }} Today’s open session is reused, otherwise a new one starts.</p>
                <div wire:loading.flex wire:target="pick" class="items-center justify-center py-6 text-sm text-ink-muted">Loading couriers…</div>
                @forelse ($this->couriers as $c)
                    <button type="button" wire:click="go({{ $c->id }})" wire:loading.attr="disabled" wire:key="qc{{ $flow }}{{ $c->id }}"
                            class="flex min-h-[60px] w-full items-center gap-3 rounded-lg border border-line px-3 py-2.5 text-left hover:border-ink-faint hover:bg-zebra">
                        <span class="flex min-w-0 flex-1 flex-col"><span class="font-semibold">{{ $c->name }}</span>
                            <span class="text-xs text-ink-muted">{{ $c->session ? 'Session '.$c->session.' open' : 'Starts a new session' }}</span></span>
                        <span @class(['rounded-full px-2.5 py-0.5 text-sm font-semibold tabular-nums', 'bg-ink text-white' => $c->waiting, 'bg-soft text-ink-muted' => ! $c->waiting])>{{ $c->waiting }}</span>
                        <span class="text-ink-faint">›</span>
                    </button>
                @empty
                    <div class="py-6 text-center text-sm text-ink-muted">No active couriers.</div>
                @endforelse
                <div wire:loading.flex wire:target="go" class="items-center justify-center py-2 text-sm text-ink-muted">Opening session…</div>
            @endif
        </div>
    </aside>
</div>
