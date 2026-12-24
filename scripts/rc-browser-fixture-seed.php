<?php
declare(strict_types=1);

use App\Models\AdminUser;
use App\Models\AppUpdate;
use App\Models\Company;
use App\Models\HotelRoom;
use App\Models\PricingPlan;
use App\Models\RestaurantFloor;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\RestaurantTable;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Services\HealthModuleService;
use App\Services\PosFeatureService;
use App\Services\PosServiceWorkflowProfiles;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$fail = static function (string $message): never {
    fwrite(STDERR, "RC BROWSER FIXTURE REFUSED: {$message}\n");
    exit(2);
};
$fixturePath = (string) getenv('RC_BROWSER_FIXTURE_OUT');
$socket = (string) getenv('DB_SOCKET');
if (PHP_SAPI !== 'cli' || getenv('RC_BROWSER_FIXTURE_FRESH') !== '1') {
    $fail('fresh reset acknowledgement is required.');
}
if (!preg_match('#^/tmp/taxnest-rc-browser-[0-9]+(?:-[A-Za-z0-9_.-]+)?/safe-runtime/browser-state/fixture\.json$#', $fixturePath)
    || !preg_match('#^/tmp/taxnest-rc-mariadb-browser-[0-9]+/run/mariadb\.sock$#', $socket)
    || is_link($fixturePath) || is_link($fixturePath.'.tmp')
    || @filetype($socket) !== 'socket' || is_link($socket)) {
    $fail('exact isolated fixture target and MariaDB socket are required.');
}
if (DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'taxnest_rc_browser'
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || config('database.connections.mysql.unix_socket') !== $socket) {
    $fail('connection is outside the browser-lab allowlist.');
}
foreach (['companies', 'users', 'admin_users', 'branches', 'hotel_rooms', 'pos_service_work_orders', 'health_patients', 'invoices', 'invoice_items', 'school_fee_receipts', 'school_fee_heads', 'hospital_invoices', 'hospital_payments', 'hospital_day_closes', 'website_clients', 'subscriptions', 'subscription_invoices'] as $table) {
    if (!Schema::hasTable($table)) {
        $fail("required migrated table is absent: {$table}");
    }
}
$announcementSource = resource_path('whats-new/return-elaan-fbr.png');
$announcementDestination = storage_path('app/public/app-updates/return-elaan-fbr.png');
if (!is_file($announcementSource)) {
    $fail('repository-owned FBR announcement image is absent.');
}
if (!is_file($announcementDestination)) {
    try {
        File::ensureDirectoryExists(dirname($announcementDestination));
        if (!File::copy($announcementSource, $announcementDestination)) {
            $fail('could not materialize the synthetic FBR announcement image.');
        }
    } catch (Throwable $e) {
        $fail('could not materialize the synthetic FBR announcement image.');
    }
}
if (!is_file($announcementDestination) || hash_file('sha256', $announcementSource) !== hash_file('sha256', $announcementDestination)) {
    $fail('synthetic FBR announcement image does not match the repository asset.');
}
if (Company::withoutGlobalScopes()->where('email', 'like', '%@rc-browser.invalid')->exists()
    || User::withoutGlobalScopes()->where('email', 'like', '%@rc-browser.invalid')->exists()) {
    $fail('fresh browser database already contains a synthetic fixture.');
}

$password = 'RcBrowser!'.bin2hex(random_bytes(18));
$now = now();
$company = static function (string $name, string $email, string $ntn, string $product, array $attributes = []): Company {
    return Company::withoutGlobalScopes()->create(array_merge([
        'name' => $name, 'email' => $email, 'ntn' => $ntn, 'phone' => '00000000000',
        'status' => 'approved', 'company_status' => 'active', 'product_type' => $product, 'default_language' => 'en',
        'is_internal_account' => true,
    ], $attributes));
};
$user = static function (Company $company, string $name, string $email, string $role, string $posRole = '', ?array $customAccess = null, ?string $healthRole = null) use ($password): User {
    $attributes = [
        'name' => $name, 'email' => $email, 'password' => Hash::make($password),
        'company_id' => $company->id, 'product_type' => $company->product_type,
        'role' => $role, 'pos_role' => $posRole ?: null, 'health_role' => $healthRole,
        'is_active' => true, 'language' => 'en',
    ];
    if ($customAccess !== null) {
        $attributes['pos_custom_access'] = json_encode($customAccess, JSON_THROW_ON_ERROR);
    }
    return User::withoutGlobalScopes()->create($attributes);
};

$hotelFlags = PosFeatureService::defaultsForCategory('hotel');
$hotelFlags['kitchen'] = true;
$hotelFlags['kot'] = true;
$hotelFlags['tables'] = true;
$hotel = $company('Synthetic RC Hotel', 'hotel-company@rc-browser.invalid', 'RCBROWSER001', 'pos', [
    'business_category' => 'hotel', 'pos_type' => 'hotel', 'feature_flags' => $hotelFlags,
    'restaurant_mode' => true, 'pos_integration_mode' => 'pra', 'pos_setup_completed' => true,
    'pos_tax_rate_cash' => 0, 'pos_tax_rate_card' => 0,
]);
$hotelBranch = DB::table('branches')->insertGetId([
    'company_id' => $hotel->id, 'name' => 'Synthetic Main Hotel Branch',
    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
]);
HotelRoom::withoutGlobalScopes()->create([
    'company_id' => $hotel->id, 'branch_id' => $hotelBranch, 'room_number' => 'RC-101',
    'room_type' => 'Synthetic Deluxe', 'capacity' => 2, 'rate_amount' => 5000,
    'rate_unit' => 'NGT', 'housekeeping' => 'clean', 'is_active' => true,
]);
foreach (['RC-201', 'RC-202'] as $number) {
    HotelRoom::withoutGlobalScopes()->create([
        'company_id' => $hotel->id, 'branch_id' => $hotelBranch, 'room_number' => $number,
        'room_type' => 'Synthetic Simple Desk', 'capacity' => 2, 'rate_amount' => 5000,
        'rate_unit' => 'NGT', 'housekeeping' => 'clean', 'is_active' => true,
    ]);
}
foreach ([
    'RC-INACTIVE' => ['is_active' => false],
    'RC-OUT' => ['service_state' => HotelRoom::SERVICE_OUT],
    'RC-DIRTY' => ['housekeeping' => HotelRoom::HK_DIRTY],
] as $number => $state) {
    HotelRoom::withoutGlobalScopes()->create(array_merge([
        'company_id' => $hotel->id, 'branch_id' => $hotelBranch, 'room_number' => $number,
        'room_type' => 'Synthetic Blocked Room', 'capacity' => 2, 'rate_amount' => 5000,
        'rate_unit' => 'NGT', 'housekeeping' => HotelRoom::HK_CLEAN,
        'service_state' => HotelRoom::SERVICE_IN, 'is_active' => true,
    ], $state));
}
$settingsHotel = $company('Synthetic Rooms Only Settings', 'settings-hotel@rc-browser.invalid', 'RCBROWSERSETTINGS', 'pos', [
    'business_category' => 'hotel', 'pos_type' => 'hotel',
    'feature_flags' => PosFeatureService::defaultsForCategory('hotel'),
    'restaurant_mode' => false, 'pos_integration_mode' => 'pra', 'pos_setup_completed' => true,
    'pos_theme' => 'blue', 'pos_tax_rate_cash' => 0, 'pos_tax_rate_card' => 0,
]);
$settingsOwner = $user($settingsHotel, 'Synthetic Hotel Settings Owner', 'hotel-settings@rc-browser.invalid', 'company_admin', 'pos_admin');
$waShop = $company('Synthetic WhatsApp Auto Send', 'wa-auto-company@rc-browser.invalid', 'RCBROWSERWA', 'pos', [
    'business_category' => 'restaurant', 'pos_type' => 'restaurant', 'pos_setup_completed' => true,
    'feature_flags' => PosFeatureService::defaultsForCategory('restaurant'), 'pos_whatsapp_bill_enabled' => true,
]);
$waShop->forceFill(['wa_api_enabled' => true, 'wa_phone_number_id' => '123456789',
    'wa_api_token' => \Illuminate\Support\Facades\Crypt::encryptString('synthetic-api-token'),
    'wa_template_name' => 'invoice_notification', 'wa_app_secret' => 'synthetic-app-secret', 'wa_attach_pdf' => true])->save();
