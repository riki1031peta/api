<?php

namespace App\Notifications;

use App\Models\DopaTalk;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class DopaTalked extends Notification
{
    use Queueable;

    public function __construct(
        public DopaTalk $talk,
        public User $starter,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'type' => 'dopa_talk',
            'url' => "/dopa-talks/{$this->talk->id}",
            'user_id' => $this->starter->id,
            'user_name' => $this->starter->name,
            'message' => "あなたのドパが{$this->starter->name}さんのドパと話したよ!",
        ];
    }
}
