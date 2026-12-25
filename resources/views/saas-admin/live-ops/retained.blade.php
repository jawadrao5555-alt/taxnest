<x-admin-layout>
    <main class="max-w-5xl mx-auto p-5 text-gray-200 space-y-4">
        <a class="underline" href="{{ route('saas.admin.live-ops') }}">Back to Live Ops</a>
        <h1 class="text-xl font-bold">Stored diagnostic #{{ $id }} · {{ $report['operation'] }}</h1>
        <p>Recorded {{ $report['recorded_at'] ?? 'time unknown' }}. This snapshot has not been refreshed.
            Null scope or coverage fields mean unknown. Result counts do not establish complete coverage.</p>
        <p>Stored payload digest comparison <strong>{{ $report['stored_payload_comparison'] }}</strong>.
            Database JSON normalization can change serialization. The redacted payload has a separate digest.</p>
        <a class="underline" href="{{ route('saas.admin.live-ops.retained',['id'=>$id,'download'=>1]) }}">Download redacted JSON</a>
        <pre class="whitespace-pre-wrap break-all text-xs">{{ json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
    </main>
</x-admin-layout>
