<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Blog;
use App\Models\BlogEmbedding;
use App\Services\GeminiService;
use Throwable;

class GenerateBlogEmbeddings extends Command
{
    protected $signature = 'blogs:generate-embeddings
                            {--limit=0 : 処理する記事数。0なら全件}
                            {--force : 既存のベクトルも再生成する}';

    protected $description = 'ブログ記事のEmbeddingを生成して保存する';

    public function handle(GeminiService $gemini): int
    {
        $limit = (int) $this->option('limit');
        $force = (bool) $this->option('force');

        $query = Blog::published()->orderBy('id');

        if ($limit > 0) {
            $query->limit($limit);
        }

        $total = $query->count();

        $this->info("対象記事数: {$total}件");

        $processed = 0;
        $skipped = 0;
        $failed = 0;

        $query->chunkById(10, function ($blogs) use (
            $gemini,
            $force,
            &$processed,
            &$skipped,
            &$failed
        ) {
            foreach ($blogs as $blog) {
                $content = html_entity_decode(
                    strip_tags($blog->content),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                );

                $text = "記事タイトル: {$blog->title}\n\n本文:\n{$content}";
                $text = mb_substr($text, 0, 12000);

                $hash = hash('sha256', $text);

                $existing = BlogEmbedding::where(
                    'blog_id',
                    $blog->id
                )->first();

                // 内容が変わっていなければスキップ
                if (
                    !$force &&
                    $existing &&
                    $existing->content_hash === $hash &&
                    $existing->model === 'gemini-embedding-2'
                ) {
                    $skipped++;
                    $this->line("SKIP: {$blog->id} {$blog->title}");
                    continue;
                }

                try {
                    $embedding = $gemini->embedBlog($blog);

                    BlogEmbedding::updateOrCreate(
                        ['blog_id' => $blog->id],
                        [
                            'embedding' => $embedding,
                            'model' => 'gemini-embedding-2',
                            'content_hash' => $hash,
                        ]
                    );

                    $processed++;

                    $this->info(
                        "完了: {$blog->id} {$blog->title}"
                    );

                    // APIへの連続リクエストを少し抑える
                    usleep(300000);

                } catch (Throwable $e) {
                    $failed++;

                    $this->error(
                        "失敗: {$blog->id} {$blog->title}"
                    );

                    $this->error($e->getMessage());

                    report($e);
                }
            }
        });

        $this->newLine();

        $this->info('===== 処理結果 =====');
        $this->info("成功: {$processed}件");
        $this->info("スキップ: {$skipped}件");
        $this->info("失敗: {$failed}件");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}