<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_fetches', function (Blueprint $table) {
            $table->id();
            $table->string('bot', 50);
            $table->string('path');
            $table->foreignId('blog_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('fetched_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_fetches');
    }
};
