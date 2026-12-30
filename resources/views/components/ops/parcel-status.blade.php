{{-- A parcel's status, the same everywhere: courier status + its way back ("Partial delivered" "Returning" → "Partial delivered" "Return received").
     <x-ops.parcel-status :s="$shipment" />   · in lists eager load returns:id,shipment_id; pass :order when $s->order isn't loaded --}}
@props(['s', 'order' => null])
@php($stage = $s->returnStage($order))
@php($back = $stage && in_array($s->courier_status, ['returning', 'returned'], true))
<span {{ $attributes->class('inline-flex flex-wrap items-center gap-1') }}>
    @unless ($back)<x-ops.badge map="courier_status" :status="$s->courier_status" />@endunless
    @if ($stage)<x-ops.badge map="parcel_return" :status="$stage" />@endif
    @if ($stage && $s->return_flag === 'damaged')<x-ops.badge tone="bad">Damaged</x-ops.badge>@endif
    @if ($stage === 'returning' && $s->courier_status === 'returned')<span class="text-xs text-ink-muted">courier says returned</span>@endif
</span>
