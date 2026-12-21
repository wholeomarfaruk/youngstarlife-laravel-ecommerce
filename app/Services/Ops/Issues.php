<?php

namespace App\Services\Ops;

use App\Models\Ops\{Batch, CustomerReturn, Issue, Order, ProductVariant, Shipment};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Issues on anything (Issue::SUBJECTS): open, note, change status, and the receive gate —
 * when a parcel comes back (Return receive / courier entry session) its open issues are shown and staff receive or deny it.
 */
class Issues
{
    /** "parcel" + 5 → Shipment 5 */
    public static function subject(string $key, int $id): ?Model
    {
        $class = Issue::SUBJECTS[$key] ?? null;
        return $class ? $class::find($id) : null;
    }

    /** typed / scanned text → [key, model]: parcel code / tracking / CID, order number, batch code, SKU / barcode, return code */
    public static function resolve(string $code): ?array
    {
        $code = trim($code); if ($code === '') return null;
        if ($s = Shipment::where('code', $code)->orWhere('tracking', $code)->orWhere('consignment_id', $code)->latest('id')->first()) return ['parcel', $s];
        if ($o = Order::live()->numbered($code)->first()) return ['order', $o];
        if ($r = CustomerReturn::where('code', $code)->first()) return ['return', $r];
        if ($b = Batch::where('code', strtoupper($code))->first()) return ['batch', $b];
        [$v, $b] = ProductVariant::resolveScan($code);
        if ($b) return ['batch', $b];
        if ($v) return ['variant', $v];
        return null;
    }

    /** $data: type, title, description, priority, check_on_receive, assigned_to, photos */
    public function create(Model $subject, array $data): Issue
    {
        $key = Issue::keyFor($subject);
        if (! $key) throw ValidationException::withMessages(['subject' => 'Issues cannot be raised on this record']);
        [$orderId, $shipmentId] = match ($key) {
            'parcel' => [$subject->order_id, $subject->id],
            'order' => [$subject->id, null],
            'return' => [$subject->order_id, null],
            default => [null, null],
        };
        return DB::transaction(function () use ($subject, $data, $key, $orderId, $shipmentId) {
            $issue = Issue::create([
                'code' => 'new-'.\Illuminate\Support\Str::random(12), 'subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->getKey(),
                'order_id' => $orderId, 'shipment_id' => $shipmentId,
                'type' => $data['type'], 'priority' => $data['priority'] ?? 'normal', 'status' => 'open',
                'title' => mb_substr(trim($data['title']), 0, 160), 'description' => trim((string) ($data['description'] ?? '')) ?: null,
                'check_on_receive' => in_array($key, ['parcel', 'order'], true) ? (bool) ($data['check_on_receive'] ?? true) : false,   // a return / batch issue never blocks a parcel
                'photos' => ($data['photos'] ?? null) ?: null, 'assigned_to' => ($data['assigned_to'] ?? null) ?: null, 'reported_by' => auth()->id(),
            ]);
            $issue->update(['code' => Issue::codeFor($issue->id)]);   // IS-1001 from its own id: unique, no race
            $this->note($issue, 'created', config('ops.issue_types.'.$issue->type, $issue->type).' · '.$issue->title);
            if ($orderId) Order::find($orderId)?->log('issue', 'Issue '.$issue->code.' opened on '.$issue->subject_label.': '.$issue->title);
            ops_log("Issue {$issue->code} opened on {$issue->subject_label}", $issue);
            return $issue;
        });
    }

    public function note(Issue $issue, string $kind, string $body): void
    {
        $issue->notes()->create(['kind' => $kind, 'body' => mb_substr(trim($body), 0, 1000), 'user_id' => auth()->id()]);
        $issue->touch();
    }

    public function setStatus(Issue $issue, string $status, ?string $resolution = null): void
    {
        abort_unless(array_key_exists($status, config('ops.issue_status')), 422);
        if ($issue->status === $status && $resolution === null) return;
        $done = ! in_array($status, Issue::OPEN, true);
        $resolution = trim((string) $resolution) ?: null;
        $issue->update(['status' => $status, 'resolved_at' => $done ? ($issue->resolved_at ?? now()) : null, 'resolved_by' => $done ? ($issue->resolved_by ?? auth()->id()) : null,
            'resolution' => $done ? ($resolution ?? $issue->resolution) : $issue->resolution]);
        $this->note($issue, 'status', '→ '.config("ops.issue_status.$status.0").($resolution ? ' · '.$resolution : ''));
        if ($issue->order_id && $done) $issue->order?->log('issue', 'Issue '.$issue->code.' '.mb_strtolower(config("ops.issue_status.$status.0")).($resolution ? ': '.$resolution : ''));
        ops_log("Issue {$issue->code} → $status", $issue);
    }

    /** the parcel was received back despite its open issues (where = session code) — resolve them too when asked */
    public function received(Shipment $s, string $where, bool $resolve = false): int
    {
        $n = 0;
        foreach (Issue::forReceive($s) as $i) {
            $this->note($i, 'received', 'Parcel '.$s->code.' received in '.$where);
            if ($resolve) $this->setStatus($i, 'resolved', 'Checked and received in '.$where);
            $n++;
        }
        return $n;
    }

    /** after the parcel was received elsewhere (EntrySessions::receive): resolve the issues that were checked at the door */
    public function resolveForParcel(Shipment $s, string $where): int
    {
        $list = Issue::forReceive($s);
        foreach ($list as $i) $this->setStatus($i, 'resolved', 'Checked and received in '.$where);
        return $list->count();
    }

    /** the parcel was NOT accepted from the courier because of its issues */
    public function denied(Shipment $s, string $where, string $why): int
    {
        $n = 0;
        foreach (Issue::forReceive($s) as $i) { $this->note($i, 'denied', 'Parcel '.$s->code.' not accepted in '.$where.': '.$why); $n++; }
        return $n;
    }

    /** "IS-1003 Damaged · IS-1004 Wrong item" — for complaints and session notes */
    public static function summary($issues): string
    {
        return collect($issues)->map(fn (Issue $i) => $i->code.' '.$i->title)->join(' · ');
    }
}
