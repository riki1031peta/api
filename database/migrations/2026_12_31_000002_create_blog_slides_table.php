<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blog_slides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blog_id')->unique()->constrained()->cascadeOnDelete();
            // fun（楽しい）か calm（落ち着いた）
            $table->string('tone', 10);
            $table->json('texts');
            // 記事が書き直されたことに気づけるように、作ったときの中身を覚えておく
            $table->string('content_hash', 64);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blog_slides');
    }
};
