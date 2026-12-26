<?php

declare(strict_types=1);

namespace App\Services\Enterprise360;

use App\Models\Company;
use App\Models\User;
use App\Services\ConsultantService;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Two-party consent for one saved PRA business date. Never an account login or a posting permission. */
final class OwnerMonitorLink
{
    public function __construct(private NativePraMonitorPreview $monitor) {}

    public function invite(int $viewerCompany, int $viewerOwner, string $date, DateTimeInterface $expires): string
    {
        return DB::transaction(function () use ($viewerCompany, $viewerOwner, $date, $expires) {
            $source = $this->actor();
            $this->owner($viewerCompany, $viewerOwner);
            $this->require((int) $source->company_id !== $viewerCompany && $expires->getTimestamp() > now()->getTimestamp());
            $this->require($this->monitor->project($source->id, $date)['coverage'] === 'complete');
            $scope = [
                'source_company' => $source->company_id, 'source_owner' => $source->id,
                'viewer_company' => $viewerCompany, 'viewer_owner' => $viewerOwner, 'business_date' => $date,
            ];
            $this->require(! DB::table('enterprise_monitor_links')->where($scope)->whereNull('revoked_at')
                ->where('expires_at', '>', now('UTC'))->lockForUpdate()->first());
            $id = (string) Str::uuid();
            DB::table('enterprise_monitor_links')->insert($scope + [
                'id' => $id, 'invited_at' => now('UTC'),
                'expires_at' => \DateTimeImmutable::createFromInterface($expires)->setTimezone(new \DateTimeZone('UTC')),
            ]);
            return $id;
        }, 3);
    }

    public function accept(string $id): void
    {
        DB::transaction(function () use ($id) {
            $link = $this->active($id);
            if ($link->accepted_at === null) {
                DB::table('enterprise_monitor_links')->where('id', $id)->update(['accepted_at' => now('UTC')]);
            }
        }, 3);
    }

    public function read(string $id): array
    {
        return DB::transaction(function () use ($id) {
            $link = $this->active($id);
            $this->require($link->accepted_at !== null && $link->accepted_at <= now('UTC')->toDateTimeString());
            $result = $this->monitor->project((int) $link->source_owner, $link->business_date);
            $this->require($link->expires_at > now('UTC')->toDateTimeString());
            return ['link_id' => $link->id, 'viewer_company' => (int) $link->viewer_company] + $result;
        }, 3);
    }

    public function revoke(string $id): void
    {
        DB::transaction(function () use ($id) {
            $actor = $this->actor();
            $link = $this->find($id);
            $this->require(($actor->id === (int) $link->source_owner && (int) $actor->company_id === (int) $link->source_company)
                || ($actor->id === (int) $link->viewer_owner && (int) $actor->company_id === (int) $link->viewer_company));
            if ($link->revoked_at === null) {
                DB::table('enterprise_monitor_links')->where('id', $id)->update([
                    'revoked_at' => now('UTC'), 'revoked_by' => $actor->id,
                ]);
            }
        }, 3);
    }

    private function active(string $id): object
    {
        $viewer = $this->actor();
        $link = $this->find($id);
        $this->require((int) $link->viewer_owner === $viewer->id && (int) $link->viewer_company === (int) $viewer->company_id);
        $this->owner((int) $link->source_company, (int) $link->source_owner);
        $now = now('UTC')->toDateTimeString();
        $this->require($link->revoked_at === null && $link->invited_at <= $now && $link->expires_at > $now);
        return $link;
    }

    private function find(string $id): object
    {
        $link = DB::table('enterprise_monitor_links')->where('id', $id)->lockForUpdate()->first();
        $this->require($link !== null && $link->id === $id);
        return $link;
    }

    private function actor(): User
    {
        $actor = auth()->user();
        $this->require(app()->environment(['local', 'testing']) && $actor instanceof User && $actor->exists
            && ! session()->has('impersonation') && ! session()->has(ConsultantService::SESSION_KEY)
            && (! app()->bound('currentCompanyId') || (int) app('currentCompanyId') === (int) $actor->company_id));
        return $this->owner((int) $actor->company_id, $actor->id);
    }

    private function owner(int $company, int $user): User
    {
        $this->require(Company::whereKey($company)->where('status', 'approved')->where('product_type', 'pos')
            ->where('company_status', 'active')->lockForUpdate()->first() !== null);
        $owner = User::whereKey($user)->where('company_id', $company)->where('role', 'company_admin')
            ->where('is_active', true)->lockForUpdate()->first();
        $this->require($owner !== null);
        return $owner;
    }

    private function require(bool $condition): void
    {
        if (! $condition) {
            throw new AuthorizationException('Monitor access unavailable for this owner and date.');
        }
    }
}
