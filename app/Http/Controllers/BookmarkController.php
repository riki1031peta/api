<?php

namespace App\Http\Controllers;

use App\Models\Blog;
use Illuminate\Http\Request;

class BookmarkController extends Controller
{
    // 自分のブックマーク一覧
    public function index(Request $request)
    {
        return $request->user()
            ->bookmarkedBlogs()
            ->paginate(20);
    }

    // 追加
    public function store(Request $request, Blog $blog)
    {
        $request->user()->bookmarkedBlogs()->syncWithoutDetaching([$blog->id]);

        return response()->noContent();
    }

    // 解除
    public function destroy(Request $request, Blog $blog)
    {
        $request->user()->bookmarkedBlogs()->detach($blog->id);

        return response()->noContent();
    }
}