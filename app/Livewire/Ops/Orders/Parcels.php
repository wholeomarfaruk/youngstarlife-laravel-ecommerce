<?php

namespace App\Livewire\Ops\Orders;

use App\Livewire\Ops\Concerns\WithTable;
use App\Models\Ops\{Courier, Issue, Shipment};
use App\Services\Couriers\{CourierException, CourierGateway};
use App\Services\Ops\OrderWorkflow;
use Livewire\Attributes\{Computed, Layout, On, Title, Url};
use Livewire\Component;

/**
 * Orders & Packing → Parcels: every parcel (ops_shipments) — find, follow up and manage.
 *  stage: to_hand (packed, still with us) · with_courier (on its way to the customer) · returning (all or part of it is coming back)
 *         · return_received (back with us) · done (delivered / return received / lost — nothing more to come)
 *  per parcel: details + timeline, edit tracking / CID, set status by hand, mark handed over, sync, label, complaint, issues (Issues\Manager)
 *  bulk: sync, print labels, mark handed over, set status, export
 */
#[Layout('layouts.ops', ['module' => 'Orders & Packing', 'title' => 'Parcels', 'tabs' => 'orders'])]
#[Title('Parcels')]
class Parcels extends Component
{
    use WithTable;

    public const STAGES = ['all' => 'All parcels', 'to_hand' => 'Not handed over', 'with_courier' => 'With courier', 'returning' => 'Returning', 'return_received' => 'Return received', 'done' => 'Finished'];

    #[Url] public string $courier = '';
    #[Url(except: 'all')] public string $stage = 'all';
    #[Url(except: false)] public bool $attention = false;   // stuck / hold / failed attempts / booking failed / complaint
    #[Url(except: false)] public bool $replaced = false;    // show parcels replaced by a re-send

    // details modal
    public ?int $openId = null;
    public array $edit = ['tracking' => '', 'consignment_id' => '', 'status' => '', 'complaint' => ''];
    public string $bulkStatus = '';

    public function updated($name): void
    {
        if (in_array($name, ['courier', 'stage', 'attention', 'replaced'])) { $this->resetPage(); $this->selected = []; }
    }

    protected function base()
    {
        return Shipment::query()
            ->when(! $this->replaced, fn ($q) => $q->whereNull('superseded_at'))
            ->when($this->courier, fn ($q, $c) => $q->where('courier_id', $c));
    }

    protected function stageScope($q, string $stage)
    {
        return match ($stage) {
            'to_hand' => $q->whereNull('handed_over_at')->where('courier_status', 'pending'),
            'with_courier' => $q->whereNotIn('courier_status', Shipment::FINAL)->where(fn ($w) => $w->whereNotNull('handed_over_at')->orWhere('courier_status', '!=', 'pending'))
                ->whereNotIn('id', Shipment::query()->awaitingReturn()->select('id')),
            'returning' => $q->awaitingReturn(),
            'return_received' => $q->returnReceived(),
            'done' => $q->whereIn('courier_status', Shipment::FINAL)->whereNotIn('id', Shipment::query()->awaitingReturn()->select('id')),
            default => $q,
        };
    }

    protected function filtered()
    {
        $q = $this->stageScope($this->base(), $this->stage)
            ->when($this->status !== 'all', fn ($q) => $q->where('courier_status', $this->status))
            ->when($this->attention, fn ($q) => $q->needsAttention())
            ->when(trim($this->search), function ($q, $s) {
                $s = trim($s); $num = ltrim($s, '#');
                $q->where(fn ($q) => $q->where('code', 'like', "%$s%")->orWhere('tracking', 'like', "%$s%")->orWhere('consignment_id', 'like', "%$s%")
                    ->orWhereHas('order', fn ($o) => $o->where('number', 'like', "%$num%")->orWhere('ship_phone', 'like', "%$s%")->orWhere('ship_name', 'like', "%$s%")));
            });
        return $this->dateRange($q, 'packed_at');
    }

    #[Computed] public function stageCounts(): array { return collect(self::STAGES)->map(fn ($_, $k) => $this->stageScope($this->base(), $k)->count())->all(); }
    #[Computed] public function counts(): array { return $this->stageScope($this->base(), $this->stage)->selectRaw('courier_status, count(*) n')->groupBy('courier_status')->pluck('n', 'courier_status')->all(); }
    #[Computed] public function attentionCount(): int { return $this->base()->needsAttention()->count(); }

