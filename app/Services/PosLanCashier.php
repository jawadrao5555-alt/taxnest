<?php

namespace App\Services;

use App\Http\Middleware\DesktopCounterSession;
use App\Models\AgentCoreScopeLease;
use App\Models\Company;
use App\Models\PosAgentDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The visitor gets an opaque short-lived request. Only the signed-in host
 * can redeem it online, and only the host receives the cashier signing key. */
final class PosLanCashier
{
    private function requireScope(bool $ok): void
    {
        if (!$ok) throw ValidationException::withMessages(['scope'=>['Cashier pairing unavailable.']]);
    }

    public function exchange(Request $request, Company $company, User $actor, int $branch, string $device): array
    {
        return DB::transaction(function () use ($request,$company,$actor,$branch,$device) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $mode = $request->header('X-NestPOS-Cashier');
            $journal = $request->header('X-NestPOS-Journal', '');
            $nonce = $request->header('X-NestPOS-Invitation', '');
            $credential = $request->header('X-NestPOS-Credential', '');
            $host = $request->header('X-NestPOS-Host', '');
            $terminal = $request->header('X-NestPOS-Drawer', '');
            $registered = fn ($uid) => PosAgentDevice::where('company_id',$company->id)->where('device_uid',$uid)
                ->when($mode !== 'check',fn ($q)=>$q->where('last_seen_at','>',now()->subMinutes(2)))->exists();
            $this->requireScope($request->isSecure() && $company->agent_enabled && $company->agent_core_enabled &&
                $company->restaurant_mode && $company->product_type === 'pos' && $company->status === 'approved' &&
                $company->company_status === 'active' && (int)$actor->company_id === (int)$company->id &&
                PosFeatureService::planAllows($company,'offline_enabled') && Str::isUuid($journal) &&
                preg_match('/^[a-f0-9]{64}$/D',$nonce) && preg_match('/^[a-f0-9]{64}$/D',$credential) &&
                $host !== '' && $device !== '' && $registered($host) &&
                DB::table('pos_counter_writer_days')->where('company_id',$company->id)->where('branch_id',$branch)
                    ->where('device_uid',$host)->where('journal_id',$journal)
                    ->where('business_date',PosBusinessDay::current($company->id))->whereNull('challenge')->exists());
            if (!$branch) AgentCoreHeadOffice::assertEligible($company,$actor);
            $terminals = PosCounterDrawer::counters($company->id);
            $this->requireScope($terminals->isEmpty() ? $terminal === '' :
                (ctype_digit($terminal) && $terminals->has((int)$terminal)));
            $context = ['type'=>'lan-cashier-v1','company'=>(int)$company->id,'branch'=>$branch,'host'=>$host,
                'journal'=>$journal,'nonce'=>$nonce,'credential'=>$credential,'terminal'=>$terminal];
            if ($mode === 'request') {
                $this->requireScope($actor->isPosCashier() && $host !== $device && $registered($device) &&
                    PosAccessService::localCoreActionAllowed($actor,$company,'order.hold') &&
                    PosAccessService::localCoreActionAllowed($actor,$company,'order.settle'));
                $binding = DesktopCounterSession::enroll($request, ['company_id'=>(string)$company->id,
                    'branch_id'=>(string)$branch,'device_id'=>$device,'user_id'=>(string)$actor->id]);
                $this->requireScope((bool)$binding);
                return ['desktop_resume'=>$binding,'cashier_ticket'=>Crypt::encryptString(json_encode($context + [
                    'actor'=>$actor->id,'client'=>$device,'expires'=>now()->timestamp+90,
                ],JSON_THROW_ON_ERROR))];
            }
            $this->requireScope(in_array($mode,['redeem','check'],true) && $host === $device && $actor->isPosAdmin());
            $ticket = $request->header('X-NestPOS-Ticket','');
            try {
                $data = json_decode(Crypt::decryptString($ticket),true,32,JSON_THROW_ON_ERROR);
            } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException $e) {
                throw ValidationException::withMessages(['scope'=>['Invalid cashier ticket.']]);
            }
            foreach ($context as $field=>$value) $this->requireScope(($data[$field] ?? null) === $value);
            $previous = $request->header('X-NestPOS-Previous','');
            $primary = $request->header('X-NestPOS-Primary','');
            $leases = app(AgentCoreScopeLeaseService::class);
            $this->requireScope(ctype_digit($primary) && $data['actor'] !== $actor->id &&
                $data['client'] !== $host && $registered($data['client']));
            $leases->assertRenewable($company,$actor,$branch,$host,$primary);
            $key = AgentCoreScopeLease::findOrFail($primary);
            $this->requireScope(hash_equals(hash_hmac('sha256',implode('|',['cashier-v1',$mode,$ticket,$previous]),
                Crypt::decryptString($key->signing_secret)), $request->header('X-NestPOS-Host-Proof','')));
            $cashier = User::where('company_id',$company->id)->whereKey($data['actor'])->first();
            $this->requireScope($cashier && $cashier->is_active && $cashier->isPosCashier() &&
                (!$branch || (int)$cashier->default_branch_id === $branch));
            if ($mode === 'check') {
                $this->requireScope(ctype_digit($previous) && AgentCoreScopeLease::whereKey($previous)
                    ->where('company_id',$company->id)->where('cashier_client_uid',$data['client'])
                    ->where('cashier_ticket_hash',hash('sha256',$ticket))->exists());
                return $leases->sharedRestaurant($company,$cashier,$branch,$host,$journal,$previous,true);
            }
            $this->requireScope($data['expires'] > now()->timestamp && $previous === '');
            // Never convert a disconnected writer into a satellite, even if
            // its lease expired today. Preserve its outstanding originals.
            [$opens] = PosBusinessDay::windowFor($company->id,PosBusinessDay::current($company->id),PosBusinessDay::current($company->id));
            $this->requireScope(!AgentCoreScopeLease::where('company_id',$company->id)
                ->where('expires_at','>=',$opens)->where(function ($q) use ($data,$host) {
                    $q->where('device_uid',$data['client'])->orWhere('user_id',$data['actor']);
                })->exists());
            $this->requireScope(\Illuminate\Support\Facades\Cache::add('cashier-invite:'.hash('sha256',$nonce),1,300));
            $grant=$leases->sharedRestaurant($company,$cashier,$branch,$host,$journal);
            AgentCoreScopeLease::whereKey($grant['lease']['lease_id'])->update([
                'cashier_client_uid'=>$data['client'], 'cashier_ticket_hash'=>hash('sha256',$ticket),
            ]);
            return $grant + ['client_uid'=>$data['client']];
        });
    }
}
