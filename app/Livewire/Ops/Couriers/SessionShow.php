<?php

namespace App\Livewire\Ops\Couriers;

use App\Models\Ops\{CourierSession, CourierSessionItem, Issue, Shipment};
use App\Services\Ops\{EntrySessions, Issues};
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\{Computed, Layout, On, Url};
use Livewire\Component;

/**
 * One entry session: scan parcels to send, receive returns, or reject damaged parcels.
 * Receiving a parcel with open issues (its own / its order's) first shows them: Receive or Deny receive.
 */
#[Layout('layouts.ops', ['module' => 'Couriers', 'title' => 'Entry session', 'tabs' => 'couriers'])]
class SessionShow extends Component
{
    public CourierSession $session;
    #[Url(except: 'sent')] public string $mode = 'sent';   // sent | returned | rejected (?mode=returned from Quick actions)
    public string $note = '';              // damage description (rejected) / optional return note
    public ?array $flash = null;
    public ?int $rejectId = null;          // parcel picked for "damaged · not received"
    public ?int $gateId = null;            // returning parcel with open issues, waiting for Receive / Deny receive
    public ?int $ackId = null;             // issues read → this parcel may be received
    public bool $resolveIssues = false;
    public string $denyNote = '';

    public function mount(CourierSession $session): void { $this->session = $session->load('courier'); if (! in_array($this->mode, ['sent', 'returned', 'rejected'], true)) $this->mode = 'sent'; }

    #[Computed] public function toSend() { return EntrySessions::toSend($this->session->courier_id); }
    #[Computed] public function toReceive() { return EntrySessions::toReceive($this->session->courier_id)->tap(fn ($l) => Shipment::loadOpenIssues($l)); }
    #[Computed] public function gateParcel(): ?Shipment { return $this->gateId ? Shipment::with('order.customer', 'courier')->find($this->gateId) : null; }
    #[Computed] public function gateIssues() { return $this->gateParcel ? Issue::forReceive($this->gateParcel) : collect(); }
    #[Computed] public function items() { return $this->session->items()->with('shipment.order:id,number,customer_id', 'shipment.order.customer:id,name', 'customerReturn:id,code,refund_amount,refunded_at', 'customerReturn.items:id,customer_return_id,condition', 'user:id,name')->get(); }
    /** parcels already rejected in this session (still expected back) */
    #[Computed] public function rejectedIds() { return $this->items->where('type', 'rejected')->pluck('shipment_id')->all(); }

    public function scan(string $code): void
    {
        $p = EntrySessions::find($code, $this->mode !== 'sent');
        if (! $p) { $this->flash = ['bad', 'Not found', $code.' is not a parcel code, tracking or order number']; return; }
        $this->act($p->id);
    }