    #[Computed]
    public function parcels()
    {
        $page = $this->filtered()->with('order:id,number,customer_id,status,ship_name,ship_phone,ship_address,total,cod', 'order.customer:id,name,phone,area', 'courier:id,name', 'returns:id,shipment_id')
            ->withCount('events')->orderByRaw('COALESCE(status_updated_at, updated_at) DESC')->orderByDesc('id')->paginate($this->perPage);
        Shipment::loadOpenIssues($page->getCollection());
        return $page;
    }

    /** issues of the open parcel: its own + its order's (newest first, resolved ones too) */
    #[Computed] public function currentIssues()
    {
        return $this->current ? Issue::forParcel($this->current)->with('reporter:id,name', 'subject')->orderByRaw("status IN ('open', 'in_progress') DESC")->latest('id')->get() : collect();
    }

    #[Computed] public function current(): ?Shipment
    {
        return $this->openId ? Shipment::with('order.customer', 'courier', 'packer:id,name', 'events', 'returns')->find($this->openId) : null;
    }

    #[On('issues-updated')]
    public function refresh(): void { unset($this->parcels, $this->counts, $this->stageCounts, $this->attentionCount, $this->current, $this->currentIssues); }

    // ── one parcel

    public function open(int $id): void
    {
        $s = Shipment::findOrFail($id);
        $this->openId = $id;
        $this->edit = ['tracking' => (string) $s->tracking, 'consignment_id' => (string) $s->consignment_id, 'status' => $s->courier_status, 'complaint' => (string) $s->complaint];
        $this->resetValidation(); unset($this->current);
        $this->dispatch('open-modal', name: 'parcel');
    }

    public function save(): void
    {
        $s = Shipment::with('order', 'courier')->findOrFail($this->openId);
        $this->validate(['edit.tracking' => 'nullable|max:40', 'edit.consignment_id' => 'nullable|max:40', 'edit.complaint' => 'nullable|max:500',
            'edit.status' => 'required|in:'.implode(',', array_keys(config('ops.courier_status')))]);
        $by = auth()->user()->name;
        foreach (['tracking' => 'Tracking', 'consignment_id' => 'CID'] as $f => $label) {
            $v = trim($this->edit[$f]) ?: null;
            if ($v !== $s->$f) { $s->update([$f => $v]); $s->order->log('courier', "$label → ".($v ?? '—')." ($by)"); }
        }
        $c = trim($this->edit['complaint']) ?: null;
        if ($c !== $s->complaint) { $s->update(['complaint' => $c]); $s->order->log('complaint', $c ? 'Complaint to '.$s->courier->name.': '.$c : "Complaint closed ($by)"); }
        if (app(OrderWorkflow::class)->courierStatus($s, $this->edit['status'], $by)) app(CourierGateway::class)->event($s, 'manual', $this->edit['status'], null, 'Set by '.$by);
        ops_log("Parcel {$s->code} updated", $s);
        $this->refresh();
        $this->dispatch('close-modal'); $this->toast('Parcel '.$s->code.' saved');
    }

    public function sync(int $id, CourierGateway $gw): void
    {
        $s = Shipment::with('courier', 'order')->findOrFail($id);
        if (! $s->booked_at || ! $s->courier?->isConnected()) { $this->toast($s->code.' was not sent through '.$s->courier?->name.' API — update it by hand', 'bad'); return; }
        try { $changed = $gw->sync($s); } catch (CourierException $e) { $this->toast($s->courier->name.': '.$e->getMessage(), 'bad'); return; }
        $this->refresh();
        $this->toast($changed ? $s->code.' → '.config('ops.courier_status.'.$s->fresh()->courier_status.'.0') : 'No change from '.$s->courier->name);
    }

    /** a lost parcel turned up → Returning again, ready to receive */
    public function found(int $id, \App\Services\Ops\Issues $issues): void
    {
        $s = Shipment::with('order', 'courier')->findOrFail($id);
        $issues->found($s); $this->refresh();
        $this->toast($s->code.' is coming back again');
    }

    public function handOver(int $id): void
    {
        $n = $this->handOverMany([$id]);
        $this->toast($n ? 'Marked as handed over' : 'Only a packed order\'s parcel can be handed over', $n ? 'ok' : 'bad');
    }