$waOwner = $user($waShop, 'Synthetic WhatsApp Owner', 'wa-auto-owner@rc-browser.invalid', 'company_admin', 'pos_admin');
// Mixed fulfillment uses its own fictional company, products, customer and tables.
$mixedShop = $company('Synthetic Mixed Service', 'mixed-company@rc-browser.invalid', 'RCBROWSERMIXED', 'pos', [
    'business_category' => 'restaurant', 'pos_type' => 'restaurant', 'restaurant_mode' => true,
    'feature_flags' => array_merge(PosFeatureService::defaultsForCategory('restaurant'), ['inventory' => false, 'delivery' => true, 'customer_profile' => true]),
    'inventory_enabled' => false, 'pos_setup_completed' => true, 'table_click_direct_open' => true,
    'pos_guided_flow_enabled' => false, 'pos_tax_rate_cash' => 0, 'pos_tax_rate_card' => 0,
    'pra_reporting_enabled' => false, 'pos_cash_received_enabled' => true,
]);
$mixedOwner = $user($mixedShop, 'Synthetic Mixed Owner', 'mixed-owner@rc-browser.invalid', 'company_admin', 'pos_admin');
$mixedPlan = \App\Models\PricingPlan::create(['name' => 'Synthetic Mixed Plan', 'product_type' => 'pos', 'invoice_limit' => 100, 'price' => 100, 'is_trial' => false, 'restaurant_enabled' => true, 'riders_enabled' => true]);
\App\Models\Subscription::create(['company_id' => $mixedShop->id, 'pricing_plan_id' => $mixedPlan->id, 'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDays(30)->toDateString(), 'active' => true]);
$mixedProduct = \App\Models\PosProduct::forceCreate(['company_id' => $mixedShop->id, 'name' => 'Synthetic mixed pizza', 'price' => 100, 'is_active' => true, 'is_tax_exempt' => false]);
$mixedCustomer = \App\Models\PosCustomer::create(['company_id' => $mixedShop->id, 'name' => 'Synthetic mixed guest', 'phone' => '03000000888', 'address' => 'Synthetic mixed delivery lane', 'type' => 'unregistered']);
// Historical mixed snapshots must stay readable even though new carts use one order type.
foreach (['local', 'pra'] as $mode) {
    for ($i = 0; $i < 2; $i++) {
        $txn = DB::table('pos_transactions')->insertGetId([
            'company_id' => $mixedShop->id, 'created_by' => $mixedOwner->id,
            'invoice_number' => 'RC-MIXED-HISTORY-'.$mode.'-'.$i,
            'business_date' => \App\Services\PosBusinessDay::current($mixedShop->id),
            'status' => 'completed', 'invoice_mode' => $mode,
            'pra_status' => $mode === 'local' ? 'local' : null,
            'order_type' => 'delivery', 'has_delivery_items' => true,
            'rider_collection_amount' => 100, 'subtotal' => 100, 'tax_amount' => 0,
            'total_amount' => 100, 'payment_method' => 'cash',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('pos_transaction_items')->insert([
            'transaction_id' => $txn, 'item_type' => 'product', 'item_id' => $mixedProduct->id,
            'item_name' => 'Synthetic historical delivery line', 'quantity' => 1,
            'unit_price' => 100, 'subtotal' => 100, 'tax_amount' => 0,
            'fulfillment' => 'delivery', 'skip_kitchen' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
$mixedFloor = RestaurantFloor::create(['company_id' => $mixedShop->id, 'name' => 'Mixed floor', 'is_active' => true]);
$mixedTables = [];
foreach ([1366, 390] as $width) foreach (['counter', 'rider'] as $mode) {
    $number = 'MX'.$width.($mode === 'counter' ? 'C' : 'R');
    $table = RestaurantTable::create(['company_id' => $mixedShop->id, 'floor_id' => $mixedFloor->id, 'table_number' => $number, 'seats' => 4, 'status' => 'available', 'is_active' => true]);
    $mixedTables[$width][$mode] = ['id' => $table->id, 'number' => $number];
}

$tableShop = $company('Synthetic Table Order Recovery', 'table-orders-company@rc-browser.invalid', 'RCBROWSERTABLES', 'pos', [
    'business_category' => 'restaurant', 'pos_type' => 'restaurant',
    'feature_flags' => PosFeatureService::defaultsForCategory('restaurant'),
    'restaurant_mode' => true, 'pos_integration_mode' => 'pra', 'pos_setup_completed' => true,
    'table_click_direct_open' => true, 'pos_guided_flow_enabled' => false,
    'pos_tax_rate_cash' => 0, 'pos_tax_rate_card' => 0,
]);
// The real invoice-store route enforces subscription quota even for internal fixtures.
// Give only this synthetic shop a normal, active, bounded package; do not bypass the gate.
$addressProofPlan = \App\Models\PricingPlan::create([
    'name' => 'Synthetic delivery address proof', 'product_type' => 'pos',
    'invoice_limit' => 100, 'price' => 100, 'is_trial' => false,
]);
\App\Models\Subscription::create([
    'company_id' => $tableShop->id, 'pricing_plan_id' => $addressProofPlan->id,
    'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDays(30)->toDateString(),
    'active' => true,
]);
$tableCashier = $user($tableShop, 'Synthetic Table Cashier', 'table-orders@rc-browser.invalid', 'user', 'pos_cashier');
$tableWaiter = $user($tableShop, 'Synthetic Table Waiter', 'table-waiter@rc-browser.invalid', 'user', 'pos_waiter');
// Historical receipt fixture belongs to an already-closed trading day; it
// must not create an unrelated pending-day popup in later table journeys.
DB::table('pos_day_close_reports')->insert([
    'company_id' => $tableShop->id, 'report_date' => '2024-01-02',
    'report_number' => 'RC-HISTORICAL-CLOSED', 'created_at' => $now, 'updated_at' => $now,
]);
// Use server-backed rows for the reprint filter proof. A startup/background
// refresh must return the SAME evidence, not overwrite an injected JS-only list.
foreach ([
    ['RC-HISTORICAL-REPRINT', 'Synthetic historical date proof', 'delivery', 'cash'],
    ['RC-HISTORICAL-REPRINT-CARD', 'QA card delivery', 'delivery', 'debit_card'],
    ['RC-HISTORICAL-REPRINT-TAKE', 'QA card takeaway', 'takeaway', 'card'],
] as [$serial, $customerName, $orderType, $paymentMethod]) {
    DB::table('pos_transactions')->insert([
        'company_id' => $tableShop->id, 'created_by' => $tableCashier->id,
        'invoice_number' => $serial, 'business_date' => '2024-01-02',
        'status' => 'completed', 'invoice_mode' => 'local', 'pra_status' => 'local',
        'customer_name' => $customerName, 'payment_method' => $paymentMethod,
        'order_type' => $orderType,
        'subtotal' => 100, 'tax_rate' => 0, 'tax_amount' => 0, 'total_amount' => 100,
        'created_at' => '2024-01-02 12:00:00', 'updated_at' => '2024-01-02 12:00:00',
    ]);
}

$tableFloor = RestaurantFloor::create(['company_id' => $tableShop->id, 'name' => 'Synthetic Table Floor', 'is_active' => true]);
$tableCases = [];
$handoffCases = [];
$tableOwner = $user($tableShop, 'Synthetic Table Owner', 'table-owner@rc-browser.invalid', 'company_admin', 'pos_admin');
$riderLiveToken = 'rider-realtime-fixture-' . \Illuminate\Support\Str::random(32);
$riderLive = \App\Models\PosRider::create(['company_id' => $tableShop->id, 'name' => 'Synthetic Live Rider',
    'is_active' => true, 'on_duty' => true, 'duty_started_at' => $now, 'app_token' => hash('sha256', $riderLiveToken),
    'last_lat' => 31.51, 'last_lng' => 74.31, 'last_located_at' => $now->copy()->subSeconds(30)]);
$riderLiveToken = $riderLive->id . '|' . $riderLiveToken;
$riderLive->update(['app_token' => hash('sha256', $riderLiveToken)]);
$tableManager = $user($tableShop, 'Synthetic Transfer Manager', 'table-manager@rc-browser.invalid', 'user', 'pos_manager');
// Separate fictional companies keep read-only phone-search proof independent of
// transactional table/rider journeys and exercise the real company-scoped routes.
// Independent opt-in auto-KOT fixture: selection cancellation must never post an order.
$b03Shop=$company('Synthetic B03 auto KOT','b03-auto-company@rc-browser.invalid','RCBROWSERB03','pos',[
    'business_category'=>'restaurant','pos_type'=>'restaurant','restaurant_mode'=>true,
    'feature_flags'=>PosFeatureService::defaultsForCategory('restaurant'),'pos_integration_mode'=>'pra',
    'pos_setup_completed'=>true,'pos_guided_flow_enabled'=>false,'dine_in_auto_kot'=>true,
    'pos_tax_rate_cash'=>0,'pos_tax_rate_card'=>0,
]);
$b03Owner=$user($b03Shop,'Synthetic B03 owner','b03-owner@rc-browser.invalid','company_admin','pos_admin');
$b03Product=\App\Models\PosProduct::forceCreate(['company_id'=>$b03Shop->id,'name'=>'Synthetic B03 draft meal','price'=>100,'is_active'=>true,'is_tax_exempt'=>false]);
$b03Floor=RestaurantFloor::create(['company_id'=>$b03Shop->id,'name'=>'Synthetic B03 floor','is_active'=>true]);
$b03Table=RestaurantTable::create(['company_id'=>$b03Shop->id,'floor_id'=>$b03Floor->id,'table_number'=>'B03-1','seats'=>4,'status'=>'available','is_active'=>true]);

// Isolated note visibility journey: no real sale, printer or fiscal submission.
$kotNoteShop=$company('Synthetic KOT Notes','kot-note-company@rc-browser.invalid','RCBROWSERNOTES','pos',[
    'business_category'=>'restaurant','pos_type'=>'restaurant','restaurant_mode'=>true,
    'feature_flags'=>PosFeatureService::defaultsForCategory('restaurant'),'pos_setup_completed'=>true,
    'pos_guided_flow_enabled'=>false,'kot_show_kitchen_notes'=>false,
]);
// Accommodation permits a Customize-granted cashier to use kitchen settings
// while HotelSettingsProfile keeps the receipt designer admin-only.
$kotLimitedShop=$company('Synthetic Hotel Kitchen','kot-limited-company@rc-browser.invalid','RCBROWSERKOTLIMIT','pos',[
    'business_category'=>'hotel','pos_type'=>'hotel','restaurant_mode'=>true,
    'feature_flags'=>array_replace(PosFeatureService::defaultsForCategory('hotel'), ['kitchen'=>true,'kot'=>true,'tables'=>true]),
    'pos_integration_mode'=>'pra','pos_setup_completed'=>true,'pos_guided_flow_enabled'=>false,
    'kot_show_kitchen_notes'=>false,
]);
$kotLimitedUser=$user($kotLimitedShop,'Synthetic Hotel Kitchen Staff','kot-limited@rc-browser.invalid','staff','pos_cashier');
// pos_custom_access intentionally cannot be mass assigned. Persist this
// synthetic user's explicit grant and check the effective role after reload.
$kotLimitedUser->pos_custom_access = json_encode(['dashboard','customize'], JSON_THROW_ON_ERROR);
$kotLimitedUser->saveOrFail();
$kotLimitedUser->refresh();
if ($kotLimitedUser->posCustomAllows('customize') !== true || $kotLimitedUser->isPosAdmin()
    || !\App\Services\HotelSettingsProfile::isAccommodation($kotLimitedShop)) {
    throw new RuntimeException('Invalid limited kitchen fixture permissions');
}
$kotNoteOwner=$user($kotNoteShop,'Synthetic Notes Owner','kot-note-owner@rc-browser.invalid','company_admin','pos_admin');
$kotNoteOrder=RestaurantOrder::create(['company_id'=>$kotNoteShop->id,'order_number'=>'SYNTHETIC-NOTES',
    'order_type'=>'takeaway','status'=>'held','created_by'=>$kotNoteOwner->id,'kitchen_notes'=>'Pack separately',
    'subtotal'=>100,'tax_amount'=>0,'discount_amount'=>0,'total_amount'=>100]);
$kotNoteOrder->items()->create(['item_type'=>'manual','item_name'=>'Synthetic Meal','quantity'=>1,'unit_price'=>100,'subtotal'=>100]);

// Keep both viewport runs on the same synthetic trading day, even when
// the suite crosses midnight or the default 06:00 cutoff. Leave real clocks,
// production defaults and the separate rollover tests unchanged.
$contactSeedAt = now(config('app.timezone'));
$contactCutoffFor = require __DIR__.'/lib/contact-fixture-cutoff.php';
$contactCutoff = $contactCutoffFor($contactSeedAt);
$contactShop = $company('Synthetic Contact Search', 'contact-company@rc-browser.invalid', 'RCBROWSERCONTACT', 'pos', [
    'pos_business_day_cutoff' => $contactCutoff,
    'business_category' => 'restaurant', 'pos_type' => 'restaurant', 'restaurant_mode' => true,
    'feature_flags' => PosFeatureService::defaultsForCategory('restaurant'),
    'pos_integration_mode' => 'pra', 'pos_setup_completed' => true, 'pos_guided_flow_enabled' => false,
    'pos_tax_rate_cash' => 0, 'pos_tax_rate_card' => 0,
]);
$contactOwner = $user($contactShop, 'Synthetic Contact Owner', 'contact-owner@rc-browser.invalid', 'company_admin', 'pos_admin');
$contactForeign = $company('Synthetic Foreign Contact', 'foreign-contact@rc-browser.invalid', 'RCBROWSERCONTACTX', 'pos');
$contactDay = \App\Services\PosBusinessDay::current($contactShop->id);
// Exercise the actual resolver across the browser acceptance window.
if (\App\Services\PosBusinessDay::cutoffFor($contactShop->id) !== $contactCutoff
    || \App\Services\PosBusinessDay::forMoment($contactShop->id, $contactSeedAt->copy()->addHours(4)) !== $contactDay) {
    throw new RuntimeException('Contact fixture changes trading day during browser acceptance');
}
$contactOldDay = \Illuminate\Support\Carbon::parse($contactDay)->subDays(2)->toDateString();
// This historical fixture is already closed; retain the real pending-day guard.
\App\Models\PosDayCloseReport::forceCreate([
    'company_id' => $contactShop->id, 'branch_id' => 0, 'report_date' => $contactOldDay,
    'business_date' => $contactOldDay, 'report_number' => 'RC-CONTACT-CLOSED', 'closed_by' => $contactOwner->id,
]);
$contactCases = [
    ['RC-CONTACT-A', 'Synthetic Contact A', '0300-123 4567', $contactDay, $contactShop->id],
    ['RC-CONTACT-B', 'Synthetic Contact B', '0311 987-6543', $contactDay, $contactShop->id],
    ['RC-CONTACT-OLD', 'Synthetic Contact Old', '0300 123-4567', $contactOldDay, $contactShop->id],
    ['RC-CONTACT-FOREIGN', 'Synthetic Foreign Contact Bill', '0300-123 4567', $contactDay, $contactForeign->id],
];
foreach ($contactCases as [$number, $name, $phone, $day, $companyId]) {
    \App\Models\PosTransaction::forceCreate([
        'company_id' => $companyId, 'invoice_number' => $number, 'customer_name' => $name, 'customer_phone' => $phone,
        'delivery_address' => 'Synthetic Garden Road', 'business_date' => $day,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => $companyId === $contactShop->id ? $contactOwner->id : null,
        'order_type' => 'delivery', 'status' => 'completed', 'invoice_mode' => 'pra', 'pra_status' => 'failed',
        'payment_method' => 'cash', 'subtotal' => 100, 'total_amount' => 100, 'tax_rate' => 0, 'tax_amount' => 0,
    ]);
}
$printEvidenceShop = $company('Synthetic Print Evidence', 'print-evidence@rc-browser.invalid', 'RCBROWSERPRINT', 'pos', [
    'business_category' => 'restaurant', 'pos_type' => 'restaurant', 'restaurant_mode' => true,
    'feature_flags' => PosFeatureService::defaultsForCategory('restaurant'), 'pos_integration_mode' => 'pra', 'pos_setup_completed' => true,
]);
$printEvidenceOwner = $user($printEvidenceShop, 'Synthetic Print Owner', 'print-evidence-owner@rc-browser.invalid', 'company_admin', 'pos_admin');
\App\Models\PosPrintJob::forceCreate(['company_id' => $printEvidenceShop->id, 'type' => 'proof',
    'target_printer' => 'Synthetic delayed queue', 'status' => 'pending', 'created_at' => $now->copy()->subHours(3)]);
\App\Models\PosPrintJob::forceCreate(['company_id' => $printEvidenceShop->id, 'type' => 'proof',
    'target_printer' => 'Synthetic no-document queue', 'status' => 'done', 'result_outcome' => 'no_document',
    'no_document_reason' => 'station_has_no_eligible_lines', 'result_received_at' => $now]);
\App\Models\PosPrintJob::forceCreate(['company_id' => $printEvidenceShop->id, 'type' => 'proof',
    'target_printer' => 'Synthetic Windows queue', 'status' => 'done', 'result_outcome' => 'spool_accepted', 'result_received_at' => $now]);
foreach (['held', 'preparing', 'ready'] as $index => $status) {
    $table = RestaurantTable::create([
        'company_id' => $tableShop->id, 'floor_id' => $tableFloor->id,
        'table_number' => 'RC-'.($index + 1), 'seats' => 4, 'status' => 'occupied',
        'occupied_since' => $now, 'is_active' => true,
    ]);
    $order = RestaurantOrder::create([
        'company_id' => $tableShop->id, 'table_id' => $table->id,
        'order_number' => 'RC-TABLE-'.($index + 1), 'order_type' => 'dine_in',
        'source' => 'waiter', 'status' => $status, 'created_by' => $tableWaiter->id,
        'subtotal' => 500, 'total_amount' => 500,
    ]);
    RestaurantOrderItem::create([
        'order_id' => $order->id, 'item_type' => 'manual', 'item_name' => 'Synthetic '.$status.' dish',
        'quantity' => 1, 'unit_price' => 500, 'subtotal' => 500,
    ]);
    $tableCases[] = ['tableId' => $table->id, 'number' => $table->table_number,
        'orderId' => $order->id, 'itemName' => 'Synthetic '.$status.' dish', 'status' => $status];
}
foreach (['desktop', 'mobile'] as $viewport) {
    $table = RestaurantTable::create(['company_id' => $tableShop->id, 'floor_id' => $tableFloor->id,
        'table_number' => 'HANDOFF-'.$viewport, 'seats' => 4, 'status' => 'occupied', 'occupied_since' => $now, 'is_active' => true]);
    $order = RestaurantOrder::create(['company_id' => $tableShop->id, 'table_id' => $table->id,
        'order_number' => 'RC-HANDOFF-'.$viewport, 'order_type' => 'dine_in', 'source' => 'waiter',
        'status' => 'held', 'created_by' => $tableWaiter->id, 'assigned_cashier_id' => $tableOwner->id,
        'subtotal' => 500, 'total_amount' => 500]);
    RestaurantOrderItem::create(['order_id' => $order->id, 'item_type' => 'manual',
        'item_name' => 'Synthetic handoff '.$viewport, 'quantity' => 1, 'unit_price' => 500, 'subtotal' => 500]);
    $handoffCases[$viewport] = ['tableId' => $table->id, 'number' => $table->table_number, 'orderId' => $order->id,
        'itemName' => 'Synthetic handoff '.$viewport];
}
// Repeated dish rows reproduce delete -> CANCEL plus duplicate ADD, separately per viewport.
$kotDeleteCases = [];
foreach (['desktop', 'mobile'] as $viewport) {
    $table = RestaurantTable::create(['company_id' => $tableShop->id, 'floor_id' => $tableFloor->id,
        'table_number' => 'KOT-DELETE-'.$viewport, 'seats' => 4, 'status' => 'occupied', 'occupied_since' => $now, 'is_active' => true]);
    $order = RestaurantOrder::create(['company_id' => $tableShop->id, 'table_id' => $table->id,
        'order_number' => 'RC-KOT-DELETE-'.$viewport, 'order_type' => 'dine_in', 'source' => 'waiter',
        'status' => 'held', 'created_by' => $tableWaiter->id, 'subtotal' => 600, 'total_amount' => 600,
        'kot_sent_at' => $now]);
    $lineIds = [];
    foreach ([1, 2, 3] as $qty) {
        $lineIds[] = RestaurantOrderItem::create(['order_id' => $order->id, 'item_type' => 'manual',
            'item_name' => 'Synthetic repeated dish', 'quantity' => $qty, 'unit_price' => 100,
            'subtotal' => $qty * 100, 'special_notes' => 'same notes', 'kot_printed_at' => $now])->id;
    }
    $kotDeleteCases[$viewport] = ['number' => $table->table_number, 'orderId' => $order->id, 'lineIds' => $lineIds];
}
$hotelOwner = $user($hotel, 'Synthetic Hotel Owner', 'hotel-owner@rc-browser.invalid', 'company_admin', 'pos_admin');
$hotelManager = $user($hotel, 'Synthetic Hotel Front Desk Manager', 'hotel-manager@rc-browser.invalid', 'staff', 'pos_manager', ['dashboard', 'hotel', 'hotel_housekeeping']);
$hotelManager->forceFill(['default_branch_id' => $hotelBranch])->save();
$hotelHousekeeping = $user($hotel, 'Synthetic Hotel Housekeeping', 'hotel-housekeeping@rc-browser.invalid', 'staff', 'pos_cashier', ['dashboard', 'hotel_housekeeping']);
$hotelOutlet = $user($hotel, 'Synthetic Restaurant Outlet Cashier', 'hotel-outlet@rc-browser.invalid', 'staff', 'pos_cashier', ['dashboard', 'orders']);
$hotelDenied = $user($hotel, 'Synthetic Hotel Denied Waiter', 'hotel-denied@rc-browser.invalid', 'staff', 'pos_waiter');

$service = $company('Synthetic RC Event Services', 'service-company@rc-browser.invalid', 'RCBROWSER002', 'pos', [
    'business_category' => 'event_management', 'pos_type' => 'event_management',
    'feature_flags' => PosFeatureService::defaultsForCategory('event_management'),
    'restaurant_mode' => false, 'pos_integration_mode' => 'pra', 'pos_setup_completed' => true,
    'pos_tax_rate_cash' => 0, 'pos_tax_rate_card' => 0,
]);
$serviceWorker = $user($service, 'Synthetic Event Workflow Admin', 'service-work-orders@rc-browser.invalid', 'company_admin', 'pos_admin');
$serviceManager = $user($service, 'Synthetic Event Workflow Manager', 'service-manager@rc-browser.invalid', 'staff', 'pos_manager', ['dashboard', 'service_jobs']);
$serviceDenied = $user($service, 'Synthetic Event Workflow Denied Waiter', 'service-denied@rc-browser.invalid', 'staff', 'pos_waiter');

// School fees are a separate non-fiscal cash ledger, with fictional identifiers only.
$school = $company('Synthetic RC School', 'school-company@rc-browser.invalid', 'RCSCHOOL001', 'fbrpos', [
    'business_category' => 'education', 'pos_type' => 'education', 'fbr_pos_enabled' => true,
    'fbr_reporting_enabled' => false, 'fbr_pos_environment' => 'sandbox',
    'pos_setup_completed' => true, 'feature_flags' => PosFeatureService::defaultsForCategory('education'),
]);
$schoolUser = $user($school, 'Synthetic School Owner', 'school-fees@rc-browser.invalid', 'company_admin', 'pos_admin');
\App\Models\Subscription::create(['company_id' => $school->id, 'active' => true,
    'override_type' => 'lifetime', 'start_date' => now(), 'end_date' => now()->addYear()]);

// Separate viewport tenant: final close is immutable and cannot be reopened
// merely to repeat browser acceptance at another viewport.
$schoolMobile = $company('Synthetic RC Mobile School', 'school-mobile-company@rc-browser.invalid', 'RCSCHOOL002', 'fbrpos', [
    'business_category' => 'education', 'pos_type' => 'education', 'fbr_pos_enabled' => true,
    'fbr_reporting_enabled' => false, 'fbr_pos_environment' => 'sandbox',
    'pos_setup_completed' => true, 'feature_flags' => PosFeatureService::defaultsForCategory('education'),
]);
$schoolMobileUser = $user($schoolMobile, 'Synthetic Mobile School Owner', 'school-mobile-fees@rc-browser.invalid', 'company_admin', 'pos_admin');
\App\Models\Subscription::create(['company_id' => $schoolMobile->id, 'active' => true,
    'override_type' => 'lifetime', 'start_date' => now(), 'end_date' => now()->addYear()]);

// Independent fictional hospital tenant per viewport; no health details or fiscal calls.
$hospitalCases = [];
foreach ([1366, 390] as $width) {
    $hospital = $company('Synthetic RC Hospital '.$width, 'hospital-company-'.$width.'@rc-browser.invalid', 'RCHOSP'.$width, 'fbrpos', [
        'business_category' => 'clinic', 'pos_type' => 'clinic', 'fbr_pos_enabled' => true,
        'fbr_reporting_enabled' => false, 'fbr_pos_environment' => 'sandbox',
        'pos_setup_completed' => true, 'feature_flags' => PosFeatureService::defaultsForCategory('clinic'),
    ]);
    $hospitalUser = $user($hospital, 'Synthetic Hospital Owner '.$width, 'hospital-cash-'.$width.'@rc-browser.invalid', 'company_admin', 'pos_admin');
    \App\Models\Subscription::create(['company_id' => $hospital->id, 'active' => true,
        'override_type' => 'lifetime', 'start_date' => now(), 'end_date' => now()->addYear()]);
    $hospitalCases[$width] = $hospitalUser->email;
}

// Read-only compatibility fixtures from the old retail ledger. These are
// fictional stored values, never submitted or represented as real FBR acceptance.
$schoolLegacyInvoices = [];
foreach ([1366 => [$school, $schoolUser], 390 => [$schoolMobile, $schoolMobileUser]] as $width => [$legacySchool, $legacyOwner]) {
    $legacyId = DB::table('fbr_pos_transactions')->insertGetId([
        'company_id' => $legacySchool->id, 'branch_id' => null,
        'invoice_number' => 'SYN-SCHOOL-LEGACY-'.$width, 'invoice_mode' => 'fbr',
        'subtotal' => 1000, 'tax_amount' => 180, 'tax_rate' => 18, 'total_amount' => 1180,
        'payment_method' => 'cash', 'status' => 'completed', 'fbr_status' => 'submitted',
        'fbr_invoice_number' => 'SYNTHETIC-LEGACY-'.$width, 'created_by' => $legacyOwner->id,
        'fbr_response' => json_encode(['secret' => 'SYN-LEGACY-PRIVATE-RESPONSE']),
        'customer_ntn' => 'SYN-LEGACY-PRIVATE-ID',
        'created_at' => $now->copy()->subMonth(), 'updated_at' => $now->copy()->subMonth(),
    ]);
    DB::table('fbr_pos_transaction_items')->insert([
        'transaction_id' => $legacyId, 'item_name' => 'Synthetic legacy test item',
        'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000, 'tax_rate' => 18, 'tax_amount' => 180, 'total' => 1180,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $schoolLegacyInvoices[$width] = $legacyId;
}

$fiscal = $company('Synthetic RC FBR Retail', 'fiscal-company@rc-browser.invalid', 'RCBROWSER003', 'fbrpos', [
    'business_category' => 'retail', 'pos_type' => 'retail', 'fbr_pos_enabled' => true,
    'pos_setup_completed' => true,
]);
$fiscalUser = $user($fiscal, 'Synthetic FBR Retail Owner', 'fiscal@rc-browser.invalid', 'company_admin', 'pos_admin');
// Fictional directory rows expose every status and the unreadable offline alert.
foreach (['approved', 'active', 'pending', 'suspended', 'rejected'] as $n => $status) {
    $company('Synthetic Contrast '.$status, 'contrast-'.$status.'@rc-browser.invalid', '990090'.$n,
        ['pos', 'di', 'fbrpos', 'pos', 'di'][$n], [
            'owner_name' => 'Synthetic Contrast Owner', 'status' => $status,
            'agent_enabled' => $status === 'approved', 'agent_last_seen' => $now->copy()->subHours(4),
            'agent_version' => '1.0.0', 'pos_printer_settings' => ['silent_print_enabled' => true],
        ]);
}
$fiscal->forceFill(['fbr_sales_tax_registration_number'=>'1234567890123','fbr_tax_office'=>'Fictional tax office','fbr_pos_id'=>'1010',
 'address'=>'Fictional fiscal outlet','invoice_display_prefs'=>['fbrpos'=>['show_tax'=>false,'show_verify_line'=>false,'show_address'=>false,'show_ntn'=>false]]])->save();
$fiscalReceipt = \App\Models\FbrPosTransaction::create(['company_id'=>$fiscal->id,'invoice_number'=>'RC-FISCAL-RECEIPT','invoice_mode'=>'fbr',
 'fbr_status'=>'submitted','fbr_invoice_number'=>'9000000000001','status'=>'completed','subtotal'=>1000,'total_amount'=>1180,'tax_rate'=>18,'tax_amount'=>180,'payment_method'=>'card','created_by'=>$fiscalUser->id]);
$fiscalReceipt->items()->create(['item_name'=>'Synthetic fiscal goods','quantity'=>1,'unit_price'=>1000,'subtotal'=>1000,'total'=>1180,'tax_rate'=>18,'tax_amount'=>180]);
$reconcileCases = [];
foreach ([1366, 390] as $width) {
    foreach (['accepted', 'not_accepted'] as $decision) {
        $bill = \App\Models\FbrPosTransaction::withoutGlobalScopes()->create([
            'company_id' => $fiscal->id, 'invoice_number' => 'RC-RECONCILE-'.$width.'-'.$decision,
            'invoice_mode' => 'fbr', 'fbr_status' => 'verification_pending', 'status' => 'completed',
            'subtotal' => 1000, 'tax_amount' => 180, 'total_amount' => 1180,
            'payment_method' => 'cash', 'created_by' => $fiscalUser->id,
        ]);
        $reconcileCases[$width][$decision] = $bill->id;
    }
}

// Existing bell history does not represent a new publication during these unrelated navigation tests.
foreach (['pos', 'fbr_pos'] as $audience) {
    AppUpdate::withoutEvents(fn () => AppUpdate::create([
        'title' => "Synthetic {$audience} top navigation check",
        'points' => ['Browser fixture notification'],
        'audience' => $audience,
        'audience_family' => 'all',
        'type' => 'improvement',
        'is_published' => true,
    ]));
}

$bulkRiderCompany = $company('Synthetic Bulk Rider Cash', 'bulk-rider@rc-browser.invalid', 'RCBULKRIDER', 'pos', [
    'business_category' => 'restaurant', 'pos_type' => 'restaurant', 'pos_setup_completed' => true,
    'feature_flags' => PosFeatureService::defaultsForCategory('restaurant'),
]);
$bulkRiderOwner = $user($bulkRiderCompany, 'Synthetic Bulk Rider Owner', 'bulk-rider-owner@rc-browser.invalid', 'company_admin', 'pos_admin');
$bulkRiderCases = [];
foreach ([1366, 390] as $width) {
    $riderId = DB::table('pos_riders')->insertGetId(['company_id' => $bulkRiderCompany->id, 'name' => 'Synthetic Rider '.$width, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $ids = [];
    for ($i = 1; $i <= 3; $i++) {
        $ids[] = DB::table('pos_transactions')->insertGetId([
            'company_id' => $bulkRiderCompany->id, 'created_by' => $bulkRiderOwner->id,
            'invoice_number' => 'RC-RIDER-'.$width.'-'.$i, 'business_date' => \App\Services\PosBusinessDay::current($bulkRiderCompany->id),
            'status' => 'completed', 'invoice_mode' => 'local', 'pra_status' => 'local',
            'customer_name' => 'Synthetic rider customer '.$i, 'payment_method' => 'cash', 'order_type' => 'delivery',
            'subtotal' => 100, 'tax_rate' => 0, 'tax_amount' => 0, 'total_amount' => 100,
            'rider_id' => $riderId, 'delivery_status' => 'dispatched', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $bulkRiderCases[$width] = ['riderId' => $riderId, 'ids' => $ids];
}

// Independent synthetic delivery-credit tenants keep viewport recovery ledgers separate.
$deliveryCreditCases = [];
foreach ([1366, 390] as $width) {
    $creditShop = $company('Synthetic Credit Shop '.$width, 'credit-shop-'.$width.'@rc-browser.invalid', 'RCCREDIT'.$width, 'pos', [
        'business_category'=>'restaurant','pos_type'=>'restaurant','pos_setup_completed'=>true,
        'feature_flags'=>array_merge(PosFeatureService::defaultsForCategory('restaurant'), ['delivery'=>true]),
        'inventory_enabled'=>false,
    ]);
    $creditOwner = $user($creditShop, 'Synthetic Credit Owner '.$width, 'credit-owner-'.$width.'@rc-browser.invalid', 'company_admin', 'pos_admin');
    $creditRiderUser = $user($creditShop, 'Synthetic Credit Rider '.$width, 'credit-rider-'.$width.'@rc-browser.invalid', 'staff', 'pos_rider');
    $creditRider = \App\Models\PosRider::create(['company_id'=>$creditShop->id,'user_id'=>$creditRiderUser->id,'name'=>'Synthetic Credit Rider '.$width,'is_active'=>true]);
    $creditIds=[];
    foreach (['received','credit'] as $mode) {
        $bill=DB::table('pos_transactions')->insertGetId([
            'company_id'=>$creditShop->id,'created_by'=>$creditOwner->id,'invoice_number'=>'SYN-CREDIT-PRIVATE-'.$width.'-'.$mode,
            'business_date'=>\App\Services\PosBusinessDay::current($creditShop->id),'status'=>'completed','invoice_mode'=>'local','pra_status'=>'local',
            'customer_name'=>'Synthetic '.$mode.' customer '.$width,'customer_phone'=>'00000000000','payment_method'=>'cash','order_type'=>'delivery',
            'subtotal'=>100,'tax_rate'=>0,'tax_amount'=>0,'total_amount'=>100,'rider_collection_amount'=>100,
            'rider_id'=>$creditRider->id,'delivery_status'=>'dispatched','created_at'=>$now,'updated_at'=>$now,
        ]);
        DB::table('pos_transaction_items')->insert(['transaction_id'=>$bill,'item_name'=>'Synthetic private invoice item','quantity'=>1,'unit_price'=>100,'subtotal'=>100,'tax_amount'=>0,'created_at'=>$now,'updated_at'=>$now]);
        $creditIds[$mode]=$bill;
    }
    $deliveryCreditCases[$width]=['login'=>$creditOwner->email,'riderLogin'=>$creditRiderUser->email,'ids'=>$creditIds];
}

// These journeys compare freshly seeded orders with the active business day.
// Keep the fixture's rollover outside the browser run when seeding near 06:00 PKT.
$topSellingSeedHour = now(config('app.timezone'))->hour;
$topSellingCutoff = $topSellingSeedHour >= 4 && $topSellingSeedHour < 8 ? '11:30' : '06:00';
$topSellingCompany = $company('Synthetic Top Selling', 'top-selling-company@rc-browser.invalid', 'RCTOPSELL001', 'pos', [
    'business_category' => 'restaurant', 'pos_type' => 'restaurant', 'restaurant_mode' => true,
    'pos_business_day_cutoff' => $topSellingCutoff,
    'feature_flags' => PosFeatureService::defaultsForCategory('restaurant'), 'pos_setup_completed' => true,
]);
$topSellingOwner = $user($topSellingCompany, 'Synthetic Top Selling Owner', 'top-selling-owner@rc-browser.invalid', 'company_admin', 'pos_admin');
$topSellingOrder = RestaurantOrder::create(['company_id' => $topSellingCompany->id, 'order_number' => 'RC-TOP-ORDER', 'order_type' => 'takeaway', 'status' => 'completed', 'created_by' => $topSellingOwner->id, 'subtotal' => 13600, 'total_amount' => 13600]);
for ($i = 1; $i <= 16; $i++) {
    RestaurantOrderItem::create(['order_id' => $topSellingOrder->id, 'item_type' => 'manual', 'item_name' => 'Synthetic complete item '.$i, 'quantity' => $i, 'unit_price' => 100, 'subtotal' => $i * 100]);
}
// Dedicated recipient categories keep the newly published fixtures out of other customer journeys.
$noticePosSettings = ['business_category' => 'electronics', 'pos_type' => 'retail', 'pos_setup_completed' => true];
$notificationPra = $company('Synthetic Notification PRA', 'notification-pra@rc-browser.invalid', 'RCNOTICEPRA', 'pos', $noticePosSettings);
$notificationFbr = $company('Synthetic Notification FBR', 'notification-fbr@rc-browser.invalid', 'RCNOTICEFBR', 'fbrpos', $noticePosSettings + ['fbr_pos_enabled' => true]);
$notificationDi = $company('Synthetic Notification DI', 'notification-di@rc-browser.invalid', 'RCNOTICEDI', 'di', ['sector_type' => 'Agriculture']);
$notificationUsers = [];
foreach (['pra' => $notificationPra, 'fbr' => $notificationFbr, 'di' => $notificationDi] as $panel => $noticeCompany) {
    $noticeAudience = ['pra' => 'pos', 'fbr' => 'fbr_pos', 'di' => 'di'][$panel];
    $noticeCategories = [$panel === 'di' ? 'di_agriculture' : 'electronics'];
    foreach (['desktop', 'mobile', 'preflight-desktop', 'preflight-mobile'] as $viewport) {
        $account = $user($noticeCompany, 'Synthetic Notification '.$panel.' '.$viewport,
            'notice-'.$panel.'-'.$viewport.'@rc-browser.invalid', 'company_admin', 'pos_admin');
        $account->forceFill(['pra_elaan_seen_at' => now()])->save();
        $notificationUsers[$panel][$viewport] = $account->email;
    }
    for ($i = 1; $i <= 7; $i++) {
        AppUpdate::withoutEvents(fn () => AppUpdate::create([
            'title' => 'Synthetic routine '.$panel.' '.$i, 'points' => $i === 1
                ? ['Reception notice', 'Build date packaging se aye gi; metadata na ho to unavailable bataya jaye ga.']
                : ['Reception notice'],
            'audience' => $noticeAudience,
            'target_categories' => $noticeCategories,
            'is_published' => true, 'is_featured' => false,
        ]));
    }
    AppUpdate::create([
        'title' => 'Synthetic new routine '.$panel,
        'points' => ['Published after the historical notifications'],
        'audience' => $noticeAudience, 'target_categories' => $noticeCategories, 'is_published' => true,
    ]);
    if ($panel === 'di') continue;
    foreach (['a', 'b'] as $receipt) {
        AppUpdate::create([
            'title' => 'Synthetic featured '.$panel, 'points' => ['Important reception notice',
                'Build date packaging se aye gi; metadata na ho to unavailable bataya jaye ga.'],
            'audience' => $noticeAudience,
            'target_categories' => $noticeCategories,
            'is_published' => true, 'is_featured' => true,
            'deployment_key' => sha1('synthetic-notification-'.$panel.'-'.$receipt),
        ]);
    }
}

$health = $company('Synthetic Browser Health Clinic', 'health-company@rc-browser.invalid', 'RCBROWSER004', 'health', [
    'health_org_type' => 'clinic', 'health_modules' => HealthModuleService::MODULES,
    'health_setup_completed' => true,
]);
$healthBranch = DB::table('branches')->insertGetId([
    'company_id' => $health->id, 'name' => 'Synthetic Health Main Branch',
    'is_head_office' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
]);
$healthUser = $user($health, 'Synthetic Health Owner', 'health@rc-browser.invalid', 'company_admin', '', null, 'health_owner');
$healthRestrictedBranch = DB::table('branches')->insertGetId([
    'company_id' => $health->id, 'name' => 'Synthetic Health Restricted Branch',
    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
]);
$healthBranchUser = $user($health, 'Synthetic Health Branch Receptionist', 'health-branch@rc-browser.invalid', 'staff', '', null, 'health_receptionist');
DB::table('branch_user')->insert([
    'user_id' => $healthBranchUser->id, 'branch_id' => $healthBranch,
    'access_level' => 'full', 'created_at' => $now, 'updated_at' => $now,
]);
$healthOwnPatient = DB::table('health_patients')->insertGetId([
    'company_id' => $health->id, 'branch_id' => $healthBranch,
    'mrn' => 'RC-OWN-001', 'name' => 'Synthetic Own Branch Patient',
    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
]);
$healthOtherBranchPatient = DB::table('health_patients')->insertGetId([
    'company_id' => $health->id, 'branch_id' => $healthRestrictedBranch,
    'mrn' => 'RC-OTHER-BRANCH-001', 'name' => 'Synthetic Other Branch Patient',
    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
]);
$healthOther = $company('Synthetic Isolated Health Tenant', 'health-isolated-company@rc-browser.invalid', 'RCBROWSER005', 'health', [
    'health_org_type' => 'clinic', 'health_modules' => ['opd'], 'health_setup_completed' => true,
]);
$healthOtherBranch = DB::table('branches')->insertGetId([
    'company_id' => $healthOther->id, 'name' => 'Synthetic Isolated Branch',
    'is_head_office' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
]);
$healthForeignPatient = DB::table('health_patients')->insertGetId([
    'company_id' => $healthOther->id, 'branch_id' => $healthOtherBranch,
    'mrn' => 'RC-ISOLATED-001', 'name' => 'Synthetic Isolated Patient',
    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
]);
$categoryJourneys = [];
foreach (['pra' => 'pos', 'fbr' => 'fbrpos'] as $panel => $product) {
    foreach (array_merge(PosFeatureService::categories($panel), ['general']) as $index => $category) {
        $profileCompany = new Company(['business_category' => $category, 'pos_type' => $category, 'product_type' => $product]);
        $profile = PosFeatureService::profile($profileCompany);
        $landing = $profile['landing'];
        $path = $panel === 'fbr' ? '/fbr-pos/billing' : ($landing === 'hotel_front_desk' ? '/pos/hotel'
            : ($landing === 'service_work_orders' ? '/pos/work-orders' : '/pos/invoice/create'));
        $nativeMarker = $panel === 'fbr' ? 'FBR POS Plans' : ($landing === 'hotel_front_desk' ? 'Hotel front desk' : ($landing === 'service_work_orders' ? PosServiceWorkflowProfiles::forCompany($profileCompany)['noun'].' Board' : 'Current Order'));
        $companyCategory = $company("Synthetic {$panel} {$category}", "category-{$panel}-{$category}@rc-browser.invalid", 'RCB'.str_pad((string) (600 + count($categoryJourneys)), 8, '0', STR_PAD_LEFT), $product, [
            'business_category' => $category, 'pos_type' => $category,
            'feature_flags' => PosFeatureService::defaultsForCategory($category),
            'inventory_enabled' => $panel === 'pra' && $category === 'restaurant',
            'fbr_pos_enabled' => $panel === 'fbr', 'pos_module_extras' => [], 'pharmacy_mode' => $category === 'pharmacy', 'pos_setup_completed' => true,
            'pos_integration_mode' => $panel === 'fbr' ? 'fbr' : 'pra',
        ]);
        $categoryUser = $user($companyCategory, "Synthetic {$category} owner", "category-user-{$panel}-{$category}@rc-browser.invalid", 'company_admin', 'pos_admin');
        if ($panel === 'fbr' && in_array($category, ['education', 'clinic'], true)) {
            // Preserve the complete category actor matrix, but assert the native
            // school desk rather than retail stock/service workflows. The
            // dedicated school-fees journey performs cash and reprint mutations.
            \App\Models\Subscription::create(['company_id' => $companyCategory->id, 'active' => true,
                'override_type' => 'lifetime', 'start_date' => now(), 'end_date' => now()->addYear()]);
            $categoryJourneys[] = [
                'name' => "category-{$panel}-{$category}", 'login' => $categoryUser->email, 'password' => $password,
                'loginPath' => '/fbr-pos/login', 'paths' => [$category === 'clinic' ? '/fbr-pos/hospital' : '/fbr-pos/school-fees'],
                'expectedPaths' => [$category === 'clinic' ? '/fbr-pos/hospital' : '/fbr-pos/school-fees'], 'markers' => [$category === 'clinic' ? 'Hospital' : 'School fee collection'],
                'mainMarkers' => [$category === 'clinic' ? 'Hospital' : 'School fee collection'],
            ];
            continue;
        }
        if ($panel === 'pra' && $category === 'restaurant') {
            $inventoryOwner = $categoryUser;
        }
        $categoryJourneys[] = [
            'name' => "category-{$panel}-{$category}", 'login' => $categoryUser->email, 'password' => $password,
            'loginPath' => $panel === 'fbr' ? '/fbr-pos/login' : '/pos/login', 'paths' => [$path],
            'expectedPaths' => [$path], 'markers' => [$nativeMarker], 'mainMarkers' => [$nativeMarker],
            'categoryCoverage' => ['panel' => $panel, 'category' => $category, 'landing' => $landing,
                'mismatchPath' => $panel === 'fbr' ? ($category === 'salon' ? '/fbr-pos/stock' : ($category === 'general' ? null : '/fbr-pos/services')) : ($landing === 'service_work_orders' ? '/pos/hotel' : '/pos/work-orders'),
                'sameProductPositivePath' => $panel === 'fbr' ? ($category === 'pharmacy' ? '/fbr-pos/pharmacy/batches' : ($category === 'salon' ? '/fbr-pos/services' : '/fbr-pos/stock')) : null],
        ];
    }
}

 // Synthetic customer amounts: seed persisted snapshots, never submit to PRA.
$amountCompany = $company('Synthetic Customer Amount Audit', 'amount-company@rc-browser.invalid', 'RCBAMOUNT01', 'pos', [
    'business_category' => 'restaurant', 'pos_type' => 'restaurant',
    'feature_flags' => PosFeatureService::defaultsForCategory('restaurant'),
    'restaurant_mode' => true, 'pos_integration_mode' => 'pra', 'pos_setup_completed' => true,
    'pra_reporting_enabled' => false, 'pos_tax_rate_cash' => 0, 'pos_tax_rate_card' => 0,
]);
$amountOwner = $user($amountCompany, 'Synthetic Amount Owner', 'amount-owner@rc-browser.invalid', 'company_admin', 'pos_admin');
// Historical frozen cash evidence for the read-only connector; no close action or fiscal call.
$diagnosticDate = $now->copy()->subDays(7)->toDateString();
\App\Models\PosDayCloseReport::forceCreate([
    'company_id' => $amountCompany->id, 'branch_id' => 0, 'report_date' => $diagnosticDate, 'report_number' => 'RC-DIAGNOSTIC-CASH',
    'total_invoices'=>3, 'returns_count'=>1, 'other_amount'=>0,
    'opening_float' => 0, 'cash_amount' => 800, 'card_amount' => 200, 'expected_cash' => 750, 'counted_cash' => 760, 'cash_variance' => 10,
    'rider_summary' => ['cash_out' => 100, 'cash_in' => 50, 'notes' => 'SYNTHETIC-PRIVATE-RIDER'],
    'counter_summary' => [['terminal_id' => 0, 'opening' => 0, 'cash_sales' => 800, 'rider_out' => 100, 'rider_in' => 50, 'expected' => 750, 'counted' => 760, 'variance' => 10]],
]);
// Independent source evidence: the frozen arithmetic passes, but cash is Rs100 low.
DB::table('pos_day_openings')->insert(['company_id'=>$amountCompany->id,'branch_id'=>0,'business_date'=>$diagnosticDate,'opening_cash'=>0]);
foreach ([[900,'cash','sale',false],[100,'cash','sale',true],[100,'cash','return',false],[200,'debit_card','sale',false],[50,'cash','sale',false]] as $n => [$amount,$method,$kind,$delivery]) {
    $sourceDate = $n === 4 ? $now->copy()->subDays(8)->toDateString() : $diagnosticDate;
    $sourceBill = \App\Models\PosTransaction::forceCreate(['company_id'=>$amountCompany->id,'created_by'=>$amountOwner->id,
        'invoice_number'=>'RC-DIAG-SOURCE-'.$n,'invoice_mode'=>'pra','status'=>'completed','transaction_type'=>$kind,
        'subtotal'=>$amount,'total_amount'=>$amount,'payment_method'=>$method,'business_date'=>$sourceDate,
        'order_type'=>$delivery?'delivery':'takeaway','rider_partial_paid'=>0,
        'created_at'=>$sourceDate.' 22:00:00','updated_at'=>$sourceDate.' 22:00:00']);
}
DB::table('pos_rider_settlements')->insert(['company_id'=>$amountCompany->id,'rider_id'=>0,'panel'=>'pra',
    'business_date'=>$diagnosticDate,'total_amount'=>50,'bill_count'=>1,'created_at'=>$diagnosticDate.' 23:00:00',
    'allocation'=>json_encode([['bill_id'=>$sourceBill->id,'amount'=>50,'business_date'=>$sourceBill->business_date]])]);
$sampleUpload = ['version'=>1,'stream_id'=>'22222222-2222-4222-8222-222222222222','pending'=>2,'dropped'=>0,'resets'=>0,'storage_status'=>'available',
    'events'=>[['sequence'=>1,'at'=>$now->copy()->subDays(2)->toISOString(),'pending_callbacks'=>2,'raw_error'=>'FICTIONAL_DIAGNOSTIC_SECRET'],
        ['sequence'=>3,'at'=>$now->toISOString(),'pending_callbacks'=>0]]];
foreach ([1,2] as $retry) {
    $ack = app(\App\Services\PraAgentDiagnosticEvidence::class)->ingest($amountCompany, 'FICTIONAL_DIAGNOSTIC_SECRET', $sampleUpload);
    if (($ack['accepted'] ?? []) !== [1,3]) throw new RuntimeException('Native diagnostic upload/deduplication failed');
}
$amountCustomer = \App\Models\PosCustomer::create([
    'company_id' => $amountCompany->id, 'name' => 'Synthetic Amount Customer', 'phone' => '00000000111',
]);
$amountCases = [];
foreach ([['AMOUNT-QR-316', 'qr_payment', 14, 316], ['AMOUNT-CASH-330', 'cash', 0, 330]] as [$number, $method, $discount, $payable]) {
    $amountBill = \App\Models\PosTransaction::create([
        'company_id' => $amountCompany->id, 'created_by' => $amountOwner->id,
        'customer_id' => $amountCustomer->id, 'customer_name' => $amountCustomer->name,
        'customer_phone' => $amountCustomer->phone, 'invoice_number' => $number,
        'invoice_mode' => 'local', 'status' => 'completed', 'transaction_type' => 'sale',
        'subtotal' => 330, 'discount_amount' => $discount, 'tax_rate' => 0, 'tax_amount' => 0,
        'total_amount' => $payable, 'tax_inclusive' => false, 'payment_method' => $method,
    ]);
    \App\Models\PosTransactionItem::create([
        'transaction_id' => $amountBill->id, 'item_type' => 'manual', 'item_name' => 'Synthetic Menu Item',
        'quantity' => 1, 'unit_price' => 330, 'subtotal' => 330, 'tax_rate' => 0, 'tax_amount' => 0,
    ]);
    $amountCases[] = ['id' => $amountBill->id, 'invoice' => $number, 'payable' => $payable];
}
$diagnosticJob = \App\Models\PosPrintJob::create(['company_id'=>$amountCompany->id,
    'transaction_id'=>$amountBill->id, 'type'=>'proof', 'status'=>'pending', 'target_printer'=>'Fictional diagnostic printer']);
\App\Services\PrintJobEvidence::record($amountCompany->id, 'result_received', $diagnosticJob->id, 1,
    ['outcome'=>'spool_accepted', 'claim_token'=>'FICTIONAL_DIAGNOSTIC_SECRET', 'target_printer'=>'FICTIONAL_DIAGNOSTIC_SECRET']);
DB::table('pos_print_jobs')->where('id', $diagnosticJob->id)->delete();

$admin = AdminUser::create([
    'name' => 'Synthetic RC Platform Administrator', 'email' => 'hotel-admin-manage-as@rc-browser.invalid',
    'password' => Hash::make($password), 'role' => 'super_admin',
]);
$expectedCategoryEmails = [];
foreach (['pra', 'fbr'] as $panel) {
    foreach (array_merge(PosFeatureService::categories($panel), ['general']) as $category) {
        $expectedCategoryEmails[] = "category-user-{$panel}-{$category}@rc-browser.invalid";
    }
}
if (User::withoutGlobalScopes()->whereIn('email', $expectedCategoryEmails)->count() !== count($expectedCategoryEmails)) {
    $fail('fresh category actor matrix was not persisted.');
}

// Dedicated fictional accepted invoice; no external regulator request.
$creditCompany = $company('Synthetic Credit Review Hotel', 'credit-hotel@rc-browser.invalid', 'RCBRCREDIT01', 'pos', [
    'business_category' => 'hotel', 'pos_type' => 'hotel', 'feature_flags' => PosFeatureService::defaultsForCategory('hotel'),
    'pos_integration_mode' => 'pra', 'pos_setup_completed' => true, 'pra_reporting_enabled' => false,
    'pos_tax_rate_cash' => 0, 'pos_tax_rate_card' => 0,
]);
$creditOwner = $user($creditCompany, 'Synthetic Credit Review Owner', 'credit-owner@rc-browser.invalid', 'company_admin', 'pos_admin');
$creditOwner->update(['pra_reporting_enabled' => false]);
$creditStays = app(\App\Services\HotelStayService::class);
$creditRoom = $creditStays->createRoom((int) $creditCompany->id, ['room_number' => 'CREDIT-1', 'room_type' => 'Standard',
    'capacity' => 2, 'rate_amount' => 1000, 'rate_unit' => 'NGT', 'branch_id' => null]);
$creditStay = $creditStays->book((int) $creditCompany->id, (int) $creditOwner->id, [
    'room_id' => $creditRoom->id, 'check_in_date' => $now->toDateString(), 'check_out_date' => $now->copy()->addDays(2)->toDateString(),
    'guest_name' => 'Synthetic credit review guest', 'walk_in' => true,
]);
$creditFolio = app(\App\Services\HotelFolioService::class);
$creditFolio->postPayment($creditStay, ['amount' => 2000, 'payment_method' => 'cash'], (int) $creditOwner->id);
$creditBill = $creditFolio->settleCoveredCharges($creditStay, (int) $creditOwner->id, 'cash')['transaction'];
$creditBill->update(['invoice_mode' => 'pra', 'pra_status' => 'submitted', 'pra_invoice_number' => 'SYNTHETIC-CREDIT-ORIGINAL']);

// Separate, explicitly synthetic accepted credit for refund form rendering only.
// No API call is made and no real acceptance is represented by this fixture.
$refundRoom = $creditStays->createRoom((int) $creditCompany->id, [
    'room_number' => 'CREDIT-REFUND', 'room_type' => 'Standard', 'capacity' => 2,
    'rate_amount' => 1000, 'rate_unit' => 'NGT', 'branch_id' => null,
]);
$refundStay = $creditStays->book((int) $creditCompany->id, (int) $creditOwner->id, [
    'room_id' => $refundRoom->id, 'check_in_date' => $now->toDateString(),
    'check_out_date' => $now->copy()->addDays(2)->toDateString(),
    'guest_name' => 'Synthetic accepted credit guest', 'walk_in' => true,
]);
$creditFolio->postPayment($refundStay, ['amount' => 2000, 'payment_method' => 'cash'], (int) $creditOwner->id);
$refundOriginal = $creditFolio->settleCoveredCharges($refundStay, (int) $creditOwner->id, 'cash')['transaction'];
$refundOriginal->update(['invoice_mode' => 'pra', 'pra_status' => 'submitted', 'pra_invoice_number' => 'SYNTHETIC-REFUND-ORIGINAL']);
$acceptedCredit = $refundOriginal->replicate();
$acceptedCredit->fill([
    'invoice_number' => 'SYNTHETIC-ACCEPTED-CREDIT', 'parent_transaction_id' => $refundOriginal->id,
    'transaction_type' => 'return', 'total_amount' => 1000, 'subtotal' => 1000,
    'payment_method' => 'hotel_credit_note', 'cash_received' => 0, 'change_due' => 0,
    'pra_status' => 'submitted', 'pra_invoice_number' => 'SYNTHETIC-ACCEPTED-CREDIT-FISCAL',
]);
$acceptedCredit->save();
// Link the fictional credit to its folio so the actual protected Print route is exercised.
$refundCharge = \App\Models\HotelFolioEntry::where('stay_id', $refundStay->id)->where('entry_type', 'charge')->firstOrFail();
$refundAdjustment = $refundCharge->replicate();
$refundAdjustment->fill([
    'entry_type' => 'adjustment', 'pos_transaction_id' => $acceptedCredit->id,
    'reverses_entry_id' => $refundCharge->id, 'description' => 'Synthetic accepted credit for receipt rendering',
    'quantity' => 1, 'unit_amount' => -1000, 'amount' => -1000, 'gross_amount' => -1000,
]);
$refundAdjustment->save();
\App\Models\HotelCreditNote::create([
    'company_id' => $creditCompany->id, 'stay_id' => $refundStay->id,
    'original_transaction_id' => $refundOriginal->id, 'credit_transaction_id' => $acceptedCredit->id,
    'created_by' => $creditOwner->id, 'request_key' => 'synthetic-browser-refund-001',
    'reason' => 'Synthetic accepted-credit form fixture', 'selection' => null,
]);


 // Separate unused rows make each viewport repeat the original pcs-to-kg edit.
$unitFlags = array_merge(PosFeatureService::defaultsForCategory('restaurant'), ['recipes' => true]);
$unitCompany = $company('Synthetic Ingredient Unit Audit', 'unit-company@rc-browser.invalid', 'RCBUNIT01', 'pos', [
    'business_category' => 'restaurant', 'pos_type' => 'restaurant', 'feature_flags' => $unitFlags,
    'restaurant_mode' => true, 'pos_integration_mode' => 'pra', 'pos_setup_completed' => true,
    'pra_reporting_enabled' => false,
]);
$unitOwner = $user($unitCompany, 'Synthetic Unit Owner', 'unit-owner@rc-browser.invalid', 'company_admin', 'pos_admin');
$unitCases = [];
foreach ([1366, 390] as $width) {
    $unused = \App\Models\Ingredient::create([
        'company_id' => $unitCompany->id, 'name' => 'Synthetic Unused Chicken '.$width,
        'unit' => 'pcs', 'base_unit' => 'pcs', 'conversion_factor' => 1,
        'current_stock' => 0, 'cost_per_unit' => 100, 'min_stock_level' => 0, 'is_active' => true,
    ]);
    $unitCases[$width] = ['id' => $unused->id, 'name' => $unused->name];
}
$unitStocked = \App\Models\Ingredient::create([
    'company_id' => $unitCompany->id, 'name' => 'Synthetic Stocked Chicken',
    'unit' => 'pcs', 'base_unit' => 'pcs', 'conversion_factor' => 1,
    'current_stock' => 50, 'cost_per_unit' => 100, 'min_stock_level' => 0, 'is_active' => true,
]);

// Native report pagination on the existing disposable ingredient owner.
$kitchenRow = ['company_id'=>$unitCompany->id, 'ingredient_id'=>$unitStocked->id,
    'created_at'=>'2026-04-02 16:00:00', 'quantity'=>-2, 'type'=>'recipe_sale'];
DB::table('ingredient_movements')->insert(array_fill(0, 501, $kitchenRow));
DB::table('ingredient_movements')->insert(['created_at'=>'2026-04-03 00:00:00'] + $kitchenRow);
DB::table('recipe_consumptions')->insert([
    ['company_id'=>$unitCompany->id, 'ingredient_id'=>$unitStocked->id, 'transaction_id'=>1,
        'quantity'=>2, 'unit_cost'=>3, 'created_at'=>'2026-04-02 16:00:00'],
    ['company_id'=>$unitCompany->id, 'ingredient_id'=>$unitStocked->id, 'transaction_id'=>2,
        'quantity'=>3, 'unit_cost'=>null, 'created_at'=>'2026-04-02 16:00:00'],
]);

// Actual stored document previews: disposable fixtures, never fiscal transport.
$previewDiCompany = $company('Synthetic Admin DI Preview', 'admin-di-preview@rc-browser.invalid', 'RCBADMINPREVIEW', 'di', ['fbr_environment'=>'sandbox']);
$previewDi = \App\Models\Invoice::forceCreate(['company_id'=>$previewDiCompany->id,'invoice_number'=>'RC-ADMIN-DI-PREVIEW','internal_invoice_number'=>'RC-ADMIN-DI-PREVIEW','buyer_name'=>'Synthetic Preview Buyer','invoice_date'=>'2026-10-01','status'=>'draft','total_amount'=>118,'total_value_excluding_st'=>100,'total_sales_tax'=>18]);
\App\Models\InvoiceItem::forceCreate(['invoice_id'=>$previewDi->id,'hs_code'=>'0101.2100','description'=>'Synthetic admin preview line','quantity'=>1,'price'=>100,'tax'=>18,'tax_rate'=>18]);
$previewFbr = \App\Models\FbrPosTransaction::forceCreate(['company_id'=>$fiscal->id,'invoice_number'=>'RC-ADMIN-FBR-PREVIEW','invoice_mode'=>'local','status'=>'completed','fbr_status'=>'local','created_by'=>$fiscalUser->id,'subtotal'=>100,'tax_amount'=>18,'total_amount'=>118,'payment_method'=>'cash']);
\App\Models\FbrPosTransactionItem::forceCreate(['transaction_id'=>$previewFbr->id,'item_name'=>'Synthetic admin preview line','quantity'=>1,'unit_price'=>100,'subtotal'=>100,'tax_amount'=>18,'total'=>118,'tax_rate'=>18]);
$wrongProductDi = \App\Models\Invoice::forceCreate(['company_id'=>$fiscal->id,'invoice_number'=>'RC-CROSS-PRODUCT-SECRET','buyer_name'=>'Synthetic Wrong Product','status'=>'draft','total_amount'=>999999]);
$adminPreviewDocuments = [
 ['metric'=>'di_invoices','product'=>'di','company'=>$previewDiCompany->id,'record'=>$previewDi->id,'reference'=>$previewDi->invoice_number],
 ['metric'=>'pos_transactions','product'=>'pos','company'=>$amountCompany->id,'record'=>$amountBill->id,'reference'=>$amountBill->invoice_number],
 ['metric'=>'fbrpos_transactions','product'=>'fbrpos','company'=>$fiscal->id,'record'=>$previewFbr->id,'reference'=>$previewFbr->invoice_number],
];

// Dedicated disposable owner-consent companies isolate each product and viewport.
// No archive preference is seeded: the real UI must begin with retention OFF.
$optionalArchiveJourneys = [];
foreach (['pos' => '/pos', 'fbrpos' => '/fbr-pos'] as $archiveProduct => $archivePrefix) {
    $archiveCases = [];
    foreach ([1366, 390] as $archiveWidth) {
        $archiveCompany = $company('Synthetic Optional Archive '.$archiveProduct.' '.$archiveWidth,
            'archive-'.$archiveProduct.'-'.$archiveWidth.'@rc-browser.invalid',
            'RCARCHIVE'.$archiveProduct.$archiveWidth, $archiveProduct, [
                'business_category'=>'retail', 'pos_type'=>'retail', 'pos_setup_completed'=>true,
                'fbr_pos_enabled'=>$archiveProduct==='fbrpos', 'inventory_enabled'=>false,
                'pos_tax_rate_cash'=>0, 'pos_tax_rate_card'=>0,
            ]);
        $archiveOwner = $user($archiveCompany, 'Synthetic Optional Archive Owner',
            'archive-owner-'.$archiveProduct.'-'.$archiveWidth.'@rc-browser.invalid', 'company_admin', 'pos_admin');
        $archiveModel = $archiveProduct === 'pos' ? \App\Models\PosTransaction::class : \App\Models\FbrPosTransaction::class;
        $archiveItemModel = $archiveProduct === 'pos' ? \App\Models\PosTransactionItem::class : \App\Models\FbrPosTransactionItem::class;
        $archiveBill = $archiveModel::forceCreate([
            'company_id'=>$archiveCompany->id, 'created_by'=>$archiveOwner->id,
            'invoice_number'=>'RC-OPTIONAL-'.$archiveProduct.'-'.$archiveWidth,
            'invoice_mode'=>'local', ($archiveProduct==='pos'?'pra_status':'fbr_status')=>'local',
            'status'=>'completed', 'subtotal'=>100, 'tax_amount'=>0, 'total_amount'=>100,
            'payment_method'=>'cash', 'business_date'=>now()->toDateString(),
        ]);
        $archiveItem = ['transaction_id'=>$archiveBill->id, 'item_name'=>'Synthetic optional support line',
            'quantity'=>1, 'unit_price'=>100, 'subtotal'=>100, 'tax_amount'=>0];
        if ($archiveProduct==='pos') $archiveItem += ['item_type'=>'product', 'item_id'=>0];
        else $archiveItem += ['total'=>100, 'tax_rate'=>0];
        $archiveItemModel::forceCreate($archiveItem);
        $archiveCases[$archiveWidth] = ['login'=>$archiveOwner->email, 'billId'=>$archiveBill->id,
            'reference'=>$archiveBill->invoice_number, 'companyId'=>$archiveCompany->id];
    }
    $optionalArchiveJourneys[] = [
        'name'=>'optional-support-copies-'.$archiveProduct, 'login'=>$archiveCases[1366]['login'],
        'password'=>$password, 'loginPath'=>$archivePrefix.'/login',
        'paths'=>[$archivePrefix.'/local-support-copies'], 'markers'=>['Optional local bill support copies','Retention OFF'],
        'optionalArchive'=>['prefix'=>$archivePrefix, 'cases'=>$archiveCases, 'validUntil'=>now()->addDays(7)->toDateString(),
            'admin'=>['login'=>$admin->email, 'password'=>$password, 'loginPath'=>'/admin/login']],
    ];
}

// Enforce the actual production policy in the disposable invoice-preview browser
// journey; application/runtime/database remain isolated and synthetic.
$fixtureEnvironment = app()->environment();
try {
    app()->instance('env', 'production');
    $policyResponse = (new \App\Http\Middleware\SecurityHeaders)->handle(
        \Illuminate\Http\Request::create('http://127.0.0.1/admin/dashboard/details/pos_transactions'),
        fn () => response('<html></html>')
    );
    $adminPreviewCsp = $policyResponse->headers->get('Content-Security-Policy');
} finally {
    app()->instance('env', $fixtureEnvironment);
}
if (!$adminPreviewCsp) throw new RuntimeException('Production CSP missing from preview fixture');

// B02 has its own fictional tenant; existing journeys and their counts stay isolated.
$b02Company = $company('Synthetic B02 shop', 'b02-company@rc-browser.invalid', 'RCB02-001', 'pos', [
    'business_category' => 'restaurant', 'pos_type' => 'restaurant',
    'feature_flags' => PosFeatureService::defaultsForCategory('restaurant'),
    'restaurant_mode' => true, 'pos_integration_mode' => 'pra', 'pos_setup_completed' => true,
    'pos_guided_flow_enabled' => false, 'inventory_enabled' => false, 'pra_reporting_enabled' => false,
    'pos_tax_rate_cash' => 16, 'pos_tax_rate_card' => 5, 'pos_tax_pricing_mode' => 'exclusive',
]);
$b02Owner = $user($b02Company, 'Synthetic B02 owner', 'b02-owner@rc-browser.invalid', 'company_admin', 'pos_admin');
$b02Plan = \App\Models\PricingPlan::create(['name' => 'Synthetic B02 package', 'product_type' => 'pos',
    'invoice_limit' => 100, 'price' => 100, 'is_trial' => false, 'deals_enabled' => true]);
\App\Models\Subscription::create(['company_id' => $b02Company->id, 'pricing_plan_id' => $b02Plan->id,
    'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDays(30)->toDateString(), 'active' => true]);
$b02Food = \App\Models\PosProduct::create(['company_id' => $b02Company->id, 'name' => 'Synthetic B02 food',
    'price' => 800, 'cost_price' => 300, 'category' => 'Food', 'is_active' => true, 'show_on_sale' => true]);
$b02Drink = \App\Models\PosProduct::create(['company_id' => $b02Company->id, 'name' => 'Synthetic B02 drink',
    'price' => 200, 'cost_price' => 30, 'category' => 'Drinks', 'is_tax_exempt' => true, 'is_active' => true, 'show_on_sale' => true]);
$b02Deal = \App\Models\PosDeal::create(['company_id' => $b02Company->id, 'name' => 'Synthetic B02 mixed meal', 'price' => 800, 'is_active' => true]);
foreach ([$b02Food, $b02Drink] as $component) DB::table('pos_deal_items')->insert([
    'deal_id' => $b02Deal->id, 'pos_product_id' => $component->id, 'quantity' => 1, 'created_at' => $now, 'updated_at' => $now,
]);

// B01 isolates each viewport's company; account review never changes a real paid term.
$b01Cases = [];
$b01Plan = \App\Models\PricingPlan::create(['name'=>'Synthetic B01 catalogue', 'product_type'=>'pos',
    'price'=>9999, 'invoice_limit'=>100, 'user_limit'=>2, 'branch_limit'=>1, 'is_active'=>true, 'is_trial'=>false]);
foreach ([1366, 390] as $b01Width) {
    $b01Company = $company('Synthetic B01 '.$b01Width, 'b01-'.$b01Width.'@rc-browser.invalid', 'RCB01-'.$b01Width, 'pos', ['is_internal_account'=>false]);
    $b01Sub = \App\Models\Subscription::create(['company_id'=>$b01Company->id, 'pricing_plan_id'=>$b01Plan->id,
        'billing_cycle'=>'annual', 'start_date'=>'2025-01-01', 'end_date'=>'2025-12-31', 'final_price'=>12499, 'active'=>true]);
    $b01Charge = \App\Models\SubscriptionInvoice::create(['company_id'=>$b01Company->id, 'subscription_id'=>$b01Sub->id,
        'amount'=>12499, 'status'=>'pending', 'due_date'=>'2025-01-01']);
    \App\Models\SubscriptionPayment::create(['subscription_invoice_id'=>$b01Charge->id, 'amount'=>200,
        'payment_method'=>'bank_transfer', 'transaction_ref'=>'RC-B01-PAY-'.$b01Width, 'paid_at'=>$now]);
    \App\Models\PaymentProof::create(['company_id'=>$b01Company->id, 'amount'=>200, 'payment_method'=>'bank_transfer',
        'reference'=>'RC-B01-PROOF-'.$b01Width, 'payment_date'=>$now, 'status'=>'pending',
        'proof_path'=>'synthetic/pruned-b01.png', 'file_pruned_at'=>$now]);
    $b01Cases[$b01Width] = ['companyId'=>$b01Company->id, 'subId'=>$b01Sub->id, 'paymentRef'=>'RC-B01-PAY-'.$b01Width,
        'proofRef'=>'RC-B01-PROOF-'.$b01Width, 'foreignRef'=>'RC-B01-PROOF-'.($b01Width===1366?390:1366)];
}

$surveyJourneys=[];
foreach ([['pos','/pos/login','/pos/dashboard','pos'],['di','/login','/dashboard','di'],['fbrpos','/fbr-pos/login','/fbr-pos/dashboard','fbrpos'],['erps','/health/login','/health/dashboard','health']] as [$product,$loginPath,$path,$route]) {
    $sc=$company('Synthetic survey '.$product,$product.'-survey-company@rc-browser.invalid','RCSV'.strtoupper($product),$product,['fbr_pos_enabled'=>$product==='fbrpos','pos_setup_completed'=>true,'business_category'=>$product==='erps'?'health':'general','health_setup_completed'=>true,'health_org_type'=>'clinic','health_modules'=>HealthModuleService::MODULES]);
    $logins=[]; $targetUsers=[];
    foreach ([1366,390] as $width) {
        $su=$user($sc,'Synthetic survey owner',$product.'-survey-'.$width.'@rc-browser.invalid','company_admin',in_array($product,['pos','fbrpos'])?'pos_admin':'',null,$product==='erps'?'health_owner':null);
        $logins[$width]=$su->email;$targetUsers[]=$su->id;
    }
    $survey=\App\Models\Survey::create(['title'=>'Synthetic scoped survey '.$product,'intro'=>'Synthetic feedback only','questions'=>[
        ['key'=>'rating','text'=>'Rate the screen','type'=>'rating','options'=>array_map(fn($n)=>['key'=>(string)$n,'label'=>(string)$n],range(1,5))],
        ['key'=>'text','text'=>'Your suggestion','type'=>'text','options'=>[]]],
        'audience'=>$product==='pos'?'pos_all':$product,'is_published'=>true,'starts_at'=>now()->subMinute(),'expires_at'=>now()->addDays(3),
        'targeting'=>['users'=>$targetUsers],'response_policy'=>'user']);
    $surveyJourneys[]=['name'=>'survey-'.$product,'login'=>$logins[1366],'password'=>$password,'loginPath'=>$loginPath,'paths'=>[$path],'markers'=>[],
        'surveyJourney'=>['id'=>$survey->id,'title'=>$survey->title,'logins'=>$logins,'path'=>$path,'route'=>$route],
        'nativeAgent'=>$product==='pos'?'TaxNestPOSApp/1.2.1':($product==='di'?'TaxNestDIApp/1.0.4':($product==='fbrpos'?'TaxNestFBRPosApp/1.2.0':null))];
}

$taxCases=[];
$fiscalToolbarCompanies=[];
$feeToggleCompanies=[];
foreach([1366,390] as $width){
    $taxCompany=$company('Synthetic tax integration '.$width,'tax-integration-'.$width.'@rc-browser.invalid',str_pad('92'.$width,7,'0',STR_PAD_RIGHT),'pos',[
        'business_category'=>'restaurant','pos_type'=>'restaurant','restaurant_mode'=>true,'pos_setup_completed'=>true,
        'feature_flags'=>array_merge(PosFeatureService::defaultsForCategory('restaurant'),['inventory'=>false]),
        'inventory_enabled'=>false,'pra_reporting_enabled'=>true,'pra_environment'=>'sandbox','pra_pos_id'=>'10000',
        'province'=>'Punjab','address'=>'Synthetic integration street','receipt_printer_size'=>$width===390?'58mm':'80mm']);
    // Isolated, synthetic registration for the one-click preference round trip.
    // No credentials, submissions or sales. Leave the unverified fixture intact.
    $feeCompany = $company('Synthetic fee toolbar '.$width, 'fee-toolbar-'.$width.'@rc-browser.invalid',
        str_pad('94'.$width, 7, '0', STR_PAD_RIGHT), 'pos', ['pra_reporting_enabled' => true]);
    $feeToggleCompanies[$width] = $feeCompany->id;
    $at = now()->utc();
    $posId = '71'.$width;
    DB::table('pos_ims_profiles')->insert([
        'company_id' => $feeCompany->id, 'enabled' => true, 'environment' => 'production',
        'production_pos_id' => $posId, 'production_confirmed_at' => $at->copy()->subDays(4),
    ]);
    $fiscalToolbarCompanies[$width]=$taxCompany->id;
    $taxOwner=$user($taxCompany,'Synthetic integration owner','tax-integration-owner-'.$width.'@rc-browser.invalid','company_admin','pos_admin');
    $taxBill=\App\Models\PosTransaction::forceCreate(['company_id'=>$taxCompany->id,'invoice_number'=>'SYN-TAX-'.$width,'status'=>'completed',
        'invoice_mode'=>'pra','transaction_type'=>'sale','subtotal'=>100,'tax_amount'=>16,'total_amount'=>116,'discount_amount'=>0,
        'payment_method'=>'cash','pra_status'=>'submitted','pra_invoice_number'=>'SYN-PRA-'.$width]);
    \App\Models\PosTransactionItem::forceCreate(['transaction_id'=>$taxBill->id,'item_type'=>'product','item_name'=>'Synthetic meal',
        'quantity'=>2,'unit_price'=>50,'subtotal'=>100,'taxable_base'=>100,'exempt_base'=>0,'tax_amount'=>16,'tax_rate'=>16]);
    // Receipt-only acknowledgement is synthetic evidence, never a regulator call.
    $dualBill=$taxBill->replicate(); $dualBill->invoice_number='SYN-DUAL-'.$width; $dualBill->save();
    foreach($taxBill->items as $item){$copy=$item->replicate();$copy->transaction_id=$dualBill->id;$copy->save();}
    \App\Models\PosDiSandboxSubmission::create(['company_id'=>$taxCompany->id,'source_transaction_id'=>$dualBill->id,
        'created_by'=>$taxOwner->id,'environment'=>'sandbox','state'=>'accepted','snapshot'=>[],
        'sandbox_invoice_number'=>'SYN-FBR-'.$width,'attempts'=>[]]);
    $legacyBill=$taxBill->replicate();$legacyBill->invoice_number='SYN-RECOVER-'.$width;
    $legacyBill->tax_inclusive=false;$legacyBill->tax_rate=16;$legacyBill->save();
    foreach($taxBill->items as $item){$copy=$item->replicate();$copy->transaction_id=$legacyBill->id;
        $copy->taxable_base=null;$copy->exempt_base=null;$copy->save();}
    // Fictional central-portal evidence: no regulator or local IMS request.
    $portalBill=$taxBill->replicate();$portalBill->invoice_number='SYN-PORTAL-BILL-'.$width;$portalBill->save();
    foreach($taxBill->items as $item){$copy=$item->replicate();$copy->transaction_id=$portalBill->id;$copy->save();}
    $portalSnapshot=\App\Services\PosFiscalSnapshot::capture($taxCompany,$portalBill,true);
    $portalSnapshot['pos_id']=12345;
    $portalRecord=\App\Models\PosImsSubmission::create(['company_id'=>$taxCompany->id,'source_transaction_id'=>$portalBill->id,
        'created_by'=>$taxOwner->id,'environment'=>'sandbox','connection_mode'=>'fiscal_device',
        'state'=>'verification_required','snapshot'=>$portalSnapshot,'attempts'=>[['at'=>now()->toIso8601String(),
            'state'=>'verification_required','error_codes'=>[],'diagnostic'=>'invalid_json_result']]]);
    $portalPayload=app(\App\Services\PosImsReportingService::class)->template($portalRecord);
    foreach($portalPayload['Items'] as &$line){$line['TaxRate']=16;$line['TaxCharged']=16;$line['TotalAmount']=116;}unset($line);
    $portalPayload['TotalTaxCharged']=16;$portalPayload['TotalBillAmount']=116;
    $portalRecord->update(['payload'=>$portalPayload]);
    $taxCases[$width]=['login'=>$taxOwner->email,'bill'=>$taxBill->id,'dualBill'=>$dualBill->id,'legacyBill'=>$legacyBill->id,
        'portal'=>['id'=>$portalRecord->id,'usin'=>$portalPayload['USIN'],'date'=>substr($portalPayload['DateTime'],0,10),
            'reference'=>'SYN-PORTAL-'.$width]];
}
$reviewedDeviceProofCases=[];
foreach ([1366,390] as $proofWidth) {
    $proofCompany=$company('Synthetic Device Review '.$proofWidth,'proof-company-'.$proofWidth.'@rc-browser.invalid','RCPROOF'.$proofWidth,'pos',['pra_reporting_enabled'=>false,'pos_setup_completed'=>true]);
    DB::table('pos_agent_devices')->insert(['company_id'=>$proofCompany->id,'device_uid'=>'Synthetic-Browser-Device-'.$proofWidth,'created_at'=>now(),'updated_at'=>now()]);
    $proofReviewer=AdminUser::create(['name'=>'Synthetic Proof Reviewer '.$proofWidth,'email'=>'proof-reviewer-'.$proofWidth.'@rc-browser.invalid','password'=>$password,'role'=>'super_admin']);
    $proofSupport=AdminUser::create(['name'=>'Synthetic Proof Support '.$proofWidth,'email'=>'proof-support-'.$proofWidth.'@rc-browser.invalid','password'=>$password,'role'=>'support']);
    $reviewedDeviceProofCases[$proofWidth]=['companyId'=>$proofCompany->id,'login'=>$proofReviewer->email,'support'=>$proofSupport->email];
}
$reviewedDeviceProofCases[1366]['foreignCompanyId']=$reviewedDeviceProofCases[390]['companyId'];
$reviewedDeviceProofCases[390]['foreignCompanyId']=$reviewedDeviceProofCases[1366]['companyId'];
$cashierPolicyCases=[];
foreach ([1366,390] as $policyWidth) {
    $policyCompany=$company('Synthetic Cashier Policy '.$policyWidth,'policy-company-'.$policyWidth.'@rc-browser.invalid','RCPOLICY'.$policyWidth,'pos',[
        'pos_integration_mode'=>'pra','pra_reporting_enabled'=>false,'pos_setup_completed'=>true,'pos_tax_rate_cash'=>16,'pos_tax_rate_card'=>5]);
    $policyPlan=\App\Models\PricingPlan::create(['name'=>'Synthetic cashier policy '.$policyWidth,'product_type'=>'pos','price'=>100,'invoice_limit'=>100]);
    \App\Models\Subscription::create(['company_id'=>$policyCompany->id,'pricing_plan_id'=>$policyPlan->id,'active'=>true,'start_date'=>now()->subDay()->toDateString(),'end_date'=>now()->addDays(30)->toDateString()]);
    $policyOwner=$user($policyCompany,'Synthetic Policy Owner','policy-owner-'.$policyWidth.'@rc-browser.invalid','company_admin','pos_admin');
    $policyCashier=$user($policyCompany,'Synthetic Policy Cashier','policy-cashier-'.$policyWidth.'@rc-browser.invalid','user','pos_cashier');
    $policyAdmin=$user($policyCompany,'Synthetic Policy Admin','policy-admin-'.$policyWidth.'@rc-browser.invalid','user','pos_admin');
    $cashierPolicyCases[$policyWidth]=['owner'=>$policyOwner->email,'cashier'=>$policyCashier->email,'admin'=>$policyAdmin->email,'cashierId'=>$policyCashier->id];
}
$cashierPolicyCases[1366]['foreignId']=$cashierPolicyCases[390]['cashierId'];
$cashierPolicyCases[390]['foreignId']=$cashierPolicyCases[1366]['cashierId'];
$staffCases=[];
foreach ([1366,390] as $staffWidth) {
    $staffCompany=$company('Synthetic Staff Approval '.$staffWidth,'staff-company-'.$staffWidth.'@rc-browser.invalid','RCSTAFF'.$staffWidth,'pos',[
        'pos_integration_mode'=>'pra','pra_reporting_enabled'=>false,'pos_setup_completed'=>true,'pos_tax_rate_cash'=>16,'pos_tax_rate_card'=>5]);
    $staffPlan=\App\Models\PricingPlan::create(['name'=>'Synthetic staff acceptance '.$staffWidth,'product_type'=>'pos','price'=>100,'invoice_limit'=>100]);
    \App\Models\Subscription::create(['company_id'=>$staffCompany->id,'pricing_plan_id'=>$staffPlan->id,'active'=>true,'start_date'=>now()->subDay()->toDateString(),'end_date'=>now()->addDays(30)->toDateString()]);
    $staffOwner=$user($staffCompany,'Synthetic Staff Owner','staff-owner-'.$staffWidth.'@rc-browser.invalid','company_admin','pos_admin');
    $staffCashier=$user($staffCompany,'Synthetic Staff Cashier','staff-cashier-'.$staffWidth.'@rc-browser.invalid','user','pos_cashier');
    $staffCases[$staffWidth]=['owner'=>$staffOwner->email,'cashier'=>$staffCashier->email,'employee'=>$staffCashier->id];
}
$securityCases=[];
foreach ([1366,390] as $securityWidth) {
    $billingViewer=AdminUser::create(['name'=>'Synthetic billing viewer '.$securityWidth,
        'email'=>'billing-viewer-'.$securityWidth.'@rc-browser.invalid','password'=>\Illuminate\Support\Facades\Hash::make($password),'role'=>'viewer']);
    $securityCases[$securityWidth]['billingViewer']=$billingViewer->email;
    $viewerCompany=$company('Synthetic viewer revocation '.$securityWidth,
        'viewer-revocation-'.$securityWidth.'@rc-browser.invalid','RCVIEW'.$securityWidth,'pos',[
            'pos_setup_completed'=>true,'pos_integration_mode'=>'local']);
    $viewer=$user($viewerCompany,'Synthetic Local Bills Viewer',
        'local-viewer-revoke-'.$securityWidth.'@rc-browser.invalid','employee','local_viewer');
    $securityCases[$securityWidth]['viewer']=[
        'companyId'=>$viewerCompany->id,'userId'=>$viewer->id,'email'=>$viewer->email,
        'newPassword'=>'SyntheticViewerNew!'.bin2hex(random_bytes(12)),'admin'=>$admin->email,
    ];
    foreach (['incomplete','ready','reset'] as $setupState) {
        $setupCompany=$company('Synthetic setup '.$setupState.' '.$securityWidth,'setup-'.$setupState.'-'.$securityWidth.'@rc-browser.invalid',
            'RCSET'.$setupState.$securityWidth,'di',['onboarding_completed'=>false,
                'fbr_sandbox_token'=>$setupState==='ready'?'FICTIONAL_LOCAL_ONLY_TOKEN':null]);
        $setupUser=$user($setupCompany,'Synthetic setup owner','setup-owner-'.$setupState.'-'.$securityWidth.'@rc-browser.invalid','company_admin');
        $securityCases[$securityWidth][$setupState]=$setupUser->email;
        if ($setupState==='ready') {
            \App\Models\Branch::create(['company_id'=>$setupCompany->id,'name'=>'Existing fictional branch']);
            \App\Models\Product::create(['company_id'=>$setupCompany->id,'name'=>'Existing fictional product','hs_code'=>'0000.0000']);
            \App\Models\Invoice::create(['company_id'=>$setupCompany->id,'buyer_name'=>'Fictional draft buyer']);
        }
        if ($setupState==='reset') {
            $setupToken=bin2hex(random_bytes(32));
            DB::table('password_reset_otps')->insert(['email'=>$setupUser->email,'otp'=>'123456','token'=>$setupToken,
                'product_type'=>'di','used'=>false,'expires_at'=>now()->addHours(4),'created_at'=>now(),'updated_at'=>now()]);
            $securityCases[$securityWidth]['reset']=['email'=>$setupUser->email,'token'=>$setupToken,
                'newPassword'=>'SyntheticNew!'.bin2hex(random_bytes(12)),
                'companyId'=>$setupCompany->id,'userId'=>$setupUser->id];
            $expiredExport=\App\Models\AuditPack::create(['company_id'=>$setupCompany->id,'user_id'=>$setupUser->id,
                'date_from'=>'2026-01-01','date_to'=>'2026-01-31','status'=>'ready','progress'=>100]);
            $expiredExport->forceFill(['created_at'=>now()->subDays(8),
                'file_path'=>'audit-packs/company_'.$setupCompany->id.'/fbr-audit-pack-'.$expiredExport->id.'.zip','file_size'=>18])->save();
            \Illuminate\Support\Facades\Storage::disk('local')->put($expiredExport->file_path,'SYNTHETIC ZIP DATA');
            $securityCases[$securityWidth]['reset']['expiredPackId']=$expiredExport->id;
            DB::table('invoices')->insert(['company_id'=>$setupCompany->id,
                'invoice_number'=>'RC-EXPORT-'.$securityWidth,'internal_invoice_number'=>'RC-EXPORT-'.$securityWidth,
                'invoice_date'=>now()->toDateString(),'status'=>'locked','fbr_status'=>'sandbox',
                'buyer_name'=>'Fictional export buyer','total_amount'=>0,'total_sales_tax'=>0,'total_value_excluding_st'=>0,
                'created_at'=>now(),'updated_at'=>now()]);
            $pendingExport=\App\Models\AuditPack::create(['company_id'=>$setupCompany->id,'user_id'=>$setupUser->id,
                'date_from'=>now()->toDateString(),'date_to'=>now()->toDateString(),'status'=>'pending']);
            $pendingExport->forceFill(['updated_at'=>now()->subMinute()])->save(['timestamps'=>false]);
            $securityCases[$securityWidth]['reset']['pendingPackId']=$pendingExport->id;
            $supportCase=\App\Models\SupportCase::create([
                'company_id'=>$setupCompany->id,'assigned_admin_id'=>$admin->id,'opened_by_admin_id'=>$admin->id,
                'source_box'=>'inbox','source_uid'=>900000+$securityWidth,
                'source_message_id'=>'<synthetic-support-'.$securityWidth.'@rc-browser.invalid>',
                'subject'=>'Synthetic support lifecycle '.$securityWidth,'status'=>\App\Models\SupportCase::STATUS_OPEN,
                'opened_at'=>now(),
            ]);
            \App\Models\SupportCaseEvent::create([
                'support_case_id'=>$supportCase->id,'actor_admin_id'=>$admin->id,'event_type'=>'opened',
                'from_status'=>null,'to_status'=>\App\Models\SupportCase::STATUS_OPEN,
                'note'=>'Synthetic browser fixture case.','occurred_at'=>now(),
            ]);
            $securityCases[$securityWidth]['supportAdmin']=$admin->email;
            $securityCases[$securityWidth]['supportCaseId']=$supportCase->id;
            $relatedSupportCase=\App\Models\SupportCase::create([
                'company_id'=>$setupCompany->id,'assigned_admin_id'=>$admin->id,'opened_by_admin_id'=>$admin->id,
                'source_box'=>'inbox','source_uid'=>910000+$securityWidth,'subject'=>'Synthetic duplicate message '.$securityWidth,
                'status'=>'open','opened_at'=>now(),
            ]);
            $securityCases[$securityWidth]['relatedSupportCaseId']=$relatedSupportCase->id;
        }
    }
}
// Usage metadata is generated by the accounting service only; never call a provider.
$expenseCases=[];
foreach([1366,390] as $width){
 $reviewer=AdminUser::create(['name'=>'Synthetic Expense Owner '.$width,'email'=>'expense-owner-'.$width.'@rc-browser.invalid','password'=>$password,'role'=>'super_admin']);
 $support=AdminUser::create(['name'=>'Synthetic Expense Support '.$width,'email'=>'expense-support-'.$width.'@rc-browser.invalid','password'=>$password,'role'=>'support']);
 $expenseCases[$width]=['login'=>$reviewer->email,'support'=>$support->email];
}
$pilotFiscalCases=[];
foreach([1366,390] as $fiscalWidth){
 $fiscalAdmin=AdminUser::create(['name'=>'Synthetic Fiscal Reviewer '.$fiscalWidth,'email'=>'pilot-fiscal-admin-'.$fiscalWidth.'@rc-browser.invalid','password'=>$password,'role'=>'super_admin']);
 $fiscalSupport=AdminUser::create(['name'=>'Synthetic Fiscal Support '.$fiscalWidth,'email'=>'pilot-fiscal-support-'.$fiscalWidth.'@rc-browser.invalid','password'=>$password,'role'=>'support']);
 $pilotFiscalCases[$fiscalWidth]=['login'=>$fiscalAdmin->email,'support'=>$fiscalSupport->email,'companies'=>[]];
 foreach(['education'=>'school','clinic'=>'hospital'] as $fiscalCategory=>$fiscalLabel){
  $fiscalCompany=$company('Synthetic fiscal '.$fiscalLabel.' '.$fiscalWidth,'pilot-fiscal-'.$fiscalLabel.'-'.$fiscalWidth.'@rc-browser.invalid','RCPFC'.$fiscalLabel.$fiscalWidth,'fbrpos',['pos_type'=>$fiscalCategory,'business_category'=>$fiscalCategory,'pos_setup_completed'=>true,'fbr_pos_enabled'=>true,'fbr_reporting_enabled'=>false,'pra_reporting_enabled'=>false]);
  $fiscalOwner=$user($fiscalCompany,'Synthetic fiscal tenant','pilot-fiscal-owner-'.$fiscalLabel.'-'.$fiscalWidth.'@rc-browser.invalid','company_admin','pos_admin');
  $pilotFiscalCases[$fiscalWidth]['companies'][]=['id'=>$fiscalCompany->id,'category'=>$fiscalLabel,'owner'=>$fiscalOwner->email];
 }
}
$aiUsageCases=[];
foreach ([1366,390] as $width) {
    $reviewer=AdminUser::create(['name'=>'Synthetic AI reviewer '.$width,'email'=>'ai-reviewer-'.$width.'@rc-browser.invalid','password'=>$password,'role'=>'super_admin']);
    $support=AdminUser::create(['name'=>'Synthetic AI support '.$width,'email'=>'ai-support-'.$width.'@rc-browser.invalid','password'=>$password,'role'=>'support']);
    $aiUsageCases[$width]=['admin'=>$reviewer->email,'support'=>$support->email,'panels'=>[]];
    foreach (['pos','fbrpos'] as $product) {
        $category=$product==='pos'?'retail':'education';
        $c=$company('Synthetic AI usage '.$product.' '.$width,'ai-company-'.$product.'-'.$width.'@rc-browser.invalid','RCAI'.$product.$width,$product,['pos_type'=>$category,'business_category'=>$category,'pos_setup_completed'=>true,'fbr_pos_enabled'=>$product==='fbrpos','pra_reporting_enabled'=>false,'fbr_reporting_enabled'=>false]);
        $owner=$user($c,'Synthetic usage owner','ai-owner-'.$product.'-'.$width.'@rc-browser.invalid','company_admin','pos_admin');
        $cashier=$user($c,'Synthetic usage cashier','ai-cashier-'.$product.'-'.$width.'@rc-browser.invalid','employee','pos_cashier');
        DB::table('madadgar_budget_policies')->insert(['company_id'=>$c->id,'model'=>'gpt-4o-mini','currency'=>'USD','input_per_million'=>'1.000000','output_per_million'=>'1.000000','monthly_budget'=>'0.001000','configured_by'=>$reviewer->id,'created_at'=>now(),'updated_at'=>now()]);
        \App\Services\MadadgarUsage::local($c,'local',3);
        $event=\App\Services\MadadgarUsage::begin($c,100,600);
        \App\Services\MadadgarUsage::finish($event,10,['prompt_tokens'=>12,'completion_tokens'=>8]);
        $uncertain=\App\Services\MadadgarUsage::begin($c,100,600);
        \App\Services\MadadgarUsage::finish($uncertain,11,null,'provider_transport_error');
        try { \App\Services\MadadgarUsage::begin($c,100,600); throw new RuntimeException('Synthetic cap did not block'); }
        catch (RuntimeException $e) { if($e->getMessage()!=='Madadgar company AI budget unavailable')throw $e; }
        $aiUsageCases[$width]['panels'][]=['companyId'=>$c->id,'companyName'=>$c->name,'login'=>$owner->email,'cashier'=>$cashier->email,'prefix'=>$product==='pos'?'/pos':'/fbr-pos'];
    }
}
// Synthetic frozen-close and recipe evidence; never dispatches PRA or an AI provider.
$praReadCases=[];
foreach([1366,390] as $width){
 $flags=PosFeatureService::defaultsForCategory('restaurant');foreach(['inventory','recipes','kitchen','kot'] as $flag)$flags[$flag]=true;
 $c=$company('Synthetic PRA reads '.$width,'pra-read-'.$width.'@rc-browser.invalid','RCPRAREAD'.$width,'pos',['business_category'=>'restaurant','pos_type'=>'restaurant','restaurant_mode'=>true,'pos_setup_completed'=>true,'pra_reporting_enabled'=>false,'feature_flags'=>$flags]);
 $o=$user($c,'Synthetic read owner','pra-read-owner-'.$width.'@rc-browser.invalid','company_admin','pos_admin');
 $cashier=$user($c,'Synthetic read cashier','pra-read-cashier-'.$width.'@rc-browser.invalid','user','pos_cashier');
 $branches=[];foreach(['A','B'] as $label)$branches[$label]=DB::table('branches')->insertGetId(['company_id'=>$c->id,'name'=>'Synthetic Recipe '.$label,'is_active'=>true,'is_head_office'=>$label==='A','created_at'=>$now,'updated_at'=>$now]);
 $o->forceFill(['default_branch_id'=>$branches['A']])->save();$cashier->forceFill(['default_branch_id'=>$branches['A']])->save();
 DB::table('branch_user')->insert(['user_id'=>$cashier->id,'branch_id'=>$branches['A'],'access_level'=>'full','created_at'=>$now,'updated_at'=>$now]);
 $product=\App\Models\PosProduct::forceCreate(['company_id'=>$c->id,'name'=>'SYNTHETIC-PRIVATE-RECIPE-'.$width,'price'=>100,'is_active'=>true,'is_tax_exempt'=>false]);
 $ingredient=DB::table('ingredients')->insertGetId(['company_id'=>$c->id,'name'=>'SYNTHETIC-PRIVATE-INGREDIENT','unit'=>'kg','base_unit'=>'kg','cost_per_unit'=>10,'current_stock'=>11,'min_stock_level'=>0,'is_active'=>true,'created_at'=>$now,'updated_at'=>$now]);
 DB::table('product_recipes')->insert(['company_id'=>$c->id,'product_id'=>$product->id,'ingredient_id'=>$ingredient,'quantity_needed'=>2,'waste_percent'=>10,'is_active'=>true,'created_at'=>$now,'updated_at'=>$now]);
 DB::table('ingredient_stocks')->insert(['company_id'=>$c->id,'ingredient_id'=>$ingredient,'branch_id'=>$branches['A'],'quantity'=>4.4,'created_at'=>$now,'updated_at'=>$now]);
 DB::table('pos_day_close_reports')->insert(['company_id'=>$c->id,'branch_id'=>$branches['A'],'report_date'=>now(config('reporting_connector.timezone','Asia/Karachi'))->toDateString(),'report_number'=>'SYN-READ-'.$width,'cash_amount'=>123,'expected_cash'=>123,'counted_cash'=>120,'cash_variance'=>-3,'closed_by'=>$o->id,'created_at'=>$now,'updated_at'=>$now]);
 $praReadCases[$width]=['login'=>$o->email,'cashier'=>$cashier->email,'company'=>$c->id,'campus'=>$branches['A'],'otherCampus'=>$branches['B'],'product'=>$product->id];
}
foreach([1366=>390,390=>1366] as $width=>$other){$praReadCases[$width]['foreignCompany']=$praReadCases[$other]['company'];$praReadCases[$width]['foreignCampus']=$praReadCases[$other]['campus'];}

$diReadCases=[];
foreach([1366,390] as $width){
    $readCompany=$company('Synthetic DI read '.$width,'di-read-company-'.$width.'@rc-browser.invalid','RCDIREAD'.$width,'di', [
        // Synthetic labels only. Neither tenant has a fiscal connection or submits invoices.
        'fbr_environment' => $width === 1366 ? 'sandbox' : 'production',
    ]);
    $readOwner=$user($readCompany,'Synthetic DI read owner','di-read-owner-'.$width.'@rc-browser.invalid','company_admin');
    $readCashier=$user($readCompany,'Synthetic DI read cashier','di-read-cashier-'.$width.'@rc-browser.invalid','user','pos_cashier');
    foreach(['locked'=>$width===1366?321:654,'draft'=>999] as $status=>$total){
        \App\Models\Invoice::withoutEvents(fn()=>\App\Models\Invoice::withoutGlobalScopes()->create(['company_id'=>$readCompany->id,'invoice_number'=>'SYN-READ-'.$width.'-'.$status,'buyer_name'=>'SYNTHETIC-PRIVATE-BUYER-'.$width,'buyer_ntn'=>'','buyer_address'=>'Synthetic address','status'=>$status,'total_amount'=>$total,'total_value_excluding_st'=>$total,'total_sales_tax'=>0,'document_type'=>'Sale Invoice','created_at'=>$now,'updated_at'=>$now]));
    }
    $diReadCases[$width]=['login'=>$readOwner->email,'cashier'=>$readCashier->email,'company'=>$readCompany->id,'total'=>$width===1366?'321.00':'654.00','foreignTotal'=>$width===1366?'654.00':'321.00'];
}
foreach([1366=>390,390=>1366] as $width=>$other)$diReadCases[$width]['foreignCompany']=$diReadCases[$other]['company'];
$privateProfileCases = [];
foreach ([1366, 390] as $width) {
    $profileCompany = $company('Synthetic private profile '.$width, 'private-profile-'.$width.'@rc-browser.invalid', 'RCPROFILE'.$width, 'di');
    $profileOwner = $user($profileCompany, 'Synthetic profile owner', 'private-profile-owner-'.$width.'@rc-browser.invalid', 'company_admin');
    $privateProfileCases[$width] = ['login'=>$profileOwner->email, 'companyName'=>$profileCompany->name, 'companyId'=>$profileCompany->id];
}
$greetingCases = [];
foreach ([1366, 390] as $width) {
    $greetCompany = $company('Synthetic greeting workspace '.$width, 'greeting-'.$width.'@rc-browser.invalid', 'RCGREET'.$width, 'di');
    $greetOwner = $user($greetCompany, 'Synthetic greeting owner', 'greeting-owner-'.$width.'@rc-browser.invalid', 'company_admin');
    $greetingCases[$width] = ['login'=>$greetOwner->email];
}
// Keep synthetic media in existing disposable storage, never mutate committed public/videos.
File::ensureDirectoryExists(storage_path('app/public/rc-browser-tutorials'));
File::copy(base_path('tests/Fixtures/media/tutorial-playback.webm'), storage_path('app/public/rc-browser-tutorials/rc-onboarding-synthetic.webm'));
File::put(storage_path('app/public/rc-browser-tutorials/rc-onboarding-synthetic.vtt'),
    "WEBVTT\n\nNOTE ".str_repeat('x', 8400)."\n\n00:00.000 --> 00:03.900\nیہ تربیتی ویڈیو ہے۔\n");
foreach (['di'=>'Synthetic searchable guide', 'nestpos'=>'Synthetic PRA playback', 'fbrpos'=>'Synthetic FBR playback'] as $product=>$title) {
    \App\Models\TutorialVideo::create([
        'slug'=>'rc-onboarding-synthetic-'.$product, 'product'=>$product, 'title'=>$title,
        'description'=>'Synthetic accessibility acceptance only', 'category'=>'shuruat',
        'video_url'=>'/storage/rc-browser-tutorials/rc-onboarding-synthetic.webm',
        'caption_path'=>'/storage/rc-browser-tutorials/rc-onboarding-synthetic.vtt', 'caption_language'=>'ur',
        'is_published'=>true, 'show_public'=>$product==='di', 'controls_applied'=>true,
        'transcript'=>'Synthetic transcript only', 'release_version'=>'synthetic-build', 'reviewed_on'=>'2026-01-01',
    ]);
}
// Synthetic state fixtures only: no fiscal transport is invoked or configured.
$diInventoryCases=[];
foreach ([1366,390] as $width) {
    $stockCompany=$company('Synthetic DI stock '.$width,'di-stock-'.$width.'@rc-browser.invalid','RCDISTOCK'.$width,'di',['inventory_enabled'=>true]);
    $stockOwner=$user($stockCompany,'Synthetic stock owner','di-stock-owner-'.$width.'@rc-browser.invalid','company_admin');
    $stockProduct=\App\Models\Product::withoutGlobalScopes()->create(['company_id'=>$stockCompany->id,'name'=>'Synthetic DI KG stock '.$width,'hs_code'=>'33049900','uom'=>'KG','is_active'=>true,'default_price'=>100,'default_tax_rate'=>0]);
    DB::table('inventory_stocks')->insert(['company_id'=>$stockCompany->id,'product_id'=>$stockProduct->id,'branch_id'=>null,'quantity'=>'100.0000','min_stock_level'=>0,'avg_purchase_price'=>0,'last_purchase_price'=>0,'created_at'=>$now,'updated_at'=>$now]);
    $stockCases=[];
    foreach (['posted'=>['50.0000','production'],'sandbox'=>['25.0000','sandbox'],'hold'=>['10.1234','production']] as $kind=>[$quantity,$environment]) {
        $invoice=\App\Models\Invoice::withoutGlobalScopes()->create(['company_id'=>$stockCompany->id,'invoice_number'=>'SYN-DI-STOCK-'.$width.'-'.$kind,'buyer_name'=>'Synthetic stock buyer','buyer_ntn'=>'','buyer_address'=>'Synthetic address','total_amount'=>round((float)$quantity*100,2),'total_value_excluding_st'=>round((float)$quantity*100,2),'total_sales_tax'=>0,'status'=>'draft','document_type'=>'Sale Invoice','inventory_enabled_snapshot'=>true,'inventory_environment_snapshot'=>$environment]);
        $invoice->items()->create(['hs_code'=>'33049900','description'=>'Synthetic stock line','quantity'=>$quantity,'price'=>100,'tax'=>0,'default_uom'=>'KG','inventory_snapshot'=>['version'=>1,'company_id'=>$stockCompany->id,'product_id'=>$stockProduct->id,'branch_id'=>null,'base_uom'=>'KG','base_quantity'=>$quantity,'source_invoice_item_id'=>null]]);
        \App\Services\DiFiscalSubmissionState::accepted($invoice,'SYNTHETIC-NOT-REGULATOR-'.$width.'-'.$kind,$environment,'synthetic_browser_fixture');
        if($kind==='hold') {
            // Simulate an acknowledged fixture whose local projection has not completed.
            $invoice->inventory_posting_state='reconciliation_hold';
            $invoice->save();
            $invoice->refresh()->load('items'); // Sign durable DB defaults, not an incompletely hydrated factory model.
            $invoice->integrity_hash=\App\Services\IntegrityHashService::generate($invoice);
            $invoice->save();
        } else \App\Services\DiInvoiceInventory::saveAccepted($invoice);
        $stockCases[$kind]=['id'=>$invoice->id,'reference'=>$invoice->internal_invoice_number??$invoice->invoice_number,'ack'=>$invoice->fbr_invoice_number];
    }
    $diInventoryCases[$width]=['login'=>$stockOwner->email,'product'=>$stockProduct->id,'invoices'=>$stockCases];
}
foreach([1366=>390,390=>1366] as $width=>$other) {
    $diInventoryCases[$width]['foreignInvoice']=$diInventoryCases[$other]['invoices']['posted']['id'];
    $diInventoryCases[$width]['foreignProduct']=$diInventoryCases[$other]['product'];
}

// Deterministic company-read acceptance. Provider mode is local; credentials untouched.
\App\Models\SystemSetting::set('madadgar_enabled','1');
\App\Models\SystemSetting::set('madadgar_mode','local');
$madadgarReadCases=[];
foreach ([1366,390] as $width) {
    $readSchool=$company('Synthetic scoped school '.$width,'read-school-'.$width.'@rc-browser.invalid','RCREAD'.$width,'fbrpos',['business_category'=>'education','pos_type'=>'education','fbr_pos_enabled'=>true,'fbr_reporting_enabled'=>false,'fbr_pos_environment'=>'sandbox','pos_setup_completed'=>true,'feature_flags'=>PosFeatureService::defaultsForCategory('education')]);
    \App\Models\Subscription::create(['company_id'=>$readSchool->id,'active'=>true,'override_type'=>'lifetime','start_date'=>$now,'end_date'=>now()->addYear()]);
    $readOwner=$user($readSchool,'Synthetic scoped owner','read-owner-'.$width.'@rc-browser.invalid','company_admin','pos_admin');
    $readCashier=$user($readSchool,'Synthetic scoped cashier','read-cashier-'.$width.'@rc-browser.invalid','user','pos_cashier');
    $readCampuses=[];
    foreach (['A'=>12345,'B'=>99999] as $label=>$amount) {
        $branch=DB::table('branches')->insertGetId(['company_id'=>$readSchool->id,'name'=>'Synthetic Read Campus '.$label,'is_active'=>true,'is_head_office'=>$label==='A','created_at'=>$now,'updated_at'=>$now]);
        $readCampuses[$label]=$branch;
        DB::table('school_fee_receipts')->insert(['company_id'=>$readSchool->id,'branch_id'=>$branch,'collected_by'=>$readOwner->id,'request_key'=>(string)\Illuminate\Support\Str::uuid(),'student_reference'=>'SYNTHETIC-PRIVATE-READ-'.$label,'fee_head'=>'tuition','amount_paisa'=>$amount,'payment_method'=>'cash','collected_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
    }
    $readOwner->forceFill(['default_branch_id'=>$readCampuses['A']])->save();
    $readCashier->forceFill(['default_branch_id'=>$readCampuses['A']])->save();
    DB::table('branch_user')->insert(['user_id'=>$readCashier->id,'branch_id'=>$readCampuses['A'],'access_level'=>'full','created_at'=>$now,'updated_at'=>$now]);
    $madadgarReadCases[$width]=['login'=>$readOwner->email,'cashier'=>$readCashier->email,'campus'=>$readCampuses['A'],'otherCampus'=>$readCampuses['B'],'company'=>$readSchool->id,'date'=>now()->toDateString()];
}
foreach([1366=>390,390=>1366] as $width=>$other)$madadgarReadCases[$width]['foreignCompany']=$madadgarReadCases[$other]['company'];

$policyCases=[];
foreach([1366,390] as $width){
    $policyCompany=$company('Synthetic prospective policy '.$width,'policy-company-'.$width.'@rc-browser.invalid','RCPOLICY'.$width,'di',['is_internal_account'=>false,'onboarding_completed'=>true]);
    $policyOwner=$user($policyCompany,'Synthetic policy owner','policy-owner-'.$width.'@rc-browser.invalid','company_admin');
    $policyPlan=\App\Models\PricingPlan::create(['name'=>'Synthetic selected trial '.$width,'product_type'=>'di','price'=>1000,'invoice_limit'=>25,'is_trial'=>false,'is_public'=>true]);
    $policySubscription=\App\Services\TrialSubscriptionService::ensureSelectedTrial($policyCompany->id,'di',$policyPlan->id);
    $policyCases[$width]=['login'=>$policyOwner->email,'terms'=>\App\Services\ProspectiveSubscriptionPolicy::display($policySubscription),'plan'=>$policyPlan->name];
}
require __DIR__.'/lib/prospective-reminder-fixture.php';
$billingSelectionCases = [];
foreach ([1366,390] as $width) {
    $billingCompany = $company('Synthetic Billing Selection '.$width, 'billing-selection-'.$width.'@rc-browser.invalid', 'RCBILLSEL'.$width, 'di',
        ['is_internal_account' => false, 'onboarding_completed' => true]);
    $billingOwner = $user($billingCompany, 'Synthetic Billing Owner', 'billing-owner-'.$width.'@rc-browser.invalid', 'company_admin');
    $oldPlan = \App\Models\PricingPlan::create(['name' => 'Synthetic Original '.$width, 'product_type' => 'di',
        'price' => 100, 'invoice_limit' => 25, 'is_trial' => false, 'is_public' => true]);
    \App\Models\Subscription::create(['company_id' => $billingCompany->id, 'pricing_plan_id' => $oldPlan->id, 'active' => true,
        'start_date' => now()->subDay(), 'end_date' => now()->addMonths(6), 'billing_cycle' => 'annual', 'final_price' => 1000]);
    $nextPlan = \App\Models\PricingPlan::create(['name' => 'Synthetic Selected '.$width, 'product_type' => 'di',
        'price' => 200, 'invoice_limit' => 50, 'is_trial' => false, 'is_public' => true]);
    $billingSelectionCases[$width] = ['login' => $billingOwner->email, 'planId' => $nextPlan->id, 'original' => $oldPlan->name, 'originalPlanId' => $oldPlan->id];
    $publicPlans=[];
    foreach(['di','pos','fbrpos','erps'] as $signupProduct){
        // POS/FBR deliberately expose only their canonical sellable packages.
        // Do not invent a plan that the actual signup correctly refuses to offer.
        $signupPlan=match($signupProduct){
            'pos'=>\App\Services\PosPlanComparisonService::plans()->first(),
            'fbrpos'=>\App\Services\FbrPosPlanComparisonService::plans()->first(),
            'erps'=>\App\Models\PricingPlan::create([
                'name' => 'Synthetic Signup ERP '.$width,
                'product_type' => \App\Support\NestErps::PRODUCT_TYPE,
                'erps_vertical' => \App\Support\NestErps::HEALTH,
                'erp_website_price_visible' => true,
                'price' => 1000, 'price_yearly' => 12000, 'invoice_limit' => 25, 'is_trial' => false, 'is_public' => true,
            ]),
            default=>\App\Models\PricingPlan::create(['name'=>'Synthetic Signup '.$signupProduct.' '.$width,'product_type'=>$signupProduct,'price'=>1000,'price_yearly'=>12000,'invoice_limit'=>25,'is_trial'=>false,'is_public'=>true]),
        };
        if(!$signupPlan)$fail('canonical synthetic signup catalogue is empty for '.$signupProduct);
        $publicPlans[$signupProduct]=['id'=>$signupPlan->id,'name'=>$signupPlan->name];
    }
    $billingSelectionCases[$width]['publicPlans']=$publicPlans;

}
$websiteBillingContrastJourneys = [];
$posBillingPlans = [
    'pos' => \App\Services\PosPlanComparisonService::plans(),
    'fbrpos' => \App\Services\FbrPosPlanComparisonService::plans(),
];
foreach (['di' => '/login', 'pos' => '/pos/login', 'fbrpos' => '/fbr-pos/login', 'health' => '/health/login'] as $product => $loginPath) {
    foreach (['light' => false, 'dark' => true] as $theme => $dark) {
        $cases = [];
        foreach ([1366, 390] as $width) {
            $key = 'billing-contrast-'.$product.'-'.$theme.'-'.$width;
            $posProduct = in_array($product, ['pos', 'fbrpos'], true);
            // Quotes belong to a company, so keep each billable case isolated.
            $tenant = $product === 'health' ? $health : $company(
                'Synthetic Billing Contrast '.$product.' '.$theme.' '.$width,
                $key.'@rc-browser.invalid',
                'RCBC'.strtoupper($product).($dark ? 'D' : 'L').$width,
                $product,
                $posProduct ? [
                    'is_internal_account' => false,
                    'business_category' => 'retail', 'pos_type' => 'retail',
                    'pos_setup_completed' => true, 'fbr_pos_enabled' => $product === 'fbrpos',
                    'feature_flags' => PosFeatureService::defaultsForCategory('retail'),
                ] : ['is_internal_account' => false, 'onboarding_completed' => true],
            );
            $account = $user($tenant, 'Synthetic Billing Contrast Owner', $key.'-owner@rc-browser.invalid',
                'company_admin', $posProduct ? 'pos_admin' : '', null, $product === 'health' ? 'health_owner' : null);
            $account->forceFill(['dark_mode' => $dark, 'pra_elaan_seen_at' => $now])->save();
            $cases[$width] = ['login' => $account->email];
            if ($product === 'health') {
                continue;
            }
            $plan = PricingPlan::findOrFail($billingSelectionCases[$width]['publicPlans'][$product]['id']);
            $original = $product === 'di'
                ? PricingPlan::findOrFail($billingSelectionCases[$width]['originalPlanId'])
                : ($posBillingPlans[$product]->firstWhere('id', '!=', $plan->id) ?? $plan);
            Subscription::create([
                'company_id' => $tenant->id, 'pricing_plan_id' => $original->id, 'active' => true,
                'start_date' => now()->subDay(), 'end_date' => now()->addMonths(6),
                'billing_cycle' => 'annual', 'final_price' => 1000,
            ]);
            $cases[$width] += ['planId' => $plan->id, 'planName' => $plan->name, 'originalPlanId' => $original->id];
        }
        $websiteBillingContrastJourneys[] = [
            'name' => 'website-billing-contrast-'.$product.'-'.$theme, 'login' => $cases[1366]['login'],
            'password' => $password, 'loginPath' => $loginPath, 'paths' => [],
            'websiteBillingContrast' => ['product' => $product, 'dark' => $dark, 'cases' => $cases],
        ];
    }
}
\App\Models\GlobalHsMaster::updateOrCreate(['hs_code' => '99010000'], ['description' => 'Synthetic unreported packing fixture',
    'schedule_type' => 'standard', 'tax_rate' => 18, 'default_uom' => 'KG']);
$diBulkCases = [];
foreach ([1366, 390] as $width) {
    $bulkCompany = $company('Synthetic DI Packing '.$width, 'di-packing-company-'.$width.'@rc-browser.invalid', 'RCBULKDI'.$width, 'di',
        ['is_internal_account' => false, 'onboarding_completed' => true]);
    $bulkOwner = $user($bulkCompany, 'Synthetic DI Packing Owner', 'di-packing-owner-'.$width.'@rc-browser.invalid', 'company_admin');
    $bulkPlan = \App\Models\PricingPlan::create(['name' => 'Synthetic DI Cycles '.$width, 'product_type' => 'di',
        'price' => 1000, 'price_monthly' => 1000, 'price_quarterly' => 2970, 'price_semi_annual' => 5820,
        'price_yearly' => 11280, 'is_trial' => false, 'invoice_limit' => -1, 'is_public' => true]);
    \App\Models\Subscription::create(['company_id' => $bulkCompany->id, 'pricing_plan_id' => $bulkPlan->id,
        'active' => true, 'billing_cycle' => 'annual', 'final_price' => 11280,
        'start_date' => now()->subDay(), 'end_date' => now()->addYearNoOverflow()]);
    $diBulkCases[$width] = ['login' => $bulkOwner->email, 'companyId' => $bulkCompany->id, 'planId' => $bulkPlan->id];
}
// Public client cards in this guarded fixture use fictional branding only.
$clientLogo = 'iVBORw0KGgoAAAANSUhEUgAAAFAAAAAwCAIAAAAJh2qgAAAA60lEQVR4nO2auw0CMRBEfQiR0AMxKXVQBCllUAYpRVAHKTE9kJCYwCL0rC3dh52dl651mqe980fnIeecIrFaOsDcSJiddcugzf4wdY6x+DwfeIDdYUe2qSGtIezLtoAzI2GPtgWQvCrs17ZQyx9ulpYwO03rsMnxdgHV+wlVZyZchyXMjoTZCSc8zrLUBT7BTb2lDddhCbMjYXYWmKW7eF23oLo7v3sfGK7DEmZHwuxImB0JszPUrjx4/9WSKgfvcB2WMDsS/mFelvhzavlRh/06g+TGK+3RGWe2v2Ffzmba6saDFc3S7IQT/gJL8jBdHe4YfAAAAABJRU5ErkJggg==';
$clientLogoPath = 'company-logos/rc-browser-showcase.png';
if (!Storage::disk('public')->put($clientLogoPath, base64_decode($clientLogo, true))) {
    $fail('could not materialize the synthetic profile logo.');
}
$clientPlans = [];
foreach ([
    ['Synthetic Retail Studio', 'pos', $clientLogoPath, $now, false],
    ['Synthetic Invoice Studio', 'di', null, $now, false],
    ['Synthetic Unpublished Studio', 'pos', null, null, false],
    ['Synthetic Expired Studio', 'pos', $clientLogoPath, $now, true],
] as $index => [$displayName, $product, $logoPath, $publishedAt, $expired]) {
    $client = $company($displayName, "showcase-{$index}@rc-browser.invalid", "RCBROWSERCLIENT{$index}", $product, [
        'is_internal_account' => false, 'logo_path' => $logoPath,
    ]);
    $plan = $clientPlans[$product] ??= PricingPlan::create([
        'name' => 'Synthetic showcase package', 'product_type' => $product,
        'price' => 1000, 'is_trial' => false, 'is_public' => false, 'invoice_limit' => 10,
    ]);
    $term = Subscription::create([
        'company_id' => $client->id, 'pricing_plan_id' => $plan->id, 'billing_cycle' => 'annual',
        'active' => true, 'final_price' => 1000, 'start_date' => $now->copy()->subWeek(),
        'end_date' => $expired ? $now->copy()->subDay() : $now->copy()->addMonth(),
    ]);
    SubscriptionInvoice::create([
        'company_id' => $client->id, 'subscription_id' => $term->id, 'status' => 'paid',
        'amount' => 1000, 'paid_at' => $now->copy()->subWeek(), 'due_date' => $now->copy()->subWeek(),
    ]);
    DB::table('website_clients')->insert([
        'company_id' => $client->id, 'display_name' => $displayName, 'product' => $product,
        'sync_company_logo' => true, 'published_at' => $publishedAt, 'created_at' => $now, 'updated_at' => $now,
    ]);
}

$liveOpsSchoolErp = $company('Synthetic Live Ops School ERP', 'live-ops-school-erp@rc-browser.invalid', 'RCLIVEOPSSCHOOL', 'erps', ['erps_vertical' => 'school']);
$liveOpsProducts = [
    ['name' => $amountCompany->name, 'product' => 'pos', 'check' => 'PRA fiscal attempts'],
    ['name' => $fiscal->name, 'product' => 'fbrpos', 'check' => 'FBR POS fiscal attempts'],
    ['name' => $previewDiCompany->name, 'product' => 'di', 'check' => 'Digital invoicing fiscal attempts'],
    ['name' => $school->name, 'product' => 'fbrpos', 'check' => 'School fee receipts'],
    ['name' => $hospital->name, 'product' => 'fbrpos', 'check' => 'Hospital payment receipts'],
    ['name' => $health->name, 'product' => 'erps', 'check' => 'Healthcare federal submissions',
        'branch' => $healthBranch, 'foreignBranch' => $healthOtherBranch],
    ['name' => $liveOpsSchoolErp->name, 'product' => 'erps', 'check' => 'ERP module activity'],
];

$fixture = [
    'generated_at' => $now->toIso8601String(), 'synthetic' => true,
    'readOnlyJourneys' => array_merge([
        ['name'=>'tax-integrations','login'=>$taxCases[1366]['login'],'password'=>$password,'loginPath'=>'/pos/login','paths'=>['/pos/customize'],'markers'=>[],'taxIntegrations'=>$taxCases],
        ['name'=>'delivery-contact-search','login'=>$contactOwner->email,'password'=>$password,'loginPath'=>'/pos/login',
            'paths'=>['/pos/deliveries'],'markers'=>['Synthetic Contact A'],'deliveryContactSearch'=>true],
        ['name'=>'fbr-fiscal-receipt','login'=>$fiscalUser->email,'password'=>$password,'loginPath'=>'/fbr-pos/login','paths'=>['/fbr-pos/transaction/'.$fiscalReceipt->id.'/receipt'],'markers'=>['FBR: 9000000000001','STRN: 1234567890123','Tax Asaan / SMS 9966'],'fiscalReceipt'=>true],
        ['name'=>'fbr-identity-settings','login'=>$fiscalUser->email,'password'=>$password,'loginPath'=>'/fbr-pos/login','paths'=>['/fbr-pos/settings/identities'],'markers'=>['Branch / terminal FBR identity']],
        ['name' => 'readonly-reporting-connection', 'login' => $admin->email, 'password' => $password, 'loginPath' => '/admin/login',
            'paths' => ['/admin/reporting/connections'], 'markers' => ['Read-only reporting connections'],
            'reportingConnector' => ['companyId' => $amountCompany->id, 'companyName' => $amountCompany->name, 'foreignCompanyName' => $hotel->name, 'billing' => 646, 'date' => $now->toDateString(), 'dayCloseDate'=>$diagnosticDate, 'diagnosticBillId'=>$amountBill->id, 'diagnosticInvoiceSerial'=>$amountBill->invoice_number, 'diagnosticJobId'=>$diagnosticJob->id]],
        ['name'=>'whatsapp-optional-autosend','login'=>$waOwner->email,'password'=>$password,'loginPath'=>'/pos/login',
            'paths'=>['/pos/settings/whatsapp-delivery'],'markers'=>['WhatsApp auto-send'], 'whatsappAutoSend'=>true],
        ['name'=>'rider-realtime-map','login'=>$tableOwner->email,'password'=>$password,'loginPath'=>'/pos/login',
            'paths'=>['/pos/riders/tracking'],'markers'=>['Synthetic Live Rider'],
            'riderRealtime'=>['id'=>$riderLive->id,'token'=>$riderLiveToken]],
        ['name'=>'admin-live-ops-readability','login'=>$admin->email,'password'=>$password,'loginPath'=>'/admin/login','paths'=>['/admin/live-ops'],'markers'=>['Live Ops'],'liveOpsReadability'=>true,'liveOpsProducts'=>$liveOpsProducts],
        ['name'=>'admin-company-directory-contrast','login'=>$admin->email,'password'=>$password,'loginPath'=>'/admin/login','paths'=>['/admin/companies?search=Synthetic%20Contrast'],'expectedPaths'=>['/admin/companies'],'markers'=>['Synthetic Contrast Owner'],'companyDirectoryContrast'=>true,'fiscalToolbarCompanies'=>$fiscalToolbarCompanies,'feeToggleCompanies'=>$feeToggleCompanies,'contrastProofCompanyId'=>$b01Cases[1366]['companyId']],
        ['name'=>'admin-dashboard-details','login'=>$admin->email,'password'=>$password,'loginPath'=>'/admin/login','paths'=>['/admin/dashboard'],'markers'=>['Admin Dashboard'],'dashboardDetails'=>true,'previewDocuments'=>$adminPreviewDocuments,'invoicePreviewCsp'=>$adminPreviewCsp],
        ['name' => 'customer-amount-audit', 'login' => $amountOwner->email, 'password' => $password, 'loginPath' => '/pos/login',
            'paths' => ['/pos/customers/'.$amountCustomer->id.'/history'], 'markers' => ['Synthetic Amount Customer'],
            'customerAmountAudit' => ['customerId' => $amountCustomer->id, 'cases' => $amountCases, 'spent' => 646]],
        ['name' => 'print-evidence-status', 'login' => $printEvidenceOwner->email, 'password' => $password, 'loginPath' => '/pos/login',
            'paths' => ['/pos/printer-settings'], 'markers' => ['Delayed print queue', 'Synthetic delayed queue', 'No document; no print submitted', 'Accepted by Windows; paper not verified']],
        ['name' => 'hotel-owner', 'login' => $hotelOwner->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/hotel'], 'markers' => ['Hotel front desk'], 'usableSelectors' => ['[data-hotel-desk-menu="1"] a[data-hotel-desk-link="checkin"]', '[data-hotel-reception-summary="1"]', '[data-hotel-room-check-in]']],
        ['name' => 'pra-topnav', 'login' => $hotelOwner->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/invoice/create'], 'markers' => ['Current Order'], 'mainMarkers' => ['Current Order'], 'topNavPanel' => 'pra', 'topNavFactory' => 'restaurantPos'],
        ['name'=>'tutorial-playback-public', 'login'=>$greetingCases[1366]['login'], 'password'=>$password, 'loginPath'=>'/login',
            'paths'=>['/tutorials'], 'tutorialPlayback'=>'Synthetic searchable guide'],
        ['name'=>'tutorial-playback-pra', 'login'=>$hotelOwner->email, 'password'=>$password, 'loginPath'=>'/pos/login',
            'paths'=>['/pos/tutorials'], 'tutorialPlayback'=>'Synthetic PRA playback'],
        ['name'=>'tutorial-playback-fbr', 'login'=>$fiscalUser->email, 'password'=>$password, 'loginPath'=>'/fbr-pos/login',
            'paths'=>['/fbr-pos/tutorials'], 'tutorialPlayback'=>'Synthetic FBR playback'],
        ['name' => 'pra-inventory-navigation', 'login' => $inventoryOwner->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/inventory'], 'markers' => ['Inventory Dashboard']],
        ['name' => 'pra-admin-view-topnav', 'login' => $admin->email, 'password' => $password, 'loginPath' => '/admin/login', 'submitPath' => "/admin/companies/{$hotel->id}", 'submitSelector' => 'form[action$="/impersonate"]:has(input[name="mode"][value="view"])', 'paths' => ['/pos/invoice/create'], 'markers' => ['Current Order'], 'mainMarkers' => ['Current Order'], 'topNavPanel' => 'pra', 'topNavFactory' => 'restaurantPos'],
        ['name' => 'pra-admin-manage-topnav', 'login' => $admin->email, 'password' => $password, 'loginPath' => '/admin/login', 'submitPath' => "/admin/companies/{$hotel->id}", 'submitSelector' => 'form[action$="/impersonate"]:has(input[name="mode"][value="full"])', 'paths' => ['/pos/invoice/create'], 'markers' => ['Current Order'], 'mainMarkers' => ['Current Order'], 'topNavPanel' => 'pra', 'topNavFactory' => 'restaurantPos'],
        ['name' => 'hotel-manager', 'login' => $hotelManager->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/hotel/rooms'], 'markers' => ['Rooms']],
        ['name' => 'hotel-housekeeping', 'login' => $hotelHousekeeping->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/hotel/housekeeping'], 'markers' => ['Housekeeping']],
        ['name' => 'hotel-outlet', 'login' => $hotelOutlet->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/hotel/restaurant'], 'markers' => ['Current Order'], 'allowRedirectTo' => '/pos/invoice/create'],
        ['name' => 'hotel-admin-manage-as', 'login' => $admin->email, 'password' => $password, 'loginPath' => '/admin/login', 'submitPath' => "/admin/companies/{$hotel->id}", 'submitSelector' => 'form[action$="/impersonate"]:has(input[name="mode"][value="full"])', 'paths' => ['/pos/hotel'], 'markers' => ['Hotel front desk'], 'usableSelectors' => ['[data-hotel-reception-summary="1"]', '[data-hotel-room-check-in]']],
        ['name' => 'service-work-orders-manager', 'login' => $serviceManager->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/work-orders', '/pos/work-orders/report.csv'], 'markers' => ['Event Plan Board'], 'usableSelectors' => ['a[href$="/pos/work-orders/create"]']],
        ['name' => 'health', 'login' => $healthUser->email, 'password' => $password, 'loginPath' => '/health/login', 'paths' => ['/health/dashboard'], 'markers' => ['Synthetic Browser Health Clinic']],
        ['name' => 'fiscal', 'login' => $fiscalUser->email, 'password' => $password, 'loginPath' => '/fbr-pos/login', 'paths' => ['/fbr-pos/create'], 'markers' => ['Current Order'], 'mainMarkers' => ['Current Order'], 'usableSelectors' => ['input[name="pos_product_search_nofill"]'], 'topNavPanel' => 'fbr', 'topNavFactory' => 'restaurantPos'],
        ['name' => 'fiscal-admin-view-topnav', 'login' => $admin->email, 'password' => $password, 'loginPath' => '/admin/login', 'submitPath' => "/admin/companies/{$fiscal->id}", 'submitSelector' => 'form[action$="/impersonate"]:has(input[name="mode"][value="view"])', 'paths' => ['/fbr-pos/create'], 'markers' => ['Current Order'], 'mainMarkers' => ['Current Order'], 'topNavPanel' => 'fbr', 'topNavFactory' => 'restaurantPos'],
        ['name' => 'fiscal-admin-manage-topnav', 'login' => $admin->email, 'password' => $password, 'loginPath' => '/admin/login', 'submitPath' => "/admin/companies/{$fiscal->id}", 'submitSelector' => 'form[action$="/impersonate"]:has(input[name="mode"][value="full"])', 'paths' => ['/fbr-pos/create'], 'markers' => ['Current Order'], 'mainMarkers' => ['Current Order'], 'topNavPanel' => 'fbr', 'topNavFactory' => 'restaurantPos'],
        ['name' => 'hotel-denied', 'login' => $hotelDenied->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/hotel', '/pos/hotel/restaurant'], 'denied' => true],
        ['name' => 'service-work-orders-denied', 'login' => $serviceDenied->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/work-orders', '/pos/work-orders/report.csv'], 'denied' => true],
    ], $categoryJourneys, $optionalArchiveJourneys),
    'transactionalJourneys' => [
        ['name'=>'madadgar-company-reads','manualOnly'=>true,'login'=>$madadgarReadCases[1366]['login'],'password'=>$password,'loginPath'=>'/fbr-pos/login','paths'=>[],'madadgarReadCases'=>$madadgarReadCases],
        ['name'=>'prospective-billing-policy','manualOnly'=>true,'login'=>$policyCases[1366]['login'],'password'=>$password,'loginPath'=>'/login','paths'=>[],'policyCases'=>$policyCases],
        ['name'=>'pilot-fiscal-controls','manualOnly'=>true,'login'=>$pilotFiscalCases[1366]['login'],'password'=>$password,'loginPath'=>'/admin/login','paths'=>[],'pilotFiscalCases'=>$pilotFiscalCases],
        ['name'=>'platform-expense-records','manualOnly'=>true,'login'=>$expenseCases[1366]['login'],'password'=>$password,'loginPath'=>'/admin/login','paths'=>[],'expenseCases'=>$expenseCases],
        ['name'=>'ai-usage-budget','manualOnly'=>true,'login'=>$aiUsageCases[1366]['admin'],'password'=>$password,'loginPath'=>'/admin/login','paths'=>[],'aiUsageCases'=>$aiUsageCases],
        ['name'=>'pra-bounded-reads','manualOnly'=>true,'login'=>$praReadCases[1366]['login'],'password'=>$password,'loginPath'=>'/pos/login','paths'=>[],'praReadCases'=>$praReadCases],
        ['name'=>'di-bounded-reads','manualOnly'=>true,'login'=>$diReadCases[1366]['login'],'password'=>$password,'loginPath'=>'/login','paths'=>[],'diReadCases'=>$diReadCases],
        ['name'=>'private-profile-fields','manualOnly'=>true,'login'=>$privateProfileCases[1366]['login'],'password'=>$password,'loginPath'=>'/login','paths'=>[],'privateProfileCases'=>$privateProfileCases],
        ['name'=>'opt-in-greetings-tutorials','manualOnly'=>true,'login'=>$greetingCases[1366]['login'],'password'=>$password,'loginPath'=>'/login','paths'=>[],'greetingCases'=>$greetingCases],
        ['name'=>'di-inventory-projection','manualOnly'=>true,'login'=>$diInventoryCases[1366]['login'],'password'=>$password,'loginPath'=>'/login','paths'=>[],'diInventoryCases'=>$diInventoryCases],
        ['name'=>'delivery-credit','login'=>$deliveryCreditCases[1366]['login'],'password'=>$password,'loginPath'=>'/pos/login','paths'=>['/pos/delivery-accounts'],'markers'=>['Synthetic credit customer'],'deliveryCredit'=>$deliveryCreditCases,'manualOnly'=>true],
        ['name'=>'hospital-collections','login'=>$hospitalCases[1366],'mobileLogin'=>$hospitalCases[390],'password'=>$password,'loginPath'=>'/fbr-pos/login',
            'paths'=>['/fbr-pos/hospital'],'markers'=>['Hospital'],'hospitalCollection'=>true,'manualOnly'=>true],
        ['name'=>'school-fees','login'=>$schoolUser->email,'mobileLogin'=>$schoolMobileUser->email,'password'=>$password,'loginPath'=>'/fbr-pos/login',
            'paths'=>['/fbr-pos/school-fees'],'markers'=>['School fee collection'],'schoolFee'=>true,'legacyInvoices'=>$schoolLegacyInvoices,'manualOnly'=>true],
        ['name'=>'restore-session-boundary','login'=>$admin->email,'password'=>$password,'loginPath'=>'/admin/login', 'paths'=>[], 'manualOnly'=>true, 'restoreSessionBoundary'=>true],
        ['name'=>'security-onboarding','login'=>$securityCases[1366]['incomplete'],'password'=>$password,
            'loginPath'=>'/login','paths'=>[], 'securityOnboarding'=>$securityCases],
        ['name'=>'fbr-di-bulk','login'=>$diBulkCases[1366]['login'],'password'=>$password,'loginPath'=>'/login',
            'paths'=>[], 'manualOnly'=>true, 'fbrDiBulk'=>$diBulkCases],
        ['name'=>'billing-package-selection','login'=>$billingSelectionCases[1366]['login'],'password'=>$password,'loginPath'=>'/login',
            'paths'=>[], 'billingSelection'=>$billingSelectionCases],
        ...$websiteBillingContrastJourneys,
        ['name'=>'kot-note-visibility','login'=>$kotNoteOwner->email,'password'=>$password,'loginPath'=>'/pos/login','paths'=>['/pos/invoice/create'],'markers'=>['Current Order'],'kotNoteVisibility'=>['orderId'=>$kotNoteOrder->id,'limitedLogin'=>$kotLimitedUser->email]],
        ['name'=>'reviewed-device-proof','manualOnly'=>true,'login'=>$reviewedDeviceProofCases[1366]['login'],'password'=>$password,'loginPath'=>'/admin/login','paths'=>['/admin/companies'],'markers'=>[],'reviewedDeviceProof'=>$reviewedDeviceProofCases],
        ['name'=>'cashier-online-payment-policy','manualOnly'=>true,'login'=>$cashierPolicyCases[1366]['cashier'],'password'=>$password,'loginPath'=>'/pos/login','paths'=>['/pos/invoice/create'],'markers'=>[],'cashierPolicy'=>$cashierPolicyCases],
        ['name'=>'staff-discount-approval','login'=>$staffCases[1366]['cashier'],'password'=>$password,'loginPath'=>'/pos/login','paths'=>['/pos/staff-discounts'],'markers'=>['Staff / family discount requests'],'staffDiscount'=>$staffCases],
        ...$surveyJourneys,
        ['name'=>'b01-company-account','login'=>$admin->email,'password'=>$password,'loginPath'=>'/admin/login',
            'paths'=>[], 'b01Account'=>$b01Cases],
        ['name'=>'b03-auto-kot','login'=>$b03Owner->email,'password'=>$password,'loginPath'=>'/pos/login','paths'=>['/pos/invoice/create'],'markers'=>['Current Order'],
            'b03AutoKot'=>['product'=>$b03Product->name,'tableId'=>$b03Table->id,'tableNumber'=>$b03Table->table_number]],
        ['name' => 'pra-b02-deal', 'login' => $b02Owner->email, 'password' => $password, 'loginPath' => '/pos/login',
            'paths' => ['/pos/invoice/create'], 'markers' => ['Current Order'], 'b02Deal' => ['name' => $b02Deal->name, 'product' => $b02Food->name]],
        ['name' => 'fbr-owner-reconciliation', 'login' => $fiscalUser->email, 'password' => $password,
            'loginPath' => '/fbr-pos/login', 'paths' => ['/fbr-pos/fail-queue'],
            'markers' => ['FBR Fail Queue'], 'fbrReconciliation' => $reconcileCases],
        ['name' => 'ingredient-unit-audit', 'login' => $unitOwner->email, 'password' => $password, 'loginPath' => '/pos/login',
            'paths' => ['/pos/restaurant/ingredients'], 'markers' => ['Synthetic Stocked Chicken'],
            'ingredientUnitAudit' => ['unused' => $unitCases, 'stocked' => ['id' => $unitStocked->id, 'name' => $unitStocked->name]]],
        ['name' => 'hotel-credit-review', 'login' => $creditOwner->email, 'password' => $password, 'loginPath' => '/pos/login',
            'paths' => ['/pos/hotel/stays/'.$creditStay->id.'/credit-notes'],
            'hotelCreditReview' => ['billId' => $creditBill->id, 'path' => '/pos/hotel/stays/'.$creditStay->id.'/credit-notes',
                'refundPath' => '/pos/hotel/stays/'.$refundStay->id.'/credit-notes']],
        ['name' => 'mixed-fulfillment', 'login' => $mixedOwner->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/invoice/create'], 'markers' => ['Current Order'], 'mixedFulfillment' => ['tables' => $mixedTables, 'phone' => $mixedCustomer->phone, 'customer' => $mixedCustomer->name, 'product' => $mixedProduct->name]],
        ['name' => 'occupied-table-orders', 'login' => $tableCashier->email, 'password' => $password,
            'loginPath' => '/pos/login', 'paths' => ['/pos/invoice/create'], 'markers' => ['Current Order'],
            'settingsOwner' => ['name'=>'synthetic-settings-owner','login'=>$tableOwner->email,'password'=>$password,'loginPath'=>'/pos/login'],
            'tableOrderWorkflow' => $tableCases, 'kotDeleteCases' => $kotDeleteCases, 'cashierHandoff' => ['cases' => $handoffCases, 'cashierId' => $tableCashier->id,
                'manager' => ['name' => 'synthetic-transfer-manager', 'login' => $tableManager->email, 'password' => $password, 'loginPath' => '/pos/login']]],
        ['name' => 'hotel-settings', 'login' => $settingsOwner->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/customize'], 'hotelSettingsWorkflow' => true],
        ['name' => 'reports-business-day', 'login' => $topSellingOwner->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/reports'], 'reportsBusinessDay' => \App\Services\PosBusinessDay::current($topSellingCompany->id)],
        ['name' => 'rider-selected-settlement', 'login' => $bulkRiderOwner->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/deliveries'], 'riderBulkSelection' => $bulkRiderCases],
        ['name' => 'menu-exempt-filter', 'login' => $topSellingOwner->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/products'], 'menuExemptFilter' => true],
        ['name'=>'customer-bulk-navigation','login'=>$topSellingOwner->email,'password'=>$password,'loginPath'=>'/pos/login','paths'=>['/pos/restaurant/dashboard'],'markers'=>[$topSellingCompany->name],'bulkNavigation'=>true],
        ['name' => 'restaurant-top-selling', 'login' => $topSellingOwner->email, 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/restaurant/top-selling'], 'restaurantTopSelling' => true, 'markers' => ['Synthetic complete item 16']],
        ['name' => 'notification-di', 'login' => $notificationUsers['di']['desktop'], 'mobileLogin' => $notificationUsers['di']['mobile'], 'preflightLogin' => $notificationUsers['di']['preflight-desktop'], 'preflightMobileLogin' => $notificationUsers['di']['preflight-mobile'], 'password' => $password, 'loginPath' => '/login', 'paths' => ['/profile'], 'notificationWorkflow' => 'di'],
        ['name' => 'notification-pra', 'login' => $notificationUsers['pra']['desktop'], 'mobileLogin' => $notificationUsers['pra']['mobile'], 'preflightLogin' => $notificationUsers['pra']['preflight-desktop'], 'preflightMobileLogin' => $notificationUsers['pra']['preflight-mobile'], 'password' => $password, 'loginPath' => '/pos/login', 'paths' => ['/pos/my-profile'], 'notificationWorkflow' => 'pra'],
        ['name' => 'notification-fbr', 'login' => $notificationUsers['fbr']['desktop'], 'mobileLogin' => $notificationUsers['fbr']['mobile'], 'preflightLogin' => $notificationUsers['fbr']['preflight-desktop'], 'preflightMobileLogin' => $notificationUsers['fbr']['preflight-mobile'], 'password' => $password, 'loginPath' => '/fbr-pos/login', 'paths' => ['/fbr-pos/my-profile'], 'notificationWorkflow' => 'fbr'],
        ['name' => 'hotel-simple-desk', 'login' => $hotelOwner->email, 'password' => $password, 'loginPath' => '/pos/login', 'hotelWorkflow' => true, 'paths' => ['/pos/hotel'], 'markers' => ['Hotel front desk']],
        [
        'name' => 'service-work-orders', 'login' => $serviceWorker->email, 'password' => $password,
        'loginPath' => '/pos/login', 'paths' => ['/pos/work-orders'], 'markers' => ['Event Plan Board'],
        'serviceWorkflow' => [
            'createPath' => '/pos/work-orders/create', 'customerName' => 'Synthetic Workflow Customer',
            'title' => 'Synthetic Browser Event', 'scheduledAt' => '2030-01-01T10:00',
            'quantity' => 1, 'unitPrice' => 500,
            'details' => ['event' => 'Synthetic event', 'venue' => 'Synthetic venue', 'guest_count' => '10'],
            'transitions' => ['brief_confirmed', 'planned', 'in_progress', 'event_complete', 'closed'],
            'invoiceMarker' => 'Fiscal sale',
        ],
    ]],
    'isolation' => [
        'healthCompanyId' => $health->id, 'healthBranchId' => $healthBranch,
        'foreignHealthCompanyId' => $healthOther->id, 'foreignHealthBranchId' => $healthOtherBranch,
        'branchUser' => ['login' => $healthBranchUser->email, 'password' => $password, 'loginPath' => '/health/login'],
        'ownPatient' => ['id' => $healthOwnPatient, 'identifier' => 'RC-OWN-001'],
        'otherBranchPatient' => ['id' => $healthOtherBranchPatient, 'identifier' => 'RC-OTHER-BRANCH-001'],
        'foreignTenantPatient' => ['id' => $healthForeignPatient, 'identifier' => 'RC-ISOLATED-001'],
    ],
];
$temporary = "{$fixturePath}.tmp";
if (file_put_contents($temporary, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL, LOCK_EX) === false
    || !rename($temporary, $fixturePath)) {
    $fail('fixture write failed.');
}
chmod($fixturePath, 0600);
fwrite(STDOUT, "RC browser fresh synthetic fixture ready.\n");