    public function act(int $shipmentId, ?string $mode = null): void
    {
        if ($mode && in_array($mode, ['sent', 'returned', 'rejected'])) $this->mode = $mode;
        $p = \App\Models\Ops\Shipment::with('order', 'courier')->findOrFail($shipmentId);
        $svc = app(EntrySessions::class);
        try {
            if ($this->mode === 'rejected' && trim($this->note) === '') { $this->rejectId = $p->id; $this->flash = ['warn', $p->code.' · '.$p->order->number, 'Describe the damage, then press "Not received"']; return; }
            // partial delivery: open the item check — only what came back is ticked there (it asks about open issues too)
            if ($this->mode === 'returned' && $this->needsItemCheck($p)) {
                $this->redirectRoute('ops.returns.receive', ['parcel' => $p->code, 'entry' => $this->session->id], navigate: true);
                return;
            }
            // open issues on a returning parcel → show them first: Receive or Deny receive
            if ($this->mode === 'returned' && $this->ackId !== $p->id && (($n = Issue::forReceive($p)->count()) || ($p->isLost() && $this->session->is_open && $p->courier_id === $this->session->courier_id))) {
                $this->gateId = $p->id; $this->reset('denyNote', 'resolveIssues'); unset($this->gateParcel, $this->gateIssues);
                $this->flash = $p->isLost() ? ['warn', '⚠ '.$p->code.' · '.$p->order->number.' was marked lost', 'Is it really here? Then press Receive']
                    : ['warn', '⚠ '.$p->code.' · '.$p->order->number.' has '.$n.' open issue'.($n > 1 ? 's' : ''), 'Read them below, then Receive or Deny receive'];
                return;
            }
            match ($this->mode) {
                'sent' => $svc->send($this->session, $p),
                'returned' => $svc->receive($this->session, $p, $this->note ?: null),
                'rejected' => $svc->reject($this->session, $p, $this->note),
            };
        } catch (ValidationException $e) {
            $this->reset('gateId', 'ackId');   // next scan of this parcel shows its issues again
            $this->flash = ['bad', $p->code.' · '.$p->order->number, collect($e->errors())->flatten()->first(), $this->otherMode($p)]; return;
        }
        $this->flash = match ($this->mode) {
            'sent' => ['info', '✓ '.$p->code.' handed over', $p->order->number.' · '.tk($p->cod_amount).' COD · order → Shipped'],
            'returned' => ($w = EntrySessions::flagText($p)) ? ['warn', '✓ '.$p->code.' received · ⚠ '.$w, $p->order->number.' · keep it apart and inspect it in Returns'] : ['ok', '✓ '.$p->code.' received back', $p->order->number.' · return created — inspect it in Returns'],
            'rejected' => ['bad', '✗ '.$p->code.' not received (damaged)', 'Complaint recorded · parcel stays with '.$this->session->courier->name],
        };
        if ($this->mode === 'returned' && $this->ackId === $p->id && $this->resolveIssues) app(Issues::class)->resolveForParcel($p, $this->session->code);
        $this->reset('note', 'rejectId', 'gateId', 'ackId', 'resolveIssues', 'denyNote'); $this->refresh();
        $this->dispatch('issues-updated');
    }

    /** a partial delivery coming back to this session's courier, and this user may open Return receive */
    protected function needsItemCheck(Shipment $p): bool
    {
        return $p->courier_status === 'partial_delivered' && ! $p->isSuperseded() && $this->session->is_open && $p->courier_id === $this->session->courier_id
            && \App\Http\Middleware\OpsAccess::allowed(auth()->user(), 'Orders & Packing') && $p->returnStage() === 'returning';
    }

    /** scanned in the wrong mode → the right one as a button under the message: [mode, label, parcel id] or null */
    protected function otherMode(Shipment $p): ?array
    {
        if (! $this->session->is_open || $p->courier_id !== $this->session->courier_id) return null;
        if ($this->mode === 'sent' && $p->returnStage() === 'returning') return ['returned', 'It is coming back → Receive return', $p->id];
        if ($this->mode === 'returned' && $p->courier_status === 'pending' && ! $p->isSuperseded() && $p->order->status === 'packed') return ['sent', 'Hand it over instead', $p->id];
        return null;
    }

    /** issues read → receive the parcel */
    public function acceptGate(): void
    {
        if (! $this->gateId) return;
        if (($p = $this->gateParcel) && $p->isLost() && $this->session->is_open && $p->courier_id === $this->session->courier_id) app(Issues::class)->found($p);   // it turned up
        $this->ackId = $this->gateId;
        $this->act($this->gateId, 'returned');
    }

    /** Damaged: taken in and flagged — kept apart, its items are inspected in Returns */
    public function damagedGate(): void
    {
        $p = $this->gateParcel; if (! $p) { $this->gateId = null; return; }
        if ($this->session->is_open && $p->courier_id === $this->session->courier_id) { $p->update(['return_flag' => 'damaged']); unset($this->gateParcel); }
        $this->acceptGate();
    }

    /** Lost: decided at the gate by an admin (the parcel's issue says why) */
    public function lostGate(Issues $svc): void
    {
        $s = $this->gateParcel; if (! $s) { $this->gateId = null; return; }
        try { $svc->lostAtGate($s); }
        catch (ValidationException $e) { $this->flash = ['bad', 'Could not mark '.$s->code.' lost', collect($e->errors())->flatten()->first()]; return; }
        $this->reset('gateId', 'ackId', 'resolveIssues', 'denyNote'); $this->refresh();
        $this->flash = ['bad', $s->code.' marked lost', 'Scan it again if it turns up'];
        $this->dispatch('issues-updated');
    }

