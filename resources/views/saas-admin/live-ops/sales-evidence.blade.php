@php
    $detail = isset($report['data']['sales_evidence']);
    $shops = $detail ? [[
        'name' => $report['data']['company']['name'] ?? 'Company',
        'sales_evidence' => $report['data']['sales_evidence'],
    ]] : ($report['data']['owner_company_cards'] ?? []);
    $money = static fn ($v) => is_numeric($v) ? 'Rs. '.number_format((float) $v, 2) : '—';
@endphp
@if($shops)
<section class="mb-5 space-y-3 text-sm text-gray-200">
    <h2 class="text-lg font-semibold">Sales by business date</h2>
    <p>{{ $report['scope']['date_from'] ?? '—' }} to {{ $report['scope']['date_to'] ?? '—' }} · Pakistan time</p>
    <p>Billing counts completed records still available. A saved close preserves the figures recorded at closing. Compare the two columns separately. Returns, branch scope and later changes can affect the comparison. A difference alone does not prove lost bills or missing cash.</p>
    <p>Agent and server health describe the latest observation. Check timestamps on error samples. A dash means no figure is available. Fleet results cover only the companies listed.</p>
        <p>Receipts cover dated PRA panel settlements, including shop collections. “Bills receiving cash” counts valid allocation entries; “fully settled” is the receipt's bill count. A partial handover can make those figures different. A bill may appear more than once. Receipts are not additional sales.</p>
        <p>New receipts can retain an immutable “open at receipt / selected” scope snapshot. Legacy receipts show unavailable; their history is never reconstructed. The dashboard is current, branch/stream scoped and can cover different dates, so its count can still differ.</p>
        <p>Receipt drill-down shows only retained numeric receipt evidence; it does not expose notes, staff or customer details. POS cash receipts have no supported immutable reversal-event source. A returned or later-changed bill is not proof that a receipt was reversed.</p>
        <p>A rider balance snapshot is the whole rider khata immediately after one retained receipt, at the shown timestamp. It is not a current balance or a branch balance. Branch IDs on receipts do not create a historical branch-balance snapshot.</p>
        @if(!empty($report['data']['printer']['job_coverage']['truncated']))
            <p class="text-amber-300">Only part of the print history is shown. Select fewer dates.</p>
        @endif
    @foreach($shops as $shop)
        @continue(empty($shop['sales_evidence']))
        @php
            $undatedReceipts = collect($shop['sales_evidence'])->max('undated_receipts');
            $undatedReceived = collect($shop['sales_evidence'])->first(fn ($day) => !empty($day['undated_receipts']))['undated_received'] ?? null;
        @endphp
        <details class="rounded border border-gray-700 p-3" @if($detail) open @endif>
            <summary class="cursor-pointer font-semibold">{{ $shop['name'] }} · {{ ($shop['issues_line'] ?? null) === 'None' ? 'No flagged issue in available records' : ($shop['issues_line'] ?? 'Business dates') }}</summary>
            @isset($shop['printer'])
                <p>Installed version {{ $shop['agent_version'] ?? '—' }} · target {{ $shop['target'] ?? '—' }}</p>
                <p>Latest agent {{ $shop['agent'] }} · last seen {{ $shop['last_seen'] ?: '—' }} · update {{ $shop['stage'] ?? '—' }} {{ $shop['update_at'] }}</p>
                <p>Printing · {{ $shop['printer'] }} · {{ $shop['printer'] === 'UNKNOWN' ? '—' : $shop['print_jobs'] }} jobs. Physical output is unverified.</p>
                <p>PRA currently {{ $shop['pra_enabled_now'] ? 'enabled' : 'disabled' }} · selected dates · {{ $shop['pra'] }}</p>
            @endisset
            @if($undatedReceipts)
                <p class="text-amber-300">{{ $undatedReceipts }} PRA receipt(s), {{ $money($undatedReceived) }}, have no business date. They are excluded from every dated row and must be reviewed separately.</p>
            @endif
            <div class="overflow-x-auto">
                <table class="w-full text-left">
                    <thead><tr><th>Date</th><th>Completed rows / gross</th><th>Saved bills / closing total</th>
                        <th>Receipts / bills receiving cash / fully settled / received</th><th>Review</th></tr></thead>
                    <tbody>
                    @foreach($shop['sales_evidence'] as $day)
                        <tr class="border-t border-gray-700">
                            <td class="py-2 pr-3">{{ $day['day'] }}</td>
                            <td>{{ $day['rows'] ?? '—' }} / {{ $money($day['amount']) }}</td>
                            <td>{{ $day['closed_bills'] ?? '—' }} / {{ $money($day['closed_amount']) }}</td>
                            <td>{{ $day['receipts'] ?? '—' }} / {{ $day['allocation_entries'] ?? '—' }} / {{ $day['fully_settled_bills'] ?? '—' }} / {{ $money($day['received']) }}
                                @if(($day['settlement_detail_status'] ?? 'Unavailable') !== 'Complete')
                                    <div class="text-amber-300">Allocation detail: {{ $day['settlement_detail_status'] ?? 'Unavailable' }}</div>
                                @endif
                            </td>
                            <td>{{ $day['status'] }}</td>
                        </tr>
                        @if(array_key_exists('verified_pra_day_close_scopes', $day))
                            <tr><td colspan="5" class="pb-3">
                                <strong>Verified PRA close scopes: {{ $day['verified_pra_day_close_scopes'] }}</strong>
                                @if($day['pra_day_close_missing']) · Missing evidence: {{ $day['pra_day_close_missing'] }} @endif
                                @foreach($day['pra_day_close'] as $scope)
                                    <div>{{ $scope['branch_id'] ? 'Branch #'.$scope['branch_id'] : 'Company-wide / unassigned' }}
                                        · {{ $scope['status'] }} · retained sales / net: {{ $scope['bill_count'] ?? '—' }} / {{ $money($scope['bill_net']) }}
                                        · saved sales / net: {{ $scope['saved_count'] ?? '—' }} / {{ $money($scope['saved_net']) }}
                                        @if($scope['reason']) · {{ $scope['reason'] }} @endif
                                    </div>
                                @endforeach
                            </td></tr>
                        @endif
                        @if(!empty($day['closing']))
                            <tr><td colspan="5" class="pb-3">Saved close ·
                                @foreach($day['closing'] as $field => $value)
                                    {{ ucfirst(str_replace('_', ' ', $field)) }} {{ $money($value) }}{{ $loop->last ? '' : ' · ' }}
                                @endforeach
                            </td></tr>
                        @endif
                        @if(($day['receipt_detail_status'] ?? 'Unavailable') !== 'Complete')
                            <tr><td colspan="5" class="pb-3 text-amber-300">Receipt drill-down: {{ $day['receipt_detail_status'] ?? 'Unavailable' }}@if(!empty($day['receipt_detail_reason'])) · {{ $day['receipt_detail_reason'] }}@endif</td></tr>
                        @endif
                        @if(!empty($day['settlement_receipts']))
                            <tr><td colspan="5" class="pb-3">
                                <details>
                                    <summary class="cursor-pointer">Receipt drill-down · {{ count($day['settlement_receipts']) }} retained receipt(s)</summary>
                                    <div class="overflow-x-auto pt-2">
                                        <table class="w-full text-left">
                                            <thead><tr><th>Receipt / time</th><th>Kind / branch</th><th>Cash</th><th>Bills receiving cash / fully settled</th><th>Outstanding after / reversal evidence</th></tr></thead>
                                            <tbody>
                                            @foreach($day['settlement_receipts'] as $receipt)
                                                <tr class="border-t border-gray-700">
                                                    <td>#{{ $receipt['receipt_id'] }} / {{ $receipt['occurred_at'] ?? '—' }}</td>
                                                    <td>{{ ucfirst($receipt['kind']) }} / {{ $receipt['branch_id'] ?? '—' }}</td>
                                                    <td>{{ $money($receipt['amount']) }}</td>
                                                    <td>{{ $receipt['allocation_entries'] ?? '—' }} / {{ $receipt['fully_settled_bills'] }}
                                                        @if(($receipt['allocation_status'] ?? 'Unavailable') !== 'Complete')
                                                            <div class="text-amber-300">Allocation: {{ $receipt['allocation_status'] }}</div>
                                                        @elseif($receipt['partial'] === true)
                                                            <div>Partial cash receipt</div>
                                                        @endif
                                                        @if(($receipt['scope_snapshot_status'] ?? 'Unavailable') === 'Complete')
                                                            <div>Open at receipt / selected: {{ $receipt['scope_snapshot']['open_bill_count'] }} / {{ $receipt['scope_snapshot']['selected_bill_count'] }}</div>
                                                            <div>Scope: {{ $receipt['scope_snapshot']['selection_mode'] }} · {{ strtoupper($receipt['scope_snapshot']['billing_scope']) }} · captured {{ $receipt['scope_snapshot']['captured_at'] }}</div>
                                                        @else
                                                            <div class="text-amber-300">Original scope: {{ $receipt['scope_snapshot_status'] ?? 'Unavailable' }} · {{ $receipt['scope_snapshot_reason'] ?? 'Not retained' }}</div>
                                                        @endif
                                                    </td>
                                                    <td>{{ $money($receipt['outstanding_after']) }} / {{ $receipt['reversal_evidence'] }}</td>
                                                </tr>
                                            @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </details>
                            </td></tr>
                        @endif
                        @if((int) ($day['receipts'] ?? 0) > 0 && ($day['rider_balance_status'] ?? 'Unavailable') !== 'Complete')
                            <tr><td colspan="5" class="pb-3 text-amber-300">Rider balance snapshots: {{ $day['rider_balance_status'] ?? 'Unavailable' }}@if(!empty($day['rider_balance_reason'])) · {{ $day['rider_balance_reason'] }}@endif</td></tr>
                        @endif
                        @if(!empty($day['rider_balance_snapshots']))
                            <tr><td colspan="5" class="pb-3">
                                <details>
                                    <summary class="cursor-pointer">Rider balance snapshots · {{ count($day['rider_balance_snapshots']) }} retained rider(s)</summary>
                                    <div class="overflow-x-auto pt-2">
                                        <table class="w-full text-left">
                                            <thead><tr><th>Rider ID</th><th>Latest receipt / time</th><th>After-balance</th><th>Scope</th></tr></thead>
                                            <tbody>
                                            @foreach($day['rider_balance_snapshots'] as $snapshot)
                                                <tr class="border-t border-gray-700">
                                                    <td>#{{ $snapshot['rider_id'] }}</td>
                                                    <td>#{{ $snapshot['receipt_id'] }} / {{ $snapshot['as_of'] }}</td>
                                                    <td>{{ $money($snapshot['outstanding_after']) }}</td>
                                                    <td>{{ $snapshot['scope'] }}</td>
                                                </tr>
                                            @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </details>
                            </td></tr>
                        @endif
                        @if((int) ($day['receipts'] ?? 0) > 0 && ($day['branch_balance_status'] ?? 'Unavailable') !== 'Complete')
                            <tr><td colspan="5" class="pb-3 text-amber-300">Branch balance: {{ $day['branch_balance_status'] ?? 'Unavailable' }} · {{ $day['branch_balance_reason'] }}</td></tr>
                        @endif
                    @endforeach
                    </tbody>
                </table>
            </div>
            @unless($detail)
                <form method="post" action="{{ route('saas.admin.live-ops.diagnose') }}">
                    @csrf
                    <label>Check
                        <select name="operation" class="bg-gray-950">
                            @foreach(['COMPANY_DIAGNOSTIC'=>'Full company report', 'COMPANY_HEALTH'=>'Company health', 'BILLING_SUMMARY'=>'Billing', 'AGENT_HEALTH'=>'Latest agent', 'PRINTER_HEALTH'=>'Print jobs', 'PRA_HEALTH'=>'PRA', 'ERROR_SUMMARY'=>'Errors', 'INVOICE_DIAGNOSTIC'=>'Exact saved invoice'] as $op => $label)
                                <option value="{{ $op }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Invoice lookup only
                        <input class="bg-gray-950" name="invoice_reference" maxlength="80" placeholder="Exact invoice number">
                    </label>
                    <input type="hidden" name="company_id" value="{{ $shop['company_id'] }}">
                    <input type="hidden" name="date_from" value="{{ $report['scope']['date_from'] }}">
                    <input type="hidden" name="date_to" value="{{ $report['scope']['date_to'] }}">
                    <button class="mt-2 rounded bg-indigo-600 px-3 py-2 text-white">Open diagnostic</button>
                </form>
            @endunless
        </details>
    @endforeach
</section>
@endif
