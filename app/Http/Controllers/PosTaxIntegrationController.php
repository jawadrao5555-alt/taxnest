<?php
namespace App\Http\Controllers;
use App\Models\{AuditLog, Company, PosImsProfile, PosImsSubmission, PosDiSandboxProfile, PosTransaction};
use App\Services\{PosImsPortalReport, PosImsPortalBatch, PosFederalAddonAccess, PosImsReportingService, PosTaxIntegrationEndpoints};
use App\Support\{PosImsClaimObservation, PraDiSandboxGate};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Validator};

class PosTaxIntegrationController extends Controller
{
    private function company(Request $request): Company
    {
        $u=auth('pos')->user();abort_unless($u && $u->isCompanyAdmin() && $u->is_active,403);
        $c=Company::where('product_type','pos')->findOrFail($u->company_id);
        abort_unless($c->status==='approved' && $c->company_status==='active',403);
        if (!$request->isMethod('GET')) {
            $t=$request->input('_token');abort_unless(is_string($t) && hash_equals($request->session()->token(),$t),419);
        }
        return $c;
    }
    public function index(Request $request)
    {
        $company=$this->company($request);
        $diProfile=PosDiSandboxProfile::where('company_id',$company->id)->first();
        $imsProfile=PosImsProfile::where('company_id',$company->id)->first();
        return response()->view('pos.tax-integrations',compact('company','diProfile','imsProfile'))->header('Cache-Control','no-store, private');
    }
    public function ims(Request $request)
    {
        $company=$this->company($request);abort_unless(PraDiSandboxGate::setupAvailable(),404);
        abort_unless(PosFederalAddonAccess::allows($company, 'federal_ims'), 403);
        $profile=PosImsProfile::where('company_id',$company->id)->first();
        $records=PosImsSubmission::where('company_id',$company->id)->latest('id')->limit(30)->get();
        $devices=\Illuminate\Support\Facades\Schema::hasTable('pos_agent_devices') ? \App\Models\PosAgentDevice::where('company_id',$company->id)->orderBy('id')->get() : collect();
        $deviceOptions=$devices->map(fn($d)=>['uid'=>$d->device_uid,'online'=>$d->isOnline(),'services'=>$d->local_fbr_ims ?? []])->values();
        $sales=PosTransaction::where('company_id',$company->id)->where('status','completed')->latest('id')->limit(30)->get();
        $savedCounter=$profile?->device_uid ? $devices->firstWhere('device_uid',$profile->device_uid) : null;
        $bindingProof=$profile && $this->hasStoredImsBinding($profile) && !$this->isImsBindingReadOnly($request)
            ? $this->imsBindingProof($request,$profile) : null;
        $feeReviewStatus = app(\App\Services\PosImsFeeSetupStatus::class)->forCompany($company, $profile);
        $preference = \App\Services\PosImsFeePreference::describe($company);
        return response()->view('pos.ims.setup',compact('company','profile','records','sales','devices','deviceOptions','savedCounter','bindingProof','feeReviewStatus') + $preference)->header('Cache-Control','no-store, private');
    }
    public function toggleFee(Request $request)
    {
        $company = $this->company($request);
        abort_unless(PraDiSandboxGate::setupAvailable(), 404);
        abort_unless(PosFederalAddonAccess::allows($company, 'federal_ims'), 403);
        $reason = \App\Services\PosImsFeePreference::toggle($request, auth('pos')->user(), (int) $company->id);
        abort_if($reason !== null, 409, $reason ?? '');

        return redirect()->route('pos.tax-integrations.ims')->with('success', 'Fee preference saved. Mandatory fees still apply.');
    }

    public function feePreference(Request $request, int $branchId, int $factId)
    {
        $company = $this->company($request);
        abort_unless(PraDiSandboxGate::setupAvailable(), 404);
        abort_unless(PosFederalAddonAccess::allows($company, 'federal_ims'), 403);
        \App\Services\PosImsFeePreference::change($request, auth('pos')->user(), (int) $company->id, $branchId, $factId);

        return redirect()->route('pos.tax-integrations.ims')->with('success', 'Online fee preference updated.');
    }

