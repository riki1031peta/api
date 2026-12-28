<?php

namespace App\Http\Controllers;

use App\Models\Favorite;
use App\Models\User;
use App\Services\DopaService;

class ProfileController extends Controller
{
    /**
     * 公開プロフィール（未ログインでも見られる）。
     * 個人情報を誤って出さないよう、返す項目をここで明示する。
     */
    public function show(User $user, DopaService $dopaService)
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
            'dopa' => $dopa ? [
                'name' => $dopa->name,
                'level' => $dopa->level,
                'stage' => $dopa->stage,
                'stage_name' => $dopaService->stageName($dopa->stage),
                'type' => $dopa->type,
            ] : null,
            'blogs' => $blogs,
            'blogs_count' => $blogs->count(),
            'favorites_count' => Favorite::whereIn('blog_id', $blogs->modelKeys())->count(),
        ]);
    }
}
