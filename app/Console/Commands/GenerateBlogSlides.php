<?php

namespace App\Console\Commands;

use App\Models\Blog;
use App\Models\BlogSlide;
use App\Services\GeminiService;
use Illuminate\Console\Command;

class GenerateBlogSlides extends Command
{
    protected $signature = 'blogs:generate-slides
                            {--limit=20 : AIで作る記事の数。0なら全部}
                            {--force : もうある分も作り直す}';

    protected $description = '流し見用の紙芝居を、新しい記事から順にAIで作る';

    public function handle(GeminiService $gemini): int
    {
        $limit = (int) $this->option('limit');
        $made = 0;
        $failed = 0;

        foreach (Blog::published()->with(['category', 'slide'])->latest('published_at')->lazy(50) as $blog) {
            if ($limit > 0 && $made + $failed >= $limit) {
                break;
            }

            $hash = BlogSlide::hashOf($blog);
            if (! $this->option('force') && $blog->slide?->content_hash === $hash) {
                continue;
            }

            try {
                BlogSlide::updateOrCreate(
                    ['blog_id' => $blog->id],
                    [...$gemini->feedSlides($blog), 'content_hash' => $hash],
                );
                $made++;
                $this->info("完了: {$blog->id} {$blog->title}");
            } catch (\Throwable $e) {
                $failed++;
                $this->error("失敗: {$blog->id} {$blog->title}");
                $this->line($e->getMessage());
            }
        }

        $this->info("作った: {$made}件 / 失敗: {$failed}件");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
