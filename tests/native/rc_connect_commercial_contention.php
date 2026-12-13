<?php

declare(strict_types=1);

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\FbrLog;
use App\Models\Invoice;
use App\Models\PaymentProof;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Services\DiFiscalSubmissionState;
use App\Services\FbrService;
use App\Services\IntegrityHashService;
use App\Services\TaxNestConnect\ActivatePaidTerm;
use App\Services\TaxNestConnect\CommercialFinance;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Services\TaxNestConnect\NativeDiSandboxBinding;
use App\Services\TaxNestConnect\PaidInvoiceUsage;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

$db = getenv('DB_DATABASE') ?: '';
$socket = getenv('DB_SOCKET') ?: '';
$matched = preg_match('/^taxnest_rc_([a-z0-9_]+)_full$/D', $db, $match);
$barrierDir = $matched ? '/tmp/taxnest-rc-mariadb-'.$match[1].'/run' : '';
$unix = $matched && $socket === $barrierDir.'/mariadb.sock';
$tcp = $matched && getenv('RC_PRA_LOOPBACK_TCP') === '1' && getenv('TAXNEST_RC_NO_EXTERNAL_FISCAL') === '1'
    && $socket === '' && getenv('DB_HOST') === '127.0.0.1' && getenv('DB_PORT') === '33141';
if (getenv('APP_ENV') !== 'rc-mariadb' || ! getenv('LD_PRELOAD') || (! $unix && ! $tcp)
    || ! is_dir($barrierDir) || realpath($barrierDir) !== $barrierDir) {
    fwrite(STDERR, "Refusing non-disposable database.\n");
    exit(2);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'mysql' || config('database.connections.mysql.database') !== $db
    || config('database.connections.mysql.unix_socket') !== $socket
    || ($tcp && (config('database.connections.mysql.host') !== '127.0.0.1' || (string)config('database.connections.mysql.port') !== '33141'))) {
    throw new RuntimeException('Refusing effective DB configuration.');
}
Http::preventStrayRequests();
// Only after the disposable database/transport guard: exercise fictional rehearsal finance.
$app->detectEnvironment(fn () => 'testing');
config(['taxnest-connect-billing.enabled' => true, 'taxnest-connect-billing.purchase_enabled' => true,
    'taxnest-connect-billing.activation_enabled' => true, 'taxnest-connect-billing.admission_enabled' => true,
    'taxnest-connect-billing.di_metering_enabled' => true, 'taxnest-connect-billing.finance_enabled' => true]);
