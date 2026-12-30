<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            // 通報された投稿を書いた人。本人が退会しても、通報の記録は残す
            $table->foreignId('target_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('target_type', 20);
            $table->unsignedBigInteger('target_id');
            $table->string('reason', 20);
            $table->text('detail')->nullable();
            // 投稿が消されたり書き換えられたりしても確認できるように、通報したときの内容を残す
            $table->text('snapshot');
            $table->string('url');
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
            $table->unique(['reporter_id', 'target_type', 'target_id']);
            $table->index('handled_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};
