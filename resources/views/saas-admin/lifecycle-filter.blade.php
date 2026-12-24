<select name="lifecycle" aria-label="Subscription dates and grants" class="rounded-lg bg-gray-800 border-gray-700 text-white text-sm">
    <option value="">All lifecycle states</option>
    @foreach(\App\Services\CompanyLifecycleFilter::OPTIONS as $key => $label)
        <option value="{{ $key }}" @selected(request('lifecycle') === $key)>{{ $label }}</option>
    @endforeach
</select>
