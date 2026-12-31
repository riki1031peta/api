<?php

namespace App\Console\Commands;

use App\Models\Blog;
use App\Services\BlogSlideService;
use Illuminate\Console\Command;

class GenerateBlogSlides extends Command
{
    protected $signature = 'blogs:generate-slides
                            {--limit=20 : AIで作る記事の数。0なら全部}
                            {--force : もうある分も作り直す}';

    protected $description = '流し見用の紙芝居を、新しい記事から順にAIで作る';

    public function handle(BlogSlideService $slides): int
    {
        $limit = (int) $this->option('limit');
        $made = 0;
        $failed = 0;

        foreach (Blog::published()->with(['category', 'slide'])->latest('published_at')->lazy(50) as $blog) {
            if ($limit > 0 && $made + $failed >= $limit) {
                break;
            }

            try {
                if (! $slides->generate($blog, (bool) $this->option('force'))) {
                    continue;
                }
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
