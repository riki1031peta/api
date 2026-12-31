<?php

namespace App\Http\Controllers;

use App\Models\Blog;
use App\Services\MentionService;
use Illuminate\Http\Request;

class MentionController extends Controller
{
    /** コメントで「@」を打ったときの、名前の候補 */
    public function index(Request $request, Blog $blog, MentionService $mentions)
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:50']]);

        return response()->json(
            $mentions->candidates($request->user(), $validated['q'] ?? '', $blog)
        );
    }
}