    private function hasStoredImsBinding(PosImsProfile $p): bool
    {
        return filled($p->device_uid) || filled($p->local_ims_url);
    }

    private function isImsBindingReadOnly(Request $request): bool
    {
        return (bool)($request->session()->get('impersonation.readonly') ?? false);
    }

    private function imsBindingProof(Request $request, PosImsProfile $p): string
    {
        return hash_hmac('sha256',json_encode([
            $p->getKey(), $p->company_id, auth('pos')->id(), $p->environment, $p->connection_mode,
            $p->{$p->environment.'_pos_id'}, $p->enabled, $p->device_uid, $p->local_ims_url,
            $p->getRawOriginal('updated_at'),
        ],JSON_THROW_ON_ERROR), $request->session()->token());
    }

    public function clearImsBinding(Request $request)
    {
        $company=$this->company($request);
        abort_unless(PraDiSandboxGate::setupAvailable(),404);
        abort_if($this->isImsBindingReadOnly($request),403);
        $data=$request->validate([
            'expected_binding'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'confirm_clear_binding'=>'required|accepted',
        ]);

        DB::transaction(function() use($company,$request,$data) {
            $locked=Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $actor=auth('pos')->user()?->fresh();
            abort_unless($actor && $actor->is_active && $actor->isCompanyAdmin()
                && (int)$actor->company_id === (int)$locked->id
                && $locked->product_type==='pos' && $locked->status==='approved' && $locked->company_status==='active',403);
            $p=PosImsProfile::where('company_id',$locked->id)->lockForUpdate()->first();
            abort_unless($p && $this->hasStoredImsBinding($p)
                && hash_equals($this->imsBindingProof($request,$p),$data['expected_binding']),409,
                'The saved FBR IMS counter designation changed. Refresh before clearing it.');
            $before=['mode'=>$p->connection_mode,'environment'=>$p->environment,'enabled'=>$p->enabled,
                'has_device'=>filled($p->device_uid),'has_local_url'=>filled($p->local_ims_url)];
            $p->device_uid=null;
            $p->local_ims_url=null;
            if ($p->connection_mode==='fiscal_device') $p->enabled=false;
            $p->updated_by=$actor->id;
            $p->save();
            AuditLog::create([
                'company_id'=>$locked->id,'user_id'=>$actor->id,'action'=>'pra_fbr_ims_counter_unbound',
                'entity_type'=>'pos_ims_profile','entity_id'=>$p->getKey(),'old_values'=>$before,
                'new_values'=>array_replace($before,['enabled'=>$p->enabled,'has_device'=>false,'has_local_url'=>false]),
            ]);
        });
        return redirect()->route('pos.tax-integrations.ims')
            ->with('success','Saved FBR IMS counter designation cleared. No invoice was sent. PRA pairing and queues were not changed.');
    }