function prove(bool $ok, string $msg): void {
    if (! $ok) { throw new RuntimeException($msg); }
}
function awaitFile(string $file): void {
    for ($i=0; $i<1500; $i++) {
        if (is_file($file)) { return; }
        usleep(20000);
    }
    throw new RuntimeException('Concurrent finance worker timed out.');
}
function identity(int $c, int $b, string $run, string $index): InvoiceIdentity {
    return new InvoiceIdentity($c,$b,'production','fbr_di','QA-DI-'.$run.'-'.$index);
}
function completeFixtureDi(InvoiceIdentity $identity, string $number): void {
    DB::transaction(function () use ($identity,$number): void {
        Company::whereKey($identity->companyId)->lockForUpdate()->firstOrFail();
        $original = DB::table('connect_invoice_inbox')->where('identity_hash',$identity->key())->lockForUpdate()->first();
        $link = DB::table('connect_di_links')->where('inbox_id',$original->id)->lockForUpdate()->first();
        $native = Invoice::withoutGlobalScopes()->whereKey($link->native_invoice_id)->lockForUpdate()->firstOrFail();
        DiFiscalSubmissionState::accepted($native,$number,'production','fbr_authoritative_acknowledgement');
        app(\App\Services\TaxNestConnect\OriginalDiAcceptance::class)->persist((int)$original->id,$native);
    }, 3);
}
function seedFixtureDi(InvoiceIdentity $id, int $grant, string $number): void {
    $inbox=app(PaidInvoiceUsage::class)->admit($id,['external_invoice_id'=>$id->sourceInvoiceId,'amount'=>'100.00'],$grant,1);
    $native=Invoice::withoutGlobalScopes()->create(['company_id'=>$id->companyId,'branch_id'=>$id->branchId,'invoice_number'=>$id->sourceInvoiceId,
        'buyer_name'=>'Fixture','total_amount'=>100,'source'=>NativeDiSandboxBinding::SOURCE,'client_reference'=>NativeDiSandboxBinding::nativeReference($id),
        'di_api_request_hash'=>$inbox->payload_hash,'submitted_at'=>now(),'fiscal_submission_environment'=>'production']);
    $native->items()->create(['hs_code'=>'1234.5678','schedule_type'=>'standard','description'=>'Synthetic',
        'quantity'=>1,'price'=>100,'tax'=>0,'tax_rate'=>0,'default_uom'=>'Numbers, pieces, units']);
    DB::table('connect_di_links')->insert(['inbox_id'=>$inbox->id,'native_invoice_id'=>$native->id,'created_at'=>now()]);
    $native->refresh();
    DiFiscalSubmissionState::verificationRequired($native,'production','original_connect_dispatch');
    $wire=app(FbrService::class)->buildPayload($native,true);
    $flags=JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR;
    $native->fiscal_payload_hash=hash('sha256',json_encode($wire,$flags|JSON_PRESERVE_ZERO_FRACTION));
    $native->save();
    FbrLog::create(['invoice_id'=>$native->id,'status'=>'success','environment_used'=>'production',
        'request_payload'=>json_encode(['redacted'=>true,'payload_sha256'=>hash('sha256',json_encode($wire,$flags))]),
        'response_payload'=>json_encode(['redacted'=>true,'invoiceNumber'=>$number,'response_sha256'=>hash('sha256','synthetic-'.$number)])]);
}
if (($argv[1] ?? null) === 'worker') {
    [, , $run, $kind, $name, $cid, $other, $bid, $pid] = $argv;
    prove((bool)preg_match('/^[a-f0-9]{16}$/D',$run) && in_array($kind,['bank','usage','issue','settle'],true)
        && in_array($name,['a','b'],true) && ctype_digit($cid) && ctype_digit($bid) && ctype_digit($pid) && ctype_digit($other), 'Invalid worker.');
    $dir = $barrierDir.'/finance-'.$run;
    touch($dir.'/'.$kind.'-ready-'.$name);
    awaitFile($dir.'/'.$kind.'-go');
    if ($kind === 'bank') {
        try {
            DB::transaction(function () use ($name,$pid,$cid,$other,$run): void {
                // The two reviewers hold different tenant locks.
                Company::whereKey($name === 'a' ? $cid : $other)->lockForUpdate()->firstOrFail();
                if ($name === 'a') {
                    $p = PaymentProof::whereKey($pid)->lockForUpdate()->firstOrFail();
                    $p->update(['status'=>'verified','verified_at'=>now()]);
                } else {
                    PaymentProof::create(['company_id'=>$other, 'request_type'=>'subscription','status'=>'verified',
                        'amount'=>'10.00','payment_method'=>'bank','reference'=>' rc-bank-'.$run.' ', 'proof_path'=>'fixture']);
                }
            }, 3);
            $result = 'allocated';
        } catch (HttpException $e) {
            prove($e->getStatusCode() === 409,'Unexpected review denial.');
            $result = 'conflict';
        }
    } elseif ($kind === 'usage') {
        $svc = app(PaidInvoiceUsage::class);
        foreach (($name === 'a' ? ['a','b'] : ['b','a']) as $index) {
            $identity = identity((int)$cid,(int)$bid,$run,$index);
            completeFixtureDi($identity,'QA-991-'.$run.$index);
            $posted = $svc->recordAcceptedDi($identity);
            prove($posted !== null,'Persisted central proof was not recorded.');
        }
        $result = 'recovered';
    } else {
        auth('admin')->setUser(AdminUser::where('email','qa-'.$run.'@example.test')->firstOrFail());
        $term=DB::table('connect_invoice_admissions as a')->join('connect_invoice_inbox as i','i.id','=','a.inbox_id')
            ->where('i.company_id',$cid)->first(['a.quote_reference','a.entitlement_id']);
        $finance=app(CommercialFinance::class);
        // The fixture always starts with ab; neither worker sends the canonical spelling.
        $reference = $name === 'a' ? strtoupper($term->quote_reference) : 'a'.strtoupper(substr($term->quote_reference, 1));
        try {
            if ($kind === 'issue') {
                $finance->issue((int)$cid,$reference,(string)Str::uuid(),2,today()->addDay()->toDateString());
            } else {
                $doc=DB::table('connect_usage_statements as s')->join('subscription_invoices as d','d.id','=','s.subscription_invoice_id')
                    ->where('s.entitlement_id',$term->entitlement_id)->value('d.document_number');
                $finance->settle((int)$cid,$reference,['request_id'=>(string)Str::uuid(),'document_number'=>$doc,'amount_minor'=>250,
                    'transfer_on'=>today()->toDateString(),'bank_reference'=>'RC-OVER-'.$run],'%PDF-SYNTHETIC');
            }
            $result='allocated';
        } catch (HttpException $e) {
            prove($e->getStatusCode() === 409,'Unexpected invoice or receipt denial.');
            $result='conflict';
        }
    }
    file_put_contents($dir.'/'.$kind.'-result-'.$name,$result);
    exit(0);
}
$run = bin2hex(random_bytes(8));
$newCompany = fn ($s) => Company::create(['name'=>'Synthetic finance '.$s, 'ntn'=>substr($run,0,10).$s,
    'product_type'=>'di','company_status'=>'active','status'=>'approved']);