    /** not accepted because of its issues → stays with the courier, complaint + "denied" note on each issue */
    public function denyGate(EntrySessions $svc): void
    {
        $p = $this->gateParcel; if (! $p) { $this->gateId = null; return; }
        $why = trim($this->denyNote) ?: 'Open issues: '.Issues::summary($this->gateIssues);
        try { $svc->reject($this->session, $p, mb_substr($why, 0, 230), 'Parcel'); }
        catch (ValidationException $e) { $this->flash = ['bad', 'Could not deny '.$p->code, collect($e->errors())->flatten()->first()]; return; }
        $this->flash = ['bad', '✗ '.$p->code.' not received', 'Stays with '.$this->session->courier->name.' · complaint recorded on the parcel and its issues'];
        $this->reset('gateId', 'ackId', 'resolveIssues', 'denyNote'); $this->refresh();
        $this->dispatch('issues-updated');
    }

    public function cancelGate(): void { $this->reset('gateId', 'ackId', 'resolveIssues', 'denyNote', 'flash'); }

    #[On('issues-updated')]
    public function issuesChanged(): void { unset($this->toReceive, $this->gateIssues); if ($this->gateId && $this->gateIssues->isEmpty() && ! $this->gateParcel?->isLost()) $this->gateId = null; }

    /** before receiving: mark a returning parcel as damaged / inspect / keep separate, with a note */
    public function saveReturnNote(int $id, ?string $flag, ?string $note): void
    {
        $p = \App\Models\Ops\Shipment::where('courier_id', $this->session->courier_id)->findOrFail($id);
        $flag = array_key_exists((string) $flag, EntrySessions::FLAGS) ? $flag : null; $note = trim((string) $note) ?: null;
        $p->update(['return_flag' => $flag, 'return_note' => $note ? mb_substr($note, 0, 255) : null]);
        if ($flag || $note) $p->order->log('return', 'Return note on '.$p->code.': '.EntrySessions::flagText($p));
        unset($this->toReceive); $this->dispatch('toast', message: $flag || $note ? 'Note saved on '.$p->code : 'Note cleared');
    }

    public function pickReject(int $id): void { $this->mode = 'rejected'; $this->rejectId = $id; $p = \App\Models\Ops\Shipment::with('order')->find($id); $this->flash = ['warn', $p->code.' · '.$p->order->number, 'Describe the damage, then press "Not received"']; }
    public function rejectPicked(): void { if ($this->rejectId) $this->act($this->rejectId); }

    public function undo(int $itemId): void
    {
        $it = CourierSessionItem::where('courier_session_id', $this->session->id)->findOrFail($itemId);
        try { app(EntrySessions::class)->undo($it); } catch (ValidationException $e) { $this->flash = ['bad', 'Cannot undo', collect($e->errors())->flatten()->first()]; return; }
        $this->flash = ['warn', 'Undone', $it->shipment->code.' · '.CourierSessionItem::TYPES[$it->type][0].' removed']; $this->refresh();
    }

    public function close()
    {
        $this->session->update(['status' => 'closed', 'closed_at' => now()]);
        ops_log('Closed entry session '.$this->session->code, $this->session);
        $this->dispatch('toast', message: 'Session '.$this->session->code.' closed');
        $this->js("window.open('".route('ops.couriers.session.print', $this->session)."', '_blank')");
    }

    public function reopen(): void { $this->session->update(['status' => 'open', 'closed_at' => null]); $this->dispatch('toast', message: 'Session reopened'); }

    public function saveRider(string $rider, string $phone): void { $this->session->update(['rider' => trim($rider) ?: null, 'rider_phone' => trim($phone) ?: null]); $this->dispatch('toast', message: 'Pickup man saved'); }

    protected function refresh(): void { unset($this->toSend, $this->toReceive, $this->items, $this->rejectedIds); }

    public function render() { return view('livewire.ops.couriers.session-show')->title($this->session->code); }
}