    public function saveIms(Request $request)
    {
        $tokens=$request->only(['sandbox_token','production_token']);
        foreach (array_keys($tokens) as $k) { $request->request->remove($k); if($request->isJson())$request->json()->remove($k); }
        $c=$this->company($request);abort_unless(PraDiSandboxGate::setupAvailable(),404);
        abort_if($this->isImsBindingReadOnly($request),403);
        $data=$request->validate(['expected_ims_binding'=>['nullable','string','regex:/^[a-f0-9]{64}$/D'],
            'enabled'=>'required|boolean','environment'=>'required|in:sandbox,production',
            'connection_mode'=>'required|in:cloud,fiscal_device',
            'sandbox_pos_id'=>['nullable','regex:/^[1-9][0-9]{0,8}$/'], 'production_pos_id'=>['nullable','regex:/^[1-9][0-9]{0,8}$/'],
            'sandbox_url'=>'nullable|string|max:500','production_url'=>'nullable|string|max:500',
            'device_uid'=>['nullable','string','max:100','regex:/^[a-zA-Z0-9_-]+$/'],
            'local_ims_url'=>'nullable|string|max:500','confirm_setup'=>'sometimes|accepted','confirm_production'=>'sometimes|accepted']);
        Validator::make($tokens,['sandbox_token'=>['nullable','string','max:8192','regex:/^[\x21-\x7E]+$/'],
            'production_token'=>['nullable','string','max:8192','regex:/^[\x21-\x7E]+$/']])->validate();
        foreach(['sandbox','production'] as $env) $data[$env.'_url']=PosTaxIntegrationEndpoints::checked('ims',$env,$data[$env.'_url'] ?? null);
        if (!empty($data['local_ims_url'])) Validator::make($data,['local_ims_url'=>['regex:~^http://(?:127\.0\.0\.1|localhost):[0-9]{4,5}/(?:api/IMSFiscal/GetInvoiceNumberByModel|TcpService/IMSHttp)$~']])->validate();
        if (!empty($data['local_ims_url'])) {
            $port=(int)parse_url($data['local_ims_url'],PHP_URL_PORT);
            abort_unless($port>=1024 && $port<=65535,422,'Use the designated local FBR IMS port.');
        }
        $replaced=DB::transaction(function() use($c,$data,$tokens,$request){
            $c = Company::whereKey($c->id)->lockForUpdate()->firstOrFail();
            $actor=auth('pos')->user()?->fresh();
            abort_unless($actor && $actor->is_active && $actor->isCompanyAdmin()
                && (int)$actor->company_id === (int)$c->id
                && $c->product_type==='pos' && $c->status==='approved' && $c->company_status==='active',403);
            $p=PosImsProfile::where('company_id',$c->id)->lockForUpdate()->first() ?? new PosImsProfile(['company_id'=>$c->id]);
            $priorDevice=$p->device_uid;
            $requestedDevice=$data['device_uid'] ?? null;
            $newDevice=filled($requestedDevice) && $requestedDevice !== $priorDevice;
            $replaced=$newDevice && filled($priorDevice);
            if ($newDevice) {
                abort_if(blank($data['local_ims_url'] ?? null),422,'Select the local FBR IMS service on the newly designated PC.');
            }
            if ($replaced || filled($data['expected_ims_binding'] ?? null)) {
                abort_unless($p->exists && !empty($data['expected_ims_binding'])
                    && hash_equals($this->imsBindingProof($request,$p),$data['expected_ims_binding']),409,
                    'The saved FBR IMS counter changed. Refresh before saving a replacement.');
            }
            $writesToken = array_filter($tokens, fn ($token) => is_string($token) && $token !== '') !== [];
            $deviceUid = $data['device_uid'] ?? $p->device_uid;
            $localUrl = $data['local_ims_url'] ?? $p->local_ims_url;
            $writesDeviceConnection = $deviceUid && $localUrl
                && ($deviceUid !== $p->device_uid || $localUrl !== $p->local_ims_url);
            // Check access before changing the credentials or local connection that qualify a legacy profile.
            if ($data['enabled'] || $writesToken || $writesDeviceConnection) {
                abort_unless(\App\Services\PosFederalAddonAccess::allows($c, 'federal_ims'), 403, 'IMS setup requires an active paid add-on.');
            }
            foreach(['sandbox','production'] as $env) {
                foreach(['pos_id','url'] as $field) if(array_key_exists($env.'_'.$field,$data))$p->{$env.'_'.$field}=$data[$env.'_'.$field];
                if(is_string($tokens[$env.'_token'] ?? null) && $tokens[$env.'_token']!=='')$p->{$env.'_token'}=$tokens[$env.'_token'];
            }
            if ($newDevice) {
                $counter=\App\Models\PosAgentDevice::where('company_id',$c->id)->where('device_uid',$requestedDevice)->first();
                abort_unless($counter?->isOnline() && collect($counter->local_fbr_ims ?? [])->contains(
                    fn ($service) => is_array($service) && ($service['url'] ?? null) === $data['local_ims_url']
                ),422,'Select an online company PC and a local IMS service reported by that PC.');
            }
            // Blank setup fields do not unbind a counter. Use the confirmed FBR-only action.
            foreach(['device_uid','local_ims_url'] as $k) if(isset($data[$k]))$p->$k=$data[$k];
            if($data['enabled']) {
                Validator::make($data,['confirm_setup'=>'accepted'])->validate();
                Validator::make(['pos_id'=>$p->{$data['environment'].'_pos_id'}],['pos_id'=>'required'])->validate();
                if($data['connection_mode']==='cloud') Validator::make(['token'=>$p->{$data['environment'].'_token'}],['token'=>'required'])->validate();
                else {
                    Validator::make(['device_uid'=>$p->device_uid,'local_ims_url'=>$p->local_ims_url],['device_uid'=>'required','local_ims_url'=>'required'])->validate();
                    abort_unless($c->agent_enabled,422,'Pair the Desktop Agent first. Its existing PRA mode will be preserved.');
                }
                if($data['environment']==='production') {
                    abort_unless(config('pra_di_sandbox.production_enabled'),422);
                    Validator::make($data,['confirm_production'=>'accepted'])->validate();$p->production_confirmed_at=now();
                }
                PosDiSandboxProfile::where('company_id',$c->id)->update(['enabled'=>false]);
            }
            $p->fill(['environment'=>$data['environment'],'connection_mode'=>$data['connection_mode'],'updated_by'=>$actor->id]);
            $beforeEnabled = (bool) $p->getRawOriginal('enabled');
            $previousEnvironment = $p->getRawOriginal('environment');
            \App\Services\PosReportingPreference::saveIms($c, $p, (bool) $data['enabled']);
            if ($beforeEnabled && (!$p->enabled || $previousEnvironment !== $p->environment)) {
                AuditLog::create(['company_id'=>$c->id,'user_id'=>$actor->id,'action'=>'pos_reporting_changed',
                    'entity_type'=>'Company','entity_id'=>$c->id,'ip_address'=>$request->ip(),
                    'new_values'=>['channel'=>'ims','before'=>$beforeEnabled,'enabled'=>$p->enabled,
                        'previous_environment'=>$previousEnvironment,'environment'=>$p->environment]]);
            }
            if ($replaced) AuditLog::create([
                'company_id'=>$c->id,'user_id'=>$actor->id,'action'=>'pra_fbr_ims_counter_replaced',
                'entity_type'=>'pos_ims_profile','entity_id'=>$p->getKey(),
                'old_values'=>['designated_device_replaced'=>true],
                'new_values'=>['mode'=>$p->connection_mode,'environment'=>$p->environment,'enabled'=>$p->enabled],
            ]);
            return $replaced;
        });
        return redirect()->route('pos.tax-integrations.ims')->with('success',$replaced
            ? 'IMS counter replaced. The previous PC can no longer claim new IMS work. Old invoices, PRA pairing and printers are unchanged.'
            : 'FBR POS settings saved. No invoice sent. When enabled, this selects IMS as the federal reporting channel; DI credentials and history are retained.');
    }
    private function record(Company $c,int $id): PosImsSubmission
    { return PosImsSubmission::where('company_id',$c->id)->findOrFail($id); }
    public function capture(Request $request,PosImsReportingService $svc)
    {
        $c=$this->company($request);$d=$request->validate(['transaction_id'=>'required|integer','environment'=>'required|in:sandbox,production','confirm_copy'=>'accepted']);
        $r=$svc->capture($c,$d['transaction_id'],auth('pos')->id(),$d['environment']);return redirect()->route('pos.tax-integrations.ims.show',$r->id);
    }
    public function show(Request $request,int $id,PosImsReportingService $svc)
    {
        $company = $this->company($request);
        $record = $this->record($company, $id);
        $payload = $record->payload ?? $svc->template($record);
        $branch = app()->bound('currentBranchId') ? app('currentBranchId') : null;
        $source = $branch > 0 ? PosTransaction::withoutGlobalScope('hide_archived')
            ->where('company_id', $company->id)->where('branch_id', $branch)
            ->find($record->source_transaction_id) : null;
        $evidence = 'branch_unverified';
        if ($source) {
            $returns = $source->returns()->withoutGlobalScope('hide_archived')->where('company_id', $company->id);
            if ((clone $returns)->where('branch_id', $branch)->exists()) {
                $evidence = 'linked_return';
            } elseif ($source->status !== 'completed' || $source->transaction_type !== 'sale'
                || $source->parent_transaction_id !== null
                || $source->transaction_type !== ($record->snapshot['transaction_type'] ?? null)
                || $returns->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', '!=', $branch))->exists()) {
                $evidence = 'link_unverified';
            } else {
                $evidence = $record->recoveryEvidence();
            }
        }
        $profile=$record->state==='queued_agent' ? PosImsProfile::where('company_id',$company->id)->first() : null;
        $heldOnOriginalConnection=$profile && $profile->enabled && !$svc->matchesFrozenConnection($record,$profile);
        $claimObservation=$profile && $profile->enabled && $profile->connection_mode==='fiscal_device'
            && $profile->environment===$record->environment
            ? PosImsClaimObservation::read($profile) : null;
        return response()->view('pos.ims.show', compact('record', 'payload', 'evidence', 'heldOnOriginalConnection', 'claimObservation'))->header('Cache-Control', 'no-store, private');
    }
    public function prepare(Request $request,int $id,PosImsReportingService $svc)
    {
        $c=$this->company($request);$this->record($c,$id);
        $d=$request->validate(['payload_json'=>'required|json|max:100000','mapping_reviewed'=>'accepted']);
        $p=json_decode($d['payload_json'],true,32);abort_unless(is_array($p) && json_last_error()===JSON_ERROR_NONE,422,'Enter an IMS JSON object of supported depth.');
        $svc->prepare($c->id,$id,$p);return redirect()->route('pos.tax-integrations.ims.show',$id)->with('success','IMS payload saved. Nothing sent.');
    }
    public function submit(Request $request,int $id,PosImsReportingService $svc)
    {
        $c=$this->company($request);$this->record($c,$id);$request->validate(['confirm_submit'=>'accepted']);
        $svc->submit($c->id,$id,auth('pos')->id());return redirect()->route('pos.tax-integrations.ims.show',$id);
    }
    public function refreshConnection(Request $request,int $id,PosImsReportingService $svc)
    {
        $c=$this->company($request);$this->record($c,$id);$request->validate(['confirm_connection'=>'accepted']);
        $svc->refreshConnection($c->id,$id,auth('pos')->id());
        return redirect()->route('pos.tax-integrations.ims.show',$id)->with('success','Current IMS connection selected for this undispatched/rejected bill. Original financial amounts are preserved. Review and save the mapping again.');
    }
    public function portalReport(Request $request)
    {
        $company=$this->company($request);
        $pending=PosImsSubmission::where('company_id',$company->id)
            ->where('environment','production')->where('state','local_accepted')
            ->orderBy('id')->paginate(25,['id','fiscal_number','attempted_at']);

        return response()->view('pos.ims.report',compact('company','pending'))
            ->header('Cache-Control','no-store, private');
    }

