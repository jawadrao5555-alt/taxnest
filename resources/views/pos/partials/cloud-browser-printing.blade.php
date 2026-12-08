<section data-cloud-browser-print-guide class="rounded-xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-950 dark:border-sky-800 dark:bg-sky-950/30 dark:text-sky-100">
    <h2 class="font-bold">{{ __('pos.cloud_browser_print_title') }}</h2>
    <p class="mt-2">{{ __('pos.cloud_browser_print_body') }}</p>
    <ol class="mt-2 list-decimal space-y-1 pl-5">
        <li>{{ __('pos.cloud_browser_print_printer') }}</li>
        <li>{{ __('pos.cloud_browser_print_policy') }}</li>
        <li>{{ __('pos.cloud_browser_print_check') }} <a class="font-bold underline" href="{{ $browserPrintCheckUrl }}" target="_blank" rel="noopener">{{ __('pos.cloud_browser_print_sample_button') }}</a></li>
    </ol>
    <p class="mt-2 font-semibold">{{ __('pos.cloud_browser_print_limit') }}</p>
    <p class="mt-1 text-xs">{{ __('pos.cloud_browser_print_scope') }}</p>
</section>
