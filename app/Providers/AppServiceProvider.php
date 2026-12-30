<?php

namespace App\Providers;

use App\Models\User;
use App\Services\PushService;
use Illuminate\Auth\Events\Login;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // ログインと会員登録のときに、最終ログイン日時を記録する
        Event::listen(function (Login $event) {
            if ($event->user instanceof User) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
            }
        });

        // サイト内のお知らせを、スマホにも届ける。待たせないように、画面に返事をしたあとで送る
        Event::listen(function (NotificationSent $event) {
            if ($event->channel !== 'database' || ! $event->notifiable instanceof User) {
                return;
            }

            $user = $event->notifiable;
            $data = $event->notification->toDatabase($user);

            defer(fn () => app(PushService::class)->send(
                $user,
                $data['message'],
                $data['url'] ?? "/blogs/{$data['blog_id']}",
            ));
        });
    }
}
