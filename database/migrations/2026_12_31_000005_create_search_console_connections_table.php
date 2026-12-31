<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // サイト全体で1件だけ
        Schema::create('search_console_connections', function (Blueprint $table) {
            $table->id();
            // つないだ管理者。退会したら、その人のGoogleの許可も一緒に消す
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('site');
            $table->text('refresh_token');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_console_connections');
    }
};