$c = $newCompany('a'); $c->forceFill(['fbr_environment'=>'production'])->save();
$other = $newCompany('b');
$b = (int)DB::table('branches')->insertGetId(['company_id'=>$c->id, 'name'=>'Synthetic branch','code'=>'B'.substr($run,0,7),'is_active'=>true]);
$actor = AdminUser::create(['name'=>'Finance QA','email'=>'qa-'.$run.'@example.test','password'=>'local-only','role'=>'admin']);
auth('admin')->setUser($actor);
$newProof = function (string $ref, Company $c) use ($actor): PaymentProof {
    $terms=['version'=>1,'currency'=>'PKR','service'=>'fbr_di','term_months'=>1,'subtotal_minor'=>1000,
        'discount_minor'=>0,'quoted_total_minor'=>1000,'invoice_allowance'=>1,'overage_unit_minor'=>250,'expires_on'=>today()->addDay()->toDateString()];
    $snapshot=json_encode($terms,JSON_THROW_ON_ERROR);
    $qid=DB::table('connect_billing_quotes')->insertGetId(['company_id'=>$c->id,'created_by_admin_id'=>$actor->id,
        'reference'=>'ab'.substr((string)Str::uuid(), 2),'request_id'=>(string)Str::uuid(),'snapshot'=>$snapshot,'snapshot_hash'=>hash('sha256',$snapshot),'created_at'=>now()]);
    $proof = new PaymentProof(['company_id'=>$c->id,'request_type'=>PaymentProof::CONNECT_PURCHASE,'status'=>'pending',
        'verified_by'=>$actor->id,'amount'=>'10.00','reference'=>$ref,'payment_method'=>'bank','proof_path'=>'fixture']);
    $proof->forceFill(['connect_quote_id'=>$qid])->save();
    return $proof;
};
$bankProof=$newProof('RC-BANK-'.$run,$c);
$purchase=$newProof('RC-SUB-'.$run,$c);
$term=DB::transaction(function () use ($purchase,$c) {
    Company::whereKey($c->id)->lockForUpdate()->firstOrFail();
    $purchase->update(['status'=>'verified','verified_at'=>now()]);
    return app(ActivatePaidTerm::class)->activate($c->id,$purchase->id);
});
$grant=(int)DB::table('connect_api_grants')->insertGetId(['company_id'=>$c->id,'branch_id'=>$b,'environment'=>'production',
    'service'=>'fbr_di','generation'=>1,'token_hash'=>hash('sha256','synthetic-'.$run)]);
foreach (['a','b'] as $index) {
    $id=identity($c->id,$b,$run,$index);
    seedFixtureDi($id,$grant,'QA-991-'.$run.$index);
}
$dir=$barrierDir.'/finance-'.$run;
prove(mkdir($dir,0700),'Could not initialize guard directory.');
$workers=[];
try {
    foreach (['bank','usage','issue','settle'] as $kind) {
        $workers=[];
        foreach (['a','b'] as $name) {
            $p=new Process([PHP_BINARY,__FILE__,'worker',$run,$kind,$name,(string)$c->id,(string)$other->id,(string)$b,(string)$bankProof->id]);
            $p->setTimeout(75); $p->start(); $workers[]=$p;
        }
        awaitFile($dir.'/'.$kind.'-ready-a'); awaitFile($dir.'/'.$kind.'-ready-b'); touch($dir.'/'.$kind.'-go');
        foreach ($workers as $p) { $p->wait(); prove($p->isSuccessful(),'Worker failed: '.$p->getErrorOutput()); }
        $results=[file_get_contents($dir.'/'.$kind.'-result-a'),file_get_contents($dir.'/'.$kind.'-result-b')];
        sort($results);
        prove($results===($kind==='usage'?['recovered','recovered']:['allocated','conflict']),'Unexpected allocation outcome.');
    }
    $ref=strtolower('RC-BANK-'.$run);
    prove(PaymentProof::where('status','verified')->whereRaw('LOWER(TRIM(reference)) = ?',[$ref])->count()===1,
        'An original transfer was verified twice.');
    $usage=DB::table('connect_accepted_usage')->where('entitlement_id',$term->id)->orderBy('ordinal')->get();
    prove($usage->count()===2 && (int)$usage[0]->ordinal===1 && (int)$usage[0]->charge_minor===0
        && (int)$usage[1]->ordinal===2 && (int)$usage[1]->charge_minor===250,'Usage allocation changed on replay.');
    $statements=DB::table('connect_usage_statements')->where('entitlement_id',$term->id)->get();
    prove($statements->count()===1 && (int)$statements[0]->first_ordinal===2 && (int)$statements[0]->last_ordinal===2,'Duplicate overage issuance.');
    $docId=$statements[0]->subscription_invoice_id;
    prove(DB::table('connect_usage_settlements')->where('subscription_invoice_id',$docId)->count()===1
        && DB::table('subscription_payments')->where('subscription_invoice_id',$docId)->count()===1,'Concurrent settlement duplicated receipt.');
    echo "PASS: concurrent cross-product bank allocation, two original DI acceptance accruals, two replays, one included and one overage, no provider contact.\n";
    $canonical = DB::table('connect_billing_quotes')->where('id', $purchase->connect_quote_id)->value('reference');
    $document = SubscriptionInvoice::findOrFail($docId);
    $receipt = SubscriptionPayment::where('subscription_invoice_id', $docId)->sole();
    prove($document->document_snapshot['connect_quote']['reference'] === $canonical
        && $receipt->receipt_snapshot['connect_quote']['reference'] === $canonical,
        'Quote reference casing leaked into immutable finance evidence.');
    auth('admin')->setUser($actor);
    $mixed = 'a'.strtoupper(substr($canonical, 1));
    prove(app(CommercialFinance::class)->settlementEvidence((int) $c->id, $mixed, $document->document_number) === '%PDF-SYNTHETIC',
        'Original settlement evidence could not be recovered by the mixed-case reference.');
    echo "PASS: native mixed-case quote issue, settlement and evidence lookup preserve the canonical quote.\n";
    echo "PASS: single reviewed overage invoice and single settlement under concurrent Connect billing workers.\n";
} finally {
    foreach ($workers as $p) { if ($p->isRunning()) $p->stop(); }
    foreach (glob($dir.'/*') ?: [] as $f) { unlink($f); }
    rmdir($dir);
}

