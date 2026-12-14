<?php
declare(strict_types=1);

use App\Models\Company;
use App\Services\TaxNestConnect\{DiSandboxDispatch, DiSandboxIntake};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\{Crypt, DB, Http, Queue};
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
    || ($tcp && (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '33141'))) {
    throw new RuntimeException('Refusing effective DB configuration.');
}
Http::preventStrayRequests();

function check(bool $ok, string $message): void
{
    if (! $ok) throw new RuntimeException($message);
}
function awaitFile(string $file): void
{
    for ($i = 0; $i < 1500; $i++) {
        if (is_file($file)) return;
        usleep(20000);
    }
    throw new RuntimeException('Timed out waiting for concurrent worker.');
}

// Only this guarded native test instance runs the application's testing lane. All provider traffic is fake.
$app->instance('env', 'testing');
Queue::fake();

if (($argv[1] ?? null) === 'worker') {
    [, , $cid, $bid, $run, $who] = $argv;
    check(ctype_digit($cid) && ctype_digit($bid) && preg_match('/\A[a-f0-9]{16}\z/', $run) && in_array($who,['a','b'], true), 'Invalid worker arguments.');
    $dir = $barrierDir.'/di-connect-'.$run;
    $company = Company::findOrFail((int) $cid);
    $grant = DB::table('connect_api_grants')->where(['company_id'=>$cid,'branch_id'=>$bid,'service'=>'fbr_di','environment'=>'sandbox'])->sole();
    config(['taxnest-connect.enabled'=>true,'taxnest-connect.di_sandbox_dispatch'=>true,'taxnest-connect.di_sandbox_intake'=>true,
        'taxnest-connect.di_sandbox_profiles'=>[$cid=>[$bid=>['seller_tax_id'=>$company->ntn,'seller_name'=>$company->name,
            'seller_address'=>$company->address,'seller_province'=>'Punjab','scenarios'=>['SN001']]]],
        'taxnest-connect.di_sandbox_item_maps'=>[$cid=>[$bid=>['GOODS'=>['hs_code'=>'2523.2900','description'=>'Synthetic native goods',
            'default_uom'=>'Numbers, pieces, units','schedule_type'=>'standard','tax_rate'=>'18.00']]]]]);
    $source = 'DI-RACE-'.$run;
    $p = ['schema_version'=>'connect-di-v1','external_invoice_id'=>$source,'issued_at'=>'2024-12-01T09:00:00+00:00','currency'=>'PKR',
        'payment_method'=>'cash','scenario_id'=>'SN001','buyer'=>['name'=>'Synthetic buyer','address'=>'QA lane','province'=>'Sindh',
            'registration_type'=>'Registered','role'=>'business','tax_id'=>'A123456'],
        'lines'=>[['item_code'=>'GOODS','item_type'=>'goods','quantity'=>'1.000','unit_price'=>'100.00','discount_amount'=>'0.00',
            'tax_amount'=>'18.00','line_total'=>'118.00']],
        'subtotal'=>'100.00','discount_amount'=>'0.00','tax_amount'=>'18.00','invoice_total'=>'118.00','received_amount'=>'118.00'];
    Http::fake(function (Request $request) use ($dir, $run, $who) {
        check(DB::transactionLevel()===0 && $request->method()==='POST' && $request->url()==='https://gw.fbr.gov.pk/di_data/v1/di/postinvoicedata_sb', 'Uncommitted or misrouted DI send.');
        file_put_contents($dir.'/sends', $who.PHP_EOL, FILE_APPEND|LOCK_EX);
        touch($dir.'/sending');
        awaitFile($dir.'/concurrent-read');
        return Http::response(['invoiceNumber'=>'9990017DI9'.$run, 'validationResponse'=>['statusCode'=>'00','status'=>'Valid',
            'invoiceStatuses'=>[['itemSNo'=>'1','statusCode'=>'00','status'=>'Valid']]]]);
    });
    // Force contention at the actual company mutex before either client can finish its intake.
    if ($who==='a') {
        $held = false;
        DB::listen(function ($query) use ($dir, &$held) {
            if ($held || !str_contains(strtolower($query->sql),'for update') || !str_contains($query->sql,'`companies`')) return;
            $held = true;
            touch($dir.'/a-holds-company'); awaitFile($dir.'/b-attempts-company');
        });
    } else {
        $attempted = false;
        DB::connection()->beforeExecuting(function ($sql) use ($dir, &$attempted) {
            if ($attempted || !str_contains(strtolower($sql),'for update') || !str_contains($sql,'`companies`')) return;
            $attempted = true;
            awaitFile($dir.'/a-holds-company'); touch($dir.'/b-attempts-company');
        });
    }
    touch($dir.'/ready-'.$who); awaitFile($dir.'/start');
    $api = app(DiSandboxIntake::class);
    $ack = $api->submit($grant,$p);
    check($ack['status']==='verification_pending' && $ack['fiscal_number']===null, 'Premature receipt.');
    file_put_contents($dir.'/reference-'.$who,$ack['reference']);
    awaitFile($dir.'/reference-'.($who==='a'?'b':'a'));
    $id = (int)DB::table('connect_invoice_inbox')->where('reference',$ack['reference'])->sole(['id'])->id;
    // Both processes now consume the same reserved job, while the winner's simulated response is held.
    app(DiSandboxDispatch::class)->send($id);
    $saved=$api->recover($grant,$source);
    if($saved['status']==='verification_pending'){
        awaitFile($dir.'/sending');
        check($saved['fiscal_number']===null,'Pending read exposed a number.');
        touch($dir.'/concurrent-read');
    }
    file_put_contents($dir.'/status-'.$who,$saved['status']);
    exit;
}
$run=bin2hex(random_bytes(8));
$company=Company::create(['name'=>'Synthetic DI contention '.$run,'ntn'=>(string)random_int(9000000,9999999),
    'address'=>'QA fixture','province'=>'Punjab','product_type'=>'di','status'=>'approved','company_status'=>'active']);
