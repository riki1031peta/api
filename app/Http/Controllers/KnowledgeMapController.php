<?php

namespace App\Http\Controllers;

use App\Models\BlogEmbedding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class KnowledgeMapController extends Controller
{
    public function index()
    {
        // Embeddingが存在する記事を取得
        $embeddings = BlogEmbedding::with('blog:id,title,thumbnail,user_id')
            ->get()
            ->filter(fn ($item) => $item->blog !== null);

        // 記事一覧（ノード）
        $nodes = $embeddings->map(function ($item) {
            return [
                'id' => (string) $item->blog_id,
                'title' => $item->blog->title,
                'user_id' => $item->blog->user_id,
                'thumbnail' => $item->blog->thumbnail
                    ? Storage::disk('public')->url($item->blog->thumbnail)
                    : null,
            ];
        })->values();

        // ノードとして存在する記事ID
        $blogIds = $embeddings->pluck('blog_id')->all();

        // 記事同士のつながり（エッジ）
        $edges = DB::table('blog_relations')
            ->whereIn('blog_id', $blogIds)
            ->whereIn('related_blog_id', $blogIds)
            ->get()
            ->map(function ($relation) {
                return [
                    'source' => (string) $relation->blog_id,
                    'target' => (string) $relation->related_blog_id,
                    'similarity' => (float) $relation->similarity,
                ];
            })
            ->values();

        return response()->json([
            'nodes' => $nodes,
            'edges' => $edges,
        ]);
    }
}