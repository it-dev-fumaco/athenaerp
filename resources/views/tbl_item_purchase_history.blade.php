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
        'fully_received' => ['label' => 'Fully Received', 'class' => 'prh-status-full', 'icon' => 'fa-check-circle'],
        'partially_received' => ['label' => 'Partially Received', 'class' => 'prh-status-partial', 'icon' => 'fa-exclamation-circle'],
        'not_received' => ['label' => 'Not Received', 'class' => 'prh-status-none', 'icon' => 'fa-times-circle'],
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
                <thead>
                    <tr>
                        <th>PO No.</th>
                        <th>PO Date</th>
                        <th>Supplier</th>
                        <th>Supplier Group</th>
                        <th class="prh-num">PO Quantity</th>
                        <th class="prh-num">Total Received</th>
                        <th class="prh-center">Received Qty (%)</th>
                        <th class="prh-num">Purchase Rate (Avg)</th>
                        <th class="prh-num">Valuation Rate</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($list as $order)
                        @php
                            $open = $loop->first;
                            $rowId = 'prh-row-'.$loop->iteration;
                            $status = $statuses[$order->status] ?? $statuses['not_received'];
                            $percent = (float) $order->received_percent;
                            $percentClass = $percent + 0.05 >= 100 ? 'prh-pct-full' : ($percent > 0 ? 'prh-pct-partial' : 'prh-pct-none');
                            $orderUom = $order->stock_uom ?: $uom;
                        @endphp
                        <tr class="prh-order">
                            <td>
                                <div class="prh-po">
                                    <input type="checkbox" class="prh-check" id="{{ $rowId }}" @checked($open)>
                                    <label class="prh-toggle" for="{{ $rowId }}" aria-expanded="{{ $open ? 'true' : 'false' }}" aria-label="Show purchase receipts for {{ $order->name }}">
                                        <i class="fas fa-chevron-down" aria-hidden="true"></i>
                                    </label>
                                    @if ($order->url)
                                        <a class="prh-link" href="{{ $order->url }}" target="_blank" rel="noopener">{{ $order->name }}</a>
                                    @else
                                        <span class="prh-doc">{{ $order->name }}</span>
                                    @endif
                                </div>
                            </td>
                            <td class="prh-muted">{{ $formatDate($order->transaction_date) ?? '—' }}</td>
                            <td class="prh-supplier">{{ $order->supplier_label }}</td>
                            <td class="prh-group">{{ $order->supplier_group !== '' ? $order->supplier_group : '—' }}</td>
                            <td class="prh-num">{{ $formatQty($order->po_qty) }}@if ($orderUom) {{ $orderUom }}@endif</td>
                            <td class="prh-num">{{ $formatQty($order->received_qty) }}@if ($orderUom) {{ $orderUom }}@endif</td>
                            <td class="prh-center"><span class="prh-pct {{ $percentClass }}">{{ $formatPercent($percent) }}%</span></td>
                            <td class="prh-num">{{ $formatRate($order->avg_purchase_rate) ?? '—' }}</td>
                            <td class="prh-num">{{ $formatRate($order->avg_valuation_rate) ?? '—' }}</td>
                            <td>
                                <span class="prh-status {{ $status['class'] }}">
                                    <i class="fas {{ $status['icon'] }}" aria-hidden="true"></i>
                                    {{ $status['label'] }}
                                </span>
                            </td>
                        </tr>
                        <tr class="prh-detail">
                            <td colspan="10">
                                @if (count($order->receipts))
                                    <table class="prh-child">
                                        <thead>
                                            <tr>
                                                <th>PR No.</th>
                                                <th class="prh-num">Qty Received</th>
                                                <th>Date Received</th>
                                                <th>Received By</th>
                                                <th class="prh-num">Purchase Rate</th>
                                                <th class="prh-num">Valuation Rate</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($order->receipts as $receipt)
                                                <tr>
                                                    <td>
                                                        @if ($receipt['url'])
                                                            <a class="prh-link" href="{{ $receipt['url'] }}" target="_blank" rel="noopener">{{ $receipt['name'] }}</a>
                                                        @else
                                                            {{ $receipt['name'] }}
                                                        @endif
                                                    </td>
                                                    <td class="prh-num">{{ $formatQty($receipt['qty']) }}@if ($receipt['stock_uom']) {{ $receipt['stock_uom'] }}@endif</td>
                                                    <td>{{ $formatDate($receipt['posting_date']) ?? '—' }}</td>
                                                    <td>{{ $receipt['received_by'] !== '' ? $receipt['received_by'] : '—' }}</td>
                                                    <td class="prh-num">{{ $formatRate($receipt['purchase_rate']) ?? '—' }}</td>
                                                    <td class="prh-num">{{ $formatRate($receipt['valuation_rate']) ?? '—' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                @else
                                    <div class="prh-empty-receipts">No purchase receipts for this order.</div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="prh-empty">No purchase orders found.</td>
                        </tr>
                    @endforelse
                </tbody>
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
        margin-bottom: 14px;
    }

    .prh-card {
        display: flex;
        align-items: center;
        gap: 12px;
        min-width: 0;
        background: #fff;
        border: 1px solid #e7edf4;
        border-radius: 12px;
        padding: 14px 16px;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
    }

    .prh-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 40px;
        height: 40px;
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
        border: 1px solid #e7edf4;
        border-radius: 12px;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
        overflow: hidden;
    }

    .prh-table-wrap { overflow-x: auto; }

    .prh-table {
        width: 100%;
        min-width: 1100px;
        border-collapse: collapse;
        font-size: 13px;
        color: #1f2937;
    }

    .prh-table thead th {
        background: #f8fafc;
        color: #64748b;
        font-size: 12px;
        font-weight: 700;
        padding: 12px 10px;
        border-bottom: 1px solid #e8edf3;
        white-space: nowrap;
        text-align: left;
    }

    .prh-table tbody td {
        padding: 12px 10px;
        border-bottom: 1px solid #f1f5f9;
        vertical-align: middle;
    }

    .prh-table .prh-num,
    .prh-child .prh-num { text-align: right; white-space: nowrap; }

    .prh-table .prh-center,
    .prh-child .prh-center { text-align: center; }

    .prh-po {
        display: flex;
        align-items: center;
        gap: 6px;
    }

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
        color: #64748b;
        cursor: pointer;
    }

    .prh-toggle .fa-chevron-down { transition: transform 0.15s ease; }

    .prh-order:has(.prh-check:checked) .prh-toggle .fa-chevron-down { transform: rotate(180deg); }

    .prh-link {
        color: #2563eb;
        font-weight: 600;
        white-space: nowrap;
    }

    .prh-link:hover { text-decoration: underline; }

    .prh-doc { font-weight: 600; color: #1e293b; white-space: nowrap; }

    .prh-muted { color: #64748b; white-space: nowrap; }

    .prh-supplier {
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.01em;
        max-width: 240px;
        line-height: 1.35;
    }

    .prh-group {
        color: #475569;
        white-space: nowrap;
    }

    .prh-pct,
    .prh-status {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        border-radius: 999px;
        padding: 3px 10px;
        font-size: 12px;
        font-weight: 700;
        white-space: nowrap;
    }

    .prh-pct-full { background: #d1fae5; color: #059669; }
    .prh-pct-partial { background: #dbeafe; color: #2563eb; }
    .prh-pct-none { background: #f1f5f9; color: #64748b; }

    .prh-status-full { background: #ecfdf3; color: #16a34a; }
    .prh-status-partial { background: #fff7ed; color: #d97706; }
    .prh-status-none { background: #f1f5f9; color: #64748b; }

    .prh-detail { display: none; }

    .prh-order:has(.prh-check:checked) + .prh-detail { display: table-row; }

    .prh-detail td {
        background: #f3f8ff;
        padding: 8px 12px 12px 36px;
    }

    .prh-child {
        width: 100%;
        border-collapse: collapse;
        font-size: 13px;
    }

    .prh-child th {
        color: #64748b;
        font-size: 12px;
        font-weight: 700;
        padding: 6px 10px 8px 0;
        text-align: left;
        background: transparent;
        border: 0;
    }

    .prh-child td {
        background: transparent;
        border: 0;
        padding: 6px 10px 6px 0;
        color: #334155;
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
