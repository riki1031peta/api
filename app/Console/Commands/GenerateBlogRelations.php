<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\BlogEmbedding;
use Illuminate\Support\Facades\DB;

class GenerateBlogRelations extends Command
{
    protected $signature = 'blogs:generate-relations
                            {--threshold=0.65 : 類似度の最低値}
                            {--top=5 : 各記事の接続候補数}';

    protected $description = 'ブログ記事同士の類似度を計算する';

    public function handle(): int
    {
        $threshold = (float) $this->option('threshold');
        $top = (int) $this->option('top');

        if ($threshold < -1 || $threshold > 1 || $top < 1) {
            $this->error('thresholdは-1〜1、topは1以上にしてください。');
            return self::FAILURE;
        }

        $embeddings = BlogEmbedding::with('blog')
            ->get()
            ->filter(fn ($item) => $item->blog !== null)
            ->values();

        $count = $embeddings->count();

        $this->info("Embedding取得件数: {$count}件");

        if ($count < 2) {
            $this->error('比較できる記事が足りません。');
            return self::FAILURE;
        }

        $vectors = [];

        foreach ($embeddings as $item) {
            $vectors[$item->blog_id] = $item->embedding;
        }

        // ベクトルの長さを事前計算
        $norms = [];

        foreach ($vectors as $id => $vector) {
            $norms[$id] = sqrt(
                array_sum(array_map(
                    fn ($value) => $value * $value,
                    $vector
                ))
            );
        }

        // 各記事の類似記事候補
        $neighbors = [];

        $ids = array_keys($vectors);

        for ($i = 0; $i < count($ids); $i++) {
            for ($j = $i + 1; $j < count($ids); $j++) {
                $idA = $ids[$i];
                $idB = $ids[$j];

                $a = $vectors[$idA];
                $b = $vectors[$idB];

                if (
                    count($a) !== count($b) ||
                    $norms[$idA] == 0 ||
                    $norms[$idB] == 0
                ) {
                    continue;
                }

                $dot = 0;

                foreach ($a as $index => $value) {
                    $dot += $value * $b[$index];
                }

                $similarity = $dot / (
                    $norms[$idA] * $norms[$idB]
                );

                if ($similarity < $threshold) {
                    continue;
                }

                $neighbors[$idA][] = [
                    'id' => $idB,
                    'similarity' => $similarity,
                ];

                $neighbors[$idB][] = [
                    'id' => $idA,
                    'similarity' => $similarity,
                ];
            }
        }

        // 既存の関係を作り直す
        DB::transaction(function () use (
            $neighbors,
            $top,
            &$saved
        ) {
            DB::table('blog_relations')->delete();

            $relations = [];

            foreach ($neighbors as $blogId => $items) {
                usort(
                    $items,
                    fn ($a, $b) =>
                        $b['similarity'] <=> $a['similarity']
                );

                foreach (array_slice($items, 0, $top) as $item) {
                    $relatedId = $item['id'];

                    // 同じ組み合わせを1件にする
                    $first = min($blogId, $relatedId);
                    $second = max($blogId, $relatedId);

                    $key = "{$first}_{$second}";

                    $relations[$key] = [
                        'blog_id' => $first,
                        'related_blog_id' => $second,
                        'similarity' => $item['similarity'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
            }

            foreach (array_chunk(array_values($relations), 500) as $chunk) {
                DB::table('blog_relations')->insert($chunk);
            }

            $saved = count($relations);
        });

        $this->info("作成された関係: {$saved}件");

        return self::SUCCESS;
    }
}