    public function previewReport(Request $request, PosImsPortalReport $parser, PosImsPortalBatch $batch)
    {
        $company=$this->company($request);
        $text=$request->post('report') ?? '';
        // Never flash pasted report data, which can include buyer identifiers.
        $request->request->remove('report');
        $file=$request->file('report_file');
        if (!is_string($text) || ($file && ($text!=='' || !$file instanceof \Illuminate\Http\UploadedFile
            || !$file->isValid() || $file->getSize()>PosImsPortalReport::MAX_BYTES))) {
            return redirect()->route('pos.tax-integrations.ims.report')->with('error','Paste the table or choose one CSV/TSV file up to 512 KiB.');
        }
        if ($file) $text=(string) $file->get();
        try {
            $rows=$parser->parse($text);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->route('pos.tax-integrations.ims.report')->withErrors($e->errors());
        }
        $results=$batch->preview($company->id,$rows);
        $ids=array_values(array_column(array_filter($results,fn($r)=>$r['status']==='match'),'id'));
        // Bind only normalized evidence to this admin, tenant, session and short preview window.
        $ticket=\Illuminate\Support\Facades\Crypt::encryptString(json_encode([
            'purpose'=>'ims-live-report-v1','company'=>$company->id,'actor'=>auth('pos')->id(),
            'session'=>hash('sha256',$request->session()->token()),'expires'=>now()->addMinutes(15)->timestamp,
            'digest'=>hash('sha256',$text),'rows'=>$rows,'ids'=>$ids,
        ],JSON_THROW_ON_ERROR));

        return response()->view('pos.ims.report',compact('company','rows','results','ids','ticket'))
            ->header('Cache-Control','no-store, private');
    }

