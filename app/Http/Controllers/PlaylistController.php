<?php

namespace App\Http\Controllers;

use App\Models\User;

class PlaylistController extends Controller
{
    private const SERVICES = ['spotify', 'apple_music', 'soundcloud'];

    private const LIMIT = 100;

    /**
     * プレイリストを登録している人の一覧（未ログインでも見られる）。
     * どれもプロフィールで公開している内容で、返す項目をここで明示する。
     */
    public function index()
    {
        $users = User::query()
            ->where(function ($query) {
                foreach (self::SERVICES as $service) {
                    $query->orWhere("social_links->{$service}", 'like', 'https://%');
                }
            })
            ->latest('id')
            ->limit(self::LIMIT)
            ->get(['id', 'name', 'icon', 'social_links']);

        return response()->json($users->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'icon' => $user->icon,
            'links' => array_filter(array_intersect_key($user->social_links, array_flip(self::SERVICES))),
        ]));
    }
}
