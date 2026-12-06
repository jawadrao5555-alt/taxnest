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
        <p>Receipts cover dated PRA panel settlements, including shop collections. A bill may appear more than once. Undated receipts are excluded. Receipts are not additional sales.</p>
        @if(!empty($report['data']['printer']['job_coverage']['truncated']))
            <p class="text-amber-300">Only part of the print history is shown. Select fewer dates.</p>
        @endif
    @foreach($shops as $shop)
        @continue(empty($shop['sales_evidence']))
        <details class="rounded border border-gray-700 p-3" @if($detail) open @endif>
            <summary class="cursor-pointer font-semibold">{{ $shop['name'] }} · {{ ($shop['issues_line'] ?? null) === 'None' ? 'No flagged issue in available records' : ($shop['issues_line'] ?? 'Business dates') }}</summary>
            @isset($shop['printer'])
                <p>Installed version {{ $shop['agent_version'] ?? '—' }} · target {{ $shop['target'] ?? '—' }}</p>
                <p>Latest agent {{ $shop['agent'] }} · last seen {{ $shop['last_seen'] ?: '—' }} · update {{ $shop['stage'] ?? '—' }} {{ $shop['update_at'] }}</p>
                <p>Printing · {{ $shop['printer'] }} · {{ $shop['printer'] === 'UNKNOWN' ? '—' : $shop['print_jobs'] }} jobs. Physical output is unverified.</p>
                <p>PRA currently {{ $shop['pra_enabled_now'] ? 'enabled' : 'disabled' }} · selected dates · {{ $shop['pra'] }}</p>
            @endisset
            <div class="overflow-x-auto">
                <table class="w-full text-left">
                    <thead><tr><th>Date</th><th>Completed rows / gross</th><th>Saved bills / closing total</th>
                        <th>Receipts / bill entries / received</th><th>Review</th></tr></thead>
                    <tbody>
                    @foreach($shop['sales_evidence'] as $day)
                        <tr class="border-t border-gray-700">
                            <td class="py-2 pr-3">{{ $day['day'] }}</td>
                            <td>{{ $day['rows'] ?? '—' }} / {{ $money($day['amount']) }}</td>
                            <td>{{ $day['closed_bills'] ?? '—' }} / {{ $money($day['closed_amount']) }}</td>
                            <td>{{ $day['receipts'] ?? '—' }} / {{ $day['bill_entries'] ?? '—' }} / {{ $money($day['received']) }}</td>
                            <td>{{ $day['status'] }}</td>
                        </tr>
                        @if(!empty($day['closing']))
                            <tr><td colspan="5" class="pb-3">Saved close ·
                                @foreach($day['closing'] as $field => $value)
                                    {{ ucfirst(str_replace('_', ' ', $field)) }} {{ $money($value) }}{{ $loop->last ? '' : ' · ' }}
                                @endforeach
                            </td></tr>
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
