<?php

namespace App\Services\TaxNestConnect;

use App\Mail\ConnectDeveloperSignInCode;
use App\Models\AdminUser;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\MailFake;

/** External developers never become ERP users. An accepted invitation is valid for one access version only. */
final class ExternalDeveloper
{
    private const TABLE = 'connect_developer_vendors';

    public const COOKIE = 'connect_sandbox_developer';

    public function __construct(private DeveloperWorkspace $workspace) {}

    public static function current(object $access): ?object
    {
        $vendor = DB::table(self::TABLE)->where(['access_id' => $access->id, 'access_version' => $access->version])
            ->whereIn('status', ['awaiting_admin', 'invited', 'active'])->lockForUpdate()->first(['id', 'status', 'review_by', 'accept_by']);
        if ($vendor) {
            $deadline = match ($vendor->status) {
                'awaiting_admin' => $vendor->review_by,
                'invited' => $vendor->accept_by,
                default => null,
            };
            if ($vendor->status !== 'active' && (! $deadline || $deadline <= now()->toDateTimeString())) {
                $vendor->status = 'expired';
            }
        }

        return $vendor;
    }

    public static function close(string $id): void
    {
        DB::table(self::TABLE)->where('id', $id)->update(['status' => 'revoked', 'email_cipher' => null, 'email_key' => null,
            'code_hash' => null, 'session_hash' => null, 'updated_at' => now()]);
    }

    private static function emailKey(string $email): string
    {
        return hash_hmac('sha256', strtolower(trim($email)), (string) config('app.key'));
    }

