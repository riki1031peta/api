<?php

namespace App\Http\Controllers;

use App\Models\User;

class ParkController extends Controller
{
    private const LIMIT = 30;

    private const BLOGS_PER_USER = 5;

    /**
     * ドパークを歩き回るドパたち（未ログインでも見られる）。
     * ドパの会話に参加していて、公開記事がある人だけを出す。ドパの名前は公開しない。
     */
    public function dopas()
    {
        $users = User::query()
            ->where('allow_dopa_talks', true)
            ->whereHas('dopa')
            ->whereHas('blogs', fn ($query) => $query->published())
            ->with([
                'dopa',
                'blogs' => fn ($query) => $query
                    ->published()
                    ->latest('published_at')
                    ->limit(self::BLOGS_PER_USER),
            ])
            ->inRandomOrder()
            ->limit(self::LIMIT)
            ->get();

        return response()->json($users->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'stage' => (string) $user->dopa->stage,
            'type' => $user->dopa->type,
            'blogs' => $user->blogs->map->only(['id', 'title'])->values(),
        ]));
    }
}
