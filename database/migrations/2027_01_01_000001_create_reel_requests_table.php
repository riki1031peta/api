<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reel_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blog_id')->unique()->constrained()->cascadeOnDelete();
            // pending（対応前）・working（対応中）・done（対応済）・declined（見送り）
            $table->string('status', 10)->default('pending')->index();
            // 申請した人からの要望
            $table->string('note', 500)->nullable();
            $table->timestamp('requested_at');
            $table->string('video_path')->nullable();
            // アップロードしただけではリールに出さず、確認してから出す
            $table->timestamp('video_published_at')->nullable();
            // 動画を作ったあとに記事が書き直されたことに気づけるように、そのときの中身を覚えておく
            $table->string('content_hash', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reel_requests');
    }
};