    protected function handOverMany(array $ids): int
    {
        $n = 0; $wf = app(OrderWorkflow::class);
        foreach (Shipment::with('order.shipment')->whereIn('id', $ids)->whereNull('superseded_at')->whereNull('handed_over_at')->get() as $s) {
            if ($s->order?->status !== 'packed') continue;
            $wf->setStatus($s->order, 'shipped'); $n++;
        }
        $this->refresh();
        return $n;
    }

    // ── bulk actions on the selected parcels

    public function syncSelected(CourierGateway $gw): void
    {
        $ok = 0; $changed = 0; $skipped = 0; $failed = [];
        foreach (Shipment::with('courier', 'order')->whereIn('id', $this->selected)->get() as $s) {
            if (! $s->booked_at || $s->isFinal() || ! $s->courier?->isConnected()) { $skipped++; continue; }
            try { $changed += (int) $gw->sync($s); $ok++; }
            catch (CourierException $e) { $failed[] = $s->code; }
        }
        $this->refresh();
        $this->toast("Synced $ok · $changed changed".($skipped ? " · $skipped skipped (not sent through an API, or finished)" : '').($failed ? ' · failed: '.implode(', ', array_slice($failed, 0, 5)) : ''), $failed ? 'bad' : 'ok');
    }

    public function handOverSelected(): void
    {
        $n = $this->handOverMany($this->selected);
        $skipped = count($this->selected) - $n;
        $this->toast("$n handed over".($skipped ? " · $skipped skipped (not packed, or already handed over)" : ''));
    }

    public function setStatusSelected(): void
    {
        $this->validate(['bulkStatus' => 'required|in:'.implode(',', array_keys(config('ops.courier_status')))], ['bulkStatus.required' => 'Pick a status first.']);
        $by = auth()->user()->name; $n = 0;
        foreach (Shipment::with('order', 'courier')->whereIn('id', $this->selected)->get() as $s) {
            if (app(OrderWorkflow::class)->courierStatus($s, $this->bulkStatus, $by)) { app(CourierGateway::class)->event($s, 'manual', $this->bulkStatus, null, 'Set by '.$by); $n++; }
        }
        $this->refresh();
        $this->toast("$n parcel".($n === 1 ? '' : 's').' → '.config("ops.courier_status.{$this->bulkStatus}.0"));
        $this->bulkStatus = '';
    }

    /** parcel labels of the selected parcels (one per order) in a new tab */
    public function printSelected(): void
    {
        $ids = Shipment::whereIn('id', $this->selected)->pluck('order_id')->unique()->implode(',');
        if ($ids) $this->js('window.open('.json_encode(route('ops.orders.parcel-labels', ['ids' => $ids])).', "_blank")');
    }

    /** CSV of the selected parcels — or of every parcel in the current filter when nothing is selected */
    public function export()
    {
        $q = $this->selected ? Shipment::whereIn('id', $this->selected) : $this->filtered()->limit(5000);
        $rows = $q->with('order:id,number,customer_id,status,ship_name,ship_phone,ship_address', 'courier:id,name', 'returns:id,shipment_id')->orderByDesc('id')->get();
        Shipment::loadOpenIssues($rows);
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Parcel', 'Order', 'Customer', 'Phone', 'Address', 'Courier', 'CID', 'Tracking', 'COD', 'Charge', 'Status', 'Return', 'Packed', 'Handed over', 'Last update', 'Needs attention', 'Complaint']);
            foreach ($rows as $p) fputcsv($out, [$p->code, $p->order?->number, $p->order?->ship_name, $p->order?->ship_phone, $p->order?->ship_address, $p->courier?->name, $p->consignment_id, $p->tracking, $p->cod_amount, $p->charge,
                config("ops.courier_status.{$p->courier_status}.0", $p->courier_status), config('ops.parcel_return.'.$p->returnStage().'.0', ''), $p->packed_at?->format('Y-m-d H:i'), $p->handed_over_at?->format('Y-m-d H:i'), $p->status_updated_at?->format('Y-m-d H:i'), implode(' · ', $p->attentionReasons()), $p->complaint]);
            fclose($out);
        }, 'parcels-'.now()->format('Y-m-d-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    public function render() { return view('livewire.ops.orders.parcels', ['couriers' => Courier::pluck('name', 'id')]); }
}
