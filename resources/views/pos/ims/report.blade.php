@extends('pos.di-sandbox.layout')
@section('title', 'Match FBR Live report')
@section('content')
<p><a href="{{ route('pos.tax-integrations.ims') }}">Back to IMS</a> · {{ $company->name }} · Production</p>
@isset($results)
<section class="card">
    <h2>Exact matches ({{ count($ids) }} of {{ count($results) }})</h2>
    <p>Nothing has changed yet. Check the invoice numbers and amounts against the Live report. The balance uses the amount sent to IMS, excluding the separate POS fee.</p>
    <div class="scroll"><table>
        <thead><tr><th>Invoice / USIN</th><th>POS / Date</th><th>IMS balance</th><th>Result</th></tr></thead>
        <tbody>
        @foreach($results as $i => $result)
            <tr>
                <td>{{ $result['number'] }}<br>{{ $result['usin'] }}</td>
                <td>{{ $rows[$i]['pos_id'] }}<br>{{ $rows[$i]['invoice_date'] }}</td>
                <td>{{ $rows[$i]['total_amount'] }}</td>
                <td>
                    @if($result['status']==='match')
                        <a href="{{ route('pos.tax-integrations.ims.show',$result['id']) }}">Exact match</a> · will update
                    @elseif($result['status']==='already')
                        Already accepted · unchanged
                    @elseif($result['status']==='unmatched')
                        No matching production number · unchanged
                    @else
                        Duplicate, different details or ineligible status · review separately
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    @if(count($ids))
        <form method="post" action="{{ route('pos.tax-integrations.ims.report.apply') }}">
            @csrf
            <input type="hidden" name="ticket" value="{{ $ticket }}">
            <label><input type="checkbox" name="confirm_live" value="1" required>
                I checked these matches against this company's original eFBR Live report. Record my confirmation as portal evidence.</label>
            <p>The preview expires in 15 minutes. No invoice will be sent or printed.</p>
            <button type="submit">Confirm matching invoices ({{ count($ids) }})</button>
        </form>
    @endif
    <p><a href="{{ route('pos.tax-integrations.ims.report') }}">Discard preview and start again</a></p>
</section>
@else
<div class="columns">
<section class="card">
    <h2>Check multiple invoices</h2>
    <p>Open the company's eFBR IMS report in <strong>Live</strong> mode. Copy the invoice table with its headings, or save it as UTF-8 CSV or TSV. Omit buyer NTN and CNIC columns if possible.</p>
    <p>Use up to 250 rows and 512 KiB per batch. Save Excel sheets as CSV first. Keep invoice numbers as text and dates as YYYY-MM-DD.</p>
    <form method="post" enctype="multipart/form-data" action="{{ route('pos.tax-integrations.ims.report.preview') }}">
        @csrf
        <label for="report">Paste the table including headings</label>
        <textarea rows="7" name="report" id="report" autocomplete="off" spellcheck="false"></textarea>
        <label for="report_file">Or choose a CSV or TSV file</label>
        <input type="file" id="report_file" name="report_file" accept=".csv,.tsv,.txt">
        <p>Preview only compares existing records. You can confirm exact matches on the next screen. This records your portal check. It sends nothing to FBR.</p>
        <button type="submit">Preview matches</button>
    </form>
</section>
<section class="card">
    <h2>Awaiting central confirmation ({{ $pending->total() }})</h2>
    <p>Local IMS has issued these numbers. They may already appear on the portal. Do not submit them again.</p>
    <ul>
    @forelse($pending as $record)
        <li><a href="{{ route('pos.tax-integrations.ims.show',$record->id) }}">{{ $record->fiscal_number }}</a> · {{ $record->attempted_at?->format('Y-m-d') }}</li>
    @empty
        <li>No locally accepted production invoices are waiting.</li>
    @endforelse
    </ul>
    @if($pending->previousPageUrl())<a href="{{ $pending->previousPageUrl() }}">Previous</a>@endif
    @if($pending->nextPageUrl())<a href="{{ $pending->nextPageUrl() }}">Next</a>@endif
</section>
</div>
@endisset
@endsection
