<?php

namespace App\Http\Controllers;

use App\Models\AiFetch;
use App\Models\Blog;
use App\Support\AiServices;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AiFetchController extends Controller
{
    /**
     * AIがページを読みに来たことを記録する（フロントのサーバーから呼ばれる）
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'bot' => ['required', 'string', Rule::in(array_keys(AiServices::BOTS))],
            'path' => ['required', 'string', 'max:255', 'starts_with:/'],
        ]);

        $blogId = preg_match('#^/blogs/(\d{1,18})/?$#', $data['path'], $matches)
            ? Blog::published()->whereKey($matches[1])->value('id')
            : null;

        AiFetch::create([...$data, 'blog_id' => $blogId, 'fetched_at' => now()]);

        return response()->noContent();
    }
}
