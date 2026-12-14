@extends('connect-developer.workspace-layout')
@section('title', 'Connect production key review')
@section('content')
<h1>Connect production key review</h1>
@forelse($requests as $item)
    <section>
        <h2>{{ ucfirst($item->action) }} · {{ $labels[$item->service] }}</h2>
        <p>Company {{ $item->company_id }} · Branch {{ $item->branch_id }} · Generation {{ $item->generation }}</p>
        @include('connect-developer.production-pairing', ['service' => $item->service, 'pairing' => $item->pairing ?? null])
        <p>Requested by owner {{ $item->owner_id }}. Expires {{ $item->expires_at }}.</p>
        @foreach(['approve', 'decline'] as $decision)
            <form method="post" action="{{ route('connect.developer.production.admin.review', [$item->id, $decision]) }}">
                @csrf
                @foreach(['company_id', 'branch_id', 'service', 'generation', 'action'] as $field)
                    <input type="hidden" name="{{ $field }}" value="{{ $item->$field }}">
                @endforeach
                <button>{{ ucfirst($decision) }} {{ $item->action }} request</button>
            </form>
        @endforeach
    </section>
@empty
    <p>No pending production key requests.</p>
@endforelse
@if($requests->previousPageUrl())<a href="{{ $requests->previousPageUrl() }}">Previous requests</a>@endif
@if($requests->nextPageUrl())<a href="{{ $requests->nextPageUrl() }}">Next requests</a>@endif
@endsection