    public static function invite(int $accessId, int $version, string $email): void
    {
        DB::table(self::TABLE)->insert(['id' => (string) Str::uuid(), 'access_id' => $accessId, 'access_version' => $version,
            'status' => 'awaiting_admin', 'email_cipher' => Crypt::encryptString($email), 'email_key' => self::emailKey($email),
            'review_by' => now()->addHours(24), 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function pending()
    {
        // Called after the same superadmin-only gate as the credential review queue.
        AdminUser::requireSuperAdministrator();

        return DB::table(self::TABLE.' as v')->join('connect_developer_access as a', 'a.id', '=', 'v.access_id')
            ->whereColumn('a.version', 'v.access_version')->where('v.status', 'awaiting_admin')->where('v.review_by', '>', now())
            ->orderBy('v.created_at')->orderBy('v.id')->paginate(25, ['v.id', 'a.company_id', 'a.branch_id', 'a.service', 'v.access_version', 'v.email_cipher'], 'vendor_page')
            ->through(static function ($row) {
                $row->recipient = Crypt::decryptString($row->email_cipher);
                unset($row->email_cipher);

                return $row;
            });
    }

    /** Read the scope identifiers first, then lock company, membership, and invitation in that order. */
    private function run(string $id, Closure $op): mixed
    {
        $seed = DB::table(self::TABLE.' as v')->join('connect_developer_access as a', 'a.id', '=', 'v.access_id')
            ->where('v.id', $id)->whereColumn('v.access_version', 'a.version')->first(['a.*']);
        abort_unless($seed, 403);

        return DB::transaction(function () use ($seed, $id, $op) {
            [$scope,$access,$company] = $this->workspace->vendorScope($seed);
            $v = DB::table(self::TABLE)->where(['id' => $id, 'access_id' => $access->id, 'access_version' => $access->version])->lockForUpdate()->first();
            abort_unless($v, 403);

            return $op($v, $scope, $access, $company);
        }, 3);
    }

    private function transportReady(): bool
    {
        if (app()->environment('testing') && Mail::getFacadeRoot() instanceof MailFake) {
            return true;
        }

        // Never write authentication codes to logs, or silently discard them in an array transport.
        return in_array(config('mail.mailers.'.config('mail.default').'.transport'), ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true);
    }

    private function challenge(object $v): array
    {
        abort_unless(config('taxnest-connect.enabled') === true, 403);
        abort_unless($this->transportReady(), 503);
        $code = bin2hex(random_bytes(24));
        DB::table(self::TABLE)->where('id', $v->id)->update(['code_hash' => hash('sha256', $code), 'code_failures' => 0, 'code_sent_at' => now(),
            'code_expires_at' => now()->addMinutes(15), 'updated_at' => now()]);

        return [Crypt::decryptString($v->email_cipher), $v->id, $code];
    }

    private function deliver(array $delivery, bool $firstInvitation = false): void
    {
        [$email,$id,$code] = $delivery;
        try {
            Mail::to($email)->send(new ConnectDeveloperSignInCode($id, $code));
        } catch (\Exception) {
            // Cancel only this unconsumed code. A concurrent verification or fresh challenge wins.
            DB::table(self::TABLE)->where('id', $id)->where('code_hash', hash('sha256', $code))
                ->update(['code_hash' => null, 'code_sent_at' => null, 'code_expires_at' => null] +
                    ($firstInvitation ? ['status' => 'awaiting_admin', 'accept_by' => null] : []));
            if ($firstInvitation) {
                abort(503, 'Invitation delivery could not be confirmed. The administrator can review it again.');
            }
        }
    }

    public function review(string $id, string $decision, array $expected): void
    {
        $this->workspace->gate();
        $admin = AdminUser::requireSuperAdministrator();
        $delivery = $this->run($id, function ($v, $s, $access) use ($admin, $decision, $expected) {
            abort_unless($v->status === 'awaiting_admin' && $v->review_by > now()->toDateTimeString(), 409);
            foreach ($s + ['version' => $access->version] as $key => $value) {
                abort_unless((string) $value === ($expected[$key] ?? null), 409);
            }
            if ($decision === 'decline') {
                self::close($v->id);
                DB::table(self::TABLE)->where('id', $v->id)->update(['reviewed_by' => $admin->id, 'status' => 'declined']);

                return null;
            }
            $delivery = $this->challenge($v);
            DB::table(self::TABLE)->where('id', $v->id)->update(['reviewed_by' => $admin->id, 'status' => 'invited', 'accept_by' => now()->addDay()]);

            return $delivery;
        });
        if ($delivery) {
            $this->deliver($delivery, true);
        }
    }

    public function sendCode(string $id, string $email): void
    {
        $this->workspace->gate();
        abort_unless(config('taxnest-connect.enabled') === true, 403);
        // Uniform response for an unknown ID/address, an inactive invitation and the cooldown.
        $seed = DB::table(self::TABLE)->where('id', $id)->where('email_key', self::emailKey($email))
            ->whereIn('status', ['invited', 'active'])->exists();
        if (! $seed) {
            return;
        }
        try {
            $delivery = $this->run($id, function ($v) use ($email) {
                if (! $this->canSignIn($v) || ! hash_equals((string) $v->email_key, self::emailKey($email))
                    || ($v->code_sent_at && $v->code_sent_at > now()->subMinutes(2)->toDateTimeString())) {
                    return null;
                }

                return $this->challenge($v);
            });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            if (! in_array($error->getStatusCode(), [403, 503], true)) {
                throw $error;
            }

            return;
        }
        if ($delivery) {
            $this->deliver($delivery);
        }
    }

    private function canSignIn(object $vendor): bool
    {
        return $vendor->status === 'active' || ($vendor->status === 'invited' && $vendor->accept_by && $vendor->accept_by > now()->toDateTimeString());
    }

    public function verify(string $id, string $code): string
    {
        $this->workspace->gate();
        abort_unless(config('taxnest-connect.enabled') === true, 403);
        $ticket = $this->run($id, function ($v) use ($code) {
            if (! $this->canSignIn($v) || ! $v->code_hash || $v->code_expires_at <= now()->toDateTimeString()
                || $v->code_failures >= 5) {
                return null;
            }
            if (! hash_equals($v->code_hash, hash('sha256', $code))) {
                $count = (int) $v->code_failures + 1;
                DB::table(self::TABLE)->where('id', $v->id)->update(['code_failures' => $count, 'code_hash' => $count >= 5 ? null : $v->code_hash]);

                return null;
            }
            $ticket = bin2hex(random_bytes(32));
            DB::table(self::TABLE)->where('id', $v->id)->update(['status' => 'active', 'accepted_at' => $v->accepted_at ?? now(), 'accept_by' => null,
                'code_hash' => null, 'code_expires_at' => null, 'session_hash' => hash('sha256', $ticket), 'session_expires_at' => now()->addHours(8), 'updated_at' => now()]);

            return $ticket;
        });
        abort_unless($ticket, 403);

        return $ticket;
    }

    public function session(?string $ticket, Closure $op): mixed
    {
        $this->workspace->gate();
        abort_unless($ticket && preg_match('/\A[a-f0-9]{64}\z/', $ticket), 403);
        $hash = hash('sha256', $ticket);
        $id = DB::table(self::TABLE)->where('session_hash', $hash)->value('id');
        abort_unless($id, 403);

        return $this->run($id, function ($v, $s, $access, $company) use ($hash, $op) {
            abort_unless($v->status === 'active' && $v->session_hash && hash_equals($v->session_hash, $hash)
                && $v->session_expires_at > now()->toDateTimeString(), 403);

            return $op($v, $s, $access, $company);
        });
    }

    public function logout(?string $ticket): void
    {
        $this->workspace->gate();
        if (! $ticket || ! preg_match('/\A[a-f0-9]{64}\z/', $ticket)) {
            return;
        }

        // Signing out is deliberately idempotent. An expired or newly-revoked
        // session must still be removable from this browser without reopening
        // its former company/branch scope.
        DB::table(self::TABLE)->where('session_hash', hash('sha256', $ticket))
            ->update(['session_hash' => null, 'session_expires_at' => null, 'updated_at' => now()]);
    }
}
