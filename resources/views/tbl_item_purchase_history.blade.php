@php
    $formatQty = function ($qty) {
        $rounded = round((float) $qty, 2);
        if (abs($rounded - round($rounded)) < 0.001) {
            return number_format($rounded);
        }

        return number_format($rounded, 2);
    };
    $formatPercent = function ($percent) {
        $rounded = round((float) $percent, 1);
        if (abs($rounded - round($rounded)) < 0.05) {
            return number_format($rounded, 0);
        }

        return number_format($rounded, 1);
    };
    $formatRate = function ($rate) {
        if ($rate === null || $rate === '') {
            return null;
        }

        return '₱'.number_format((float) $rate, 2);
    };
    $formatDate = function ($date) {
        if (! $date) {
            return null;
        }

        return \Carbon\Carbon::parse($date)->format('M j, Y');
    };
    $uom = $summary['uom'] ?? '';
    $statuses = [
        'fully_received' => ['label' => 'Fully Received', 'class' => 'prh-status-full', 'icon' => 'fa-check'],
        'partially_received' => ['label' => 'Partially Received', 'class' => 'prh-status-partial', 'icon' => 'fa-exclamation'],
        'not_received' => ['label' => 'Not Received', 'class' => 'prh-status-none', 'icon' => ''],
    ];
@endphp

