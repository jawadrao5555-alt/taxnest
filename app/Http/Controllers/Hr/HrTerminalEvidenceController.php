<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Services\HrReviewedTerminals;
use App\Services\HrWorkspaceAccess;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class HrTerminalEvidenceController extends Controller
{
    public function index(Request $request, int $organization, HrReviewedTerminals $terminals, HrWorkspaceAccess $access): View
    {
        $access->membership($organization, (int) auth('hr')->id(), 'attendance.approve');
        $filters = $request->validate([
            'terminal' => ['nullable', 'integer', 'min:1'],
            'before' => ['nullable', 'integer', 'min:1'],
        ]);
        $terminal = isset($filters['terminal']) ? (int) $filters['terminal'] : null;
        $before = isset($filters['before']) ? (int) $filters['before'] : null;
        $page = $terminals->evidenceForReview($organization, $terminal, $before);

        return view('hr.terminal-evidence', [
            'organization' => $organization,
            'terminal' => $terminal,
            'rows' => $page['rows'],
            'nextBefore' => $page['next_before_id'],
        ]);
    }
}
