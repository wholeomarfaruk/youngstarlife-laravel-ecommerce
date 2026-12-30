<?php

namespace App\Models\Ops;

use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany, MorphTo};

/**
 * An issue (IS-1001) raised on anything — see SUBJECTS. Parcel and order issues also carry order_id / shipment_id so
 * a scanned parcel finds its own issues and its order's (Issue::forParcel). Created / changed through App\Services\Ops\Issues.
 */
class Issue extends OpsModel
{
    protected $guarded = [];
    protected $casts = ['photos' => 'array', 'types' => 'array', 'check_on_receive' => 'bool', 'resolved_at' => 'datetime'];

    /** short key (used in URLs and $dispatch('issue-create', { type, id })) → model */
    public const SUBJECTS = [
        'parcel' => Shipment::class, 'order' => Order::class, 'batch' => Batch::class, 'product' => Product::class, 'variant' => ProductVariant::class,
        'purchase' => PurchaseOrder::class, 'customer' => Customer::class, 'supplier' => Supplier::class, 'return' => CustomerReturn::class,
    ];
    public const SUBJECT_LABELS = ['parcel' => 'Parcel', 'order' => 'Order', 'batch' => 'Batch', 'product' => 'Product', 'variant' => 'Variant', 'purchase' => 'Purchase', 'customer' => 'Customer', 'supplier' => 'Supplier', 'return' => 'Return'];
    /** still needs someone */
    public const OPEN = ['open', 'in_progress'];

    public function subject(): MorphTo { return $this->morphTo(); }
    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
    public function shipment(): BelongsTo { return $this->belongsTo(Shipment::class); }
    public function reporter(): BelongsTo { return $this->belongsTo(\App\Models\User::class, 'reported_by'); }
    public function assignee(): BelongsTo { return $this->belongsTo(\App\Models\User::class, 'assigned_to'); }
    public function resolver(): BelongsTo { return $this->belongsTo(\App\Models\User::class, 'resolved_by'); }
    public function notes(): HasMany { return $this->hasMany(IssueNote::class)->latest('id'); }

    public function scopeOpen($q) { return $q->whereIn('status', self::OPEN); }

    /** issues of a parcel: its own + those on its order (an order issue applies to every parcel of the order) */
    public function scopeForParcel($q, Shipment $s)
    {
        return $q->where(fn ($w) => $w->where('shipment_id', $s->id)->orWhere(fn ($o) => $o->where('order_id', $s->order_id)->whereNull('shipment_id')));
    }

    /** issues of an order: on the order itself or on any of its parcels */
    public function scopeForOrder($q, int $orderId) { return $q->where('order_id', $orderId); }

    /** open issues to show when this parcel comes back from the courier */
    public static function forReceive(Shipment $s)
    {
        return static::open()->forParcel($s)->where('check_on_receive', true)->with('reporter:id,name', 'subject')->latest('id')->get();
    }

    /** every reason picked for this issue (older issues: just the one) */
    public function allTypes(): array { return $this->types ?: [$this->type]; }
    /** "Damaged · Wrong item / size / colour" */
    public function getTypeLabelAttribute(): string { return self::typeLabels($this->allTypes()); }
    public static function typeLabels(array $types): string { return collect($types)->map(fn ($t) => config('ops.issue_types.'.$t, $t))->join(' · '); }

    public function isOpen(): bool { return in_array($this->status, self::OPEN, true); }

    public static function codeFor(int $id): string { return 'IS-'.(1000 + $id); }

    public static function keyFor($model): ?string { return array_search($model::class, self::SUBJECTS, true) ?: null; }

    public function getSubjectKeyAttribute(): ?string { return array_search($this->subject_type, self::SUBJECTS, true) ?: null; }

    /** P1009 · #102 · B014 · product name… */
    public function getSubjectLabelAttribute(): string
    {
        $m = $this->subject;
        if (! $m) return '(deleted)';
        return match ($m::class) {
            Shipment::class, Batch::class, CustomerReturn::class => (string) $m->code,
            Order::class, PurchaseOrder::class => (string) $m->number,
            ProductVariant::class => $m->label,
            default => (string) ($m->name ?? '#'.$m->getKey()),
        };
    }

    /** where the subject lives in Ops */
    public function getSubjectUrlAttribute(): ?string
    {
        $m = $this->subject;
        if (! $m) return null;
        return match ($m::class) {
            Shipment::class => route('ops.orders.parcels', ['search' => $m->code]),
            Order::class => route('ops.orders.show', $m),
            Batch::class => route('ops.batches.index', ['search' => $m->code]),
            Product::class => route('ops.products.edit', $m),
            ProductVariant::class => route('ops.products.edit', $m->product_id),
            PurchaseOrder::class => route('ops.purchases.edit', $m),
            Customer::class => route('ops.customers.index', ['search' => $m->phone ?? $m->name]),
            Supplier::class => route('ops.suppliers.index', ['search' => $m->name]),
            CustomerReturn::class => route('ops.trace', ['q' => $m->code]),
            default => null,
        };
    }
}
