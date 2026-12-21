<?php

namespace App\Livewire\Ops;

use App\Http\Middleware\OpsAccess;
use App\Models\Ops\{Courier, CourierSession};
use App\Services\Ops\EntrySessions;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Floating "Quick actions" tab on the right edge of every Ops page (layouts.ops).
 *   Parcel pickup to courier   → pick courier → today's open entry session for it (or a new one), "Hand over" mode
 *   Parcel receive from courier → pick courier → same session, "Receive return" mode (issues gate there)
 *   + shortcuts: pack & scan, return receive (check items), create issue, trace
 * The menu opens in the browser; couriers and their counts load only when a courier action is picked.
 */
class QuickActions extends Component
{
    public ?string $flow = null;   // null (menu) | sent | returned

    public function pick(string $flow): void { $this->flow = in_array($flow, ['sent', 'returned'], true) ? $flow : null; unset($this->couriers); }
    public function back(): void { $this->flow = null; }

    public function canCouriers(): bool { return OpsAccess::allowed(auth()->user(), 'Couriers'); }
    public function canOrders(): bool { return OpsAccess::allowed(auth()->user(), 'Orders & Packing'); }
    public function canIssues(): bool { return OpsAccess::allowed(auth()->user(), 'Issues'); }

    /** active couriers with what is waiting: parcels packed for pickup / parcels to bring back, and their open session today */
    #[Computed]
    public function couriers()
    {
        if (! $this->flow) return collect();
        $open = CourierSession::where('status', 'open')->whereDate('created_at', today())->orderBy('id')->get()->keyBy('courier_id');   // keyBy keeps the last = newest, the one go() opens
        return Courier::where('is_active', true)->orderBy('id')->get(['id', 'name'])->map(fn ($c) => (object) [
            'id' => $c->id, 'name' => $c->name, 'session' => $open[$c->id]->code ?? null,
            'waiting' => $this->flow === 'sent'
                ? \App\Models\Ops\Shipment::where('courier_id', $c->id)->where('courier_status', 'pending')->count()                                        // = EntrySessions::toSend
                : EntrySessions::returningQuery()->where('courier_id', $c->id)->count() + EntrySessions::exchangeOldQuery()->where('courier_id', $c->id)->count(),   // = toReceive
        ])->sortByDesc('waiting')->values();
    }

    /** open today's session for this courier (or start one) in the picked mode */
    public function go(int $courierId)
    {
        abort_unless($this->flow && $this->canCouriers(), 403);
        $c = Courier::where('is_active', true)->findOrFail($courierId);
        $s = CourierSession::where('courier_id', $c->id)->where('status', 'open')->whereDate('created_at', today())->latest('id')->first();
        if (! $s) {
            $s = CourierSession::create(['code' => CourierSession::nextCode(), 'courier_id' => $c->id, 'opened_by' => auth()->id()]);
            ops_log('Opened entry session '.$s->code.' · '.$c->name.' (quick action)', $s);
        }
        return $this->redirectRoute('ops.couriers.session', ['session' => $s, 'mode' => $this->flow], navigate: true);
    }

    public function render() { return view('livewire.ops.quick-actions'); }
}
