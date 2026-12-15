<?php

namespace App\Models;

use App\Models\Scopes\CompanyScope;
use Illuminate\Database\Eloquent\Model;

class HealthLabResult extends Model
{
    protected $fillable = [
        'company_id', 'health_lab_specimen_id', 'revision', 'version', 'value', 'unit',
        'reference', 'interpretation', 'amendment_reason', 'entered_by', 'verified_by', 'verifier_name', 'verified_at',
        'critical_acknowledged_at', 'critical_acknowledged_by', 'critical_acknowledger_name',
        'formula_snapshot',
    ];

    protected $casts = [
        'verified_at' => 'datetime',
        'critical_acknowledged_at' => 'datetime',
        'formula_snapshot' => 'array',
        'revision' => 'integer',
        'version' => 'integer',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new CompanyScope);
        static::updating(function (HealthLabResult $result): void {
            if ($result->getOriginal('verified_at') !== null) {
                $acknowledgementFields = [
                    'critical_acknowledged_at', 'critical_acknowledged_by', 'critical_acknowledger_name', 'updated_at',
                ];
                if (array_diff(array_keys($result->getDirty()), $acknowledgementFields) !== []) {
                    throw new \LogicException('A verified laboratory result requires a new revision.');
                }
            }
        });
    }
}
