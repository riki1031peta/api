<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 流し見で見せる、記事の「紙芝居」 */
class BlogSlide extends Model
{
    protected $fillable = [
        'blog_id',
        'tone',
        'texts',
        'content_hash',
    ];

    protected $casts = [
        'texts' => 'array',
    ];

    public static function hashOf(Blog $blog): string
    {
        return hash('sha256', $blog->title."\n".$blog->content);
    }
}
