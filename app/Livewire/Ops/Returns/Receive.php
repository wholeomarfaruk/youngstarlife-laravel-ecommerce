<?php

namespace App\Livewire\Ops\Returns;

use App\Models\Ops\{Account, Batch, Courier, CustomerReturn, CustomerReturnItem, Issue, Order, OrderItem, ProductVariant, Shipment, Transaction};
use App\Services\Ops\{EntrySessions, ExchangeService, Issues, ReturnStock, StockService};
use App\Livewire\Ops\Concerns\WithTable;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\{Computed, Layout, On, Title, Url};
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('layouts.ops', ['module' => 'Orders & Packing', 'title' => 'Return receive', 'tabs' => 'orders'])]
#[Title('Return receive')]
class Receive extends Component
{
    use WithTable, WithFileUploads;

    public const RETURN_STATUSES = Shipment::COMING_BACK;

    #[Url] public ?int $courier = null;
    #[Url(except: '')] public string $order = '';     // ?order=#5 → manual return of a delivered order (Create return)
    #[Url(except: 'all')] public string $view = 'all'; // received panel chips: all | today | inspect | refund | damaged
    #[Url(except: '')] public string $parcel = '';    // ?parcel=P1005 → open that parcel (Parcels → Receive return)
    #[Url] public ?int $entry = null;                  // ?entry=ID → the courier entry session that sent the parcel here (recorded there, link back)
    public bool $fast = false;                         // parcel scan = all items good
    public ?int $activeId = null;                      // shipment being checked
    public ?int $activeOrderId = null;                 // manual (delivered order) return
    public array $lines = [];                          // order_item_id => [got, condition, reason]
    public array $stickers = [];                       // order_item_id => [batch_id => units] batch stickers read on the returned units
    public string $note = ''; public string $rider = '';
    public array $photos = [];
    public ?array $flash = null;
    public array $log = [];                            // scan log [time, code, result, tone]
    public array $unexpected = [];                     // codes that matched nothing
    public array $scannedIds = [];                     // shipments confirmed in this session
    #[Url(except: '')] public string $exchange = '';   // ?exchange=#1001-EX1 from the exchange order page
    public ?int $exchangeId = null;                    // exchange whose OLD item is being checked in
    // issue gate: a scanned parcel with open issues (its own / its order's, "check when it comes back") waits for Receive or Deny receive
    public ?int $gateId = null;                        // shipment waiting for the decision
    public bool $resolveIssues = false;                // Receive → also mark its issues resolved
    public string $denyNote = '';

    public function mount(): void
    {
        $this->courier ??= $this->couriers->sortByDesc('returning')->first()?->id;   // open on the courier with the most parcels coming back
        if ($this->order && ($o = Order::live()->numbered($this->order)->first())) $this->openManual($o);
        if ($this->exchange && ($x = app(ExchangeService::class)->findReceivable($this->exchange))) $this->openExchange($x);
        if ($this->parcel !== '') { $this->scan($this->parcel); $this->parcel = ''; }
    }

    // ── exchanges: the old item comes back after the new one was delivered (ExchangeService)

    /** delivered / with-courier exchanges of this courier whose old item is still to come */
    #[Computed]
    public function exchangeDue()
    {
        return Order::live()->whereIn('exchange_state', ExchangeService::RECEIVABLE)
            ->whereHas('shipment', fn ($s) => $s->where('courier_id', $this->courier))
            ->whereHas('exchangeLine', fn ($l) => $l->where('status', 'expected'))
            ->with('exchangeOf:id,number', 'customer:id,name', 'shipment', 'exchangeLine.items.orderItem.variant.product:id,name')->orderBy('id')->get();
    }

    #[Computed] public function activeExchange(): ?Order { return $this->exchangeId ? Order::with('exchangeOf:id,number', 'customer:id,name', 'shipment.courier', 'exchangeLine.items.orderItem.variant.product:id,name', 'exchangeLine.items.orderItem.allocations.batch')->find($this->exchangeId) : null; }

    public function openExchangeById(int $id): void { if ($x = Order::find($id)) $this->openExchange($x); }

    protected function openExchange(Order $x): void
    {
        $this->reset('activeId', 'activeOrderId'); $this->exchangeId = $x->id; unset($this->activeExchange, $this->active, $this->activeOrder);
        if ($x->shipment?->courier_id && $x->shipment->courier_id !== $this->courier) { $this->courier = $x->shipment->courier_id; unset($this->expected, $this->session, $this->exchangeDue); }
        $this->lines = $this->activeExchange?->exchangeLine?->items->mapWithKeys(fn ($i) => [$i->order_item_id => ['got' => true, 'condition' => 'good', 'reason' => $i->reason]])->all() ?? [];
        $this->note = ''; $this->photos = []; $this->stickers = [];
        $this->flash = ['tone' => 'info', 'title' => 'Exchange old item · '.$x->number.' (original '.$x->exchangeOf?->number.')', 'sub' => 'Check what the rider brought back. Untick what is missing — no refund, the customer has the new item.'];
        if ($x->shipment) $this->openGate($x->shipment);
    }

