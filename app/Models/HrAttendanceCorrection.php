<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class HrAttendanceCorrection extends Model
{
    protected $fillable = [
        'organization_id', 'shift_id', 'requested_by', 'request_key', 'action', 'corrected_at_utc',
        'reason', 'status', 'decided_by', 'decided_at_utc',
    ];

    protected $casts = ['shift_id' => 'integer', 'requested_by' => 'integer'];

    public function shift(): BelongsTo
    {
        return $this->belongsTo(HrShiftAssignment::class, 'shift_id');
    }
}
