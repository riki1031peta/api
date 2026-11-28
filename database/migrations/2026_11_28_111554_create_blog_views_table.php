<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blog_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blog_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('visitor_id');
            $table->timestamp('viewed_at');
            $table->timestamps();

            // 「この人が何回来たか」「直近に来たか」の検索用
            $table->index(['blog_id', 'visitor_id', 'viewed_at']);
            $table->index(['blog_id', 'user_id']);
            $table->index('visitor_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blog_views');
    }
};