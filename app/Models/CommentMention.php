<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** コメントの中で呼ばれた人 */
class CommentMention extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'name'];

    protected $hidden = ['id', 'comment_id'];
}
