<?php

namespace App\Services;

use Illuminate\Http\Client\Response;

final class DeploymentCheckPreflight
{
    /** Keep every suite on the exact commit, including duplicate check names. */
    public static function assertGreen(Response $response, string $sha): void
    {
        $runs = $response->json('check_runs');
        if (! $response->successful() || ! is_array($runs) || ! array_is_list($runs)
            || $response->json('total_count') !== count($runs)) {
            throw new \InvalidArgumentException('Incomplete GitHub check list. Review Actions before approving.');
        }

        $validated = false;
        foreach ($runs as $run) {
            if (! is_array($run) || ! is_string($run['head_sha'] ?? null)
                || strtolower($run['head_sha']) !== strtolower($sha)) {
                throw new \InvalidArgumentException('GitHub check HEAD mismatch. Refresh the pull request.');
            }

            $name = is_string($run['name'] ?? null) ? trim($run['name']) : '';
            $status = $run['status'] ?? null;
            $conclusion = $run['conclusion'] ?? null;
            if ($name === '' || $status !== 'completed'
                || ! in_array($conclusion, ['success', 'neutral', 'skipped'], true)) {
                $state = $status === 'completed' ? $conclusion : $status;
                $state = is_string($state) && preg_match('/^[a-z_]{1,32}$/D', $state) ? $state : 'unknown';
                $label = mb_substr($name, 0, 100) ?: 'Unnamed check';
                throw new \InvalidArgumentException("{$label} ({$state}). Review Actions before approving.");
            }

            if ($name === 'validate' && $conclusion === 'success') {
                $validated = true;
            }
        }

        if (! $validated) {
            throw new \InvalidArgumentException('The required validate check is not green yet.');
        }
    }
}