    public function confirmExchange(): void
    {
        $x = $this->activeExchange; abort_unless($x, 422);
        if ($this->gateBlocks()) return;
        $this->validate(['photos.*' => 'image|max:4096']);
        $conds = collect($this->lines)->map(fn ($l) => $l['got'] ? ($l['condition'] ?: null) : 'missing')->all();
        try {
            $line = app(ExchangeService::class)->receiveOld($x, $conds, ['stickers' => $this->stickers, 'session' => $this->session, 'rider' => $this->rider ?: null, 'note' => $this->note ?: null, 'courier_id' => $this->courier,
                'photos' => collect($this->photos)->map->store('returns', 'public')->all() ?: null]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->flash = ['tone' => 'bad', 'title' => 'Not received', 'sub' => collect($e->errors())->flatten()->first()]; return;
        }
        if ($x->shipment) $this->entrySession()->items()->create(['shipment_id' => $x->shipment->id, 'type' => 'returned', 'customer_return_id' => $line->id, 'note' => 'Exchange old item', 'user_id' => auth()->id()]);
        if ($x->shipment) app(Issues::class)->received($x->shipment, $this->session, $this->resolveIssues);
        $this->logScan($line->code, 'Old item of '.$x->number, 'ok');
        $this->reset('exchangeId', 'exchange', 'lines', 'stickers', 'note', 'photos', 'resolveIssues'); unset($this->exchangeDue, $this->activeExchange, $this->received, $this->receivedCounts, $this->summary);
        $this->flash = ['tone' => 'ok', 'title' => '✓ '.$line->code.' · old item of '.$x->number.' received', 'sub' => $line->status === 'inspected' ? 'Stock updated · exchange complete' : 'Set the condition below to finish'];
        $this->dispatch('toast', message: 'Exchange '.$x->number.' complete');
    }

    #[Computed] public function couriers() { return Courier::where('is_active', true)->withCount(['shipments as returning' => fn ($q) => $q->awaitingReturn()])->orderBy('id')->get(['id', 'name', 'code']); }

    /** RRN-MMDD-NN (NN = courier position) */
    #[Computed] public function session(): string { $i = $this->couriers->search(fn ($c) => $c->id === $this->courier); return 'RRN-'.now()->format('md').'-'.str_pad((string) (($i === false ? 0 : $i) + 1), 2, '0', STR_PAD_LEFT); }

    /** Parcels this courier is sending back (not yet received here). */
    #[Computed]
    public function expected()
    {
        return Shipment::where('courier_id', $this->courier)->awaitingReturn()
            ->with('returns:id,shipment_id', 'order:id,number,customer_id,status,advance,cod,total,delivery_charge,exchange_of_id', 'order.customer:id,name', 'order.items.variant.product:id,name', 'order.items.allocations.batch:id,code,variant_id,supplier_id,purchase_order_id', 'order.items.allocations.batch.supplier:id,name', 'order.items.allocations.batch.purchaseOrder:id,number')->get()
            ->tap(fn ($list) => Shipment::loadOpenIssues($list));
    }

    // ── issue gate

    #[Computed] public function gateParcel(): ?Shipment { return $this->gateId ? Shipment::with('order:id,number,customer_id', 'order.customer:id,name', 'courier:id,name')->find($this->gateId) : null; }
    #[Computed] public function gateIssues() { return $this->gateParcel ? Issue::forReceive($this->gateParcel) : collect(); }

    /** parcels not accepted (denied) in this session — they stay with the courier */
    #[Computed] public function deniedIds(): array
    {
        return \App\Models\Ops\CourierSession::where('code', $this->session)->first()?->items()->where('type', 'rejected')->pluck('shipment_id')->all() ?? [];
    }

    /** stop at a parcel with open issues: staff read them, then Receive or Deny receive. Returns the number of issues. */
    protected function openGate(Shipment $s): int
    {
        $n = Issue::forReceive($s)->count();
        $this->reset('denyNote', 'resolveIssues');
        $this->gateId = $n || $s->isLost() ? $s->id : null; unset($this->gateParcel, $this->gateIssues);
        if ($s->isLost()) $this->flash = ['tone' => 'warn', 'title' => '⚠ '.$s->code.' was marked lost', 'sub' => 'Is it really here? Then press Receive'];
        elseif ($n) $this->flash = ['tone' => 'warn', 'title' => '⚠ '.$s->code.' has '.$n.' open issue'.($n > 1 ? 's' : ''), 'sub' => 'Read them below, then Receive or Deny receive'];
        return $this->gateId ? max(1, $n) : 0;
    }

    protected function gateBlocks(): bool
    {
        if (! $this->gateId) return false;
        $this->flash = ['tone' => 'warn', 'title' => 'Decide on the issues first', 'sub' => 'Receive or Deny receive the parcel'];
        return true;
    }

    #[On('issues-updated')]
    public function issuesChanged(): void
    {
        unset($this->gateIssues, $this->expected);
        if ($this->gateId && $this->gateIssues->isEmpty() && ! $this->gateParcel?->isLost()) $this->gateId = null;   // all issues resolved meanwhile
    }

    /** Receive: the parcel is taken in — go on checking its items (fast mode: confirm straight away) */
    public function acceptGate(): void
    {
        $s = $this->gateParcel; if (! $s) { $this->gateId = null; return; }
        $n = $this->gateIssues->count();
        if ($s->isLost()) { app(Issues::class)->found($s); unset($this->expected, $this->active, $this->activeOrder); }   // it turned up
        $this->gateId = null;
        $this->flash = ['tone' => 'info', 'title' => 'Receiving '.$s->code.' with '.$n.' issue'.($n > 1 ? 's' : ''), 'sub' => 'Check the items against the issues, then confirm'];
        $this->logScan($s->code, 'Receive despite issues', 'warn');
        if ($this->fast) { if ($this->exchangeId) $this->confirmExchange(); elseif ($this->fastFor($s)) $this->confirm(); }
    }

    /** Fast mode for this (active) parcel? A partial delivery, or one flagged damaged / inspect, is always checked by hand */
    protected function fastFor(Shipment $s): bool
    {
        return $this->fast && ! $this->keptMode() && ! in_array($s->return_flag, ['damaged', 'inspect'], true);
    }

    /** every line starts as "damaged" (→ damaged stock); staff can still change one before confirming */
    protected function linesDamaged(bool $got = false): void
    {
        foreach ($this->lines as $id => $l) $this->lines[$id] = ['got' => $got || $l['got'], 'condition' => 'damaged'] + $l;
    }

    /** Damaged: take the parcel in, its items as damaged — never confirmed automatically, even in Fast mode */
    public function damagedGate(): void
    {
        if (! ($s = $this->gateParcel)) { $this->gateId = null; return; }
        $fast = $this->fast; $this->fast = false;
        $this->acceptGate();
        $this->fast = $fast;
        $this->linesDamaged(! $this->exchangeId && ! $this->keptMode());
        $this->flash = ['tone' => 'warn', 'title' => 'Receiving '.$s->code.' as damaged', 'sub' => $this->keptMode() && ! $this->exchangeId ? 'Tick the items that came back, then confirm' : 'Change any item that is fine, then confirm'];
    }

    /** Lost: decided at the gate by an admin (the parcel's issue says why) */
    public function lostGate(Issues $svc): void
    {
        $s = $this->gateParcel; if (! $s) { $this->gateId = null; return; }
        try { $svc->lostAtGate($s); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->flash = ['tone' => 'bad', 'title' => 'Could not mark '.$s->code.' lost', 'sub' => collect($e->errors())->flatten()->first()]; return; }
        $this->cancelActive(); unset($this->expected, $this->couriers);
        $this->logScan($s->code, 'Marked lost', 'bad');
        $this->flash = ['tone' => 'bad', 'title' => $s->code.' marked lost', 'sub' => 'Scan it again if it turns up'];
        $this->dispatch('issues-updated');
    }

    /** Deny receive: not accepted from the courier → stays with them, complaint on the parcel, "denied" note on each issue */
    public function denyGate(EntrySessions $svc): void
    {
        $s = $this->gateParcel; if (! $s) { $this->gateId = null; return; }
        $why = trim($this->denyNote) ?: 'Open issues: '.Issues::summary($this->gateIssues);
        try { $svc->reject($this->entrySession(), $s->load('order', 'courier'), mb_substr($why, 0, 230), 'Parcel'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->flash = ['tone' => 'bad', 'title' => 'Could not deny '.$s->code, 'sub' => collect($e->errors())->flatten()->first()]; return; }
        $this->cancelActive(); unset($this->deniedIds, $this->expected);
        $this->logScan($s->code, 'Denied · not received', 'bad');
        $this->flash = ['tone' => 'bad', 'title' => '✗ '.$s->code.' not received', 'sub' => 'Stays with '.$s->courier->name.' · complaint recorded on the parcel and its issues'];
        $this->dispatch('issues-updated');
    }

    #[Computed] public function active(): ?Shipment { return $this->activeId ? ($this->expected->firstWhere('id', $this->activeId) ?? Shipment::with('order.items.variant.product', 'order.items.allocations.batch.supplier', 'order.items.allocations.batch.purchaseOrder', 'order.customer')->find($this->activeId)) : null; }
    #[Computed] public function activeOrder(): ?Order
    {
        if ($this->activeId) return $this->active?->order;
        return $this->activeOrderId ? Order::with('items.variant.product:id,name', 'items.allocations.batch.supplier:id,name', 'items.allocations.batch.purchaseOrder:id,number', 'customer:id,name', 'shipment')->find($this->activeOrderId) : null;
    }

    /** kept-items mode: partial delivery or a manual return of a delivered order → unticked items stay with the customer */
    public function keptMode(): bool { return ! $this->activeId || $this->active?->courier_status === 'partial_delivered'; }

    #[Computed]
    public function received()
    {
        return CustomerReturn::whereNotIn('status', ['expected', 'cancelled'])->with('order:id,number,customer_id', 'order.customer:id,name', 'items.batch:id,code', 'items.orderItem.variant.product:id,name', 'exchangeOrder:id,number')
            ->when($this->search, fn ($q, $s) => $q->where(fn ($q) => $q->where('code', 'like', "%$s%")->orWhereHas('order', fn ($o) => $o->where('number', 'like', '%'.ltrim($s, '#').'%'))))
            ->when($this->view === 'today', fn ($q) => $q->whereDate('created_at', today()))
            ->when($this->view === 'inspect', fn ($q) => $q->whereHas('items', fn ($i) => $i->whereNull('condition')))
            ->when($this->view === 'refund', fn ($q) => $q->where('refund_amount', '>', 0)->whereNull('refunded_at'))
            ->when($this->view === 'damaged', fn ($q) => $q->whereHas('items', fn ($i) => $i->whereIn('condition', ['damaged', 'used', 'broken'])))
            ->latest()->limit(40)->get();
    }

    #[Computed]
    public function receivedCounts(): array
    {
        $r = fn () => CustomerReturn::whereNotIn('status', ['expected', 'cancelled']);
        return ['all' => $r()->count(), 'today' => $r()->whereDate('created_at', today())->count(), 'inspect' => $r()->whereHas('items', fn ($i) => $i->whereNull('condition'))->count(),
            'refund' => $r()->where('refund_amount', '>', 0)->whereNull('refunded_at')->count(), 'damaged' => $r()->whereHas('items', fn ($i) => $i->whereIn('condition', ['damaged', 'used', 'broken']))->count()];
    }

    #[Computed]
    public function summary(): array
    {
        $done = CustomerReturn::where('session', $this->session)->with('items')->get();
        $items = $done->flatMap->items;
        return ['expected' => $this->expected->count() + $done->whereNotNull('shipment_id')->count(), 'received' => $done->count(), 'checking' => $this->activeId || $this->activeOrderId ? 1 : 0,
            'not_scanned' => $this->expected->count() - ($this->activeId ? 1 : 0) - ($denied = $this->expected->whereIn('id', $this->deniedIds)->reject(fn ($s) => $s->id === $this->activeId)->count()), 'denied' => $denied, 'restock' => $items->where('condition', 'good')->sum('qty'),
            'damaged' => $items->whereIn('condition', ['damaged', 'used', 'broken'])->sum('qty'), 'unexpected' => count($this->unexpected), 'exchange' => $this->exchangeDue->count()];
    }

    protected function logScan(string $code, string $result, string $tone): void { array_unshift($this->log, [now()->format('H:i:s'), $code, $result, $tone]); $this->log = array_slice($this->log, 0, 30); }

    /** units of this line that can come back now (kept-items mode: minus what came back before) */
    public function maxQty(OrderItem $i): int { return $this->keptMode() ? max(0, (int) $i->qty - (int) $i->returned_qty) : (int) $i->qty; }

    /** units ticked as returned on this line, within 0…max */
    public function lineQty(OrderItem $i): int
    {
        $l = $this->lines[$i->id] ?? null; $max = $this->maxQty($i);
        return $l && $l['got'] ? min($max, max(1, (int) ($l['qty'] ?? $max))) : 0;
    }

    /** [order_item_id => units returned] of the ticked lines */
    public function returnedQtys(Order $o): array { return $o->items->mapWithKeys(fn ($i) => [$i->id => $this->lineQty($i)])->filter()->all(); }

    /** a product scanned while checking: ticks its line. Partial / customer return: each scan of the item counts one unit */
    protected function tickUnit(OrderItem $i, int $variantId): void
    {
        $l = $this->lines[$i->id] ?? [];
        if (! $this->exchangeId && ($max = $this->maxQty($i)) < 1) return;   // all units of this line came back before
        if (! $this->exchangeId && $this->keptMode() && $i->variant_id == $variantId) $this->lines[$i->id]['qty'] = empty($l['got']) ? 1 : min($max, (int) ($l['qty'] ?? 0) + 1);
        $this->lines[$i->id]['got'] = true;
    }

    protected function startLines(Order $o, bool $got): void
    {
        $this->lines = $o->items->mapWithKeys(fn ($i) => [$i->id => ['got' => $got && $this->maxQty($i) > 0, 'qty' => $this->maxQty($i), 'condition' => 'good', 'reason' => 'Customer Changed Mind']])->all();
        $this->note = ''; $this->photos = []; $this->stickers = [];
    }

    protected function openManual(Order $o): void
    {
        if ($x = Order::where('exchange_of_id', $o->id)->whereIn('exchange_state', ExchangeService::RECEIVABLE)->latest('id')->first()) { $this->openExchange($x); return; }   // it is the exchange's old item, not a refund return
        if (! in_array($o->status, ['delivered', 'partially_delivered', 'returning', 'shipped'])) { $this->flash = ['tone' => 'bad', 'title' => 'Order '.$o->number.' is '.strtolower(config("ops.order_status.{$o->status}.0")), 'sub' => 'Only shipped or delivered orders can be returned']; return; }
        $this->activeId = null; $this->activeOrderId = $o->id; $this->startLines($o, false);
        unset($this->activeOrder);
        $this->flash = ['tone' => 'info', 'title' => 'Customer return · '.$o->number, 'sub' => 'Tick the items the customer sent back. Unticked items stay with the customer.'];
    }

    public function scan(string $code): void
    {
        $code = trim($code); if ($code === '') return;
        $up = strtoupper($code); $num = preg_replace('/^\D+/', '', $code);
        // a parcel code / tracking / CID is that parcel only: P1005 must not open order #1005
        $isParcel = Shipment::where('code', $code)->orWhere('tracking', $code)->orWhere('consignment_id', $code)->exists();
        $matches = fn ($p) => in_array($up, array_filter([strtoupper($p->code), strtoupper((string) $p->tracking), strtoupper((string) $p->consignment_id), strtoupper($p->order->number)])) || (! $isParcel && $num !== '' && preg_replace('/^\D+/', '', $p->order->number) === $num && ctype_digit($num));
        $s = $this->expected->first($matches);
        if (! $s && ! $this->activeId && ! $this->activeOrderId) {   // parcel belongs to another courier's list → switch to that courier
            $other = Shipment::query()->awaitingReturn()
                ->with('order:id,number')->get()->first($matches);
            if ($other) { $this->courier = $other->courier_id; unset($this->expected, $this->active, $this->session); $s = $this->expected->firstWhere('id', $other->id); }
        }
        if ($s) {
            $this->activeId = $s->id; $this->activeOrderId = null; unset($this->active, $this->activeOrder);
            $fast = $this->fastFor($s);
            $this->startLines($s->order, $fast);
            if ($s->return_flag === 'damaged') $this->linesDamaged();
            $w = \App\Services\Ops\EntrySessions::flagText($s);
            $this->flash = ['tone' => $w ? 'warn' : 'info', 'title' => 'Parcel matched · '.$s->code.' · '.$s->order->number.($w ? ' · ⚠ '.$w : ''), 'sub' => $fast ? 'Fast mode: all items good' : ($this->keptMode() ? 'Partial delivery: tick only the items that came back' : 'Scan each product inside')];
            $this->logScan($code, 'Parcel '.$s->code, 'info');
            if ($this->openGate($s)) { $this->logScan($code, $s->code.' has open issues', 'warn'); return; }
            if ($fast) $this->confirm();
            return;
        }
        if ($this->exchangeId && ($x = $this->activeExchange) && $this->checkUnit($x->exchangeLine?->items->map->orderItem ?? collect(), $code, 'Not the old item of this exchange')) return;
        if (! $this->activeId && ! $this->activeOrderId && ! $this->exchangeId && ($x = app(ExchangeService::class)->findReceivable($code, $this->courier))) {
            $this->openExchange($x); $this->logScan($code, 'Exchange '.$x->number, 'info');
            if ($this->fast && ! $this->gateId) $this->confirmExchange();
            return;
        }
        if (($o = $this->activeOrder) && $this->checkUnit($o->items, $code, 'Wrong item for this parcel')) return;
        if (! $this->activeId && ! $this->activeOrderId && ! $this->exchangeId && ($known = EntrySessions::find($code, true)) && $known->isLost()) {   // a lost parcel turned up: its issue first, then Receive / Deny
            if ($known->courier_id !== $this->courier) { $this->courier = $known->courier_id; unset($this->expected, $this->session); }
            $this->activeId = $known->id; unset($this->active, $this->activeOrder);
            $this->startLines($known->order, $this->fastFor($known));
            if ($known->return_flag === 'damaged') $this->linesDamaged();
            $this->openGate($known); $this->logScan($code, $known->code.' was marked lost', 'warn');
            return;
        }
        if (! $this->activeId && ! $this->activeOrderId && ! $isParcel && ($o = Order::live()->numbered($code)->first()) && in_array($o->status, ['delivered', 'partially_delivered'])) { $this->openManual($o); $this->logScan($code, 'Manual return '.$o->number, 'info'); return; }
        if (! $this->activeId && ! $this->activeOrderId && ! $this->exchangeId && ($known = EntrySessions::find($code))) {   // our parcel, just not due back
            $this->flash = ['tone' => 'warn', 'title' => $known->code.' · '.$known->order->number, 'sub' => EntrySessions::whyNotBack($known)];
            $this->logScan($code, 'Not due back', 'warn');
            return;
        }
        if (! in_array($code, $this->unexpected)) $this->unexpected[] = $code;
        $this->flash = ['tone' => 'bad', 'title' => 'Not in this courier\'s return list', 'sub' => $code.' · added to unexpected scans'];
        $this->logScan($code, 'Unexpected', 'bad');
    }

    /**
     * A unit scanned while checking a return. Its batch sticker (SKU-B014) pins which batch it goes back to — when the line was
     * packed from that batch. A sticker of the right product but another batch: still ticked, restocked where the stock was
     * deducted (the records stay true), with a warning. Returns false when the code isn't a product at all.
     */
    protected function checkUnit($items, string $code, string $wrong): bool
    {
        [$v, $b] = ProductVariant::resolveScan($code);
        if (! $v) return false;
        $packed = fn (OrderItem $i) => $i->allocations->whereNotNull('packed_at');
        if ($b && ($i = $items->first(fn ($i) => $packed($i)->contains('batch_id', $b->id)))) {
            $max = (int) $packed($i)->where('batch_id', $b->id)->sum('qty');
            if (($this->stickers[$i->id][$b->id] ?? 0) < $max) $this->stickers[$i->id][$b->id] = ($this->stickers[$i->id][$b->id] ?? 0) + 1;
            $this->tickUnit($i, $v->id);
            $this->flash = ['tone' => 'ok', 'title' => '✓ '.$v->label.' · batch '.$b->code, 'sub' => 'Goes back to batch '.$b->code.' ('.($b->supplier?->name ?? 'no supplier').')'];
            $this->logScan($code, '✓ '.$v->label.' · '.$b->code, 'ok');
            return true;
        }
        $i = $items->first(fn ($i) => $i->variant_id == $v->id || $packed($i)->contains(fn ($a) => $a->batch?->variant_id == $v->id));   // combos: a component's batch
        if (! $i) { $this->flash = ['tone' => 'bad', 'title' => $wrong, 'sub' => $v->label.($b ? ' · batch '.$b->code : '')]; $this->logScan($code, 'Wrong item', 'bad'); return true; }
        $this->tickUnit($i, $v->id);
        $sent = $packed($i)->map(fn ($a) => $a->batch?->code)->filter()->unique()->join(', ');
        $this->flash = $b
            ? ['tone' => 'warn', 'title' => '✓ '.$v->label.' — but sticker '.$b->code.' was not packed in this parcel', 'sub' => 'Restocks to '.($sent ?: 'its packed batch').' (where the stock was deducted). Check the unit is really ours.']
            : ['tone' => 'ok', 'title' => '✓ '.$v->label, 'sub' => 'Item verified · scan the batch sticker to pin its batch'];
        $this->logScan($code, '✓ '.$v->label.($b ? ' · sticker '.$b->code.' not packed here' : ''), $b ? 'warn' : 'ok');
        return true;
    }

    /** which batches a line goes back to (stickers first, then where it was packed from) — same rule as the restock itself */
    public function batchPreview(OrderItem $i, int $qty, ?int $shipmentId = null): array
    {
        $map = ReturnStock::batchesFor($i, $qty, $this->stickers[$i->id] ?? [], $shipmentId);
        $batches = Batch::with('supplier:id,name', 'purchaseOrder:id,number')->whereIn('id', array_keys(array_filter($map, fn ($n, $b) => $b, ARRAY_FILTER_USE_BOTH)))->get()->keyBy('id');
        return collect($map)->map(fn ($n, $b) => ['code' => $batches->get($b)?->code, 'supplier' => $batches->get($b)?->supplier?->name, 'po' => $batches->get($b)?->purchaseOrder?->number, 'n' => $n,
            'scanned' => (int) ($this->stickers[$i->id][$b] ?? 0)])->values()->all();
    }

    public function markAllGood(): void { foreach ($this->lines as $id => $l) $this->lines[$id] = ['got' => ($l['qty'] ?? 1) !== 0, 'condition' => 'good', 'reason' => $l['reason'] ?? ''] + $l; }

    public function cancelActive(): void { $this->reset('activeId', 'activeOrderId', 'exchangeId', 'exchange', 'lines', 'stickers', 'note', 'photos', 'flash', 'gateId', 'denyNote', 'resolveIssues'); unset($this->active, $this->activeOrder, $this->activeExchange, $this->gateParcel, $this->gateIssues); }

    /** what the customer paid that must come back (delivery charge is still billed). $returned: order_item_id => units */
    public function refundFor(Order $o, array $returned): int
    {
        $paid = $o->advance + (in_array($o->status, ['delivered']) || $o->payment_status === 'paid' ? $o->cod : 0);
        $kept = $o->items->sum(fn ($i) => max(0, $i->qty - ($returned[$i->id] ?? 0)) * $i->unit_price);
        $keptValue = $kept ? max(0, $kept - $o->discount) + $o->delivery_charge : $o->delivery_charge;
        return max(0, $paid - $keptValue);
    }

    public function confirm(): void
    {
        $o = $this->activeOrder; abort_unless($o, 422);
        if ($this->gateBlocks()) return;
        $s = $this->activeId ? $this->active : null; $kept = $this->keptMode();
        $this->validate(['photos.*' => 'image|max:4096']);
        foreach ($o->items as $i) {   // a cleared or impossible number is never guessed
            $l = $this->lines[$i->id] ?? null; $max = $this->maxQty($i);
            if ($l && $l['got'] && (! ctype_digit((string) ($l['qty'] ?? $max)) || (int) ($l['qty'] ?? $max) < 1 || (int) ($l['qty'] ?? $max) > $max)) {
                $this->flash = ['tone' => 'bad', 'title' => 'Check the quantity of '.$i->variant?->label, 'sub' => $max ? 'Write how many came back: 1 to '.$max : 'All units of this item came back before — untick it']; return;
            }
        }
        $returned = $this->returnedQtys($o);   // order_item_id => units
        if ($kept && ! $returned) { $this->flash = ['tone' => 'warn', 'title' => 'Tick at least one returned item', 'sub' => 'Unticked items stay with the customer']; return; }
        $stock = app(StockService::class);
        $replaced = $s?->isSuperseded();   // parcel replaced by a re-send: restock it, the order is already on its new parcel
        $ret = DB::transaction(function () use ($o, $s, $kept, $returned, $stock, $replaced) {
            $all = $o->items->every(fn ($i) => ($returned[$i->id] ?? 0) >= $i->qty);
            $type = $replaced ? 'resend' : ($o->exchange_of_id ? 'exchange' : ($all ? 'full' : 'partial'));
            $ret = CustomerReturn::create(['code' => 'R'.(CustomerReturn::max('id') + 1001), 'order_id' => $o->id, 'shipment_id' => $s?->id ?? $o->shipment?->id, 'courier_id' => $s?->courier_id ?? $o->shipment?->courier_id,
                'session' => $s ? $this->session : null, 'rider' => $this->rider ?: null, 'type' => $type, 'status' => 'inspected', 'note' => $this->note ?: null, 'received_by' => auth()->id(),
                'photos' => collect($this->photos)->map->store('returns', 'public')->all() ?: null, 'refund_amount' => $replaced ? 0 : $this->refundFor($o, $returned)]);
            foreach ($o->items as $i) {
                $l = $this->lines[$i->id] ?? null; if (! $l) continue;
                if (! $l['got'] && $kept) continue;                    // customer kept it → NOT returned
                $cond = $l['got'] ? ($l['condition'] ?: null) : 'missing';
                $action = $cond ? config("ops.return_conditions.$cond.1") : null;
                // one row per batch the units came from (stickers scanned here, else the batches THIS parcel was packed from) →
                // good units back into exactly those batches, damaged ones booked on them
                $n = $l['got'] ? $returned[$i->id] : (int) $i->qty;
                ReturnStock::record($ret, $i, $n, $cond, ['reason' => $cond === 'missing' ? 'Missing in parcel' : $l['reason'], 'action' => $action], $this->stickers[$i->id] ?? [], $s?->id);
                if (! $kept && $n < $i->qty) ReturnStock::record($ret, $i, $i->qty - $n, 'missing', ['reason' => 'Missing in parcel', 'action' => config('ops.return_conditions.missing.1')], [], $s?->id);   // fewer units than were packed
                if ($l['got'] && ! $replaced) $i->increment('returned_qty', $n);
            }
            $partial = $kept && ! $all;
            if ($replaced) {
                $s->update(['courier_status' => 'returned', 'status_updated_at' => now()]);
                $o->log('return', 'Old parcel '.$s->code.' back · '.$ret->code.' (the order goes out in its new parcel)');
                $this->entrySession()->items()->create(['shipment_id' => $s->id, 'type' => 'returned', 'customer_return_id' => $ret->id, 'note' => 'Replaced parcel', 'user_id' => auth()->id()]);
                ops_log("Return {$ret->code}: replaced parcel {$s->code} of {$o->number} back", $ret);
                return $ret;
            }
            $o->update(['status' => $partial ? 'partially_delivered' : 'returned']); $o->log('return', 'Return '.$ret->code.' received ('.$type.')');
            if ($s && ! $partial) $s->update(['courier_status' => 'returned', 'status_updated_at' => now()]);
            // delivery rate counts courier outcomes only: a parcel coming back = returned; partial parcel = delivered (customer kept some).
            // A customer returning an already-delivered order (manual) doesn't change it.
            if ($s && $s->courier_status !== 'delivered' && ! $o->exchange_of_id) $partial ? $o->customer()->increment('delivered_count') : $o->customer()->increment('returned_count');   // refused exchanges don't count against the delivery rate
            if ($s) ($this->fromSession($s) ?? $this->entrySession())->items()->create(['shipment_id' => $s->id, 'type' => 'returned', 'customer_return_id' => $ret->id, 'user_id' => auth()->id()]);   // Couriers → Entry sessions
            ops_log("Return {$ret->code} received for {$o->number}", $ret);
            return $ret;
        });
        if ($s) { $this->scannedIds[] = $s->id; app(Issues::class)->received($s, $this->session, $this->resolveIssues); }
        app(\App\Services\Ops\Blacklist::class)->autoCheck($o->customer);   // automation: auto-blacklist after repeated refusals
        ops_notify('returnIn', 'Return '.$ret->code.' received · '.$o->number.($ret->refund_amount ? ' · refund due '.tk($ret->refund_amount) : ''), route('ops.returns.receive', ['view' => $ret->refund_amount ? 'refund' : 'all']));
        $this->dispatch('toast', message: $ret->code.' received · stock updated');
        $this->logScan($ret->code, 'Confirmed '.$o->number, 'ok');
        $this->reset('activeId', 'activeOrderId', 'lines', 'stickers', 'note', 'photos', 'order', 'resolveIssues'); unset($this->expected, $this->received, $this->active, $this->activeOrder, $this->couriers, $this->summary);
        $this->flash = ['tone' => 'ok', 'title' => $ret->code.' received', 'sub' => $ret->refund_amount ? 'Prepaid — refund '.tk($ret->refund_amount).' due' : 'Scan the next parcel'];
    }

    /** good → restock ORIGINAL batch · damaged/used/broken → damaged stock · others → no stock change */
    protected function applyStock(?string $cond, $allocs, CustomerReturn $ret, StockService $stock, ?int $qty = null): void
    {
        ReturnStock::apply($cond, $allocs, $ret, $qty);
    }

    /** "Not inspected" → set condition later (inline on the received panel) */
    public function setCondition(int $itemId, string $cond): void
    {
        abort_unless(array_key_exists($cond, config('ops.return_conditions')), 422);
        $it = CustomerReturnItem::with('orderItem.allocations.batch', 'customerReturn')->findOrFail($itemId);
        abort_if($it->condition !== null, 422);
        DB::transaction(function () use ($it, $cond) {
            $it->update(['condition' => $cond, 'action' => config("ops.return_conditions.$cond.1")]);
            $it->batch_id
                ? ReturnStock::applyRow($it, $it->customerReturn)   // this row's own batch
                : $this->applyStock($cond, $it->orderItem->allocations()->whereNotNull('packed_at')->with('batch')->get(), $it->customerReturn, app(StockService::class), $it->qty);   // rows recorded before per-batch rows
            // last item of an exchange old-item line inspected → line done, exchange complete
            $r = $it->customerReturn;
            if ($r->status === 'received' && $r->items()->whereNull('condition')->doesntExist()) $r->update(['status' => 'inspected']);
            if ($r->exchange_order_id && ($x = Order::find($r->exchange_order_id))) app(ExchangeService::class)->sync($x);
        });
        ops_log("Return {$it->customerReturn->code}: item inspected as $cond", $it->customerReturn);
        unset($this->received, $this->receivedCounts); $this->dispatch('toast', message: 'Condition set · '.config("ops.return_conditions.$cond.2"));
    }

    public function refund(int $id, string $via): void
    {
        abort_unless(in_array($via, config('ops.accounts')), 422);
        $r = CustomerReturn::with('order')->findOrFail($id);
        if ($r->refunded_at) { $this->dispatch('toast', message: 'Already refunded', type: 'bad'); return; }   // a refund can post only once
        DB::transaction(function () use ($r, $via) {
            Transaction::create(['account_id' => Account::idFor($via), 'direction' => 'out', 'category' => 'Refund', 'amount' => $r->refund_amount, 'description' => 'Refund · '.$r->code.' · '.$r->order->number, 'date' => today(), 'ref_type' => $r->getMorphClass(), 'ref_id' => $r->id, 'user_id' => auth()->id()]);
            $r->update(['refunded_at' => now(), 'refund_via' => $via, 'status' => 'closed']);
            $r->order->update(['payment_status' => 'refunded']); $r->order->log('refund', 'Refunded '.tk($r->refund_amount).' via '.$via);
        });
        ops_log("Refunded {$r->code} ".tk($r->refund_amount)." via $via", $r);
        unset($this->received, $this->receivedCounts);
        $this->dispatch('toast', message: 'Refunded '.tk($r->refund_amount).' via '.$via);
    }

    /** the Couriers → Entry sessions record for this receiving session */
    protected function entrySession(): \App\Models\Ops\CourierSession
    {
        $es = \App\Models\Ops\CourierSession::firstOrCreate(['code' => $this->session], ['courier_id' => $this->courier, 'rider' => $this->rider ?: null, 'status' => 'open', 'opened_by' => auth()->id()]);
        if ($es->status === 'closed') $es->update(['status' => 'open', 'closed_at' => null]);
        return $es;
    }

    /** the open entry session this parcel was scanned in (?entry=) */
    protected function fromSession(?Shipment $s = null): ?\App\Models\Ops\CourierSession
    {
        $es = $this->entry ? \App\Models\Ops\CourierSession::where('status', 'open')->find($this->entry) : null;
        return $es && (! $s || $s->courier_id === $es->courier_id) ? $es : null;
    }

    #[Computed] public function backSession(): ?\App\Models\Ops\CourierSession { return $this->fromSession(); }

    /** close the session and print its receipt. Parcels that didn't come stay as they are — only an admin marks a parcel lost (Create issue → Parcel lost) */
    public function finishSession()
    {
        $left = $this->expected->reject(fn ($s) => in_array($s->id, $this->deniedIds))->count();   // still to come — they keep their status
        \App\Models\Ops\CourierSession::where('code', $this->session)->update(['status' => 'closed', 'closed_at' => now()]);
        ops_log("Finished return session {$this->session} · ".$left.' parcels still to come');
        $session = $this->session;
        if (! CustomerReturn::where('session', $session)->exists()) { $this->dispatch('toast', message: 'Session closed — nothing was received', type: 'bad'); return null; }
        $this->reset('log', 'unexpected', 'scannedIds', 'rider'); unset($this->expected, $this->couriers, $this->summary, $this->received);
        $this->dispatch('toast', message: 'Session '.$session.' finished'.($left ? ' · '.$left.' still to come' : ''));
        $this->js("window.open('".route('ops.returns.receipt', $session)."', '_blank')");
    }

    public function render() { return view('livewire.ops.returns.receive'); }
}
