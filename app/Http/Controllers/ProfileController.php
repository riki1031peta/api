<?php

namespace App\Http\Controllers;

use App\Models\DopaTalk;
use App\Models\Favorite;
use App\Models\User;
use App\Services\DopaService;
use App\Services\ProfileActivityService;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    /**
     * 公開プロフィール（未ログインでも見られる）。
     * 個人情報を誤って出さないよう、返す項目をここで明示する。
     */
    public function show(User $user, DopaService $dopaService, ProfileActivityService $activityService)
    {
        $blogs = $user->blogs()
            ->published()
            ->select('id', 'title', 'thumbnail', 'category_id', 'published_at')
            ->with('category:id,name,color')
            ->latest('published_at')
            ->get();

        $dopa = $user->dopa;

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'icon' => $user->icon,
            'bio' => $user->bio,
            // 空のときも {} で返す
            'social_links' => (object) ($user->social_links ?? []),
            // ドパの名前は公開しない
            'dopa' => $dopa ? [
                'level' => $dopa->level,
                'stage' => $dopa->stage,
                'stage_name' => $dopaService->stageName($dopa->stage),
                'type' => $dopa->type,
            ] : null,
            'blogs' => $blogs,
            'blogs_count' => $blogs->count(),
            'favorites_count' => Favorite::whereIn('blog_id', $blogs->modelKeys())->count(),
            // 会話に参加していて、ネタになる公開記事がある
            'can_dopa_talk' => $user->allow_dopa_talks && $blogs->isNotEmpty(),
            'dopa_talks' => $this->recentTalks($user),
            'activity' => $activityService->for($user),
        ]);
    }

    private function recentTalks(User $user)
    {
        return DopaTalk::visible()
            ->involving($user)
            ->with(['starter', 'partner'])
            ->latest('id')
            ->limit(3)
            ->get()
            ->map(fn ($talk) => [
                'id' => $talk->id,
                'with' => ($talk->starter_id === $user->id ? $talk->partner : $talk->starter)->name,
                'conclusion' => $talk->conclusion,
            ]);
    }

    /**
     * プロフィールに載せる項目の切り替え（本人のみ）
     */
    public function updateSettings(Request $request)
    {
        $validated = $request->validate(
            array_fill_keys(User::PROFILE_SETTINGS, ['sometimes', 'required', 'boolean'])
        );

        $request->user()->update($validated);

        return response()->json($request->user()->only(User::PROFILE_SETTINGS));
    }
}