// Verify that separate branch grants consume one company-installation DI term,
// without changing the same-branch contention case above.
$multi = $newCompany('c');
$multi->forceFill(['fbr_environment'=>'production'])->save();
$multiPurchase = $newProof('RC-MULTI-'.$run,$multi);
$multiTerm = DB::transaction(function () use ($multi,$multiPurchase) {
    Company::whereKey($multi->id)->lockForUpdate()->firstOrFail();
    $multiPurchase->update(['status'=>'verified','verified_at'=>now()]);
    return app(ActivatePaidTerm::class)->activate($multi->id,$multiPurchase->id);
});
$originals=[];
foreach (['x','y'] as $suffix) {
    $branch = (int)DB::table('branches')->insertGetId(['company_id'=>$multi->id,
        'name'=>'Synthetic branch '.$suffix,'code'=>'M'.substr($run,0,6).$suffix,'is_active'=>true]);
    $grantId = (int)DB::table('connect_api_grants')->insertGetId(['company_id'=>$multi->id,'branch_id'=>$branch,
        'environment'=>'production','service'=>'fbr_di','generation'=>1,
        'token_hash'=>hash('sha256','synthetic-multi-'.$run.$suffix)]);
    $original = identity($multi->id,$branch,$run,$suffix);
    $number = 'QA-992-'.$run.$suffix;
    seedFixtureDi($original,$grantId,$number);
    $originals[] = [$original,$number];
}
$multiUsage = app(PaidInvoiceUsage::class);
prove($originals[0][0]->branchId !== $originals[1][0]->branchId, 'Expected two distinct admitted DI branches.');
foreach ($originals as $offset => [$original,$number]) {
    completeFixtureDi($original,$number);
    $row = $multiUsage->recordAcceptedDi($original);
    prove($row !== null && (int)$row->entitlement_id === (int)$multiTerm->id
        && (int)$row->ordinal === $offset + 1 && (int)$row->charge_minor === $offset * 250,
        'One company DI allowance was not allocated across two valid branch grants.');
    $before = (array)$row;
    $replayed = $multiUsage->recordAcceptedDi($original);
    prove($replayed !== null && (array)$replayed === $before, 'Branch replay changed original DI usage.');
}
$branchUsage = DB::table('connect_accepted_usage as u')->join('connect_invoice_inbox as i','i.id','=','u.inbox_id')
    ->where('u.entitlement_id',$multiTerm->id)->orderBy('u.ordinal')->get(['i.branch_id','u.charge_minor']);
prove($branchUsage->count()===2 && (int)$branchUsage[0]->branch_id === $originals[0][0]->branchId
    && (int)$branchUsage[1]->branch_id === $originals[1][0]->branchId && (int)$branchUsage->sum('charge_minor') === 250,
    'Shared branch allowance created duplicate usage or misattributed an original.');
prove(DB::table('connect_accepted_usage')->where('entitlement_id',$term->id)->count()===2,
    'A separate company\'s branch usage changed the existing entitlement.');
echo "PASS: two scoped DI branch grants share one company allowance; each original replay is unchanged.\n";
