<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dopa_talks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('starter_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('partner_id')->constrained('users')->cascadeOnDelete();

            // 会話したときの姿。あとで進化しても、当時のまま表示する
            $table->string('starter_stage');
            $table->string('starter_type');
            $table->string('partner_stage');
            $table->string('partner_type');

            // ネタにした記事
            $table->foreignId('starter_blog_id')->nullable()->constrained('blogs')->nullOnDelete();
            $table->foreignId('partner_blog_id')->nullable()->constrained('blogs')->nullOnDelete();

            // [{"speaker": "starter", "text": "..."}, ...]
            $table->json('messages');
            $table->string('conclusion');

            $table->timestamps();
            // 削除しても1日の回数には数えるため、行は残す
            $table->softDeletes();

            $table->index('created_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('allow_dopa_talks')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('allow_dopa_talks');
        });

        Schema::dropIfExists('dopa_talks');
    }
};
