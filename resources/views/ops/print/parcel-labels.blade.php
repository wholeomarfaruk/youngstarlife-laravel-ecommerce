<!DOCTYPE html><html><head><meta charset="utf-8"><title>Parcel labels</title>
{{-- 100 × 75 mm parcel sticker: big courier ID (CID) + big barcode on top, receiver, what is inside (product · size × qty), COD --}}
<style>
    @page { size: 100mm 75mm; margin: 0 }
    * { box-sizing: border-box; margin: 0; padding: 0 }
    body { font-family: Arial, Helvetica, sans-serif; color: #000; -webkit-print-color-adjust: exact; print-color-adjust: exact }
    .lbl { width: 100mm; height: 75mm; padding: 2.5mm 3mm; break-after: page; page-break-after: always; display: flex; flex-direction: column; overflow: hidden }
    .lbl:last-child { break-after: auto; page-break-after: auto }
    .mono { font-family: "Courier New", Consolas, monospace }
    .row { display: flex; align-items: center; justify-content: space-between; gap: 2mm }

    .top { font-size: 8.5pt; border-bottom: .3mm solid #000; padding-bottom: 1mm }
    .top b { font-size: 9.5pt }

    .cid { display: flex; align-items: stretch; border: .5mm solid #000; margin-top: 1.5mm }
    .cid .k { background: #000; color: #fff; font-weight: 700; font-size: 10pt; padding: 0 2mm; display: flex; flex-direction: column; justify-content: center; text-align: center; line-height: 1.1 }
    .cid .k small { font-size: 6.5pt; font-weight: 400 }
    .cid .v { flex: 1; font-weight: 700; text-align: center; letter-spacing: .3mm; line-height: 9mm; white-space: nowrap; overflow: hidden }
    .cid .v.none { font-size: 10pt; font-weight: 400; letter-spacing: 0 }

    .bc { margin-top: 1.2mm; text-align: center }
    .bc svg { display: block; width: 100%; height: 15mm }
    .bc .code { font-size: 9pt; font-weight: 700; letter-spacing: .5mm; margin-top: .4mm }

    .to { margin-top: 1.2mm; font-size: 8.5pt; line-height: 1.25; border-top: .3mm solid #000; padding-top: 1mm }
    .to .name { font-size: 10pt; font-weight: 700 }
    .to .addr { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden }

    .items { margin-top: 1mm; border: .3mm solid #000; font-size: 10.5pt; line-height: 1.2; flex: 1; min-height: 0; overflow: hidden }
    .items .ih { background: #000; color: #fff; font-size: 8pt; font-weight: 700; padding: .3mm 1.5mm; display: flex; justify-content: space-between }
    .items .it { display: flex; align-items: flex-start; gap: 1.5mm; padding: .3mm 1.5mm; border-bottom: .2mm dashed #999 }
    .items .it:last-child { border-bottom: 0 }
    .items .nm { flex: 1; min-width: 0; white-space: normal; overflow-wrap: anywhere }   /* full product name, wraps */
    .items .nm .sub { display: block; font-size: .9em; font-weight: 700 }              /* combo picks */
    .items .sz { font-weight: 700; max-width: 30mm; overflow-wrap: anywhere; text-align: right }
    .items .q { font-weight: 700; white-space: nowrap; min-width: 7mm; text-align: right }
    .items .more { display: none }

    .foot { margin-top: 1mm }
    .foot .cod { font-size: 15pt; font-weight: 800 }
    .foot .paid { font-size: 13pt; font-weight: 800 }
    .foot .cr { font-size: 9pt; font-weight: 700; text-align: right; line-height: 1.15 }
    .foot .cr small { display: block; font-weight: 400; font-size: 7pt }

    @media screen { body { background: #e5e5e5; padding: 6mm } .lbl { background: #fff; margin: 0 auto 6mm; box-shadow: 0 1px 4px rgba(0,0,0,.25) } }
</style>
<script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.6/dist/JsBarcode.all.min.js"></script></head>
<body>
@foreach ($orders as $o)
    @php
        $s = $o->shipment;
        $cid = $s?->consignment_id ?: $s?->tracking;
        $code = $s?->code ?? ltrim($o->number, '#');
        $cidSize = ! $cid ? null : (strlen($cid) > 16 ? '15pt' : (strlen($cid) > 12 ? '18pt' : '22pt'));
        $lines = $o->items->map(fn ($i) => [
            'name' => $i->variant?->product?->name ?? $i->variant?->sku ?? 'Item',
            'combo' => $i->combo_text,
            'size' => $i->combo_text ? '' : ($i->variant?->option_text ?: ''),
            'qty' => (int) $i->qty,
        ]);
    @endphp
    <div class="lbl">
        <div class="row top"><b>{{ ops_setting('company.name', 'YoungStar Life') }}</b><span class="mono"><b>{{ $o->number }}</b> · {{ $o->created_at?->format('d M y') }}</span></div>

        <div class="cid">
            <div class="k">CID<small>{{ $s?->courier?->name ?? 'Courier' }}</small></div>
            @if ($cid)<div class="v mono" style="font-size: {{ $cidSize }}">{{ $cid }}</div>
            @else<div class="v none">Not booked with courier yet</div>@endif
        </div>

        <div class="bc">
            <svg class="barcode" jsbarcode-value="{{ $code }}"></svg>
            <div class="code mono">{{ $code }}</div>
        </div>

        <div class="to">
            <div class="row"><span class="name">{{ $o->ship_name }}</span><b class="mono" style="font-size:10pt">{{ $o->ship_phone }}</b></div>
            <div class="addr">{{ $o->ship_address }}@if ($o->zone?->name) · <b>{{ $o->zone->name }}</b>@endif</div>
        </div>

        <div class="items">
            <div class="ih"><span>PRODUCT · SIZE</span><span>QTY {{ $lines->sum('qty') }}</span></div>
            @foreach ($lines as $l)
                <div class="it" data-qty="{{ $l['qty'] }}"><span class="nm">{{ $l['name'] }}@if ($l['combo'])<span class="sub">{{ $l['combo'] }}</span>@endif</span>@if ($l['size'] !== '')<span class="sz">{{ $l['size'] }}</span>@endif<span class="q">×{{ $l['qty'] }}</span></div>
            @endforeach
            <div class="it more"><span class="nm"></span><span class="q"></span></div>   {{-- shown by fit() only if the list still cannot fit --}}
        </div>

        <div class="row foot">
            @if ($o->cod > 0)<span class="cod">COD {{ tk($o->cod) }}</span>@else<span class="paid">PAID · NO COD</span>@endif
            <span class="cr">{{ $s?->courier?->name ?? '' }}@if ($s?->tracking && $s->tracking !== $cid)<small class="mono">Trk {{ $s->tracking }}</small>@endif</span>
        </div>
    </div>
@endforeach
<script>
    JsBarcode('.barcode').options({ format: 'CODE128', width: 2.4, height: 70, margin: 0, displayValue: false }).init();
    document.querySelectorAll('.barcode').forEach(function (s) { s.setAttribute('preserveAspectRatio', 'none'); });
    // fit everything on the 100×75 mm sticker: smaller item text → shorter barcode → 1-line address → last resort "+N more items"
    function fit(lbl) {
        var box = lbl.querySelector('.items'), over = function () { return box.scrollHeight > box.clientHeight + 1; };
        var f = 10.5, svg = lbl.querySelector('.barcode');
        for (; over() && f > 9; f -= 0.5) box.style.fontSize = (f - 0.5) + 'pt';      // 1. item text a little smaller (never below 9pt yet)
        for (var h = 15; over() && h > 10; h -= 1) svg.style.height = (h - 1) + 'mm';  // 2. shorter barcode
        for (; over() && f > 7.5; f -= 0.5) box.style.fontSize = (f - 0.5) + 'pt';    // 3. item text down to 7.5pt at most
        if (over()) lbl.querySelector('.addr').style.webkitLineClamp = '1';
        var rows = [].slice.call(box.querySelectorAll('.it:not(.more)')), more = box.querySelector('.more'), hidden = [];
        while (over() && rows.length > 1) {
            var r = rows.pop(); r.style.display = 'none'; hidden.push(r);
            var q = hidden.reduce(function (t, x) { return t + (+x.dataset.qty || 0); }, 0);
            more.style.display = 'flex';
            more.querySelector('.nm').textContent = '+ ' + hidden.length + ' more item' + (hidden.length > 1 ? 's' : '') + ' — see invoice';
            more.querySelector('.q').textContent = '×' + q;
        }
    }
    window.onload = function () { document.querySelectorAll('.lbl').forEach(fit); window.print(); };
</script>
</body></html>
