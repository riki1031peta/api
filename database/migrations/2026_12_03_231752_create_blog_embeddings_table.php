
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blog_embeddings', function (Blueprint $table) {
            $table->id();

            $table->foreignId('blog_id')
                ->unique()
                ->constrained('blogs')
                ->cascadeOnDelete();

            // Geminiが生成したベクトル
            $table->json('embedding');

            // 使用したEmbeddingモデル
            $table->string('model');

            // 記事内容が変更されたか確認するためのハッシュ
            $table->string('content_hash', 64);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blog_embeddings');
    }
};
