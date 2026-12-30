<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\User;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;
use Psr\Log\NullLogger;

class PushService
{
    // 電源が切れている端末には、1日以内に起動すれば届く
    private const TTL = 86400;

    public function __construct(private ?ClientInterface $client = null) {}

    public function isConfigured(): bool
    {
        return filled(config('services.webpush.public_key')) && filled(config('services.webpush.private_key'));
    }

    /**
     * 登録している端末すべてに送る。届いた端末の数を返す。
     * 通知に失敗しても、コメントなどの元の操作は失敗させない。
     */
    public function send(User $user, string $message, string $url): int
    {
        if (! $this->isConfigured()) {
            return 0;
        }

        $subscriptions = PushSubscription::where('user_id', $user->id)->get();

        if ($subscriptions->isEmpty()) {
            return 0;
        }

        try {
            $webPush = new WebPush(
                auth: ['VAPID' => [
                    'subject' => config('services.webpush.subject'),
                    'publicKey' => config('services.webpush.public_key'),
                    'privateKey' => config('services.webpush.private_key'),
                ]],
                defaultOptions: ['TTL' => self::TTL],
                client: $this->client ?? new Client(['timeout' => 5, 'connect_timeout' => 3, 'allow_redirects' => false, 'http_errors' => false]),
                // 渡さないと、GMPなどの拡張機能がないサーバーで「入れるのがおすすめ」という警告がエラーになり、送れない
                logger: new NullLogger,
            );

            $payload = json_encode([
                'title' => 'ドパログ',
                'body' => mb_strimwidth($message, 0, 300, '…'),
                'url' => $url,
                'unread' => $user->unreadNotifications()->count(),
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            foreach ($subscriptions as $subscription) {
                $webPush->queueNotification(new Subscription(
                    $subscription->endpoint,
                    $subscription->public_key,
                    $subscription->auth_token,
                    'aes128gcm',
                ), $payload);
            }

            $sent = 0;

            foreach ($webPush->flush() as $report) {
                if ($report->isSuccess()) {
                    $sent++;
                } elseif ($report->isSubscriptionExpired()) {
                    // 通知を切った端末や、アプリを消した端末
                    PushSubscription::where('endpoint_hash', PushSubscription::hash($report->getEndpoint()))->delete();
                } else {
                    Log::warning('Push failed', [
                        'host' => parse_url($report->getEndpoint(), PHP_URL_HOST),
                        'status' => $report->getResponse()?->getStatusCode(),
                        'reason' => $report->getReason(),
                    ]);
                }
            }

            return $sent;
        } catch (\Throwable $e) {
            Log::error('Push error', ['message' => $e->getMessage()]);

            return 0;
        }
    }
}