<div class="prh">
    <div class="prh-cards">
        <div class="prh-card">
            <span class="prh-icon prh-icon-qty" aria-hidden="true"><i class="fas fa-cube"></i></span>
            <div>
                <div class="prh-card-label">Total PO Quantity</div>
                <div class="prh-card-value">{{ $formatQty($summary['total_po_qty']) }}@if ($uom) {{ $uom }}@endif</div>
            </div>
        </div>
        <div class="prh-card">
            <span class="prh-icon prh-icon-received" aria-hidden="true"><i class="fas fa-check"></i></span>
            <div>
                <div class="prh-card-label">Total Received</div>
                <div class="prh-card-value prh-card-value-green">{{ $formatQty($summary['total_received']) }}@if ($uom) {{ $uom }}@endif ({{ $formatPercent($summary['received_percent']) }}%)</div>
            </div>
        </div>
        <div class="prh-card">
            <span class="prh-icon prh-icon-rate" aria-hidden="true">₱</span>
            <div>
                <div class="prh-card-label">Average Purchase Rate</div>
                <div class="prh-card-value prh-card-value-purple">
                    {{ $formatRate($summary['avg_purchase_rate']) ?? '₱0.00' }}@if ($uom)<span class="prh-card-unit"> / {{ $uom }}</span>@endif
                </div>
            </div>
        </div>
        <div class="prh-card">
            <span class="prh-icon prh-icon-date" aria-hidden="true"><i class="fas fa-calendar-alt"></i></span>
            <div>
                <div class="prh-card-label">Last Received Date</div>
                <div class="prh-card-value">{{ $formatDate($summary['last_received_date']) ?? '—' }}</div>
            </div>
        </div>
    </div>

    <div class="prh-panel">
        <div class="prh-table-wrap">
            <table class="prh-table">
                <colgroup>
                    <col class="prh-col-chevron">
                    <col class="prh-col-po">
                    <col class="prh-col-date">
                    <col class="prh-col-supplier">
                    <col class="prh-col-group">
                    <col class="prh-col-qty">
                    <col class="prh-col-received">
                    <col class="prh-col-pct">
                    <col class="prh-col-rate">
                    <col class="prh-col-rate">
                    <col class="prh-col-status">
                </colgroup>
                <thead>
                    <tr>
                        <th></th>
                        <th>PO No.</th>
                        <th>PO Date</th>
                        <th>Supplier</th>
                        <th>Supplier Group</th>
                        <th>PO Quantity</th>
                        <th>Total Received</th>
                        <th>Received Qty (%)</th>
                        <th class="prh-rate-head">Purchase Rate<br>(Avg)</th>
                        <th>Valuation Rate</th>
                        <th>Status</th>
                    </tr>
                </thead>
                @forelse ($list as $order)
                    @php
                        $rowId = 'prh-row-'.$loop->iteration;
                        $status = $statuses[$order->status] ?? $statuses['not_received'];
                        $percent = (float) $order->received_percent;
                        $percentClass = $percent + 0.05 >= 100 ? 'prh-pct-full' : ($percent > 0 ? 'prh-pct-partial' : 'prh-pct-none');
                        $orderUom = $order->stock_uom ?: $uom;
                    @endphp
                    <tbody class="prh-order-block">
                        <tr class="prh-order">
                            <td class="prh-chevron-cell">
                                <input type="checkbox" class="prh-check" id="{{ $rowId }}" checked>
                                <label class="prh-toggle" for="{{ $rowId }}" aria-expanded="true" aria-label="Show purchase receipts for {{ $order->name }}">
                                    <i class="fas fa-chevron-down" aria-hidden="true"></i>
                                </label>
                            </td>
                            <td>
                                @if ($order->url)
                                    <a class="prh-link" href="{{ $order->url }}" target="_blank" rel="noopener">{{ $order->name }}</a>
                                @else
                                    <span class="prh-doc">{{ $order->name }}</span>
                                @endif
                            </td>
                            <td class="prh-date">{{ $formatDate($order->transaction_date) ?? '—' }}</td>
                            <td class="prh-supplier">{{ $order->supplier_label }}</td>
                            <td class="prh-group">{{ $order->supplier_group !== '' ? $order->supplier_group : '—' }}</td>
                            <td class="prh-qty">{{ $formatQty($order->po_qty) }}@if ($orderUom) {{ $orderUom }}@endif</td>
                            <td class="prh-qty">{{ $formatQty($order->received_qty) }}@if ($orderUom) {{ $orderUom }}@endif</td>
                            <td><span class="prh-pct {{ $percentClass }}">{{ $formatPercent($percent) }}%</span></td>
                            <td class="prh-rate">{{ $formatRate($order->avg_purchase_rate) ?? '—' }}</td>
                            <td class="prh-rate">{{ $formatRate($order->avg_valuation_rate) ?? '—' }}</td>
                            <td>
                                <span class="prh-status {{ $status['class'] }}">
                                    @if ($status['icon'] !== '')
                                        <span class="prh-status-icon" aria-hidden="true"><i class="fas {{ $status['icon'] }}"></i></span>
                                    @endif
                                    {{ $status['label'] }}
                                </span>
                            </td>
                        </tr>
                        <tr class="prh-detail">
                            <td class="prh-chevron-gap"></td>
                            <td colspan="10" class="prh-detail-cell">
                                @if (count($order->receipts))
                                    <table class="prh-child">
                                        <colgroup>
                                            <col style="width: 18%">
                                            <col style="width: 16.4%">
                                            <col style="width: 16.4%">
                                            <col style="width: 16.4%">
                                            <col style="width: 16.4%">
                                            <col style="width: 16.4%">
                                        </colgroup>
                                        <thead>
                                            <tr>
                                                <th>PR No.</th>
                                                <th>Qty Received</th>
                                                <th>Date Received</th>
                                                <th>Received By</th>
                                                <th>Purchase Rate</th>
                                                <th>Valuation Rate</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($order->receipts as $receipt)
                                                <tr>
                                                    <td class="prh-pr-no">
                                                        @if ($receipt['url'])
                                                            <a class="prh-link" href="{{ $receipt['url'] }}" target="_blank" rel="noopener">{{ $receipt['name'] }}</a>
                                                        @else
                                                            {{ $receipt['name'] }}
                                                        @endif
                                                    </td>
                                                    <td>{{ $formatQty($receipt['qty']) }}@if ($receipt['stock_uom']) {{ $receipt['stock_uom'] }}@endif</td>
                                                    <td>{{ $formatDate($receipt['posting_date']) ?? '—' }}</td>
                                                    <td>{{ $receipt['received_by'] !== '' ? $receipt['received_by'] : '—' }}</td>
                                                    <td>{{ $formatRate($receipt['purchase_rate']) ?? '—' }}</td>
                                                    <td>{{ $formatRate($receipt['valuation_rate']) ?? '—' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                @else
                                    <div class="prh-empty-receipts">No purchase receipts for this order.</div>
                                @endif
                            </td>
                        </tr>
                    </tbody>
                @empty
                    <tbody>
                        <tr>
                            <td colspan="11" class="prh-empty">No purchase orders found.</td>
                        </tr>
                    </tbody>
                @endforelse
            </table>
        </div>
    </div>

    <div class="prh-pagination" id="purchase-history-pagination">
        {{ $list->links() }}
    </div>
</div>

<style>
    .prh {
        background: #f5f7fb;
        border-radius: 12px;
        padding: 4px 2px 8px;
    }

    .prh-cards {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 12px;
        margin-bottom: 12px;
    }

    .prh-card {
        display: flex;
        align-items: center;
        gap: 12px;
        min-width: 0;
        background: #fff;
        border: 1px solid #e7edf4;
        border-radius: 12px;
        padding: 12px 16px;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
    }

    .prh-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 36px;
        height: 36px;
        border-radius: 999px;
        flex-shrink: 0;
        font-size: 16px;
        font-weight: 700;
    }

    .prh-icon-qty { background: #e8f1ff; color: #3b82f6; }
    .prh-icon-received { background: #e8f9ef; color: #22c55e; }
    .prh-icon-rate { background: #f3e8ff; color: #8b5cf6; }
    .prh-icon-date { background: #fff6e5; color: #f59e0b; }

    .prh-card-label {
        color: #94a3b8;
        font-size: 12px;
        font-weight: 600;
        line-height: 1.2;
        margin-bottom: 2px;
    }

    .prh-card-value {
        color: #1e293b;
        font-size: 18px;
        font-weight: 700;
        line-height: 1.3;
    }

    .prh-card-value-green { color: #16a34a; }
    .prh-card-value-purple { color: #6d28d9; }

    .prh-card-unit {
        font-size: 13px;
        font-weight: 600;
        color: #7c3aed;
    }

    .prh-panel {
        background: #fff;
        border: 1px solid #E5E7EB;
        border-radius: 8px;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);
        overflow: hidden;
    }

    .prh-table-wrap { overflow-x: auto; }

    .prh-table {
        width: 100%;
        min-width: 1400px;
        border-collapse: collapse;
        table-layout: fixed;
        font-size: 11px;
        color: #1f2937;
    }

    .prh-col-chevron { width: 36px; }
    .prh-col-date { width: 110px; }
    .prh-col-group { width: 110px; }
    .prh-col-qty { width: 110px; }
    .prh-col-received { width: 120px; }
    .prh-col-pct { width: 110px; }
    .prh-col-rate { width: 120px; }
    .prh-col-status { width: 150px; }

    .prh-table thead th {
        background: #F1F5F9;
        color: #1e293b;
        font-size: 11px;
        font-weight: 600;
        box-sizing: border-box;
        height: 36px;
        padding: 6px 8px;
        border: 1px solid #E5E7EB;
        text-align: center;
        vertical-align: middle;
        line-height: 1.25;
    }

    .prh-rate-head { white-space: normal; line-height: 1.1; }

    .prh-table tbody td {
        padding: 12px 8px;
        border: 1px solid #E5E7EB;
        vertical-align: middle;
        text-align: center;
    }

    .prh-table .prh-order td {
        box-sizing: border-box;
        background: #EEF4FB;
        height: 40px;
        padding: 6px 8px;
    }

    .prh-chevron-cell { padding: 8px 4px; }

    .prh-check {
        position: absolute;
        width: 1px;
        height: 1px;
        padding: 0;
        margin: -1px;
        overflow: hidden;
        clip: rect(0, 0, 0, 0);
        border: 0;
    }

    .prh-toggle {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 22px;
        height: 22px;
        margin: 0;
        padding: 0;
        border: 0;
        background: transparent;
        color: #2563EB;
        cursor: pointer;
    }

    .prh-toggle .fa-chevron-down { transition: transform 0.15s ease; }

    .prh-order:has(.prh-check:checked) .prh-toggle .fa-chevron-down { transform: rotate(180deg); }

    .prh-link {
        color: #2563EB;
        font-weight: 500;
        white-space: nowrap;
    }

    .prh-table .prh-order .prh-link,
    .prh-table .prh-order .prh-doc,
    .prh-table .prh-order td.prh-date { font-weight: 600; }

    .prh-link:hover { text-decoration: underline; }

    .prh-doc { font-weight: 500; color: #2563EB; white-space: nowrap; }

    .prh-table .prh-group {
        white-space: nowrap;
        text-align: center;
    }

    .prh-table .prh-supplier {
        font-weight: 600;
        text-transform: uppercase;
        text-align: left;
        white-space: normal;
        line-height: 1.2;
        color: #111827;
    }

    .prh-table .prh-qty {
        font-weight: 600;
        text-align: center;
        white-space: nowrap;
    }

    .prh-table .prh-rate {
        font-weight: 700;
        text-align: center;
        white-space: nowrap;
    }

    .prh-pct,
    .prh-status {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        border-radius: 999px;
        padding: 2px 8px;
        font-size: 10px;
        font-weight: 600;
        white-space: nowrap;
    }

    .prh-pct-full { background: #DCFCE7; color: #15803D; }
    .prh-pct-partial { background: #DBEAFE; color: #1D4ED8; }
    .prh-pct-none { background: #f1f5f9; color: #64748b; }

    .prh-status-full { background: #DCFCE7; color: #15803D; }
    .prh-status-partial { background: #FEF3C7; color: #B45309; }
    .prh-status-none { background: #f1f5f9; color: #64748b; }

    .prh-status-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 14px;
        height: 14px;
        border-radius: 999px;
        color: #fff;
        font-size: 8px;
        flex-shrink: 0;
    }

    .prh-status-full .prh-status-icon { background: #15803D; }
    .prh-status-partial .prh-status-icon { background: #B45309; }

    .prh-order-block .prh-detail { display: none; }

    .prh-order-block:has(.prh-check:checked) .prh-detail { display: table-row; }

    .prh-table td.prh-chevron-gap {
        background: #FFFFFF;
        border: 0;
        padding: 0;
    }

    .prh-table td.prh-detail-cell {
        padding: 0;
        border: 0;
        border-left: 1px solid #E5E7EB;
        background: #fff;
    }

    .prh-child {
        width: 100%;
        margin: 0;
        border-collapse: collapse;
        table-layout: fixed;
    }

    .prh-table .prh-child th,
    .prh-table .prh-child td {
        box-sizing: border-box;
        height: 30px;
        padding: 4px 12px;
        border: 1px solid #EDF0F4;
        vertical-align: middle;
        text-align: center;
        background: #fff;
        color: #1F2937;
        font-size: 13px;
        font-weight: 400;
        white-space: nowrap;
    }

    .prh-table .prh-child td {
        height: 24px;
        padding: 1px 12px;
        line-height: 16px;
    }

    .prh-table .prh-child th {
        background: #F8FAFC;
        color: #374151;
        font-weight: 600;
    }

    .prh-table .prh-child th:first-child,
    .prh-table .prh-child td.prh-pr-no { text-align: left; }

    .prh-table .prh-child th:first-child,
    .prh-table .prh-child td:first-child { border-left: 0; }

    .prh-table .prh-child thead th { border-top: 0; }

    .prh-table .prh-child th:last-child,
    .prh-table .prh-child td:last-child { border-right: 0; }

    .prh-table .prh-child tbody tr:last-child td { border-bottom: 0; }

    .prh-table .prh-child .prh-link {
        color: #1F2937;
        font-weight: 400;
        font-size: 13px;
    }

    .prh-empty,
    .prh-empty-receipts {
        text-align: center;
        color: #94a3b8;
        font-weight: 600;
        padding: 18px 10px;
    }

    .prh-empty-receipts { text-align: left; padding: 8px 0; }

    .prh-pagination { margin-top: 12px; }
    .prh-pagination .pagination { margin-bottom: 0; font-size: 14px; }

    @media (max-width: 992px) {
        .prh-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }

    @media (max-width: 576px) {
        .prh-cards { grid-template-columns: 1fr; }
        .prh-card-value { font-size: 16px; }
    }
</style>
