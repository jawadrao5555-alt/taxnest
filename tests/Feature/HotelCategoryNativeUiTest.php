<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HotelStay;
use App\Models\HotelFolioEntry;
use App\Models\PosPrintJob;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\HotelShell;
use App\Services\HotelStayService;
use App\Services\PosFeatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class HotelCategoryNativeUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PosFeatureService::flushGateCaches();
        PosFeatureService::assumeExtrasColumn(true);
    }

    protected function tearDown(): void
    {
        PosFeatureService::assumeExtrasColumn(null);
        PosFeatureService::flushGateCaches();
        parent::tearDown();
    }

    protected function beforeRefreshingDatabase()
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is required for these tests (phpunit.xml uses sqlite :memory:).');
        }
    }

    private function company(string $category = 'hotel', array $overrides = []): Company
    {
        $defaults = PosFeatureService::defaultsForCategory($category);
        $flags = $overrides['feature_flags'] ?? $defaults;
        unset($overrides['feature_flags']);

        return Company::create(array_merge([
            'name' => 'Hotel Native ' . $category,
            'ntn' => (string) random_int(100000000, 999999999),
            'email' => uniqid('hotel-ui-', true) . '@test.pk',
            'status' => 'approved',
            'company_status' => 'active',
            'product_type' => 'pos',
            'pos_integration_mode' => 'pra',
            'business_category' => $category,
            'feature_flags' => $flags,
            'restaurant_mode' => PosFeatureService::restaurantModeFrom($flags),
            'is_internal_account' => true,
            'pos_setup_completed' => true,
            'pos_tax_rate_cash' => 0,
            'pos_tax_rate_card' => 0,
        ], $overrides));
    }

    private function owner(Company $company): User
    {
        return User::create([
            'name' => 'Hotel Owner',
            'email' => uniqid('hotel-ui-owner-', true) . '@test.pk',
            'password' => Hash::make('Secret@12345'),
            'company_id' => $company->id,
            'role' => 'company_admin',
            'pos_role' => 'pos_admin',
            'is_active' => true,
        ]);
    }

    private function staff(Company $company, string $posRole, ?array $customAccess = null): User
    {
        $user = User::create([
            'name' => 'Hotel Staff',
            'email' => uniqid('hotel-ui-staff-', true) . '@test.pk',
            'password' => Hash::make('Secret@12345'),
            'company_id' => $company->id,
            'role' => 'staff',
            'pos_role' => $posRole,
            'is_active' => true,
        ]);
        if ($customAccess !== null) {
            $user->forceFill(['pos_custom_access' => json_encode($customAccess)])->save();
        }

        return $user->fresh();
    }

    public function test_hotel_csv_rejects_non_numeric_non_exempt_tax_rate_filters(): void
    {
        $company = $this->company();
        $owner = $this->owner($company);
        $this->actingAs($owner, 'pos')->getJson(route('pos.hotel.folios.csv', ['tax_rate' => 'bogus']))
            ->assertUnprocessable()->assertJsonValidationErrors(['tax_rate']);
        $this->getJson(route('pos.hotel.folios.csv', ['tax_rate' => '0.000']))
            ->assertUnprocessable()->assertJsonValidationErrors(['tax_rate']);
    }

    public function test_hotel_csv_pages_archived_zero_rate_mixed_bills_and_keeps_refunds_signed(): void
    {
        $company = $this->company();
        $foreign = $this->company();
        $owner = $this->owner($company);
        $ownBranch = Branch::create(['company_id' => $company->id, 'name' => 'Export branch', 'code' => 'EX1', 'is_active' => true]);
        $otherBranch = Branch::create(['company_id' => $company->id, 'name' => 'Other branch', 'code' => 'EX2', 'is_active' => true]);
        $stamp = now()->subDays(550)->startOfDay();
        $bill = [
            'company_id' => $company->id, 'branch_id' => $ownBranch->id, 'created_by' => $owner->id,
            'invoice_number' => 'BILL', 'invoice_mode' => 'pra', 'pra_status' => 'submitted',
            'pra_invoice_number' => 'SYNTHETIC-ACK', 'status' => 'completed', 'transaction_type' => 'sale',
            'subtotal' => 30.25, 'tax_amount' => 3.40, 'total_amount' => 33.65,
            'business_date' => $stamp->toDateString(), 'created_at' => $stamp, 'updated_at' => $stamp,
        ];
        $insert = function (array $attributes) use ($bill) {
            $id = \Illuminate\Support\Facades\DB::table('pos_transactions')->insertGetId(array_replace($bill, $attributes, ['pra_invoice_number' => 'SYNTHETIC-'.$attributes['invoice_number']]));
            \Illuminate\Support\Facades\DB::table('pos_transaction_items')->insert([
                ['transaction_id' => $id, 'item_name' => 'Zero line', 'subtotal' => 10.25, 'tax_rate' => 0, 'tax_amount' => 0],
                ['transaction_id' => $id, 'item_name' => 'Other rate', 'subtotal' => 20, 'tax_rate' => 17, 'tax_amount' => 3.40],
            ]);
            return $id;
        };
        for ($i = 1; $i <= 251; $i++) {
            $insert(['invoice_number' => 'PAGE-'.$i, 'is_archived' => $i === 1]);
        }
        $insert(['invoice_number' => 'CREDIT', 'transaction_type' => 'return']);
        $insert(['invoice_number' => 'OUTSIDE-BRANCH', 'branch_id' => $otherBranch->id]);
        $insert(['invoice_number' => 'OUTSIDE-COMPANY', 'company_id' => $foreign->id, 'branch_id' => null, 'created_by' => null]);
        $insert(['invoice_number' => 'OUTSIDE-DATE', 'created_at' => $stamp->copy()->subDay()]);

        $response = $this->actingAs($owner, 'pos')->withSession(['active_branch_id' => $ownBranch->id])
            ->get(route('pos.hotel.folios.csv', ['tax_rate' => '0', 'date_from' => $stamp->toDateString(), 'date_to' => now()->toDateString()]))
            ->assertOk();
        $insert(['invoice_number' => 'INSERTED-LATER']);
        $csv = $response->streamedContent();
        $this->assertStringContainsString("CREDIT,\"Credit Note\",", $csv);
        $this->assertStringContainsString(",-10.25,0.00,-10.25,", $csv);
        $this->assertStringContainsString('"Filtered net total",2562.50', $csv);
        $this->assertStringContainsString('"Filtered net tax",0.00', $csv);
        $this->assertSame(251, preg_match_all('/^PAGE-\d+,/m', $csv));
        $this->assertStringContainsString("\nPAGE-1,Sale,", $csv);
        $this->assertStringNotContainsString('OUTSIDE-', $csv);
        $this->assertStringNotContainsString('INSERTED-LATER', $csv);

        \Illuminate\Support\Facades\Storage::fake('local');
        config(['queue.default' => 'sync']);
        $archiveUrl = $this->post(route('pos.hotel.folio-archive.create'), [
            'tax_rate' => '0', 'date_from' => $stamp->toDateString(), 'date_to' => now()->toDateString(), 'stream' => 'pra',
        ])->assertRedirect()->headers->get('Location');
        $archiveId = basename($archiveUrl);
        $this->post(route('pos.hotel.folio-archive.advance', $archiveId))->assertRedirect();
        $this->get(route('pos.hotel.folio-archive.manifest', $archiveId))->assertOk()
            ->assertJsonPath('source', 'hotel-folio')->assertJsonPath('filters.tax_rate', '0');
        $artifact = file_get_contents(\App\Services\PosReconciliationArchive::file($archiveId));
        $this->assertStringContainsString('"Exported detail rows",253', $artifact);
        $this->assertStringContainsString('"Filtered net total",2572.75', $artifact);
        $this->assertStringNotContainsString('OUTSIDE-', $artifact);
        $this->withSession(['active_branch_id' => $otherBranch->id])
            ->getJson(route('pos.hotel.folio-archive.download', $archiveId))->assertNotFound();
        $this->withSession(['active_branch_id' => $ownBranch->id]);

        $hotel = new \App\Http\Controllers\HotelBillingController();
        $prepare = new \ReflectionMethod($hotel, 'prepare');
        $build = new \ReflectionMethod($hotel, 'buildTaxReportPdfData');
        $print = \Illuminate\Http\Request::create('/pos/hotel/folios/pdf', 'GET', [
            'tax_rate' => '0', 'date_from' => $stamp->toDateString(), 'date_to' => now()->toDateString(),
            'parts' => '1', 'stream' => 'pra',
        ]);
        $prepare->invoke($hotel, $print);
        $filters = ['stream', 'invoice', 'room', 'pra_status', 'payment_state'];
        [$first] = $build->invoke($hotel, $print, 'pos.hotel.folios.pdf', $filters);
        $this->assertCount(250, $first['transactions']);
        $this->assertSame('PAGE-1', $first['transactions']->first()->invoice_number);
        $this->assertSame(253, $first['printPart']['total']);
        $this->assertStringContainsString('/pos/hotel/folios/pdf', $first['printPart']['next']);
        $next = \Illuminate\Http\Request::create($first['printPart']['next'], 'GET');
        $prepare->invoke($hotel, $next);
        [$last] = $build->invoke($hotel, $next, 'pos.hotel.folios.pdf', $filters);
        $this->assertSame(['PAGE-251', 'CREDIT', 'INSERTED-LATER'], $last['transactions']->pluck('invoice_number')->all());
        $this->assertNull($last['printPart']['next']);
    }

    public function test_hotel_csv_payment_filter_excludes_standalone_bills_and_keeps_stay_amounts_non_additive(): void
    {
        $company = $this->company();
        $owner = $this->owner($company);
        $stays = app(HotelStayService::class);
        $room = $stays->createRoom((int) $company->id, ['room_number' => 'EXPORT-PAID', 'rate_amount' => 100, 'capacity' => 2]);
        $stay = $stays->book((int) $company->id, (int) $owner->id, [
            'room_id' => $room->id, 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(), 'guest_name' => 'Synthetic paid stay',
            'walk_in' => true,
        ]);
        $db = \Illuminate\Support\Facades\DB::class;
        $insert = fn ($number) => $db::table('pos_transactions')->insertGetId([
            'company_id' => $company->id, 'branch_id' => $stay->branch_id, 'created_by' => $owner->id,
            'invoice_number' => $number, 'invoice_mode' => 'pra', 'pra_status' => 'submitted',
            'pra_invoice_number' => 'SYNTH-'.$number, 'status' => 'completed', 'transaction_type' => 'sale',
            'subtotal' => 50, 'tax_amount' => 0, 'total_amount' => 50,
            'business_date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $first = $insert('LINKED-1');
        $second = $insert('LINKED-2');
        $insert('STANDALONE');
        HotelFolioEntry::where('stay_id', $stay->id)->where('entry_type', 'charge')->update(['pos_transaction_id' => $first]);
        $entry = [
            'company_id' => $company->id, 'stay_id' => $stay->id, 'category' => 'other',
            'description' => 'Synthetic export fixture', 'quantity' => 1, 'created_by' => $owner->id,
        ];
        HotelFolioEntry::create($entry + ['entry_type' => 'adjustment', 'amount' => 50, 'unit_amount' => 50, 'pos_transaction_id' => $second]);
        HotelFolioEntry::create($entry + ['entry_type' => 'payment', 'amount' => 100, 'unit_amount' => 100, 'payment_method' => 'cash']);
        HotelFolioEntry::create($entry + ['entry_type' => 'deposit', 'amount' => 5000, 'unit_amount' => 5000, 'payment_method' => 'cash', 'is_deposit' => true]);

        $csv = $this->actingAs($owner, 'pos')->get(route('pos.hotel.folios.csv', ['payment_state' => 'paid']))
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('LINKED-1', $csv);
        $this->assertStringContainsString('LINKED-2', $csv);
        $this->assertStringNotContainsString('STANDALONE', $csv);
        $this->assertStringNotContainsString('5000.00', $csv);
        $this->assertSame(2, preg_match_all('/^LINKED-.+?,50\.00,100\.00,0\.00$/m', $csv));
        $this->assertStringContainsString('"Filtered net total",100.00', $csv);
        $this->assertStringContainsString('Stay payment columns repeat for the same stay', $csv);

        $hotel = new \App\Http\Controllers\HotelBillingController();
        $prepare = new \ReflectionMethod($hotel, 'prepare');
        $summarize = new \ReflectionMethod($hotel, 'paymentFilteredTaxSummary');
        $print = \Illuminate\Http\Request::create('/pos/hotel/folios/pdf', 'GET', ['summary' => '1', 'payment_state' => 'paid']);
        $prepare->invoke($hotel, $print);
        $netting = new \ReflectionMethod($hotel, 'taxReportNettingExprs');
        $statutory = $summarize->invoke($hotel, $print, null, $netting->invoke($hotel, $print));
        $this->assertSame(2, (int) $statutory->total_invoices);
        $this->assertSame(100.0, (float) $statutory->total_sales);
        $this->assertSame(0.0, (float) $statutory->total_tax);
        $this->get(route('pos.hotel.folios.pdf', ['summary' => 1, 'payment_state' => 'paid']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('pos.hotel.folios.pdf', ['parts' => 1, 'payment_state' => 'paid']))->assertUnprocessable();

        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\BuildHotelPaidPrintSnapshot::class]);
        config(['queue.default' => 'sync']);
        $this->post(route('pos.hotel.paid-print.create'), ['payment_state' => 'paid', 'stream' => 'pra'])
            ->assertStatus(503);
        $this->assertDatabaseMissing(\App\Services\HotelPaidPrintSnapshot::TABLE, ['actor_id' => $owner->id]);
        \Illuminate\Support\Facades\Bus::assertNotDispatched(\App\Jobs\BuildHotelPaidPrintSnapshot::class);

        // Model a real background queue without requiring an external worker in CI.
        config(['queue.default' => 'database']);
        $this->post(route('pos.hotel.paid-print.create'), ['payment_state' => 'paid', 'stream' => 'pra'])->assertRedirect();
        $pending = $db::table(\App\Services\HotelPaidPrintSnapshot::TABLE)->where('actor_id', $owner->id)->first();
        \Illuminate\Support\Facades\Bus::assertDispatched(
            \App\Jobs\BuildHotelPaidPrintSnapshot::class,
            fn ($job) => $job->snapshotId === $pending->id
        );
        $this->assertSame('queued', $pending->status);
        $this->assertSame(0, (int) $pending->rows);
        // The worker reads stored tenant and actor, not a request session.
        \Illuminate\Support\Facades\Auth::guard('pos')->forgetUser();
        app()->forgetInstance('currentCompanyId');
        (new \App\Jobs\BuildHotelPaidPrintSnapshot($pending->id))->handle();
        $snapshot = $db::table(\App\Services\HotelPaidPrintSnapshot::TABLE)->where('id', $pending->id)->first();
        $this->assertSame('ready', $snapshot->status);
        $this->assertSame(2, (int) $snapshot->rows);
        $this->assertSame(1, (int) $snapshot->parts);
        $stored = \App\Services\HotelPaidPrintSnapshot::part($snapshot, 1);
        $this->assertSame(['LINKED-1', 'LINKED-2'], array_column($stored, 'invoice'));
        $this->assertEquals([100, 100], array_column($stored, 'stay_paid'));
        // Snapshot amounts/selection are fixed even if the live stay changes.
        HotelFolioEntry::where('stay_id', $stay->id)->where('entry_type', 'payment')->update(['amount' => 5]);
        $this->assertSame($stored, \App\Services\HotelPaidPrintSnapshot::part($snapshot, 1));
        $download = route('pos.hotel.paid-print.download', [$snapshot->id, 1]);
        $this->actingAs($owner, 'pos')->get($download)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $other = $this->owner($company);
        $this->actingAs($other, 'pos')->getJson($download)->assertNotFound();
        $this->actingAs($owner, 'pos')->post(route('pos.hotel.paid-print.create'), ['payment_state' => 'due'])->assertRedirect();
        $revoked = $db::table(\App\Services\HotelPaidPrintSnapshot::TABLE)->where('actor_id', $owner->id)->where('status', 'queued')->first();
        $db::table('users')->where('id', $owner->id)->update(['is_active' => false]);
        (new \App\Jobs\BuildHotelPaidPrintSnapshot($revoked->id))->handle();
        $this->assertDatabaseHas(\App\Services\HotelPaidPrintSnapshot::TABLE, ['id' => $revoked->id, 'status' => 'revoked', 'rows' => 0]);
    }

    public function test_owner_can_edit_and_remove_unused_room_without_a_default_rate(): void
    {
        $company = $this->company();
        $owner = $this->owner($company);
        $room = app(HotelStayService::class)->createRoom((int) $company->id, [
            'room_number' => 'Room 10', 'capacity' => 2, 'rate_amount' => 0,
        ]);

        $this->actingAs($owner, 'pos')->get(route('pos.hotel.rooms', ['edit_room' => $room->id]))
            ->assertOk()->assertSee('data-hotel-edit-room="'.$room->id.'"', false)
            ->assertSee('data-hotel-remove-room="'.$room->id.'"', false)
            ->assertSee(__('hotel_rooms_manage.hotel_rate_at_checkin'));
        $this->get(route('pos.hotel.dashboard'))->assertOk()->assertDontSee('Room Room 10');
        $this->get(route('pos.hotel.stays.create', ['walk_in' => 1, 'room_id' => $room->id]))
            ->assertOk()->assertSee(__('hotel_rooms_manage.hotel_rate_at_checkin'))->assertSee('name="rate_amount"', false);
        $this->post(route('pos.hotel.stays.store'), [
            'room_id' => $room->id, 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(), 'guest_name' => 'No agreed rate',
            'walk_in' => 1,
        ])->assertSessionHasErrors('rate_amount');

        $this->put(route('pos.hotel.rooms.update', $room->id), [
            'room_number' => '10', 'room_type' => 'Family', 'capacity' => 4,
            'rate_amount' => 0, 'rate_unit' => 'NGT',
        ])->assertRedirect();
        $this->assertSame('10', $room->fresh()->room_number);
        $this->assertSame('Family', $room->fresh()->room_type);
        $this->assertEquals(0, $room->fresh()->rate_amount);

        $this->delete(route('pos.hotel.rooms.remove', $room->id))->assertRedirect(route('pos.hotel.rooms'));
        $this->assertDatabaseMissing('hotel_rooms', ['id' => $room->id]);
    }

    public function test_room_with_open_booking_cannot_be_removed_but_past_stay_is_archived_and_restorable(): void
    {
        $company = $this->company();
        $owner = $this->owner($company);
        $room = app(HotelStayService::class)->createRoom((int) $company->id, [
            'room_number' => '201', 'capacity' => 2, 'rate_amount' => 0,
        ]);
        $stay = app(HotelStayService::class)->book((int) $company->id, (int) $owner->id, [
            'room_id' => $room->id, 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(),
            'guest_name' => 'History Guest', 'rate_amount' => 3500,
        ]);

        $this->actingAs($owner, 'pos')->delete(route('pos.hotel.rooms.remove', $room->id))
            ->assertSessionHas('error');
        $this->assertTrue($room->fresh()->is_active);
        app(HotelStayService::class)->cancel($stay, (int) $owner->id);
        $this->delete(route('pos.hotel.rooms.remove', $room->id))
            ->assertRedirect(route('pos.hotel.rooms'));
        $this->assertFalse($room->fresh()->is_active);
        $this->assertDatabaseHas('hotel_stays', ['id' => $stay->id, 'room_id' => $room->id]);
        $this->get(route('pos.hotel.rooms'))->assertOk()->assertSee(__('hotel_rooms_manage.hotel_removed_rooms'));
        $this->get(route('pos.hotel.dashboard'))->assertOk()->assertDontSee('Room 201');

        $this->post(route('pos.hotel.rooms.restore', $room->id))
            ->assertRedirect(route('pos.hotel.rooms'));
        $this->assertTrue($room->fresh()->is_active);
    }

    public function test_reception_cannot_manage_rooms_and_other_company_room_is_not_accessible(): void
    {
        $company = $this->company();
        $other = $this->company();
        $room = app(HotelStayService::class)->createRoom((int) $company->id, [
            'room_number' => '301', 'capacity' => 2, 'rate_amount' => 0,
        ]);
        $reception = $this->staff($company, 'pos_cashier', ['hotel']);
        $this->actingAs($reception, 'pos')->get(route('pos.hotel.rooms'))->assertOk()
            ->assertDontSee('data-hotel-edit-room="'.$room->id.'"', false);
        $this->delete(route('pos.hotel.rooms.remove', $room->id))->assertForbidden();
        $this->post(route('pos.hotel.rooms.restore', $room->id))->assertForbidden();
        $this->actingAs($this->owner($other), 'pos')
            ->delete(route('pos.hotel.rooms.remove', $room->id))->assertRedirect('/pos/dashboard');
        $this->assertTrue($room->fresh()->is_active);
    }

    public function test_hotel_login_lands_on_front_desk_and_hides_new_sale(): void
    {
        $company = $this->company();
        $owner = $this->owner($company);
        $this->assertTrue(HotelShell::hideGenericSale($company));
        $this->assertSame('/pos/hotel', HotelShell::postLoginPath($owner));

        $html = $this->actingAs($owner, 'pos')->get('/pos/hotel')->assertOk()->getContent();
        $this->assertStringContainsString('data-hotel-native-nav="1"', $html);
        $this->assertStringNotContainsString('data-hotel-primary-actions="1"', $html);
        $this->assertStringContainsString('data-hotel-room-board="1"', $html);
        $this->assertStringContainsString('data-hotel-reception="1"', $html);
        $this->assertStringContainsString('data-hotel-desk-menu="1"', $html);
        $this->assertStringContainsString('tn-hotel-shell-grid', $html);
        $this->assertStringContainsString('grid-template-columns: 13rem minmax(0, 1fr)', file_get_contents(public_path('css/premium-native.css')));
        $this->assertStringContainsString('data-hotel-reception-summary="1"', $html);
        $this->assertStringContainsString('data-hotel-empty-rooms="1"', $html);
        $this->assertStringContainsString('data-hotel-occupancy-rate="0"', $html);
        $this->assertStringNotContainsString('data-hotel-new-booking="1"', $html);
        $this->assertStringContainsString(__('pos.hotel_stat_collections'), $html);
        $this->assertStringNotContainsString('data-nav-new-sale="static"', $html);
        $this->assertStringNotContainsString('>checked_in<', $html);
    }

    public function test_booking_uses_the_selected_guest_identity_independently_of_the_payer(): void
    {
        $company = $this->company();
        $owner = $this->owner($company);
        $guest = \App\Models\PosCustomer::create([
            'company_id' => $company->id, 'name' => 'Saved fixture',
            'phone' => '03000000011', 'cnic' => '1111111111111', 'is_active' => true,
        ]);
        $payer = \App\Models\PosCustomer::create([
            'company_id' => $company->id, 'name' => 'Payer fixture',
            'phone' => '03000000022', 'cnic' => '2222222222222', 'is_active' => true,
        ]);
        $this->actingAs($owner, 'pos');
        foreach ([false, true] as $recent) {
            $room = app(HotelStayService::class)->createRoom((int) $company->id, [
                'room_number' => $recent ? '302' : '301', 'capacity' => 2, 'rate_amount' => 5000,
            ]);
            $guestId = $recent ? null : $guest->id;
            $expectedCnic = $recent ? '3333333333333' : $guest->cnic;
            $name = $recent ? 'Recent fixture' : $guest->name;
            $phone = $recent ? '03000000033' : $guest->phone;
            $response = $this->post(route('pos.hotel.stays.store'), [
                'room_id' => $room->id, 'check_in_date' => now()->addDay()->toDateString(),
                'check_out_date' => now()->addDays(2)->toDateString(), 'rate_amount' => 5000,
                'guest_customer_id' => $guestId ?? '', 'payer_customer_id' => $payer->id,
                'guest_name' => $name, 'guest_phone' => $phone,
                'guest_cnic' => $recent ? $expectedCnic : '',
            ]);
            $response->assertSessionHasNoErrors();
            $stay = HotelStay::where('company_id', $company->id)->where('room_id', $room->id)->firstOrFail();
            $response->assertRedirect(route('pos.hotel.stays.show', $stay->id));
            $this->assertDatabaseHas('hotel_stays', [
                'id' => $stay->id, 'company_id' => $company->id, 'guest_customer_id' => $guestId,
                'payer_customer_id' => $payer->id, 'guest_cnic' => $expectedCnic,
                'guest_name' => $name, 'guest_phone' => $phone,
            ]);
            $this->assertDatabaseHas('hotel_stay_guests', [
                'company_id' => $company->id, 'stay_id' => $stay->id, 'is_primary' => true,
                'customer_id' => $guestId, 'cnic' => $expectedCnic, 'name' => $name, 'phone' => $phone,
            ]);
        }
    }

    public function test_walk_in_opens_review_popup_and_bills_allow_explicit_reprint_without_exposing_other_tenants(): void
    {
        $company = $this->company();
        $other = $this->company();
        $owner = $this->owner($company);
        $room = app(HotelStayService::class)->createRoom((int) $company->id, [
            'room_number' => '118', 'room_type' => 'Standard', 'capacity' => 2, 'rate_amount' => 5000,
        ]);
        $response = $this->actingAs($owner, 'pos')->post(route('pos.hotel.stays.store'), [
            'room_id' => $room->id, 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(), 'guest_name' => 'Walk-in',
            'walk_in' => 1, 'rate_amount' => 5000,
        ]);
        $stay = HotelStay::where('company_id', $company->id)->latest('id')->firstOrFail();
        $response->assertRedirect(route('pos.hotel.stays.show', $stay->id));
        $this->get(route('pos.hotel.stays.show', $stay->id))->assertOk()
            ->assertSee('data-auto-open="1"', false)
            ->assertSee('data-hotel-bill-desk="1"', false);
        $this->assertDatabaseMissing('pos_transactions', ['company_id' => $company->id]);
        $this->get(route('pos.hotel.stays.show', $stay->id))->assertOk()
            ->assertDontSee('data-auto-open="1"', false);
        $this->get(route('pos.hotel.stays.statement', [$stay->id, 'print' => 1]))
            ->assertOk()->assertSee('data-hotel-statement="1"', false)
            ->assertSee($stay->stay_number)->assertSee(__('hotel_bill.not_fiscal'))
            ->assertDontSee('guest_cnic');
        $this->get(route('pos.hotel.folios'))->assertOk()->assertViewIs('pos.hotel.bills')
            ->assertSee(route('pos.hotel.stays.index'));
        $this->get(route('pos.hotel.stays.index'))->assertOk()
            ->assertSee(route('pos.hotel.stays.statement', $stay->id));
        $reservedRoom = app(HotelStayService::class)->createRoom((int) $company->id, [
            'room_number' => '119', 'room_type' => 'Standard', 'capacity' => 2, 'rate_amount' => 5000,
        ]);
        $reserved = app(HotelStayService::class)->book((int) $company->id, (int) $owner->id, [
            'room_id' => $reservedRoom->id, 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(), 'guest_name' => 'Reserved guest',
        ]);
        $this->post(route('pos.hotel.stays.check-in', $reserved->id))
            ->assertRedirect(route('pos.hotel.stays.show', $reserved->id));
        $this->get(route('pos.hotel.stays.show', $reserved->id))->assertOk()
            ->assertSee('data-auto-open="1"', false);
        $foreign = $this->company();
        $foreignRoom = app(HotelStayService::class)->createRoom((int) $foreign->id, [
            'room_number' => '118', 'room_type' => 'Standard', 'capacity' => 2, 'rate_amount' => 5000,
        ]);
        $foreignStay = app(HotelStayService::class)->book((int) $foreign->id, (int) $this->owner($foreign)->id, [
            'room_id' => $foreignRoom->id, 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(), 'guest_name' => 'Other guest', 'walk_in' => true,
        ]);
        $this->get(route('pos.hotel.stays.statement', $foreignStay->id))
            ->assertRedirect(route('pos.dashboard'));
    }

    public function test_statement_has_browser_paper_choices_and_silent_queue_requires_online_agent(): void
    {
        $company = $this->company();
        $owner = $this->owner($company);
        $room = app(HotelStayService::class)->createRoom((int) $company->id, [
            'room_number' => '211', 'room_type' => 'Standard', 'capacity' => 2, 'rate_amount' => 4200,
        ]);
        $stay = app(HotelStayService::class)->book((int) $company->id, (int) $owner->id, [
            'room_id' => $room->id, 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(), 'guest_name' => 'Print guest', 'walk_in' => true,
        ]);
        $this->actingAs($owner, 'pos');
        $url = route('pos.hotel.stays.statement', $stay->id);
        foreach (['80mm' => $url, '58mm' => $url . '?paper=58mm'] as $paper => $statementUrl) {
            $this->get($statementUrl)->assertOk()
                ->assertSee('<meta name="taxnest-print-paper" content="' . $paper . '">', false)
                ->assertSee('<script src="/js/thermal-print-page.js" defer></script>', false)
                ->assertDontSee('size: ' . $paper . ' auto')
                ->assertSee('Rs 4,200.00');
        }
        $this->get($url . '?paper=a4')->assertOk()
            ->assertSee('<meta name="taxnest-print-paper" content="a4">', false)
            ->assertSee('size: A4')
            ->assertDontSee('/js/thermal-print-page.js', false)
            ->assertDontSee('id="silent-print"', false);

        $endpoint = route('pos.hotel.stays.statement.silent-print', $stay->id);
        $uuid = 'd28830e3-f368-4df1-9739-778011028402';
        $payload = ['paper' => '80mm', 'print_attempt_uuid' => $uuid];
        $this->postJson($endpoint, $payload)->assertStatus(409)->assertJsonPath('reason', 'disabled');
        $this->assertSame(0, PosPrintJob::where('company_id', $company->id)->count());

        $company->update([
            'agent_enabled' => true, 'agent_last_seen' => now(),
            'pos_printer_settings' => ['silent_print_enabled' => true, 'receipt_printer' => 'Counter Receipt'],
        ]);
        $this->postJson($endpoint, $payload)->assertOk()->assertJsonPath('deduped', false);
        $this->postJson($endpoint, $payload)->assertOk()->assertJsonPath('deduped', true);
        $this->assertDatabaseHas('pos_print_jobs', [
            'company_id' => $company->id, 'hotel_stay_id' => $stay->id,
            'type' => 'hotel_bill', 'target_printer' => 'Counter Receipt',
            'render_query' => 'paper=80mm', 'print_attempt_uuid' => $uuid,
        ]);
        $this->assertSame(1, PosPrintJob::where('company_id', $company->id)->count());

        $other = $this->company();
        $this->actingAs($this->owner($other), 'pos')->postJson($endpoint, [
            'paper' => '58mm', 'print_attempt_uuid' => '55246d5e-dacb-441e-a375-1212c6fab3de',
        ])->assertNotFound();
    }

    public function test_reception_room_actions_preselect_only_a_room_from_its_own_company(): void
    {
        $company = $this->company();
        $other = $this->company();
        $owner = $this->owner($company);
        $stays = app(HotelStayService::class);
        $vacant = $stays->createRoom((int) $company->id, [
            'room_number' => '101', 'room_type' => 'Standard', 'capacity' => 2, 'rate_amount' => 4000,
        ]);
        $occupied = $stays->createRoom((int) $company->id, [
            'room_number' => '102', 'room_type' => 'Standard', 'capacity' => 2, 'rate_amount' => 5000,
        ]);
        $foreign = $stays->createRoom((int) $other->id, [
            'room_number' => '201', 'room_type' => 'Standard', 'capacity' => 2, 'rate_amount' => 6000,
        ]);
        $stay = $stays->book((int) $company->id, (int) $owner->id, [
            'room_id' => $occupied->id,
            'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDays(2)->toDateString(),
            'guest_name' => 'Reception Guest',
            'walk_in' => true,
        ]);

        $dashboard = $this->actingAs($owner, 'pos')->get('/pos/hotel')->assertOk()->getContent();
        $this->assertStringContainsString('data-hotel-new-booking="1"', $dashboard);
        $this->assertStringContainsString('data-hotel-room-check-in="'.$vacant->id.'"', $dashboard);
        $this->assertStringContainsString('room_id='.$vacant->id, $dashboard);
        $this->assertStringContainsString('data-hotel-room-stay="'.$occupied->id.'"', $dashboard);
        $this->assertStringContainsString('data-hotel-room-state="vacant"', $dashboard);
        $this->assertStringContainsString('data-hotel-room-state="occupied"', $dashboard);
        $this->assertStringContainsString('data-hotel-occupancy-rate="50"', $dashboard);
        $this->assertStringContainsString('data-hotel-desk-link="checkin"', $dashboard);
        $this->assertStringContainsString('data-hotel-desk-link="checkout"', $dashboard);
        $this->assertStringContainsString('data-hotel-desk-link="folios"', $dashboard);
        $this->assertStringNotContainsString('data-hotel-empty-rooms="1"', $dashboard);
        $this->assertStringContainsString('data-hotel-room-group="vacant"', $dashboard);
        $this->assertStringContainsString('data-hotel-room-group="occupied"', $dashboard);
        $this->assertStringContainsString($stay->check_out_date->format('d M Y'), $dashboard);
        $this->assertStringContainsString('/pos/hotel/stays/'.$stay->id, $dashboard);
        $this->assertStringNotContainsString('data-hotel-room-check-in="'.$occupied->id.'"', $dashboard);
        $this->assertStringNotContainsString('data-hotel-room-check-in="'.$foreign->id.'"', $dashboard);

        $this->actingAs($owner, 'pos')->get('/pos/hotel/stays/create?walk_in=1&room_id='.$vacant->id)
            ->assertOk()->assertViewHas('selectedRoomId', $vacant->id)
            ->assertViewHas('roomOptions', fn ($options) => in_array((string) $vacant->id, array_column($options, 'id'), true))
            ->assertSee(':selected="String(room) === option.id"', false);
        $this->actingAs($owner, 'pos')->get('/pos/hotel/stays/create?walk_in=1&room_id='.$foreign->id)
            ->assertOk()->assertViewHas('selectedRoomId', fn ($id) => $id === null)
            ->assertViewHas('rooms', fn ($rooms) => !$rooms->contains('id', $foreign->id));
    }

    public function test_dirty_room_has_a_scoped_clean_action_and_returns_to_available_board(): void
    {
        $company = $this->company();
        $other = $this->company();
        $owner = $this->owner($company);
        $room = app(HotelStayService::class)->createRoom((int) $company->id, [
            'room_number' => '104', 'room_type' => 'Standard', 'capacity' => 2, 'rate_amount' => 4500,
        ]);
        $foreign = app(HotelStayService::class)->createRoom((int) $other->id, [
            'room_number' => '204', 'room_type' => 'Standard', 'capacity' => 2, 'rate_amount' => 4500,
        ]);
        app(HotelStayService::class)->setHousekeeping($room, 'dirty');
        $page = $this->actingAs($owner, 'pos')->get('/pos/hotel')->assertOk()->getContent();
        $this->assertStringContainsString('action="'.route('pos.hotel.rooms.housekeeping', $room->id).'"', $page);
        $this->assertStringNotContainsString('action="'.route('pos.hotel.rooms.housekeeping', $foreign->id).'"', $page);
        $this->assertStringNotContainsString('data-hotel-room-check-in="'.$room->id.'"', $page);
        $this->post(route('pos.hotel.rooms.housekeeping', $room->id), ['housekeeping' => 'clean'])->assertRedirect();
        $this->get('/pos/hotel')->assertOk()->assertSee('data-hotel-room-check-in="'.$room->id.'"', false);
        $this->post(route('pos.hotel.rooms.housekeeping', $foreign->id), ['housekeeping' => 'clean'])->assertRedirect('/pos/dashboard');
    }

    public function test_manage_as_hotel_header_keeps_exit_in_a_responsive_scoped_layout(): void
    {
        $company = $this->company();
        $owner = $this->owner($company);
        $admin = AdminUser::create([
            'name' => 'Synthetic Admin',
            'email' => 'synthetic-admin-'.uniqid().'@test.pk',
            'password' => Hash::make('Secret@12345'),
            'role' => 'super_admin',
        ]);

        $html = $this->withSession([
            'impersonation' => [
                'admin_id' => $admin->id,
                'company_id' => $company->id,
                'company_name' => 'Synthetic Manage As Hotel',
                'guard' => 'pos',
                'mode' => 'full',
                'readonly' => false,
            ],
        ])->actingAs($admin, 'admin')->actingAs($owner, 'pos')->get('/pos/hotel')->assertOk()->getContent();

        $this->assertStringContainsString('tn-impersonated-header', $html);
        $this->assertStringContainsString('tn-impersonation-header-row', $html);
        $this->assertStringContainsString('tn-impersonation-header-nav', $html);
        $this->assertStringContainsString('tn-impersonation-chip', $html);
        $this->assertStringContainsString('Exit impersonation', $html);
    }

    public function test_restaurant_mode_hotel_keeps_shell_and_separates_outlet(): void
    {
        $flags = PosFeatureService::defaultsForCategory('hotel');
        $flags['kot'] = true;
        $flags['kitchen'] = true;
        $flags['tables'] = true;
        $savedMode = true;
        $hotelKitchen = $this->company('hotel', [
            'feature_flags' => $flags,
            'restaurant_mode' => $savedMode,
            'hotel_checkout_outstanding' => 'allow',
        ]);
        $before = $hotelKitchen->fresh()->only([
            'restaurant_mode', 'business_category', 'hotel_checkout_outstanding', 'feature_flags',
        ]);
        $owner = $this->owner($hotelKitchen);

        // Stronger than PR #80: New Sale stays hidden; outlet is the kitchen door.
        $this->assertTrue(HotelShell::hideGenericSale($hotelKitchen));
        $this->assertTrue(HotelShell::restaurantOutletOn($hotelKitchen));
        $this->assertSame('/pos/hotel', HotelShell::postLoginPath($owner));
        $this->actingAs($owner, 'pos')->get('/pos/dashboard')->assertRedirect('/pos/hotel');

        $desk = $this->actingAs($owner, 'pos')->get('/pos/hotel')->assertOk()->getContent();
        $this->assertStringContainsString('data-hotel-native-nav="1"', $desk);
        $this->assertStringContainsString('data-hotel-restaurant-outlet="1"', $desk);
        $this->assertStringContainsString(__('pos.nav_hotel_restaurant_outlet'), $desk);
        $this->assertStringNotContainsString('data-nav-new-sale="static"', $desk);
        $this->assertStringNotContainsString('data-hotel-primary-actions="1"', $desk);

        $this->actingAs($owner, 'pos')->get('/pos/hotel/restaurant')
            ->assertRedirect('/pos/invoice/create');
        $sale = $this->actingAs($owner, 'pos')
            ->withSession([HotelShell::OUTLET_SESSION_KEY => true])
            ->get('/pos/invoice/create')
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('data-hotel-back-front-desk="1"', $sale);
        $this->assertStringContainsString(__('pos.hotel_back_front_desk'), $sale);
        $this->actingAs($owner, 'pos')
            ->withSession([HotelShell::OUTLET_SESSION_KEY => true])
            ->get('/pos/hotel/restaurant/exit')
            ->assertRedirect('/pos/hotel');

        // Saved settings untouched by chrome.
        $after = $hotelKitchen->fresh()->only([
            'restaurant_mode', 'business_category', 'hotel_checkout_outstanding', 'feature_flags',
        ]);
        $this->assertSame($before, $after);
        $this->assertTrue((bool) $after['restaurant_mode']);

        $retail = $this->company('retail');
        $this->assertFalse(HotelShell::hideGenericSale($retail));
        $this->assertSame('/pos/invoice/create', HotelShell::postLoginPath($this->owner($retail)));
    }

    public function test_restaurant_outlet_off_denies_sale_and_hides_entry(): void
    {
        $company = $this->company('hotel', ['restaurant_mode' => false]);
        $owner = $this->owner($company);
        $this->assertFalse(HotelShell::restaurantOutletOn($company));
        $this->actingAs($owner, 'pos')->get('/pos/transactions')->assertOk()->assertSee(route('pos.hotel.stays.create', ['walk_in' => 1]), false);
        $html = $this->actingAs($owner, 'pos')->get('/pos/hotel')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-hotel-restaurant-outlet="1"', $html);
        $this->actingAs($owner, 'pos')->get('/pos/hotel/restaurant')
            ->assertRedirect('/pos/hotel');
        $this->actingAs($owner, 'pos')->get('/pos/invoice/create')
            ->assertRedirect('/pos/hotel');
        $this->actingAs($owner, 'pos')->get('/pos/v2/invoice/create')
            ->assertRedirect('/pos/hotel');
    }

    public function test_transactions_preserve_sale_entry_with_restaurant_outlet_on(): void
    {
        $company = $this->company('hotel', ['restaurant_mode' => true]);
        $owner = $this->owner($company);
        $this->actingAs($owner, 'pos')->get('/pos/transactions')->assertOk()
            ->assertSee('data-pos-new-invoice="1" href="'.route('pos.invoice.create').'"', false);
    }

    public function test_rooms_off_does_not_rewrite_saved_flags_or_open_hotel(): void
    {
        $off = $this->company('hotel', [
            'feature_flags' => array_merge(PosFeatureService::defaultsForCategory('hotel'), ['rooms' => false]),
            'hotel_checkout_outstanding' => 'block',
        ]);
        $this->assertSame('block', $off->fresh()->hotel_checkout_outstanding);
        $this->assertFalse(HotelShell::isNativeCategory($off));
        $this->actingAs($this->owner($off), 'pos')->get('/pos/hotel')->assertRedirect('/pos/dashboard');
    }

    public function test_roles_and_second_tenant_isolation(): void
    {
        $a = $this->company();
        $b = $this->company();
        $ownerA = $this->owner($a);
        $hk = $this->staff($a, 'pos_cashier', ['dashboard', 'hotel_housekeeping']);
        $desk = $this->staff($a, 'pos_cashier', ['dashboard', 'hotel']);
        $denied = $this->staff($a, 'pos_cashier', ['dashboard', 'orders']);
        $stays = app(HotelStayService::class);
        $room = $stays->createRoom((int) $a->id, [
            'room_number' => '101', 'room_type' => 'Deluxe', 'capacity' => 2,
            'rate_amount' => 4000, 'rate_unit' => 'NGT',
        ]);
        $stay = $stays->book((int) $a->id, (int) $ownerA->id, [
            'room_id' => $room->id,
            'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDays(2)->toDateString(),
            'guest_name' => 'Native Guest',
            'walk_in' => true,
        ]);

        $this->actingAs($desk, 'pos')->get('/pos/hotel')->assertOk();
        $this->actingAs($desk, 'pos')->get('/pos/hotel/folios')->assertOk()->assertViewIs('pos.hotel.bills')
            ->assertSee(route('pos.hotel.stays.index'));
        $this->get('/pos/hotel/stays')->assertOk()->assertSee('Native Guest', false);
        $this->actingAs($hk, 'pos')->get('/pos/hotel')->assertRedirect();
        $this->actingAs($hk, 'pos')->get('/pos/hotel/housekeeping')->assertOk()->assertSee('data-hotel-room-board', false);
        $this->actingAs($hk, 'pos')->get('/pos/hotel/reservations')->assertRedirect();
        $this->actingAs($denied, 'pos')->get('/pos/hotel')->assertRedirect();
        $this->actingAs($denied, 'pos')->get('/pos/hotel/folios')->assertRedirect();
        $this->actingAs($this->owner($b), 'pos')->get('/pos/hotel/stays/'.$stay->id)->assertRedirect('/pos/dashboard');
        $this->assertSame(HotelStay::STATUS_CHECKED_IN, $stay->fresh()->status);
        $this->assertSame('/pos/hotel/housekeeping', HotelShell::postLoginPath($hk));
    }

    public function test_hotel_daily_panels_hide_manager_setup_and_correction_actions_from_reception(): void
    {
        $company = $this->company();
        $other = $this->company();
        $owner = $this->owner($company);
        $reception = $this->staff($company, 'pos_cashier', ['dashboard', 'hotel']);
        $housekeeping = $this->staff($company, 'pos_cashier', ['dashboard', 'hotel_housekeeping']);
        $room = app(HotelStayService::class)->createRoom((int) $company->id, [
            'room_number' => '101', 'room_type' => 'Deluxe', 'capacity' => 2, 'rate_amount' => 4000,
        ]);
        $stay = app(HotelStayService::class)->book((int) $company->id, (int) $owner->id, [
            'room_id' => $room->id, 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(), 'guest_name' => 'Reception Guest', 'walk_in' => true,
        ]);
        $dirtyRoom = app(HotelStayService::class)->createRoom((int) $company->id, [
            'room_number' => '102', 'room_type' => 'Deluxe', 'capacity' => 2, 'rate_amount' => 4000,
        ]);
        app(HotelStayService::class)->setHousekeeping($dirtyRoom, 'dirty');

        $ownerRooms = $this->actingAs($owner, 'pos')->get('/pos/hotel/rooms')->assertOk()->getContent();
        $this->assertStringContainsString('data-hotel-admin-setup="1"', $ownerRooms);
        $this->assertStringContainsString('name="room_number"', $ownerRooms);
        $this->actingAs($owner, 'pos')->get('/pos/hotel/reports')->assertOk();

        $rooms = $this->actingAs($reception, 'pos')->get('/pos/hotel/rooms')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-hotel-admin-setup="1"', $rooms);
        $this->assertStringNotContainsString('name="room_number"', $rooms);
        $this->assertStringNotContainsString('name="housekeeping"', $rooms);
        $desk = $this->actingAs($reception, 'pos')->get('/pos/hotel')->assertOk()->getContent();
        $this->assertStringContainsString('data-hotel-room-board="1"', $desk);
        $this->assertStringNotContainsString('data-hotel-desk-link="reports"', $desk);
        $this->assertStringNotContainsString('data-hotel-desk-link="housekeeping"', $desk);
        $this->assertStringNotContainsString('data-hotel-desk-link="rooms"', $desk);
        $stayPage = $this->actingAs($reception, 'pos')->get('/pos/hotel/stays/'.$stay->id)->assertOk()->getContent();
        $this->assertStringNotContainsString('action="'.route('pos.hotel.folio.refund', $stay->id).'"', $stayPage);
        $this->assertStringNotContainsString('action="'.route('pos.hotel.folio.reverse', $stay->id).'"', $stayPage);
        $this->actingAs($reception, 'pos')->get('/pos/hotel/reports')->assertForbidden();
        $this->actingAs($reception, 'pos')->post('/pos/hotel/stays/'.$stay->id.'/folio/refund', [])->assertForbidden();
        $this->actingAs($reception, 'pos')->post('/pos/hotel/stays/'.$stay->id.'/folio/reverse', [])->assertForbidden();

        $hk = $this->actingAs($housekeeping, 'pos')->get('/pos/hotel/housekeeping')->assertOk()->getContent();
        $this->assertStringContainsString('name="housekeeping"', $hk);
        $this->actingAs($housekeeping, 'pos')->get('/pos/hotel/stays/'.$stay->id)->assertRedirect('/pos/dashboard');
        $this->actingAs($this->owner($other), 'pos')->get('/pos/hotel/stays/'.$stay->id)->assertRedirect('/pos/dashboard');
    }

    public function test_owner_can_void_unpaid_unbilled_erroneous_stay_but_not_a_paid_or_foreign_stay(): void
    {
        $company = $this->company();
        $other = $this->company();
        $owner = $this->owner($company);
        $reception = $this->staff($company, 'pos_cashier', ['dashboard', 'hotel']);
        $room = app(HotelStayService::class)->createRoom((int) $company->id, [
            'room_number' => '909', 'room_type' => 'Standard', 'capacity' => 2, 'rate_amount' => 5000,
        ]);
        $stay = app(HotelStayService::class)->book((int) $company->id, (int) $owner->id, [
            'room_id' => $room->id, 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(), 'guest_name' => 'Mistake', 'walk_in' => true,
        ]);
        app(HotelStayService::class)->checkOut($stay, (int) $owner->id);
        $url = route('pos.hotel.stays.void-error', $stay->id);
        $this->actingAs($reception, 'pos')->post($url, ['reason' => 'Wrong booking'])->assertForbidden();
        $this->assertSame(HotelStay::STATUS_CHECKED_OUT, $stay->fresh()->status);
        $this->actingAs($owner, 'pos')->get(route('pos.hotel.stays.show', $stay->id))->assertSee('data-hotel-void-error="1"', false);
        $this->post($url, ['reason' => 'Wrong booking'])->assertRedirect();
        $this->assertSame(HotelStay::STATUS_CANCELLED, $stay->fresh()->status);
        $this->assertSame('Wrong booking', $stay->fresh()->cancel_reason);
        $this->assertEqualsWithDelta(0, (float) HotelFolioEntry::where('stay_id', $stay->id)->sum('amount'), 0.01);
        $this->assertNotNull(HotelFolioEntry::where('stay_id', $stay->id)->whereNotNull('reverses_entry_id')->first());
        $this->post($url, ['reason' => 'Wrong booking'])->assertSessionHas('error');

        $paidRoom = app(HotelStayService::class)->createRoom((int) $company->id, [
            'room_number' => '910', 'room_type' => 'Standard', 'capacity' => 2, 'rate_amount' => 5000,
        ]);
        $paidStay = app(HotelStayService::class)->book((int) $company->id, (int) $owner->id, [
            'room_id' => $paidRoom->id, 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(), 'guest_name' => 'Paid', 'walk_in' => true,
        ]);
        app(\App\Services\HotelFolioService::class)->postPayment($paidStay, [
            'amount' => 100, 'payment_method' => 'cash',
        ], (int) $owner->id);
        $this->post(route('pos.hotel.stays.void-error', $paidStay->id), ['reason' => 'Wrong booking'])->assertSessionHas('error');
        $this->assertSame(HotelStay::STATUS_CHECKED_IN, $paidStay->fresh()->status);

        $foreignRoom = app(HotelStayService::class)->createRoom((int) $other->id, [
            'room_number' => '909', 'room_type' => 'Standard', 'capacity' => 2, 'rate_amount' => 5000,
        ]);
        $foreignStay = app(HotelStayService::class)->book((int) $other->id, (int) $this->owner($other)->id, [
            'room_id' => $foreignRoom->id, 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(), 'guest_name' => 'Other', 'walk_in' => true,
        ]);
        $this->post(route('pos.hotel.stays.void-error', $foreignStay->id), ['reason' => 'Wrong booking'])
            ->assertRedirect('/pos/dashboard');
        $this->assertSame(HotelStay::STATUS_CHECKED_IN, $foreignStay->fresh()->status);
    }

    public function test_housekeeping_denied_from_restaurant_outlet(): void
    {
        $flags = PosFeatureService::defaultsForCategory('hotel');
        $flags['kitchen'] = true;
        $flags['kot'] = true;
        $company = $this->company('hotel', [
            'feature_flags' => $flags,
            'restaurant_mode' => true,
        ]);
        $hk = $this->staff($company, 'pos_cashier', ['dashboard', 'hotel_housekeeping']);
        $this->actingAs($hk, 'pos')->get('/pos/hotel/restaurant')->assertForbidden();
        $this->actingAs($hk, 'pos')->get('/pos/invoice/create')->assertRedirect('/pos/hotel/housekeeping');
    }

    public function test_user_denied_both_modules_cannot_open_outlet_or_hotel(): void
    {
        $flags = PosFeatureService::defaultsForCategory('hotel');
        $flags['kitchen'] = true;
        $flags['kot'] = true;
        $company = $this->company('hotel', [
            'feature_flags' => $flags,
            'restaurant_mode' => true,
        ]);
        $denied = $this->staff($company, 'pos_cashier', ['dashboard']);
        $this->assertFalse(HotelShell::canOpenRestaurantOutlet($denied, $company));
        $this->assertSame('/pos/dashboard', HotelShell::postLoginPath($denied));
        $this->actingAs($denied, 'pos')->get('/pos/hotel')->assertRedirect();
        $this->actingAs($denied, 'pos')->get('/pos/hotel/restaurant')->assertForbidden();
        $this->actingAs($denied, 'pos')->get('/pos/invoice/create')->assertRedirect('/pos/dashboard');
    }

    public function test_restaurant_cashier_lands_on_outlet_not_front_desk(): void
    {
        $flags = PosFeatureService::defaultsForCategory('hotel');
        $flags['kitchen'] = true;
        $flags['kot'] = true;
        $company = $this->company('hotel', [
            'feature_flags' => $flags,
            'restaurant_mode' => true,
        ]);
        $cashier = $this->staff($company, 'pos_cashier', ['dashboard', 'orders']);
        $this->assertSame('/pos/hotel/restaurant', HotelShell::postLoginPath($cashier));
        $this->assertTrue(HotelShell::canOpenRestaurantOutlet($cashier, $company));
        $this->actingAs($cashier, 'pos')->get('/pos/hotel/restaurant')
            ->assertRedirect('/pos/invoice/create');
    }

    public function test_manage_as_company_path_uses_hotel_shell(): void
    {
        $company = $this->company();
        $owner = $this->owner($company);
        $this->assertSame('/pos/hotel', HotelShell::postLoginPath($owner));

        $flags = PosFeatureService::defaultsForCategory('hotel');
        $flags['kitchen'] = true;
        $kitchen = $this->company('hotel', [
            'feature_flags' => $flags,
            'restaurant_mode' => true,
        ]);
        $this->assertSame('/pos/hotel', HotelShell::postLoginPath($this->owner($kitchen)));
    }

    public function test_second_branch_and_occupancy_due_still_count(): void
    {
        $company = $this->company();
        $stays = app(HotelStayService::class);
        $user = $this->owner($company);
        $branchA = Branch::create(['company_id' => $company->id, 'name' => 'A', 'code' => 'HA', 'is_active' => true]);
        $branchB = Branch::create(['company_id' => $company->id, 'name' => 'B', 'code' => 'HB', 'is_active' => true]);
        $roomA = $stays->createRoom((int) $company->id, [
            'room_number' => '201', 'rate_amount' => 3000, 'capacity' => 2, 'branch_id' => $branchA->id,
        ]);
        $roomB = $stays->createRoom((int) $company->id, [
            'room_number' => '301', 'rate_amount' => 3000, 'capacity' => 2, 'branch_id' => $branchB->id,
        ]);
        $stayA = $stays->book((int) $company->id, (int) $user->id, [
            'room_id' => $roomA->id,
            'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(),
            'guest_name' => 'Branch A Guest',
            'walk_in' => true,
        ]);
        $stays->book((int) $company->id, (int) $user->id, [
            'room_id' => $roomB->id,
            'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(),
            'guest_name' => 'Branch B Guest',
            'walk_in' => true,
        ]);

        $this->actingAs($user, 'pos')->withSession(['active_branch_id' => $branchA->id])
            ->get('/pos/hotel/guests')
            ->assertOk()
            ->assertSee('Branch A Guest', false)
            ->assertDontSee('Branch B Guest', false);

        $occ = $stays->occupancy((int) $company->id, (int) $branchA->id);
        $this->assertSame(1, $occ['pending_due_count']);
        $money = $stays->todayMoney((int) $company->id, (int) $branchA->id);
        $this->assertGreaterThan(0, $money['charges']);
        $this->assertSame(HotelStay::STATUS_CHECKED_IN, $stayA->fresh()->status);
    }

    public function test_stay_show_uses_readable_status_timeline_and_stay_extra_labels(): void
    {
        $company = $this->company();
        $stays = app(HotelStayService::class);
        $user = $this->owner($company);
        $room = $stays->createRoom((int) $company->id, [
            'room_number' => '401', 'rate_amount' => 2500, 'capacity' => 2,
        ]);
        $product = \App\Models\PosProduct::create([
            'company_id' => $company->id,
            'name' => 'Minibar Cola',
            'price' => 150,
            'uom' => 'NOS',
            'is_active' => true,
            'show_on_sale' => true,
        ]);
        $stay = $stays->book((int) $company->id, (int) $user->id, [
            'room_id' => $room->id,
            'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(),
            'guest_name' => 'Timeline Guest',
            'walk_in' => true,
        ]);
        $html = $this->actingAs($user, 'pos')->get('/pos/hotel/stays/'.$stay->id)->assertOk()->getContent();
        $this->assertStringContainsString(\App\Services\HotelShell::statusLabel(HotelStay::STATUS_CHECKED_IN), $html);
        $this->assertStringNotContainsString('· checked_in', $html);
        $this->assertStringContainsString(__('pos.hotel_timeline'), $html);
        $this->assertStringContainsString('id="hotel-charge"', $html);
        $this->assertStringContainsString('overflow-x-auto', $html);
        $this->assertStringContainsString('data-hotel-stay-extras="1"', $html);
        $this->assertStringContainsString(__('pos.hotel_from_product'), $html);
        $this->assertStringContainsString('Minibar Cola', $html);
        $this->assertSame('Minibar Cola', $product->fresh()->name);
    }

    public function test_canonical_profile_recognizes_legacy_hotel_without_rewriting_saved_settings(): void
    {
        $legacy = $this->company('hotel', [
            'business_category' => null,
            'pos_type' => 'hotel',
            'restaurant_mode' => true,
            'hotel_checkout_outstanding' => 'block',
        ]);
        $owner = $this->owner($legacy);
        $before = $legacy->fresh()->only([
            'business_category', 'pos_type', 'feature_flags', 'restaurant_mode',
            'hotel_checkout_outstanding',
        ]);

        $this->assertSame('hotel', PosFeatureService::profileCategory($legacy));
        $this->assertTrue(HotelShell::isNativeCategory($legacy));
        $this->assertSame('/pos/hotel', HotelShell::postLoginPath($owner));
        $this->actingAs($owner, 'pos')->get('/pos/dashboard')->assertRedirect('/pos/hotel');

        $after = $legacy->fresh()->only([
            'business_category', 'pos_type', 'feature_flags', 'restaurant_mode',
            'hotel_checkout_outstanding',
        ]);
        $this->assertSame($before, $after);
    }

    public function test_unknown_category_never_becomes_hotel_and_explicit_rooms_off_stays_closed(): void
    {
        $rooms = PosFeatureService::defaultsForCategory('hotel');

        $unknown = $this->company('hotel', [
            'business_category' => 'guest_house_unknown',
            'pos_type' => 'unknown',
            'feature_flags' => $rooms,
        ]);
        $this->assertSame('general', PosFeatureService::profileCategory($unknown));
        $this->assertFalse(HotelShell::isNativeCategory($unknown));
        $this->assertSame('/pos/invoice/create', HotelShell::postLoginPath($this->owner($unknown)));

        $legacyOff = $this->company('hotel', [
            'business_category' => null,
            'pos_type' => 'hotel',
            'feature_flags' => array_merge($rooms, ['rooms' => false]),
        ]);
        $this->assertSame('hotel', PosFeatureService::profileCategory($legacyOff));
        $this->assertFalse(HotelShell::isNativeCategory($legacyOff));
        $this->assertSame('/pos/invoice/create', HotelShell::postLoginPath($this->owner($legacyOff)));

        $knownRetailWins = $this->company('hotel', [
            'business_category' => 'retail',
            'pos_type' => 'hotel',
            'feature_flags' => $rooms,
        ]);
        $this->assertSame('retail', PosFeatureService::profileCategory($knownRetailWins));
        $this->assertFalse(HotelShell::isNativeCategory($knownRetailWins));
    }
}
