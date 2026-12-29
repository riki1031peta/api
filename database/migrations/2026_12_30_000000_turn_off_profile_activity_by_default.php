<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = [
        'show_last_login',
        'show_recent_views',
        'show_favorite_author',
        'show_recent_comments',
    ];

    /**
     * プロフィールの「最近の動き」は、本人がオンにしたときだけ公開する。
     * これまでは標準でオンだったので、今いるユーザーも一度オフにそろえる。
     */
    public function up(): void
    {
        $this->setDefault(false);

        DB::table('users')->update(array_fill_keys(self::COLUMNS, false));
    }

    // 標準の値だけを戻す（各ユーザーの元の設定は残っていないため、戻せない）
    public function down(): void
    {
        $this->setDefault(true);
    }

    private function setDefault(bool $value): void
    {
        Schema::table('users', function (Blueprint $table) use ($value) {
            foreach (self::COLUMNS as $column) {
                $table->boolean($column)->default($value)->change();
            }
        });
    }
};
