@php
    $artworkEnvironment = \App\Services\TaxNestConnect\ReceiptBrand::workspaceEnvironment();
    $connectArtwork = isset($company) && $artworkEnvironment && \App\Services\TaxNestConnect\ReceiptBrand::workspaceEntitled($company, $artworkEnvironment);
    $connectDomains = ($collectionWorkspace ?? false) && \App\Services\TaxNestConnect\CustomDomainEnrollment::available();
@endphp
@if (($connectArtwork || $connectDomains) && isset($company)
    && \App\Services\TaxNestConnect\ConnectOwner::account(auth($panel)->user(), $company->product_type)
    && !\App\Services\TaxNestConnect\ConnectOwner::delegatedSession()
    && \App\Services\TaxNestConnect\ReceiptBrand::entitled($company))
    @if (($collectionWorkspace ?? false) && empty($currentBranchId))
        <p>Select a branch to manage its private Connect sandbox receipts.</p>
    @else
        @if ($connectArtwork)
            <p><a class="underline" href="{{ route('connect.receipt-brand.'.$panel.'.owner') }}">Review this branch’s Connect {{ $artworkEnvironment === 'sandbox' ? 'sandbox ' : '' }}receipt artwork</a></p>
        @endif
        @if ($connectDomains)
            <p><a class="underline" href="{{ route($panel.'.connect.domains.index', $currentBranchId) }}">Manage this branch’s private Connect sandbox receipt domains</a></p>
        @endif
    @endif
@endif
