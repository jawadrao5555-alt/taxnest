@if(\App\Services\PosShopCashSettlement::canReview((int) app('currentCompanyId'), auth('pos')->user())
    && \Illuminate\Support\Facades\Schema::hasColumn('pos_rider_settlements', 'receipt_key'))
    <a href="{{ route('pos.deliveries.shop-cash') }}"
       class="inline-flex items-center px-3 py-2 rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-200 text-sm font-semibold hover:bg-gray-100 dark:hover:bg-gray-700"
       title="{{ __('delivery_cash.review') }}">{{ __('delivery_cash.action') }}</a>
@endif
