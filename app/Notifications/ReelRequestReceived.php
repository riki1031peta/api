<?php

namespace App\Notifications;

use App\Models\Blog;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class ReelRequestReceived extends Notification
{
    use Queueable;

    public function __construct(public Blog $blog) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'type' => 'reel_request',
            'url' => '/admin/reel-requests',
            'message' => '「'.Str::limit($this->blog->title, 60).'」の動画化の申請が届きました。',
        ];
    }
}
