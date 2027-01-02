<?php

namespace Tests\Feature;

use App\Console\Commands\SendTrialReminders;
use App\Models\Company;
use App\Models\Notification;
use App\Models\PricingPlan;
use App\Models\Subscription;
use App\Services\SubscriptionAccessService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * TASK: Expiry-reminder window boundary tests (today, +1, +2, +3 days, past).
 *
 * Locks the 2-day early-warning behaviour introduced 1 Aug 2026:
 *   - Banner services: paidEndingReminder / overrideReminder / trialStatus
 *   - Email command:   trial:reminders (SendTrialReminders) incl. dedup
 *   - Banner & email eligibility parity (non-trial plan required for paid path)
 *
 * All times are frozen at 2026-08-01 12:00 (Carbon::setTestNow).
 */
class ExpiryReminderBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-08-01 12:00:00'));

        Schema::dropAllTables();

        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('product_type')->default('di');
            $t->boolean('is_internal_account')->default(false);
            $t->string('status')->default('active');
            $t->string('company_status')->default('active');
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('role')->nullable();
            $t->timestamps();
        });

        Schema::create('pricing_plans', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->boolean('is_trial')->default(false);
            $t->integer('invoice_limit')->nullable();
            $t->string('product_type')->default('di');
            $t->decimal('price', 12, 2)->nullable();
            $t->decimal('price_quarterly', 12, 2)->nullable();
            $t->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('pricing_plan_id')->nullable();
            $t->boolean('active')->default(true);
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamp('trial_ends_at')->nullable();
            $t->string('override_type')->default('none');
            $t->timestamp('override_until')->nullable();
            $t->string('temporary_grant_basis', 10)->nullable();
            $t->unsignedBigInteger('override_by')->nullable();
            $t->timestamp('override_granted_at')->nullable();
            $t->integer('free_invoice_limit')->nullable();
            $t->timestamps();
        });

        Schema::create('notifications', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('type')->nullable();
            $t->string('title')->nullable();
            $t->text('message')->nullable();
            $t->boolean('read')->default(false);
            $t->text('metadata')->nullable();
            $t->timestamps();
        });

        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->timestamps();
        });

        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function company(array $attrs = []): Company
    {
        return Company::forceCreate(array_merge([
            'name' => 'Boundary Test Co',
            'email' => 'owner@example.test',
            'product_type' => 'di',
            'is_internal_account' => false,
            'status' => 'active',
            'company_status' => 'active',
        ], $attrs));
    }

    private function plan(bool $trial = false, ?int $invoiceLimit = null, array $attrs = []): PricingPlan
    {
        return PricingPlan::forceCreate(array_merge([
            'name' => $trial ? 'Free Trial' : 'Paid Plan',
            'is_trial' => $trial,
            'invoice_limit' => $invoiceLimit,
        ], $attrs));
    }

    private function paidSub(Company $c, ?string $endDate, ?PricingPlan $plan = null): Subscription
    {
        return Subscription::forceCreate([
            'company_id' => $c->id,
            'pricing_plan_id' => ($plan ?? $this->plan(false))->id,
            'active' => true,
            'end_date' => $endDate,
            'override_type' => 'none',
        ]);
    }

    private function overrideSub(Company $c, ?Carbon $until, ?int $freeLimit = null): Subscription
    {
        return Subscription::forceCreate([
            'company_id' => $c->id,
            'pricing_plan_id' => $this->plan(false)->id,
            'active' => true,
            'override_type' => 'temporary',
            'override_until' => $until,
            'override_granted_at' => now()->subDays(5),
            'free_invoice_limit' => $freeLimit,
        ]);
    }

    private function trialSub(Company $c, ?Carbon $endsAt, ?int $invoiceLimit = 20): Subscription
    {
        return Subscription::forceCreate([
            'company_id' => $c->id,
            'pricing_plan_id' => $this->plan(true, $invoiceLimit)->id,
            'active' => true,
            'trial_ends_at' => $endsAt,
            'override_type' => 'none',
        ]);
    }

    private function runCommand(): void
    {
        $this->artisan('trial:reminders')->assertExitCode(0);
    }

    // ------------------------------------------- paidEndingReminder (banner)

    public function test_paid_ending_reminder_end_date_today_shows_zero_days(): void
    {
        $c = $this->company();
        $this->paidSub($c, now()->toDateString());

        $r = SubscriptionAccessService::paidEndingReminder($c);
        $this->assertNotNull($r);
        $this->assertSame(0, $r['days_left']);
        $this->assertSame('2026-08-01', $r['until']);
    }

    public function test_paid_ending_reminder_plus_one_and_two_days(): void
    {
        $c1 = $this->company();
        $this->paidSub($c1, now()->addDay()->toDateString());
        $r1 = SubscriptionAccessService::paidEndingReminder($c1);
        $this->assertNotNull($r1);
        $this->assertSame(1, $r1['days_left']);

        $c2 = $this->company();
        $this->paidSub($c2, now()->addDays(2)->toDateString());
        $r2 = SubscriptionAccessService::paidEndingReminder($c2);
        $this->assertNotNull($r2);
        $this->assertSame(2, $r2['days_left']);
    }

    public function test_paid_ending_reminder_plus_three_days_is_null(): void
    {
        $c = $this->company();
        $this->paidSub($c, now()->addDays(3)->toDateString());
        $this->assertNull(SubscriptionAccessService::paidEndingReminder($c));
    }

    public function test_paid_ending_reminder_past_end_date_is_null(): void
    {
        $c = $this->company();
        $this->paidSub($c, now()->subDay()->toDateString());
        $this->assertNull(SubscriptionAccessService::paidEndingReminder($c));
    }

    public function test_paid_ending_reminder_requires_non_trial_plan(): void
    {
        // Banner/email eligibility parity: a trial plan never triggers the PAID path.
        $c = $this->company();
        $this->paidSub($c, now()->addDay()->toDateString(), $this->plan(true, 20));
        $this->assertNull(SubscriptionAccessService::paidEndingReminder($c));
    }

    public function test_paid_ending_reminder_ignores_override_subscriptions(): void
    {
        $c = $this->company();
        $sub = $this->paidSub($c, now()->addDay()->toDateString());
        $sub->update(['override_type' => 'temporary', 'override_until' => now()->addDays(10)]);
        $this->assertNull(SubscriptionAccessService::paidEndingReminder($c));
    }

    // --------------------------------------------- overrideReminder (banner)

    public static function bannerCutoffs(): array
    {
        return [
            'start' => ['2027-01-31 00:00:00', null, 1, false],
            'full day' => ['2027-02-01 00:00:00', '2027-01-31', 1, true],
            'stale marker' => ['2027-01-31 00:00:00', '2027-01-29', 1, false],
            'unreviewed' => ['2027-01-31 00:00:00', '2027-01-30', null, false],
            'timed' => ['2027-01-31 13:05:09', '2027-01-30', 1, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bannerCutoffs')]
    public function test_shared_temporary_banner_distinguishes_last_day_from_cutoff(
        string $instant, ?string $basis, ?int $admin, bool $full
    ): void {
        Carbon::setTestNow(Carbon::parse('2027-01-30 12:00:00', 'Asia/Karachi'));
        $company = $this->company();
        app()->instance('n', $company->id);
        $cutoff = Carbon::parse($instant, 'Asia/Karachi');
        $sub = $this->overrideSub($company, $cutoff, 15);
        $sub->update(['override_by' => $admin, 'temporary_grant_basis' => $basis]);
        $r = SubscriptionAccessService::overrideReminder($company);
        $this->assertSame('2027-01-31', $r['until']);
        $this->assertSame(1, $r['days_left']);
        $this->assertSame(15, $r['invoices_left']);
        $this->assertSame($full, $r['full_day']);
        foreach (['en', 'rur', 'ur'] as $locale) {
            app()->setLocale($locale);
            $html = view('components.trial-reminder-banner')->render();
            $this->assertTrue(app('translator')->hasForLocale('pos.trb_full_day', $locale));
            $this->assertTrue(app('translator')->hasForLocale('pos.trb_exact_cutoff', $locale));
            $expected = $full ? __('pos.trb_full_day', ['date' => '2027-01-31'])
                : __('pos.trb_exact_cutoff', ['date' => '2027-01-31', 'time' => substr($instant, 11)]);
            $this->assertStringContainsString($expected, $html);
            $this->assertStringContainsString(__('pos.trb_inv_n', ['count' => 15]), $html);
            $this->assertStringContainsString("sessionStorage.getItem('override_reminder_2027-01-30_1_15')", $html);
            $this->assertStringContainsString("sessionStorage.setItem('override_reminder_2027-01-30_1_15', '1')", $html);
            $this->assertStringContainsString($locale === 'ur' ? 'پاکستانی وقت' : 'PKT', $html);
            if ($locale === 'en') {
                $this->assertSame($full ? 'scheduled through the end of 2027-01-31 (PKT)'
                    : 'ends on 2027-01-31 at '.substr($instant, 11).' PKT', $expected);
            }
        }
        Carbon::setTestNow($cutoff->copy()->subSecond());
        $this->assertNotNull(SubscriptionAccessService::overrideReminder($company));
        Carbon::setTestNow($cutoff);
        $this->assertNull(SubscriptionAccessService::overrideReminder($company));
    }

    public function test_shared_grace_banner_keeps_countdown(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-30 12:00:00', 'Asia/Karachi'));
        app()->setLocale('en');
        $company = $this->company();
        app()->instance('n', $company->id);
        $sub = $this->overrideSub($company, now()->addDay()->startOfDay());
        $sub->update(['override_type' => 'grace']);
        foreach (['en', 'rur', 'ur'] as $locale) {
            app()->setLocale($locale);
            $html = view('components.trial-reminder-banner')->render();
            $this->assertStringContainsString(__('pos.trb_ends_1day', ['date' => '2027-01-31']), $html);
            $this->assertStringNotContainsString($locale === 'ur' ? 'پاکستانی وقت' : 'PKT', $html);
            $this->assertStringContainsString('override_reminder_2027-01-30_1_x', $html);
        }
    }

    public function test_override_reminder_until_later_today(): void
    {
        $c = $this->company();
        $this->overrideSub($c, now()->endOfDay());

        $r = SubscriptionAccessService::overrideReminder($c);
        $this->assertNotNull($r);
        $this->assertSame('2026-08-01', $r['until']);
        // Calendar-day diff: expiring later today = 0 → banner shows "ends today".
        $this->assertSame(0, $r['days_left']);
    }

    public function test_override_reminder_plus_one_two_three_days(): void
    {
        foreach ([1, 2, 3] as $days) {
            $c = $this->company();
            $this->overrideSub($c, now()->addDays($days));
            $r = SubscriptionAccessService::overrideReminder($c);
            $this->assertNotNull($r, "override +{$days}d should return a reminder");
            $this->assertSame($days, $r['days_left'], "override +{$days}d days_left");
        }
    }

    public function test_override_reminder_past_until_is_null(): void
    {
        $c = $this->company();
        $this->overrideSub($c, now()->subDay());
        $this->assertNull(SubscriptionAccessService::overrideReminder($c));
    }

    public function test_override_reminder_reports_invoices_left(): void
    {
        $c = $this->company();
        $this->overrideSub($c, now()->addDay(), 10);
        $r = SubscriptionAccessService::overrideReminder($c);
        $this->assertNotNull($r);
        $this->assertSame(10, $r['invoices_left']);
    }

    // -------------------------------------------------- trialStatus (banner)

    public function test_trial_status_boundaries(): void
    {
        // Ends later today → days_left exactly 0 ("expires today"), still on trial.
        $c0 = $this->company();
        $this->trialSub($c0, now()->endOfDay());
        $s0 = SubscriptionAccessService::trialStatus($c0);
        $this->assertNotNull($s0);
        $this->assertTrue($s0['on_trial']);
        $this->assertSame(0, $s0['days_left']);

        foreach ([1, 2, 3] as $days) {
            $c = $this->company();
            $this->trialSub($c, now()->addDays($days));
            $s = SubscriptionAccessService::trialStatus($c);
            $this->assertNotNull($s, "trial +{$days}d should be on trial");
            $this->assertSame($days, $s['days_left'], "trial +{$days}d days_left");
        }
    }

    public function test_trial_status_null_when_expired(): void
    {
        // Past trial → hasAccess denies → lock modal owns messaging, banner silent.
        $c = $this->company();
        $this->trialSub($c, now()->subDay());
        $this->assertNull(SubscriptionAccessService::trialStatus($c));
    }

    public function test_trial_status_null_for_non_trial_plan_and_active_override(): void
    {
        $c1 = $this->company();
        $this->paidSub($c1, now()->addYear()->toDateString());
        $this->assertNull(SubscriptionAccessService::trialStatus($c1));

        $c2 = $this->company();
        $sub = $this->trialSub($c2, now()->addDay());
        $sub->update(['override_type' => 'temporary', 'override_until' => now()->addDays(30)]);
        $this->assertNull(SubscriptionAccessService::trialStatus($c2));
    }

    // ----------------------------------------- SendTrialReminders — trial emails

    public function test_trial_email_fires_at_2_days_not_3(): void
    {
        $cIn = $this->company(['email' => 'in@example.test']);
        $this->trialSub($cIn, now()->addDays(2), null);

        $cOut = $this->company(['email' => 'out@example.test']);
        $this->trialSub($cOut, now()->addDays(3), null);

        $this->runCommand();

        $this->assertSame(1, Notification::where('company_id', $cIn->id)->where('type', 'trial_reminder_day_1')->count());
        $this->assertSame(0, Notification::where('company_id', $cOut->id)->count());
        Mail::assertSent(\App\Mail\TrialReminderMail::class, 1);
    }

    public function test_trial_email_not_sent_for_expired_trial(): void
    {
        $c = $this->company();
        $this->trialSub($c, now()->subDay(), null);
        $this->runCommand();
        $this->assertSame(0, Notification::count());
        Mail::assertNothingSent();
    }

    public function test_trial_email_dedup_on_second_run(): void
    {
        $c = $this->company();
        $this->trialSub($c, now()->addDay(), null);

        $this->runCommand();
        $this->runCommand();

        $this->assertSame(1, Notification::where('company_id', $c->id)->where('type', 'trial_reminder_day_1')->count());
        Mail::assertSent(\App\Mail\TrialReminderMail::class, 1);
    }

    // -------------------------------------- SendTrialReminders — override emails

    public function test_calendar_override_command_windows_dedup_and_banner_use_the_selected_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-24 12:00:00', 'Asia/Karachi'));
        $rows = [];
        foreach (['di' => 2, 'fbrpos' => 7] as $product => $window) {
            foreach ([$window, $window + 1] as $distance) {
                $company = $this->company(['product_type' => $product, 'email' => "{$product}{$distance}@example.test"]);
                $day = now()->addDays($distance)->startOfDay();
                $sub = $this->overrideSub($company, $day->copy()->addDay());
                $sub->update(['override_by' => 1, 'temporary_grant_basis' => $day->toDateString()]);
                $rows[] = [$company, $day, $distance === $window];
            }
        }
        $converted = $this->company(['email' => 'converted@example.test']);
        $sub = $this->overrideSub($converted, now()->addDays(2)->startOfDay());
        $sub->update(['override_by' => 1]);
        $this->runCommand();
        foreach ($rows as [$company, $day, $expected]) {
            $this->assertSame((int) $expected, Notification::where('company_id', $company->id)
                ->where('type', 'override_reminder_'.$day->toDateString())->count());
        }
        $notices = fn () => Notification::where('company_id', $converted->id)->where('type', 'like', 'override_reminder_%');
        $this->assertSame(['override_reminder_2027-01-26'], $notices()->pluck('type')->all());
        $sub->update(['temporary_grant_basis' => '2027-01-26', 'override_until' => '2027-01-27 00:00:00']);
        Carbon::setTestNow(Carbon::parse('2027-01-26 23:59:59', 'Asia/Karachi'));
        $this->runCommand();
        $this->assertSame(1, $notices()->count());
        $banner = SubscriptionAccessService::overrideReminder($converted);
        $this->assertSame(0, $banner['days_left']);
        $this->assertSame('2027-01-26', $banner['until']);
        $sub->update(['temporary_grant_basis' => '2027-01-28', 'override_until' => '2027-01-29 00:00:00']);
        $this->runCommand();
        $this->assertSame(2, $notices()->count());
        $this->assertTrue($notices()->where('type', 'override_reminder_2027-01-28')->exists());
        Carbon::setTestNow(Carbon::parse('2027-01-29 00:00:00', 'Asia/Karachi'));
        $this->assertNull(SubscriptionAccessService::overrideReminder($converted));
    }

    public static function temporaryReminderCases(): array
    {
        return [
            // Both pairs use the same notification date but end 24 hours apart.
            'January 1 reviewed' => ['2027-01-01', '2027-01-02 00:00:00', '2027-01-01', 1, 'through the end of 01 Jan 2027 (PKT).'],
            'January 1 unmarked' => ['2027-01-01', '2027-01-01 00:00:00', null, 1, 'ends on 01 Jan 2027 at 00:00:00 PKT.'],
            'January 31 reviewed' => ['2027-01-31', '2027-02-01 00:00:00', '2027-01-31', 1, 'through the end of 31 Jan 2027 (PKT).'],
            'January 31 unmarked' => ['2027-01-31', '2027-01-31 00:00:00', null, 1, 'ends on 31 Jan 2027 at 00:00:00 PKT.'],
            'stale marker' => ['2027-01-31', '2027-01-31 00:00:00', '2027-01-29', 1, 'ends on 31 Jan 2027 at 00:00:00 PKT.'],
            'no granting admin' => ['2027-01-31', '2027-01-31 00:00:00', '2027-01-30', null, 'ends on 31 Jan 2027 at 00:00:00 PKT.'],
            'timed with marker' => ['2027-01-31', '2027-01-31 13:05:09', '2027-01-30', 1, 'ends on 31 Jan 2027 at 13:05:09 PKT.'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('temporaryReminderCases')]
    public function test_temporary_email_distinguishes_selected_day_from_exact_cutoff(
        string $day, string $instant, ?string $basis, ?int $admin, string $ending
    ): void {
        Carbon::setTestNow(Carbon::parse($day.' 12:00:00', 'Asia/Karachi')->subDays(2));
        $company = $this->company(['email' => 'boundary@example.test']);
        $cutoff = Carbon::parse($instant, 'Asia/Karachi');
        $sub = $this->overrideSub($company, $cutoff, 15);
        $sub->update(['override_by' => $admin, 'temporary_grant_basis' => $basis]);

        $this->runCommand();
        $this->runCommand();

        Mail::assertSentCount(1);
        Mail::assertSent(\App\Mail\TrialReminderMail::class, fn ($mail) =>
            $mail->hasTo($company->email) && str_ends_with($mail->headline, $ending)
            && str_contains($mail->paragraphs[0], 'before your free access ends'));
        $this->assertSame(['override_reminder_'.$day], Notification::where('company_id', $company->id)->pluck('type')->all());
        $sub->refresh();
        $this->assertSame($instant, $sub->override_until->toDateTimeString());
        $this->assertSame($basis, $sub->temporary_grant_basis);
        $this->assertSame(15, $sub->free_invoice_limit);
        Carbon::setTestNow($cutoff->copy()->subSecond());
        $this->assertTrue($sub->hasActiveOverride());
        Carbon::setTestNow($cutoff);
        $this->assertFalse($sub->hasActiveOverride());
    }

    public function test_grace_reminder_retains_existing_text_and_deduplication(): void
    {
        $company = $this->company();
        $this->overrideSub($company, now()->addDay())->update(['override_type' => 'grace']);
        $this->runCommand();
        $this->runCommand();
        Mail::assertSentCount(1);
        Mail::assertSent(\App\Mail\TrialReminderMail::class, fn ($mail) =>
            $mail->headline === 'The free access granted to Boundary Test Co ends on 02 Aug 2026.'
            && str_ends_with($mail->paragraphs[0], 'before that date.'));
    }

    public function test_override_email_window_boundaries(): void
    {
        $today = $this->company(['email' => 'a@example.test']);
        $this->overrideSub($today, now()->endOfDay());          // later today → in window

        $earlier = $this->company(['email' => 'b@example.test']);
        $this->overrideSub($earlier, now()->subHours(2));        // earlier today (past) → out

        $plus2 = $this->company(['email' => 'c@example.test']);
        $this->overrideSub($plus2, now()->addDays(2));           // +2 → in

        $plus3 = $this->company(['email' => 'd@example.test']);
        $this->overrideSub($plus3, now()->addDays(3));           // +3 → out

        $this->runCommand();

        $this->assertSame(1, Notification::where('company_id', $today->id)->where('type', 'like', 'override_reminder_%')->count());
        $this->assertSame(0, Notification::where('company_id', $earlier->id)->count());
        $this->assertSame(1, Notification::where('company_id', $plus2->id)->where('type', 'like', 'override_reminder_%')->count());
        $this->assertSame(0, Notification::where('company_id', $plus3->id)->count());
    }

    public function test_fbrpos_temporary_override_email_fires_at_7_days_not_8(): void
    {
        // FBR POS temporary grants warn 7 days ahead (free-access expiry reminder, Aug 2026).
        $in = $this->company(['product_type' => 'fbrpos', 'email' => 'f7@example.test']);
        $this->overrideSub($in, now()->addDays(7));

        $out = $this->company(['product_type' => 'fbrpos', 'email' => 'f8@example.test']);
        $this->overrideSub($out, now()->addDays(8));

        // Non-fbrpos stays at the 2-day window even inside the widened query range.
        $di = $this->company(['product_type' => 'di', 'email' => 'd7@example.test']);
        $this->overrideSub($di, now()->addDays(7));

        $this->runCommand();

        $this->assertSame(1, Notification::where('company_id', $in->id)->where('type', 'like', 'override_reminder_%')->count());
        $this->assertSame(0, Notification::where('company_id', $out->id)->count());
        $this->assertSame(0, Notification::where('company_id', $di->id)->count());
    }

    public function test_override_reminder_returns_type(): void
    {
        $c = $this->company(['product_type' => 'fbrpos']);
        $this->overrideSub($c, now()->addDays(5));
        $r = SubscriptionAccessService::overrideReminder($c);
        $this->assertNotNull($r);
        $this->assertSame('temporary', $r['type']);
    }

    public function test_override_email_dedup_per_expiry_date(): void
    {
        $c = $this->company();
        $sub = $this->overrideSub($c, now()->addDay());

        $this->runCommand();
        $this->runCommand();
        $this->assertSame(1, Notification::where('company_id', $c->id)->count());

        // Extended override (NEW date within window) → warns again for the new date.
        $sub->update(['override_until' => now()->addDays(2)]);
        $this->runCommand();
        $this->assertSame(2, Notification::where('company_id', $c->id)->count());
    }

    // ------------------------------------------ SendTrialReminders — paid emails

    public function test_paid_email_window_boundaries(): void
    {
        $today = $this->company(['email' => 'p0@example.test']);
        $this->paidSub($today, now()->toDateString());           // today → in (startOfDay window)

        $plus2 = $this->company(['email' => 'p2@example.test']);
        $this->paidSub($plus2, now()->addDays(2)->toDateString()); // +2 → in

        $plus3 = $this->company(['email' => 'p3@example.test']);
        $this->paidSub($plus3, now()->addDays(3)->toDateString()); // +3 → out

        $past = $this->company(['email' => 'pp@example.test']);
        $this->paidSub($past, now()->subDay()->toDateString());    // past → out

        $this->runCommand();

        $this->assertSame(1, Notification::where('company_id', $today->id)->where('type', 'like', 'sub_renewal_reminder_%')->count());
        $this->assertSame(1, Notification::where('company_id', $plus2->id)->where('type', 'like', 'sub_renewal_reminder_%')->count());
        $this->assertSame(0, Notification::where('company_id', $plus3->id)->count());
        $this->assertSame(0, Notification::where('company_id', $past->id)->count());
        Mail::assertSent(\App\Mail\TrialReminderMail::class, 2);
    }

    public function test_pos_paid_email_quotes_current_plan_rates(): void
    {
        // POS renewal reminder quotes only the current sellable annual rate.
        $c = $this->company(['product_type' => 'pos', 'email' => 'pos@example.test']);
        $plan = $this->plan(false, null, [
            'name' => 'Unlimited',
            'product_type' => 'pos',
            'price' => 69999,
            'price_quarterly' => 19999,
        ]);
        $this->paidSub($c, now()->addDay()->toDateString(), $plan);

        $this->runCommand();

        Mail::assertSent(\App\Mail\TrialReminderMail::class, function ($mail) {
            $joined = implode(' ', $mail->paragraphs);
            return str_contains($joined, 'Unlimited')
                && str_contains($joined, 'Rs 69,999')
                && str_contains($joined, 'per year')
                && ! str_contains($joined, 'Rs 19,999')
                && ! str_contains($joined, 'per quarter');
        });
    }

    public function test_pos_paid_email_omits_quarterly_when_not_set(): void
    {
        $c = $this->company(['product_type' => 'pos', 'email' => 'pos2@example.test']);
        $plan = $this->plan(false, null, [
            'name' => 'Starter',
            'product_type' => 'pos',
            'price' => 24999,
            'price_quarterly' => null,
        ]);
        $this->paidSub($c, now()->addDay()->toDateString(), $plan);

        $this->runCommand();

        Mail::assertSent(\App\Mail\TrialReminderMail::class, function ($mail) {
            $joined = implode(' ', $mail->paragraphs);
            return str_contains($joined, 'Rs 24,999')
                && !str_contains($joined, 'per quarter');
        });
    }

    public function test_non_pos_paid_email_has_no_rate_line(): void
    {
        // DI/FBR POS rates unchanged — no rate quote for non-POS lines.
        $c = $this->company(['product_type' => 'di', 'email' => 'di@example.test']);
        $plan = $this->plan(false, null, [
            'name' => 'DI Plan',
            'product_type' => 'di',
            'price' => 4999,
        ]);
        $this->paidSub($c, now()->addDay()->toDateString(), $plan);

        $this->runCommand();

        Mail::assertSent(\App\Mail\TrialReminderMail::class, function ($mail) {
            $joined = implode(' ', $mail->paragraphs);
            return !str_contains($joined, 'Renewal rate');
        });
    }

    public function test_paid_email_requires_non_trial_plan_matching_banner(): void
    {
        // Same eligibility rule as paidEndingReminder(): trial plans excluded.
        $c = $this->company();
        $this->paidSub($c, now()->addDay()->toDateString(), $this->plan(true, 20));
        $this->runCommand();
        $this->assertSame(0, Notification::where('company_id', $c->id)->where('type', 'like', 'sub_renewal_reminder_%')->count());
    }

    public function test_paid_email_dedup_per_end_date(): void
    {
        $c = $this->company();
        $sub = $this->paidSub($c, now()->addDay()->toDateString());

        $this->runCommand();
        $this->runCommand();
        $this->assertSame(1, Notification::where('company_id', $c->id)->count());

        // Renewal to a new end_date re-arms the warning for the new period.
        $sub->update(['end_date' => now()->addDays(2)->toDateString()]);
        $this->runCommand();
        $this->assertSame(2, Notification::where('company_id', $c->id)->count());
    }

    public function test_internal_accounts_get_no_reminder_emails(): void
    {
        $c = $this->company(['is_internal_account' => true]);
        $this->paidSub($c, now()->addDay()->toDateString());
        $this->trialSub($this->company(['is_internal_account' => true]), now()->addDay());
        $this->overrideSub($this->company(['is_internal_account' => true]), now()->addDay());

        $this->runCommand();

        $this->assertSame(0, Notification::count());
        Mail::assertNothingSent();
    }
}
