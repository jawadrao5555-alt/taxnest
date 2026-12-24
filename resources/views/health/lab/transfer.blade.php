<x-health-layout>
    <section class="mx-auto max-w-4xl space-y-5 px-4 py-6 sm:px-6">
        <a class="underline" href="{{ route('health.lab') }}">Back to Lab</a>
        <h1 class="text-2xl font-bold">Historical transfer rehearsal</h1>
        <p><strong>QA only.</strong> Use fictional data. This cannot cut over a live lab, change native balances or dispatch IMS invoices.</p>
        @if($error !== null)
            <p role="alert" class="rounded-lg border border-red-600 p-3">{{ $error }}</p>
        @endif
        @if($result !== null)
            <section class="space-y-2 rounded-xl border p-4" aria-label="Transfer result">
                <h2 class="text-lg font-semibold" data-transfer-status="{{ $result['status'] }}">
                    {{ [
                        'catalogue_created' => 'One inactive catalogue test created in rehearsal',
                        'catalogue_replayed' => 'Original inactive test verified. No duplicate created.',
                        'valid_preview' => 'Preview ready for review',
                        'blocked' => 'Batch blocked, no changes made',
                        'staged' => 'Batch staged in QA',
                        'already_applied' => 'This batch was already staged',
                        'financial_totals_match' => 'Invoice balances reconcile',
                        'unreconciled' => 'Invoice balances do not yet reconcile',
                    ][$result['status']] }}
                </h2>
                @isset($result['intent'])
                    <form method="post" action="{{ route('health.lab.transfer.catalogue') }}">
                        @csrf
                        <input type="hidden" name="intent" value="{{ $result['intent'] }}">
                        <label><input type="checkbox" required name="confirm_inactive" value="1"> I checked this fictional staged test and price for the company-wide catalogue.</label>
                        <button type="submit" class="underline">Create one inactive test in rehearsal</button>
                    </form>
                @endisset
                @isset($result['source_records'])
                    <p>Source records: {{ $result['source_records'] }}</p>
                    <p>Insert: {{ $result['planned']['insert'] }} · Update: {{ $result['planned']['update'] }} · Unchanged: {{ $result['planned']['unchanged'] }}</p>
                @endisset
                @isset($result['batch_total_paisa'])
                    <p>Batch total: {{ $result['batch_total_paisa'] }} paisa</p>
                @endisset
                @if(!empty($result['issues']))
                    <ul class="list-disc ps-5">
                        @foreach(array_slice($result['issues'], 0, 50) as $issue)
                            <li>{{ $issue['record'] === null ? 'Batch' : 'Record '.$issue['record'] }}: <code>{{ $issue['code'] }}</code></li>
                        @endforeach
                    </ul>
                    @if(count($result['issues']) > 50)
                        <p>{{ count($result['issues']) - 50 }} additional issues. Narrow the extract to review the rest.</p>
                    @endif
                @endif
                @if(!empty($result['patient_mrn_review']))
                    <h3 class="font-semibold">Patient MRNs to review</h3>
                    <p>Confirm patient identities and correct these source records before planning a native import.</p>
                    <ul class="list-disc ps-5">
                        @foreach(array_slice($result['patient_mrn_review'], 0, 50, true) as $record => $code)
                            <li>Record {{ $record }}: {{ $code === 'existing_erp_mrn' ? 'MRN already used in this company' : 'MRN exceeds the ERP length limit' }}</li>
                        @endforeach
                    </ul>
                    @if(count($result['patient_mrn_review']) > 50)
                        <p>{{ count($result['patient_mrn_review']) - 50 }} additional patient records require review.</p>
                    @endif
                @endif
                @isset($result['dataset_counts'])
                    <dl>
                        @foreach($result['dataset_counts'] as $name => $count)
                            <div class="flex justify-between gap-4"><dt>{{ ucfirst($name) }}</dt><dd>{{ $count }}</dd></div>
                        @endforeach
                    </dl>
                    <p>Invoice balance mismatches: {{ $result['invoice_balance_mismatches'] }}</p>
                    <p>Invoices: {{ $result['totals_paisa']['invoices'] }} · Payments: {{ $result['totals_paisa']['payments'] }} · Outstanding: {{ $result['totals_paisa']['balances'] }} paisa</p>
                    <p>Reconciliation does not approve cutover.</p>
                @endisset
            </section>
        @endif

        <form method="POST" action="{{ route('health.lab.transfer.submit') }}" enctype="multipart/form-data" class="space-y-4 rounded-xl border p-4">
            @csrf
            <div class="grid gap-4 sm:grid-cols-2">
                <label class="block">QA branch
                    <select required name="branch" class="mt-1 block w-full rounded">
                        <option value="">Choose branch</option>
                        @foreach($branches as $branch)
                            <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">Source code
                    <input required name="source" maxlength="96" placeholder="qa-old-system" class="mt-1 block w-full rounded">
                </label>
            </div>
            <p class="text-sm">Reconcile uses only the branch and source code above. Preview and Apply also require the extract details below.</p>
            <div class="grid gap-4 sm:grid-cols-2">
                <label class="block">Dataset
                    <select name="dataset" class="mt-1 block w-full rounded">
                        @foreach($datasets as $dataset)
                            <option value="{{ $dataset }}">{{ ucfirst($dataset) }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">Delimiter
                    <select name="delimiter" class="mt-1 block w-full rounded">
                        <option value="comma">Comma (CSV)</option>
                        <option value="tab">Tab (spreadsheet paste)</option>
                        <option value="semicolon">Semicolon</option>
                    </select>
                </label>
                <label class="block">Authorization reference
                    <input name="authorization" maxlength="96" class="mt-1 block w-full rounded">
                </label>
                <label class="block">Independent record count
                    <input name="expected_records" type="number" min="1" max="5000" class="mt-1 block w-full rounded">
                </label>
                <label class="block">Independent total (paisa, financial datasets only)
                    <input name="expected_total_paisa" type="number" min="0" class="mt-1 block w-full rounded">
                </label>
            </div>
            <label class="block">Upload one UTF-8 file
                <input type="file" name="extract" accept=".csv,.tsv,.txt,text/csv,text/tab-separated-values" class="mt-1 block w-full">
            </label>
            <label class="block">Or paste a fictional CSV/TSV extract
                <textarea name="paste" rows="4" class="mt-1 block w-full rounded" spellcheck="false" autocomplete="off"></textarea>
            </label>
            <label class="block">Optional mapping (canonical=source header, one per line)
                <textarea name="mapping" rows="3" class="mt-1 block w-full rounded" spellcheck="false"></textarea>
            </label>
            <p class="text-sm">For Apply, re-enter the exact same extract and settings after a successful preview. The extract is not kept in the page or session.</p>
            <label class="flex items-center gap-2">
                <input type="checkbox" name="approved" value="1"> I reviewed and authorize this exact fictional QA batch.
            </label>
            <div class="flex flex-wrap gap-2">
                <button type="submit" name="action" value="preview" class="rounded bg-teal-700 px-4 py-2 text-white">Preview</button>
                <button type="submit" name="action" value="apply" class="rounded border px-4 py-2">Apply to QA staging</button>
                <button type="submit" name="action" value="reconcile" class="rounded border px-4 py-2">Reconcile</button>
            </div>
        </form>
    </section>
</x-health-layout>