$company->forceFill(['fbr_environment'=>'sandbox','standard_tax_rate'=>18,'fbr_sandbox_token'=>Crypt::encryptString(str_repeat('test',10))])->save();
$branch=DB::table('branches')->insertGetId(['name'=>'Synthetic DI branch','company_id'=>$company->id,'code'=>'D'.substr($run,0,8),'is_active'=>true]);
$gid=DB::table('connect_api_grants')->insertGetId(['company_id'=>$company->id,'branch_id'=>$branch,'environment'=>'sandbox','service'=>'fbr_di',
    'generation'=>1,'token_hash'=>hash('sha256', $run)]);
$dir=$barrierDir.'/di-connect-'.$run;
check(mkdir($dir,0700),'Cannot create DI barrier directory.');
$workers=[];
try {
    foreach (['a','b'] as $who) {
        $w=new Process([PHP_BINARY,__FILE__,'worker',(string)$company->id,(string)$branch,$run,$who]);
        $w->setTimeout(90);$w->start();$workers[]=$w;
    }
    awaitFile($dir.'/ready-a');awaitFile($dir.'/ready-b');touch($dir.'/start');
    foreach ($workers as $w) { $w->wait();check($w->isSuccessful(), 'DI worker failed: '.$w->getErrorOutput().$w->getOutput()); }
    $statuses=[file_get_contents($dir.'/status-a'),file_get_contents($dir.'/status-b')];sort($statuses);
    check($statuses===['accepted','verification_pending'] && count(file($dir.'/sends'))===1,'Unexpected send/receipt count.');
    $ref=file_get_contents($dir.'/reference-a');
    check($ref===file_get_contents($dir.'/reference-b'),'Replay created a second reference.');
    $inbox=DB::table('connect_invoice_inbox')->where('company_id',$company->id)->sole();
    check($inbox->reference===$ref && DB::table('invoices')->where('company_id',$company->id)->count()===1,'Native or inbox identity duplicated.');
    $claim=DB::table('connect_di_sandbox_dispatches')->where('inbox_id',$inbox->id)->sole();
    $ack=DB::table('connect_di_sandbox_acknowledgements')->where('inbox_id',$inbox->id)->sole();
    check($claim->state==='accepted' && !$ack->conflicted && $claim->fiscal_reference==='9990017DI9'.$run,'Saved evidence mismatch.');
    check(DB::table('connect_di_sandbox_acknowledgements')->insertOrIgnore(['reference_hash'=>$ack->reference_hash,'inbox_id'=>$inbox->id+1,'conflicted'=>false])===0,
        'MariaDB did not enforce the unique acknowledgement.');
    config(['taxnest-connect.enabled'=>false,'taxnest-connect.di_sandbox_intake'=>false]);
    $saved=app(DiSandboxIntake::class)->recover(DB::table('connect_api_grants')->find($gid),'DI-RACE-'.$run);
    check($saved['fiscal_number']===$claim->fiscal_reference && $saved['qr_payload']===$saved['fiscal_number'],'Kill-switch recovery lost native proof.');
    echo "PASS CONNECT-DI-SANDBOX-CONCURRENCY two concurrent admissions, one invoice, one fake POST, one pending read, one unique recovered receipt.\n";
} finally {
    foreach ($workers as $w) if ($w->isRunning()) $w->stop();
    foreach (glob($dir.'/*')?:[] as $path) unlink($path);
    rmdir($dir);
}
