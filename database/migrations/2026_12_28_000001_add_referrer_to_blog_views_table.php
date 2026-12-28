<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blog_views', function (Blueprint $table) {
            // 流入元のホスト名。(direct) = 直接, (internal) = サイト内, NULL = 計測開始前
            $table->string('referrer')->nullable()->after('visitor_id');
            $table->index('viewed_at');
        });
    }

    public function down(): void
    {
        Schema::table('blog_views', function (Blueprint $table) {
            $table->dropIndex(['viewed_at']);
            $table->dropColumn('referrer');
        });
    }
};
