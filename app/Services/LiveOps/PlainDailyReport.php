<?php

namespace App\Services\LiveOps;

use Illuminate\Support\Carbon;

final class PlainDailyReport
{
    // Only fixed translations, validated dates and counts may enter shareable text.
    public function build(array $report, array $evidence): array
    {
        $data = $report['data'];
        $cards = collect($data['owner_company_cards'] ?? []);
        $date = static fn ($s) => preg_match('/^\d{4}-\d\d-\d\d$/D', (string) $s) ? $s : '—';
        $range = $date($report['scope']['date_from']).' – '.$date($report['scope']['date_to']);
        $at = Carbon::parse($report['timestamp'])->timezone('Asia/Karachi')->format('Y-m-d H:i');
        $shown = $cards->count();
        $total = (int) $data['fleet_scope']['eligible'];
        $header = ["TaxNest | $range | Pakistan time\nChecked $at. POS shops shown $shown/$total. Coverage is partial.",
            "ٹیکس نیسٹ | $range | پاکستانی وقت\nرپورٹ کا وقت {$at}۔ شامل پی او ایس دکانیں $shown/{$total}۔ معلومات جزوی ہیں۔",
            "TaxNest | $range | Pakistan time\nCheck ka waqt $at. POS ki $total mein se $shown shops shamil hain. Maloomat adhoori hain."];
        $items = [];
        if (($data['overall']['status'] ?? '') === 'CRITICAL') {
            $items[] = ['Urgent alert. Check the critical findings in Admin before taking action.', 'فوری توجہ درکار ہے۔ کارروائی سے پہلے ایڈمن میں سنگین مسئلے کی تفصیل دیکھیں۔', 'Foran tawajjo dein. Admin mein critical alert ki tafseel dekhein.'];
        }
        foreach ($evidence['history']['days'] ?? [] as $day) {
            $d = $date($day['day']);
            $n = (int) $day['failed'];
            $m = (int) $day['missing'];
            if ($n) {
                $items[] = ["$d · $n website checks failed. Some users may have had trouble connecting. Compare the times with hosting records.",
                    "$d · ویب سائٹ کی جانچ $n بار ناکام ہوئی۔ کچھ صارفین کو رابطے میں مشکل ہوئی ہو گی۔ وقت کا ہوسٹنگ ریکارڈ سے موازنہ کریں۔",
                    "$d · Website ke $n checks fail hue. Kuch users ko connection ka masla ho sakta tha. Hosting record se waqt milayein."];
            }
            if ($m) {
                $items[] = ["$d · No reading for $m two-minute intervals. Check the monitor. Downtime is unconfirmed.",
                    "$d · دو منٹ کے $m وقفوں کا ریکارڈ نہیں ملا۔ نگرانی کا نظام چیک کریں۔ ویب سائٹ بند ہونے کی تصدیق نہیں ہوئی۔",
                    "$d · Do minute ke $m waqfon ka record nahi mila. Monitor check karein. Website band hona confirm nahi hai."];
            }
        }
        foreach ($evidence['samples'] ?? [] as $sample) {
            $d = $date($sample['date']);
            $gap = (int) ($sample['missing'] ?? 0);
            $observed = (int) ($sample['observed'] ?? 0);
            $expected = (int) ($sample['expected'] ?? 0);
            if ($gap > 0) {
                $items[] = ["$d · Collector coverage is $observed/$expected completed five-minute slots; $gap expected post-start readings are missing. Earlier unavailable history is excluded. Check monitoring before concluding there was an outage.",
                    "$d · کلیکٹر شروع ہونے کے بعد مکمل پانچ منٹ کے $expected وقفوں میں سے $observed کا ریکارڈ ہے؛ $gap متوقع ریڈنگ موجود نہیں۔ اس سے پہلے کا غیر دستیاب ریکارڈ شامل نہیں۔ بندش کی تصدیق سے پہلے نگرانی چیک کریں۔",
                    "$d · Collector start ke baad $expected complete five-minute slots mein se $observed readings hain; $gap expected readings missing hain. Purani unavailable history shamil nahi. Bandish ki tasdeeq se pehle monitoring check karein."];
            }
            foreach ($sample['events'] as $event) {
                if (! preg_match('/^([0-2][0-9]:[0-5][0-9]) · /', $event, $match)) {
                    continue;
                }
                $when = $d.' '.$match[1];
                if (str_contains($event, 'uptime decreased')) {
                    $items[] = ["$when · Server running time decreased. Check whether it restarted or the host changed.",
                        "$when · سرور کے چلنے کا دورانیہ کم ہوا۔ دوبارہ آغاز یا سرور کی تبدیلی چیک کریں۔",
                        "$when · Server ka chalne ka waqt kam hua. Restart ya host ki tabdeeli check karein."];
                }
                if (str_contains($event, 'Worker stale') || str_contains($event, 'scheduler stale')) {
                    $items[] = ["$when · A background service signal was late. Check pending work and later readings.",
                        "$when · پس منظر کی سروس کا سگنل دیر سے ملا یا نہیں آیا۔ زیر التوا کام اور بعد کا ریکارڈ دیکھیں۔",
                        "$when · Background service ka signal purana tha. Pending kaam aur baad ki readings dekhein."];
                }
                if (str_contains($event, 'mail failure recorded')) {
                    $items[] = ["$when · An email sending error was on record. Check later sends before retrying.",
                        "$when · ای میل بھیجنے کی خرابی درج تھی۔ دوبارہ بھیجنے سے پہلے بعد کا ریکارڈ دیکھیں۔",
                        "$when · Email bhejne ki kharabi darj thi. Dobara bhejne se pehle baad ka record dekhein."];
                }
            }
        }
        $limited = collect($evidence['sources'] ?? [])->where('state', 'Limited')->count();
        if ($limited) {
            $items[] = ["$limited checks found over 5,000 records each. Open the product reports for exact totals and latest times.",
                "$limited جانچوں میں ہر بار 5,000 سے زیادہ ریکارڈ ملے۔ درست تعداد اور آخری وقت کے لیے متعلقہ رپورٹ دیکھیں۔",
                "$limited checks mein har baar 5,000 se zyada records mile. Sahi tadaad aur aakhri waqt ke liye product reports dekhein."];
        }
        $unavailable = collect($evidence['timeline'] ?? [])->filter(static fn ($group) => $group === null)->count();
        if ($unavailable) {
            $items[] = ["Event history was unavailable for $unavailable sections. Check the details in Admin.",
                "$unavailable حصوں کے واقعات کا ریکارڈ دستیاب نہیں تھا۔ ایڈمن میں تفصیل دیکھیں۔",
                "$unavailable hisson ke waqiat ka record nahi mila. Admin mein tafseel dekhein."];
        }
        $missing = collect($evidence['sources'] ?? [])->whereIn('state', ['Unavailable', 'No Data'])->count();
        if ($missing) {
            $items[] = ["$missing product checks lack results. Open the relevant product report before confirming service health.",
                "$missing جانچوں کا نتیجہ دستیاب نہیں۔ سروس درست ہونے کی تصدیق سے پہلے متعلقہ رپورٹ دیکھیں۔",
                "$missing checks ka result nahi mila. Service theek honay ki tasdeeq se pehle product report dekhein."];
        }
        $companyChecks = collect($evidence['sources'] ?? [])->where('state', 'Company check')->count();
        if ($companyChecks) {
            $items[] = ["$companyChecks checks require an authorized company selection. They are unchecked company-level evidence, not fiscal failures.",
                "$companyChecks جانچوں کے لیے مجاز کمپنی منتخب کرنا ضروری ہے۔ یہ کمپنی کی سطح پر نامکمل جانچ ہے، مالیاتی نظام کی ناکامی نہیں۔",
                "$companyChecks checks ke liye authorized company select karna zaroori hai. Yeh company-level unchecked evidence hai, fiscal failure nahi."];
        }
        $historyLimited = (bool) ($evidence['history']['partial'] ?? false)
            || collect($evidence['history']['days'] ?? [])->contains(
                static fn ($day) => (int) ($day['omitted'] ?? 0) > 0
            )
            || collect($evidence['samples'] ?? [])->contains(
                static fn ($sample) => (int) ($sample['omitted'] ?? 0) > 0
            )
            || collect($evidence['timeline'] ?? [])->contains(
                static fn ($group) => is_array($group) && (bool) ($group['limited'] ?? false)
            );
        if ($historyLimited) {
            $items[] = [
                'Some history is partial or truncated. Older probe, server or event records may be omitted. Open the detailed coverage before ruling out a problem.',
                'کچھ تاریخی ریکارڈ جزوی یا محدود ہے۔ جانچ، سرور یا واقعات کا پرانا ریکارڈ شامل نہ ہو سکا۔ مسئلہ خارج کرنے سے پہلے تفصیلی کوریج دیکھیں۔',
                'Kuch purana record adhoora ya limited hai. Probe, server ya events ka purana record reh gaya ho sakta hai. Masla na honay ka faisla karne se pehle detailed coverage dekhein.',
            ];
        }
        $n = count($evidence['timeline']['Failed job']['events'] ?? []);
        if ($n) {
            $items[] = ["At least $n failed background jobs are on record. Check whether they succeeded later before retrying.",
                "کم از کم $n ناکام کام درج ہیں۔ دوبارہ چلانے سے پہلے دیکھیں کہ بعد میں مکمل ہوئے یا نہیں۔",
                "Kam az kam $n failed jobs darj hain. Dobara chalane se pehle baad ka result dekhein."];
        }
        foreach (['queue_worker_health' => ['background worker', 'پس منظر میں کام کرنے والے نظام', 'background worker'], 'scheduler_health' => ['scheduled tasks', 'مقررہ کاموں', 'scheduled tasks']] as $key => $names) {
            if (($data[$key]['heartbeat_stale'] ?? null) === true) {
                $items[] = ["At report time the {$names[0]} had stopped reporting on time. Check pending work and the last signal.",
                    "رپورٹ بناتے وقت {$names[1]} کا تازہ سگنل نہیں ملا۔ زیر التوا کام اور آخری سگنل دیکھیں۔",
                    "Report ke waqt {$names[2]} ka taaza signal nahi mila. Pending kaam aur aakhri signal check karein."];
            }
        }
        $n = $cards->where('agent', 'OFFLINE')->count();
        if ($n) {
            $items[] = ["At report time $n shops had no recent desktop signal. Check internet and the desktop app.",
                "رپورٹ کے وقت $n دکانوں سے تازہ سگنل نہیں ملا۔ انٹرنیٹ اور ڈیسک ٹاپ ایپ چیک کریں۔",
                "Report ke waqt $n shops ka desktop signal purana tha. Internet aur desktop app check karein."];
        }
        $n = $cards->sum('failed_print_jobs') + $cards->sum('stuck_print_jobs');
        if ($n) {
            $items[] = ["$n print jobs failed or stalled. Confirm what printed before trying again.",
                "$n پرنٹ کے کام ناکام ہوئے یا رک گئے۔ دوبارہ پرنٹ سے پہلے تصدیق کریں کہ پرنٹ نکلا تھا یا نہیں۔",
                "$n print jobs fail hue ya ruk gaye. Dobara print se pehle tasalli karein ke print nikla tha ya nahi."];
        }
        $n = $cards->sum('failed_abnormal');
        if ($n) {
            $items[] = ["$n PRA failures recorded. Check acknowledgement before retrying.",
                "پی آر اے کی $n ناکامیاں درج ہیں۔ دوبارہ بھیجنے سے پہلے وصولی کی تصدیق کریں۔",
                "PRA ki $n failures record hain. Dobara bhejne se pehle receipt check karein."];
        }
        $days = $cards->flatMap(fn ($card) => $card['sales_evidence'] ?? []);
        $n = $days->whereIn('status', ['Figures differ', 'Saved sales, no retained completed rows', 'Multiple closes, review branches', 'Incomplete amounts'])->count();
        if ($n) {
            $items[] = ["Sales need review for $n shop and date combinations. Compare branch closures, returns and retained bills. Missing money is unconfirmed.",
                "$n دکان اور تاریخ کے ریکارڈ کا حساب ملانا ہے۔ برانچ کی کلوزنگ، واپسی اور محفوظ بل دیکھیں۔ رقم کی کمی ثابت نہیں ہوئی۔",
                "$n shop aur tareekh ke records ka hisaab milana hai. Branch closing, returns aur saved bills dekhein. Raqam kam hona sabit nahi hua."];
        }
        if ($days->contains(fn ($day) => round((float) ($day['closing']['cash_variance'] ?? 0), 2) != 0)) {
            $items[] = [
                'A saved cash difference needs review. Match counted cash with receipts before collecting anything again.',
                'کلوزنگ میں نقد رقم کا فرق درج ہے۔ دوبارہ وصولی سے پہلے گنی گئی نقدی کو رسیدوں سے ملائیں۔',
                'Closing mein cash ka farq hai. Dobara wasooli se pehle gini hui raqam receipts se milayein.'];
        }
        $settlementDifferences = $days->filter(static fn ($day) => isset($day['allocation_entries'], $day['fully_settled_bills'])
            && (int) $day['allocation_entries'] !== (int) $day['fully_settled_bills']
        )->count();
        if ($settlementDifferences) {
            $items[] = [
                "$settlementDifferences shop/date settlement summaries show different counts for bills receiving cash and bills fully settled. Partial cash can cause this. The original selection and current dashboard count are different scopes and are unavailable here.",
                "$settlementDifferences دکان/تاریخ کے حساب میں رقم لینے والے بلوں اور مکمل طے ہونے والے بلوں کی تعداد مختلف ہے۔ جزوی رقم کی وجہ سے ایسا ہو سکتا ہے۔ اصل انتخاب اور موجودہ ڈیش بورڈ کی تعداد الگ دائرہ ہے اور یہاں دستیاب نہیں۔",
                "$settlementDifferences shop/tareekh settlement summaries mein cash lenay walay bills aur mukammal settle bills ki ginti mukhtalif hai. Partial cash se aisa ho sakta hai. Asal selection aur current dashboard count alag scope hain aur yahan available nahi.",
            ];
        }
        $allocationGaps = $days->filter(static fn ($day) => (int) ($day['receipts'] ?? 0) > 0
            && ($day['settlement_detail_status'] ?? 'Unavailable') !== 'Complete')->count();
        if ($allocationGaps) {
            $items[] = [
                "The count of bills receiving cash is unavailable for $allocationGaps shop/date rows. Open the receipt details before comparing counts.",
                "$allocationGaps دکان/تاریخ کے ریکارڈ میں نقد رقم لینے والے بلوں کی تعداد دستیاب نہیں۔ تعداد ملانے سے پہلے رسیدوں کی تفصیل دیکھیں۔",
                "$allocationGaps shop/tareekh rows mein cash lenay walay bills ki ginti available nahi. Ginti milane se pehle receipts ki tafseel dekhein.",
            ];
        }
        $undatedSettlementReceipts = $cards->sum(static fn ($card) => collect($card['sales_evidence'] ?? [])->max('undated_receipts') ?? 0
        );
        if ($undatedSettlementReceipts) {
            $items[] = [
                "$undatedSettlementReceipts PRA settlement receipts have no business date and are excluded from dated rows. Review them separately before confirming a date total.",
                "پی آر اے سیٹلمنٹ کی $undatedSettlementReceipts رسیدوں کی کاروباری تاریخ موجود نہیں، اس لیے وہ تاریخ وار حساب میں شامل نہیں۔ تاریخ کے کل کی تصدیق سے پہلے انہیں الگ دیکھیں۔",
                "$undatedSettlementReceipts PRA settlement receipts ki business date nahi hai, is liye dated rows mein shamil nahi. Tareekh ka total confirm karne se pehle alag review karein.",
            ];
        }
        $partialReceipts = $days->sum(static fn ($day) => collect($day['settlement_receipts'] ?? [])
            ->where('partial', true)->count());
        if ($partialReceipts) {
            $items[] = [
                "$partialReceipts retained cash receipts paid at least one bill partially. Review their allocation and remaining balance before comparing bill counts.",
                "$partialReceipts محفوظ نقد رسیدوں میں کم از کم ایک بل کو جزوی رقم دی گئی۔ بلوں کی تعداد ملانے سے پہلے تقسیم اور باقی رقم دیکھیں۔",
                "$partialReceipts retained cash receipts mein kam az kam aik bill ko partial cash mila. Bill counts milane se pehle allocation aur baqi balance dekhein.",
            ];
        }
        $scopeSnapshots = $days->sum(static fn ($day) => collect($day['settlement_receipts'] ?? [])
            ->where('scope_snapshot_status', 'Complete')->count());
        if ($scopeSnapshots) {
            $items[] = [
                "$scopeSnapshots new cash receipts retain the original open and selected bill counts at receipt time. These are historical scope counts; the current dashboard may still differ by date, branch or stream.",
                "$scopeSnapshots نئی نقد رسیدوں میں رسید کے وقت کھلے اور منتخب بلوں کی اصل تعداد محفوظ ہے۔ یہ تاریخی دائرے کی تعداد ہے؛ موجودہ ڈیش بورڈ تاریخ، برانچ یا سلسلے کے باعث مختلف ہو سکتا ہے۔",
                "$scopeSnapshots nai cash receipts mein receipt ke waqt asal open aur selected bills ki ginti mehfooz hai. Yeh historical scope counts hain; current dashboard tareekh, branch ya stream ki wajah se mukhtalif ho sakta hai.",
            ];
        }
        $legacyScopeReceipts = $days->sum(static fn ($day) => collect($day['settlement_receipts'] ?? [])
            ->where('scope_snapshot_status', 'Unavailable')->count());
        if ($legacyScopeReceipts) {
            $items[] = [
                "$legacyScopeReceipts retained receipts have no original scope snapshot. Their open or selected counts are unavailable and were not reconstructed.",
                "$legacyScopeReceipts محفوظ رسیدوں میں اصل دائرے کا اسنیپ شاٹ نہیں۔ ان کے کھلے یا منتخب بلوں کی تعداد دستیاب نہیں اور اسے دوبارہ اخذ نہیں کیا گیا۔",
                "$legacyScopeReceipts retained receipts mein asal scope snapshot nahi. Un ke open ya selected bill counts available nahi aur dobara infer nahi kiye gaye.",
            ];
        }
        $riderBalanceSnapshots = $days->sum(static fn ($day) => count($day['rider_balance_snapshots'] ?? []));
        if ($riderBalanceSnapshots) {
            $items[] = [
                "$riderBalanceSnapshots retained rider after-balance snapshots are available. Each is the whole rider khata immediately after the shown receipt and time; it is not a current or branch balance.",
                "$riderBalanceSnapshots محفوظ رائیڈر بقایا اسنیپ شاٹس دستیاب ہیں۔ ہر رقم دکھائی گئی رسید اور وقت کے فوراً بعد پورے رائیڈر کھاتے کی ہے؛ یہ موجودہ یا برانچ بیلنس نہیں۔",
                "$riderBalanceSnapshots retained rider after-balance snapshots available hain. Har raqam dikhai gai receipt aur waqt ke foran baad poore rider khatay ki hai; yeh current ya branch balance nahi.",
            ];
        }
        $riderBalanceGaps = $days->filter(static fn ($day) => (int) ($day['receipts'] ?? 0) > 0
            && ! in_array($day['rider_balance_status'] ?? 'Unavailable', ['Complete'], true))->count();
        if ($riderBalanceGaps) {
            $items[] = [
                "Rider balance evidence is limited or unavailable for $riderBalanceGaps shop/date rows. A missing snapshot is not a zero or current balance.",
                "$riderBalanceGaps دکان/تاریخ کے ریکارڈ میں رائیڈر بیلنس کا ثبوت محدود یا دستیاب نہیں۔ غائب اسنیپ شاٹ کو صفر یا موجودہ بیلنس نہ سمجھیں۔",
                "$riderBalanceGaps shop/tareekh rows mein rider balance evidence limited ya available nahi. Missing snapshot ko zero ya current balance na samjhein.",
            ];
        }
        $undatedRiderBalances = $cards->sum(static fn ($card) => collect($card['sales_evidence'] ?? [])->max('undated_rider_balance_events') ?? 0
        );
        if ($undatedRiderBalances) {
            $items[] = [
                "$undatedRiderBalances retained rider after-balance events have no business date and are excluded from dated snapshots.",
                "$undatedRiderBalances محفوظ رائیڈر بقایا واقعات کی کاروباری تاریخ موجود نہیں، اس لیے وہ تاریخ وار اسنیپ شاٹس میں شامل نہیں۔",
                "$undatedRiderBalances retained rider after-balance events ki business date nahi hai, is liye dated snapshots mein shamil nahi.",
            ];
        }
        if ($days->contains(static fn ($day) => (int) ($day['receipts'] ?? 0) > 0
            && ($day['branch_balance_status'] ?? 'Unavailable') === 'Unavailable')) {
            $items[] = [
                'Historical branch balance is unavailable. A receipt branch ID cannot turn a whole-rider khata snapshot into a branch balance.',
                'تاریخی برانچ بیلنس دستیاب نہیں۔ رسید کا برانچ آئی ڈی پورے رائیڈر کھاتے کے اسنیپ شاٹ کو برانچ بیلنس نہیں بناتا۔',
                'Historical branch balance available nahi. Receipt ka branch ID poore rider khatay ke snapshot ko branch balance nahi banata.',
            ];
        }
        if ($days->contains(static fn ($day) => (int) ($day['receipts'] ?? 0) > 0
            && ($day['reversal_evidence_status'] ?? 'Unavailable') === 'Unavailable')) {
            $items[] = [
                'POS cash receipt reversal history is unavailable. A returned or later-changed bill does not prove that its receipt was reversed.',
                'پی او ایس نقد رسید واپس کرنے کی تاریخ دستیاب نہیں۔ واپس یا بعد میں تبدیل ہونے والا بل رسید واپس ہونے کا ثبوت نہیں۔',
                'POS cash receipt reversal history available nahi. Returned ya baad mein badla hua bill receipt reverse honay ka saboot nahi.',
            ];
        }
        if (($data['fleet_scope']['review'] ?? 0) > 0 || ($data['overall']['status'] ?? '') === 'ATTENTION') {
            $items[] = [
                'Admin flagged records for review. Open the affected shop or system details for the remaining checks.',
                'کچھ ریکارڈ توجہ طلب ہیں۔ مزید جانچ کے لیے متعلقہ دکان یا سسٹم کی تفصیل کھولیں۔',
                'Kuch records ko check karna hai. Admin mein mutaliqa shop ya system ki tafseel kholein.'];
        }
        if (! $items) {
            $items[] = ['No specific alert in this short summary. Check detailed coverage before ruling out a problem.',
                'مختصر رپورٹ میں کوئی مخصوص تنبیہ نہیں ملی۔ مسئلہ خارج کرنے سے پہلے تفصیل دیکھیں۔',
                'Mukhtasar report mein koi khaas alert nahi mila. Tasalli ke liye tafseel dekhein.'];
        }
        $out = [];
        foreach (['en', 'ur', 'roman'] as $i => $lang) {
            $out[$lang] = ['header' => $header[$i], 'items' => array_column($items, $i)];
        }

        return $out;
    }
}
