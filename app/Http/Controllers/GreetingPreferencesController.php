<?php

namespace App\Http\Controllers;

use App\Services\CompanyGreetingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GreetingPreferencesController extends Controller
{
    private function owner(Request $request): int
    {
        $actor = $request->user();
        $current = $actor ? \App\Models\User::find($actor->id) : null;
        // Generic auth/session-generation middleware does not refresh role or membership.
        abort_unless($current && $current->is_active && $current->role === 'company_admin'
            && $current->company_id && (int) $current->company_id === (int) $actor->company_id
            && DB::table('companies')->where('id', $current->company_id)->exists(), 403);

        return (int) $current->company_id;
    }

    public static function creationIntent(int $company, int $owner): string
    {
        return Crypt::encryptString(json_encode([
            'greeting-create-v1', $company, $owner, now()->addHour()->timestamp, Str::uuid()->toString(),
        ], JSON_THROW_ON_ERROR));
    }

    public function index(Request $request)
    {
        $companyId = $this->owner($request);

        return response()->view('greetings.preferences', ['intent' => self::creationIntent($companyId, $request->user()->id), 'preferences' => DB::table('greeting_preferences')->where('company_id', $companyId)->first(), 'recipients' => DB::table('greeting_recipients')->where('company_id', $companyId)->get(), 'deliveries' => DB::table('greeting_deliveries')->where('company_id', $companyId)->latest('id')->limit(50)->get()])->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request)
    {
        $id = $this->owner($request);
        $data = $request->validate(['enabled' => 'required|boolean', 'timezone' => 'required|timezone', 'templates' => 'required|array']);
        $templates = CompanyGreetingService::validateTemplates($data['templates']);
        DB::table('greeting_preferences')->updateOrInsert(['company_id' => $id], ['enabled' => $data['enabled'], 'timezone' => $data['timezone'], 'templates' => json_encode($templates), 'updated_by' => $request->user()->id, 'updated_at' => now(), 'created_at' => now()]);

        return back()->with('success', 'Greeting preferences saved. Provider release and recipient consent remain required.');
    }

    public function recipient(Request $request)
    {
        $id = $this->owner($request);
        $data = $request->validate(['id' => 'nullable|integer|min:1', 'intent' => 'required_without:id|missing_with:id|string|max:1024', 'name' => 'required|string|max:120', 'email' => 'required|email|max:255', 'event' => 'required|in:welcome,birthday,anniversary', 'event_date' => 'required|date_format:Y-m-d', 'email_consent' => 'required|boolean']);
        $recipientId = $data['id'] ?? null;
        $intent = $data['intent'] ?? '';
        unset($data['id'], $data['intent']);
        $data += ['recorded_by' => $request->user()->id, 'consented_at' => $data['email_consent'] ? now() : null, 'updated_at' => now()];
        DB::transaction(function () use ($request, $id, $data, $recipientId, $intent) {
            $owner = $request->user()->id;
            abort_unless(DB::table('users')->where('id', $owner)->where('company_id', $id)
                ->where('is_active', true)->where('role', 'company_admin')->lockForUpdate()->first(), 403);
            $rows = DB::table('greeting_recipients')->where('company_id', $id);
            if ($recipientId !== null) {
                abort_unless($rows->where('id', $recipientId)->lockForUpdate()->first(), 404);
                // Retain the consumed key, including after consent is revoked.
                $rows->update($data + ['create_hash' => null]);
                return;
            }

            $stale = fn () => ValidationException::withMessages(['intent' => __('greetings.refresh')]);
            try {
                $grant = json_decode(Crypt::decryptString($intent), true, 8, JSON_THROW_ON_ERROR);
            } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException) {
                throw $stale();
            }
            if (!is_array($grant) || count($grant) !== 5 ||
                array_slice($grant, 0, 3) !== ['greeting-create-v1', $id, $owner] ||
                $grant[3] <= now()->timestamp || !Str::isUuid($grant[4])) {
                throw $stale();
            }
            $digest = hash('sha256', json_encode([$data['name'], $data['email'], $data['event'],
                $data['event_date'], (bool) $data['email_consent']], JSON_THROW_ON_ERROR));
            $existing = $rows->where('create_key', $grant[4])->lockForUpdate()->first();
            if ($existing) {
                if (!hash_equals((string) $existing->create_hash, $digest)) throw $stale();
                return;
            }
            DB::table('greeting_recipients')->insert($data + [
                'company_id' => $id, 'create_key' => $grant[4], 'create_hash' => $digest, 'created_at' => now(),
            ]);
        }, 3);

        return back();
    }

    public function preview(Request $request)
    {
        $this->owner($request);
        $data = $request->validate(['template' => 'required|string|max:500']);
        CompanyGreetingService::validateTemplates(['welcome' => $data['template']]);

        return response()->json(['preview' => CompanyGreetingService::render($data['template'], 'Example recipient', 'Example company'), 'sent' => false]);
    }
}