    public function applyReport(Request $request, PosImsPortalBatch $batch)
    {
        $company=$this->company($request);
        abort_unless($request->boolean('confirm_live') && is_string($request->post('ticket')),422);
        try {
            $data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($request->post('ticket')),true,32,JSON_THROW_ON_ERROR);
        } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException $e) {
            abort(422,'Invalid report preview. Preview the report again.');
        }
        abort_unless(($data['purpose'] ?? null)==='ims-live-report-v1' && $data['company']===$company->id
            && $data['actor']===auth('pos')->id() && $data['session']===hash('sha256',$request->session()->token()),403);
        abort_if($data['expires']<=now()->timestamp,409,'Preview expired. Check the report again.');
        try {
            $count=$batch->apply($company->id,auth('pos')->id(),$data['rows'],$data['digest'],$data['ids']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->route('pos.tax-integrations.ims.report')->withErrors($e->errors());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            if ($e->getStatusCode()!==409) throw $e;
            return redirect()->route('pos.tax-integrations.ims.report')->with('error','Matches changed or conflict with another record. Nothing was applied. Preview again.');
        }

        return redirect()->route('pos.tax-integrations.ims.report')
            ->with('success',"Recorded FBR Live portal evidence for {$count} invoices. No invoices were sent. Reopen receipts to see updated status.");
    }

    public function reconcilePortal(Request $request,int $id,PosImsReportingService $svc)
    {
        $c=$this->company($request);$this->record($c,$id);
        $svc->reconcilePortal($c->id,$id,auth('pos')->id(),$request->only([
            'environment','pos_id','usin','invoice_date','invoice_type','sale_value','tax_charged',
            'total_amount','quantity','fiscal_number','evidence_note','confirm_portal',
        ]));
        return redirect()->route('pos.tax-integrations.ims.show',$id)
            ->with('success','FBR portal evidence recorded. No invoice was sent. Reprint to show the recovered FBR number and QR.');
    }
    public function receipt(Request $request,int $id)
    {
        $record=$this->record($this->company($request),$id);$width=$request->query('width')==='58'?58:80;
        return response()->view('pos.ims.receipt',compact('record','width'))->header('Cache-Control','no-store, private');
    }
    public function agentClaim(Request $request,PosImsReportingService $svc)
    {
        $c=$request->attributes->get('agent_company');
        $d=$request->validate(['device_uid'=>'required|string|max:100']);
        $profile=null;
        $phase=null;
        try {
            $invoice=$svc->claim($c->id,$d['device_uid'],in_array('soap',(array)$request->input('supported_protocols',[]),true),
                static function (PosImsProfile $p, string $reason) use (&$profile,&$phase): void {
                    $profile=$p;
                    $phase=$reason;
                });
            if ($invoice !== null) $phase='claim_saved';
            return response()->json(['invoice'=>$invoice])->header('Cache-Control','no-store, private');
        } finally {
            if ($profile && $phase) PosImsClaimObservation::record($profile,$phase);
        }
    }
    public function agentResult(Request $request,PosImsReportingService $svc)
    {
        $c=$request->attributes->get('agent_company');$d=$request->validate(['id'=>'required|integer','device_uid'=>'required|string|max:100','claim'=>'required|string|size:64','response'=>'nullable|array|max:10','response_fields'=>'sometimes|array|max:16','response_fields.*'=>['string','max:100','regex:/^[A-Za-z0-9_.]+:(string|number|boolean|object|array|null)$/D'],'diagnostic'=>'nullable|in:invalid_endpoint,response_received,unrecognized_response,transport_timeout,http_error,invalid_json_result,unconfirmed_soap_or_transport']);
        $r=$svc->callback($c->id,$d['id'],$d['device_uid'],$d['claim'],$d['response'] ?? null,$d['diagnostic'] ?? null,$d['response_fields'] ?? []);
        return response()->json(['ok'=>true,'state'=>$r->state]);
    }
}
