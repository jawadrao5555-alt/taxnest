<?php

namespace App\Http\Controllers\Health;

use App\Services\HealthAccessService;
use App\Services\SwitchMigration\CsvSourcePreview;
use App\Services\SwitchMigration\LabExtract;
use App\Services\SwitchMigration\LabStagingImport;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Throwable;

final class LabTransferController extends HealthPanelController
{
    public function show()
    {
        $this->authorizeRehearsal();

        return $this->screen();
    }

    public function submit(Request $request, LabStagingImport $staging)
    {
        $this->authorizeRehearsal();
        $request->session()->forget('lab_catalogue_pending');
        $validator = Validator::make($request->all(), [
            'action' => ['required', Rule::in(['preview', 'apply', 'reconcile'])],
            'branch' => ['required', 'integer', 'min:1'],
            'source' => ['required', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,95}\z/'],
            'authorization' => ['required_unless:action,reconcile', 'nullable', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,95}\z/'],
            'dataset' => ['required_unless:action,reconcile', 'nullable', Rule::in(array_keys(LabExtract::REQUIRED))],
            'expected_records' => ['required_unless:action,reconcile', 'nullable', 'integer', 'min:1', 'max:'.CsvSourcePreview::MAX_RECORDS],
            'expected_total_paisa' => ['nullable', 'integer', 'min:0'],
            'delimiter' => ['required_unless:action,reconcile', 'nullable', Rule::in(['comma', 'semicolon', 'tab'])],
            'extract' => ['nullable', 'file', 'max:1024'],
            'paste' => ['nullable', 'string', 'max:'.CsvSourcePreview::MAX_BYTES],
            'mapping' => ['nullable', 'string', 'max:16384'],
            'approved' => ['sometimes', 'accepted'],
        ]);
        if ($validator->fails()) {
            // Never flash request values, raw uploads, pasted data, or server paths.
            return $this->screen(error: 'Check the required fields and use an extract no larger than 1 MiB.', status: 422);
        }
        $input = $validator->validated();
        $branch = (int) $input['branch'];
        $company = (int) $this->company()?->id;
        $this->requireBranch($branch);

        $previewKey = 'lab_rehearsal_preview.'.$company.'.'.$this->user()->id;
        try {
            if ($input['action'] === 'reconcile') {
                return $this->screen(result: $staging->reconcile($company, $branch, $input['source']));
            }

            $file = $request->file('extract');
            $paste = (string) ($input['paste'] ?? '');
            if (($file !== null) === ($paste !== '')) {
                throw new InvalidArgumentException('Provide exactly one local file or pasted extract.');
            }
            $bytes = $file === null ? $paste : @file_get_contents($file->getPathname(), false, null, 0, CsvSourcePreview::MAX_BYTES + 1);
            if ($bytes === false) {
                throw new InvalidArgumentException('Could not read the uploaded extract.');
            }
            $mapping = $this->mapping((string) ($input['mapping'] ?? ''));
            $apply = $input['action'] === 'apply';
            if ($apply && (empty($input['approved']) || ! $request->session()->has($previewKey))) {
                throw new InvalidArgumentException('Preview and explicitly approve this exact QA extract before applying.');
            }
            if (! $apply) {
                $request->session()->forget($previewKey);
            }

            $result = $staging->run(
                $bytes, $company, $branch, $input['source'], $input['authorization'], $input['dataset'], $mapping,
                $input['delimiter'], (int) $input['expected_records'],
                isset($input['expected_total_paisa']) ? (int) $input['expected_total_paisa'] : null,
                $apply ? $request->session()->get($previewKey) : null,
                (int) $this->user()->id,
            );
            if ($result['status'] === 'valid_preview') {
                $request->session()->put($previewKey, $result['approval_digest']);
            } elseif ($apply && $result['status'] !== 'blocked') {
                $request->session()->forget($previewKey);
                if ($input['dataset'] === 'tests' && $result['planned']['insert'] === 1 && $result['source_records'] === 1) {
                    $result['intent'] = (string) \Illuminate\Support\Str::uuid();
                    $request->session()->put('lab_catalogue_pending', [
                        'intent' => $result['intent'], 'branch' => $branch, 'digest' => $result['approval_digest'],
                        'company' => $company, 'actor' => $this->user()->id,
                    ]);
                }
            }
        } catch (InvalidArgumentException $exception) {
            return $this->screen(error: $exception->getMessage(), status: 422);
        } catch (Throwable) {
            return $this->screen(error: 'Lab rehearsal failed. No partial apply was committed.', status: 422);
        }

        return $this->screen(result: $result, status: $result['status'] === 'blocked' ? 422 : 200);
    }

    public function catalogue(Request $request, LabStagingImport $staging)
    {
        $this->authorizeRehearsal();
        $pending = $request->session()->get('lab_catalogue_pending');
        abort_unless($pending && $pending['company'] === (int) $this->company()->id
            && $pending['actor'] === $this->user()->id && $pending['intent'] === $request->input('intent')
            && $request->boolean('confirm_inactive'), 403);
        $this->requireBranch($pending['branch']);
        try {
            $status = $staging->rehearseCatalogue($pending['company'], $pending['branch'], $pending['digest']);
        } catch (AuthorizationException $denied) {
            throw $denied;
        } catch (Throwable) {
            return $this->screen(error: 'Check the staged revision, ownership and native catalogue. No new test saved.', status: 422);
        }

        return $this->screen(result: ['status' => $status]);
    }

    private function authorizeRehearsal(): void
    {
        abort_unless(app()->environment(['local', 'testing']) && config('switch.lab_rehearsal_browser') === true, 404);
        abort_unless(HealthAccessService::isOwner($this->user()) && (int) $this->company()?->id === (int) $this->user()?->company_id, 403);
    }

    private function mapping(string $text): array
    {
        $mapping = [];
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $entry) {
            if (trim($entry) === '') {
                continue;
            }
            $pair = array_map(trim(...), explode('=', $entry, 2));
            if (count($pair) !== 2 || isset($mapping[$pair[0]])) {
                throw new InvalidArgumentException('Use one distinct canonical=source header mapping per line.');
            }
            $mapping[$pair[0]] = $pair[1];
        }

        return $mapping;
    }

    private function screen(?array $result = null, ?string $error = null, int $status = 200)
    {
        // Approval remains bound to this login session; the manifest shown here contains no extract rows.
        return response()->view('health.lab.transfer', [
            'branches' => $this->branches()->where('is_active', true),
            'datasets' => array_keys(LabExtract::REQUIRED),
            'result' => $result === null ? null : array_diff_key($result, ['approval_digest' => true]),
            'error' => $error,
        ], $status)->header('Cache-Control', 'private, no-store');
    }
}
