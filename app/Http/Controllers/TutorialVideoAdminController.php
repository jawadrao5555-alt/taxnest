<?php

namespace App\Http\Controllers;

use App\Models\TutorialVideo;
use App\Services\PosFeatureService;
use App\Support\PosVocabulary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Super-admin management of tutorial videos (/admin/tutorial-videos):
 * per-video switches for "published at all" and "visible on the public
 * landing page", plus the subscription feature-gate used inside company
 * logins. Video files/rows themselves ship via migrations + the recording
 * pipeline — this page only controls visibility.
 */
class TutorialVideoAdminController extends Controller
{
    public function index()
    {
        TutorialVideo::applyOwnerControls();

        $videos = TutorialVideo::orderBy('product')->orderBy('sort')->orderBy('id')->get();

        return view('admin.tutorial-videos', [
            'videos' => $videos,
            'gateOptions' => self::gateOptions(),
            'roleOptions' => self::roleOptions(),
            'audienceOptions' => PosVocabulary::audienceOptions(),
            'canManageRelease' => auth('admin')->user()?->fresh()?->canManageRelease() ?? false,
        ]);
    }

    public function metadata(Request $request, $id)
    {
        \App\Models\AdminUser::requireReleaseAdministrator();
        $video = TutorialVideo::findOrFail($id);
        // Bind flashed validation input to the resolved video, never a posted row ID.
        $request->merge(['_tutorial_metadata_id' => (string) $video->getKey()]);
        $data = $request->validate([
            'caption_path' => ['nullable', 'string', 'max:255', 'regex:~^/videos/[a-zA-Z0-9_/-]+\.vtt$~'],
            'caption_language' => 'nullable|in:en,ur',
            'transcript' => 'nullable|string|max:20000',
            'release_version' => 'nullable|string|max:80',
            'reviewed_on' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'superseded' => 'required|boolean',
        ]);
        if (! empty($data['caption_path']) && ! (new TutorialVideo($data))->hasAvailableCaptions()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['caption_path' => 'Choose a readable local WebVTT caption file and its language.']);
        }
        $video->update($data); // Never alters publication, product, role or feature permissions.

        return back()->with('success', 'Tutorial accessibility metadata saved.');
    }

    public function togglePublished($id)
    {
        \App\Models\AdminUser::requireReleaseAdministrator();

        $video = TutorialVideo::findOrFail($id);
        $video->update(['is_published' => ! $video->is_published]);

        return redirect('/admin/tutorial-videos')->with(
            'success',
            "'{$video->title}' is now ".($video->is_published ? 'PUBLISHED (companies with the feature can watch it).' : 'UNPUBLISHED (hidden everywhere).')
        );
    }

    public function togglePublic($id)
    {
        \App\Models\AdminUser::requireReleaseAdministrator();

        $video = TutorialVideo::findOrFail($id);
        $video->update(['show_public' => ! $video->show_public]);

        return redirect('/admin/tutorial-videos')->with(
            'success',
            "'{$video->title}' is now ".($video->show_public ? 'SHOWN on the public landing page.' : 'HIDDEN from the public landing page.')
        );
    }

    public function setGate(Request $request, $id)
    {
        \App\Models\AdminUser::requireReleaseAdministrator();

        $video = TutorialVideo::findOrFail($id);
        $data = $request->validate([
            'required_feature' => 'nullable|string',
            'audience_family' => ['nullable', 'string', \Illuminate\Validation\Rule::in(\App\Services\PosCategoryProfiles::AUDIENCE_FAMILIES)],
        ]);
        $gate = (string) ($data['required_feature'] ?? '');

        if ($gate !== '' && ! array_key_exists($gate, self::gateOptions())) {
            return redirect('/admin/tutorial-videos')->with('error', 'Unknown feature gate.');
        }

        $video->update([
            'required_feature' => $gate === '' ? null : $gate,
        ] + (Schema::hasColumn('tutorial_videos', 'audience_family')
            ? ['audience_family' => $data['audience_family'] ?? $video->audience_family]
            : []));

        return redirect('/admin/tutorial-videos')->with(
            'success',
            "'{$video->title}' gate: ".($gate === '' ? 'everyone (core feature).' : $gate.' subscriptions only.')
        );
    }

    /** Role tier inside company logins (ZFC, 5 Aug 2026): staff-filtering. */
    public function setRole(Request $request, $id)
    {
        \App\Models\AdminUser::requireReleaseAdministrator();

        $video = TutorialVideo::findOrFail($id);
        $data = $request->validate([
            'min_role' => 'required|string',
            'audience_family' => ['nullable', 'string', \Illuminate\Validation\Rule::in(\App\Services\PosCategoryProfiles::AUDIENCE_FAMILIES)],
        ]);
        $role = (string) $data['min_role'];

        if (! array_key_exists($role, self::roleOptions())) {
            return redirect('/admin/tutorial-videos')->with('error', 'Unknown role tier.');
        }

        $video->update([
            'min_role' => $role,
        ] + (Schema::hasColumn('tutorial_videos', 'audience_family')
            ? ['audience_family' => $data['audience_family'] ?? $video->audience_family]
            : []));

        return redirect('/admin/tutorial-videos')->with(
            'success',
            "'{$video->title}' role tier: ".self::roleOptions()[$role].'.'
        );
    }

    /** Valid min_role values => human labels for the dropdown. */
    public static function roleOptions(): array
    {
        return [
            'any' => 'Everyone (waiter/kitchen/rider too)',
            'cashier' => 'Cashier & up',
            'admin' => 'Admin/Manager only',
        ];
    }

    /** Valid gate keys => human labels for the dropdown. */
    public static function gateOptions(): array
    {
        $opts = ['restaurant' => 'Restaurant module'];
        foreach (PosFeatureService::PLAN_GATES as $col) { // plain list of column names
            $opts[$col] = ucwords(str_replace(['_enabled', '_'], ['', ' '], $col));
        }
        // Task 1582: module FLAGS gate too (barcode / inventory / recipes …) —
        // a barcode video should not reach a salon just because barcode is
        // not a paid gate. Resolved through PosFeatureService::moduleAvailable.
        foreach (PosFeatureService::ALL_FLAGS as $flag) {
            $opts[$flag] = 'Module: '.(PosFeatureService::moduleMeta($flag)['label'] ?? ucwords(str_replace('_', ' ', $flag)));
        }

        return $opts;
    }
}
