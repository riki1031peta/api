<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dopa_chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('from_dopa');
            // 本人だけのやりとりなので、暗号にして保存する
            $table->text('content');
            // ドパが話に出した、飼い主の記事
            $table->foreignId('blog_id')->nullable()->constrained()->nullOnDelete();
            // つらそうなときに、相談先を一緒に出す
            $table->boolean('care')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dopa_chat_messages');
    }
};
