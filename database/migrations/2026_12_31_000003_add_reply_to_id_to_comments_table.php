<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            // 返信への返信のとき、どの返信に向けたものか。会話のまとまりは parent_id のまま変えない
            $table->foreignId('reply_to_id')
                ->nullable()
                ->after('parent_id')
                ->constrained('comments')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reply_to_id');
        });
    }
};
