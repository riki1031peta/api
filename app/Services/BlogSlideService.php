<?php

namespace App\Services;

use App\Models\Blog;
use App\Models\BlogSlide;
use Illuminate\Support\Facades\Log;

/** リールで見せる「紙芝居」を作る */
class BlogSlideService
{
    public function __construct(private GeminiService $gemini) {}

    /** 紙芝居を作って保存する。題名も本文も前に作ったときと同じなら、何もせず false を返す */
    public function generate(Blog $blog, bool $force = false): bool
    {
        $hash = BlogSlide::hashOf($blog);
        if (! $force && $blog->slide?->content_hash === $hash) {
            return false;
        }

        BlogSlide::updateOrCreate(
            ['blog_id' => $blog->id],
            [...$this->gemini->feedSlides($blog), 'content_hash' => $hash],
        );

        return true;
    }

    /**
     * 投稿した人を待たせないように、画面に返事をしたあとで作る。
     * 失敗しても、リールには題名と本文の出だしが出る（blogs:generate-slides で作り直せる）。
     */
    public function generateLater(Blog $blog): void
    {
        $id = $blog->id;

        defer(function () use ($id) {
            try {
                // 返事をするまでの間に、消されたり下書きに戻ったりしているかもしれないので、読み直す
                if ($blog = Blog::published()->with(['category', 'slide'])->find($id)) {
                    $this->generate($blog);
                }
            } catch (\Throwable $e) {
                Log::warning('紙芝居の生成失敗', ['blog_id' => $id, 'error' => $e->getMessage()]);
            }
        });
    }
}
