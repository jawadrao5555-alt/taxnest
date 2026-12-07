<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Enterprise360\MonitorInstallationAccess;
use App\Services\Enterprise360\MonitorSalesEvent;
use App\Services\Enterprise360\MonitorSalesProjection;
use App\Services\Enterprise360\MonitorSalesSnapshot;
use App\Services\Enterprise360\NativePraMonitorPreview;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class PreviewEnterprise360Monitor extends Command
{
    protected $signature = 'enterprise360:preview-monitor
        {--owner-id= : Active PRA POS owner in the local fixture}
        {--date= : Past saved business date in YYYY-MM-DD format}';

    protected $description = 'Preview read-only Monitor coverage from synthetic or saved local sales evidence';

    public function handle(NativePraMonitorPreview $native): int
    {
        if (! $this->laravel->environment(['local', 'testing'])) {
            $this->error('The synthetic Monitor preview is available in local and testing environments.');

            return self::FAILURE;
        }

        $owner = $this->option('owner-id');
        $date = $this->option('date');
        if ($owner !== null || $date !== null) {
            $ownerId = filter_var($owner, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($ownerId === false || ! is_string($date) || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date)) {
                $this->error('Provide an active PRA POS owner ID and a business date in YYYY-MM-DD format.');

                return self::FAILURE;
            }

            try {
                $result = $native->project($ownerId, $date);
            } catch (AuthorizationException|InvalidArgumentException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $access = new class implements MonitorInstallationAccess
        {
            public function readableInstallationIds(int $actorId): array
            {
                return $actorId === 1 ? [11, 22] : [];
            }
        };

        $start = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $end = new DateTimeImmutable('2026-01-02T00:00:00+00:00');
        $captured = $end->modify('+4 minutes');

        $result = (new MonitorSalesProjection($access))->project(
            1,
            $start,
            $end,
            $end->modify('+5 minutes'),
            600,
            new MonitorSalesSnapshot(
                11,
                $start,
                $end,
                $captured,
                true,
                MonitorSalesEvent::native('demo-sale-1', 87500),
                MonitorSalesEvent::fiscalAcknowledgement('demo-sale-1'),
                MonitorSalesEvent::native('demo-return-1', -5000),
            ),
        );

        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
