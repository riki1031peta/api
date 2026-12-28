<?php

namespace App\Http\Controllers;

use App\Models\Blog;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class SitemapController extends Controller
{
    public function index(): JsonResponse
    {
        $blogs = Blog::published()->select('id', 'updated_at')->get();

        $urls = $blogs->map(function ($blog) {
            return [
                'loc' => "/blogs/{$blog->id}",
                'lastmod' => $blog->updated_at->toIso8601String(),
            ];
        });

        // 記事を公開している人のプロフィールだけ載せる
        $profiles = User::whereHas('blogs', fn ($query) => $query->published())
            ->pluck('id')
            ->map(fn ($id) => ['loc' => "/users/{$id}"]);

        return response()->json($urls->concat($profiles));
    }
}