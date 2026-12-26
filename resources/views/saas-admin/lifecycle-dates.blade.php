@if(is_string(request('lifecycle')) && isset(\App\Services\CompanyLifecycleFilter::OPTIONS[request('lifecycle') ?? '']))
    @php $period = \App\Services\ProspectiveSubscriptionPolicy::display($term); @endphp
    <span class="block text-xs text-gray-400">
        @if(request('lifecycle') === 'unknown') Term unavailable
        @elseif(request('lifecycle') === 'suspended') Suspended
        @elseif(request('lifecycle') === 'lifetime') Lifetime
        @elseif(in_array(request('lifecycle'), ['temporary','grant'], true))
            Grant end {{ $term?->override_until?->toIso8601String() }} · date only, usage limits may apply
        @elseif(in_array(request('lifecycle'), ['trial','expired_trial'], true))
            Trial end {{ $period['trial_ends_at'] ?? $term?->trial_ends_at?->toIso8601String() ?? $term?->end_date?->toDateString() }}
        @else
            Paid end {{ $period['paid_ends_at'] ?? $term?->end_date?->toDateString() }}
            @if(!empty($period['grace_ends_at'])) · Grace end {{ $period['grace_ends_at'] }} @endif
        @endif
    </span>
@endif
