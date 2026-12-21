<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\HealthLabOrder;
use App\Models\User;
use App\Services\HealthAudit\HealthAuditRecorder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HealthLabReportPresets
{
    public const LAYOUTS = ['standard', 'compact', 'large'];
    public const ACCENTS = ['plain', 'teal', 'navy'];

    public function recent(HealthLabOrder $order): Collection
    {
        return $order->branch_id
            ? $this->scope($order)->orderByDesc('version')->limit(20)->get()
            : collect();
    }

    public function resolve(HealthLabOrder $order, int $id): object
    {
        abort_unless($order->branch_id, 404);
        $preset = $this->scope($order)->where('id', $id)->first();
        abort_unless($preset, 404);

        return $preset;
    }

    public function save(HealthLabOrder $order, User $actor, int $expectedVersion, string $layout, string $accent): void
    {
        abort_unless($order->branch_id, 404);
        abort_unless((int) $actor->company_id === (int) $order->company_id, 403);
        if (!in_array($layout, self::LAYOUTS, true) || !in_array($accent, self::ACCENTS, true)) {
            throw ValidationException::withMessages(['layout' => __('lab_workflow.state_changed')]);
        }
        DB::transaction(function () use ($order, $actor, $expectedVersion, $layout, $accent): void {
            Branch::withoutGlobalScopes()->where('company_id', $order->company_id)
                ->where('is_active', true)->lockForUpdate()->findOrFail($order->branch_id);
            $current = $this->scope($order)->orderByDesc('version')->lockForUpdate()->first();
            if ($current && $current->layout === $layout && $current->accent === $accent) {
                return;
            }
            if ((int) ($current->version ?? 0) !== $expectedVersion) {
                throw ValidationException::withMessages([
                    'expected_version' => __('lab_workflow.state_changed'),
                ]);
            }

            $version = $expectedVersion + 1;
            $id = $this->scope($order)->insertGetId([
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'version' => $version,
                'layout' => $layout,
                'accent' => $accent,
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);
            HealthAuditRecorder::record('lab.report_preset_saved', [
                'actor' => $actor,
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'category' => 'audit',
                'action' => 'saved',
                'entity_type' => 'health_lab_report_preset_versions',
                'entity_id' => $id,
                'entity_label' => 'v'.$version,
            ]);
        }, 3);
    }

    private function scope(HealthLabOrder $order): Builder
    {
        return DB::table('health_lab_report_preset_versions')
            ->where('company_id', $order->company_id)->where('branch_id', $order->branch_id);
    }
}
