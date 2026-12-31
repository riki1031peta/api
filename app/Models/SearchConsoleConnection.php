<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Googleアカウントで許可した、Search Consoleへの接続 */
class SearchConsoleConnection extends Model
{
    protected $fillable = ['user_id', 'site', 'refresh_token'];

    protected $hidden = ['refresh_token'];

    protected $casts = ['refresh_token' => 'encrypted'];
}
