<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

class BlockController extends Controller
{
    /** 自分がブロックしている人の一覧 */
    public function index(Request $request)
    {
        return response()->json(
            $request->user()->blockedUsers()->get()->map->only(['id', 'name', 'icon'])
        );
    }

    /** ブロックしたことは、相手には知らせない */
    public function store(Request $request, User $user)
    {
        abort_if($request->user()->is($user), 422, '自分はブロックできません。');

        $request->user()->blockedUsers()->syncWithoutDetaching([$user->id]);

        return response()->noContent();
    }

    public function destroy(Request $request, User $user)
    {
        $request->user()->blockedUsers()->detach($user->id);

        return response()->noContent();
    }
}
