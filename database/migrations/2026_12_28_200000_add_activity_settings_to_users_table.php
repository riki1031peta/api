<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_login_at')->nullable();

            // プロフィールに載せるかどうか（本人がマイページで切り替える）
            $table->boolean('show_last_login')->default(true);
            $table->boolean('show_recent_views')->default(true);
            $table->boolean('show_favorite_author')->default(true);
            $table->boolean('show_recent_comments')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'last_login_at',
                'show_last_login',
                'show_recent_views',
                'show_favorite_author',
                'show_recent_comments',
            ]);
        });
    }
};
