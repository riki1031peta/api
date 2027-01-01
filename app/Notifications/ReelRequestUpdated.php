<?php

namespace App\Notifications;

use App\Models\ReelRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class ReelRequestUpdated extends Notification
{
    use Queueable;

    public function __construct(public ReelRequest $reel) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $title = Str::limit($this->reel->blog->title, 60);

        return [
            'type' => 'reel_request_updated',
            'url' => $this->reel->status === 'done'
                ? "/blogs/{$this->reel->blog_id}"
                : "/admin/blogs/edit/{$this->reel->blog_id}",
            'message' => $this->reel->status === 'done'
                ? "「{$title}」のリールが動画になりました!"
                : "「{$title}」の動画化は、今回は見送りになりました。",
        ];
    }
}
