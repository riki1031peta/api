<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Services\PushService;
use Closure;
use Illuminate\Http\Request;

class PushSubscriptionController extends Controller
{
    private const LIMIT_PER_USER = 10;

    // 通知を届けるブラウザ会社のサーバー。ここ以外には送らない
    private const HOSTS = [
        'fcm.googleapis.com',
        'push.apple.com',
        'push.services.mozilla.com',
        'notify.windows.com',
    ];

    /** ブラウザが届け先を作るときに使う公開鍵。設定前はnull */
    public function key(PushService $push)
    {
        return response()->json([
            'key' => $push->isConfigured() ? config('services.webpush.public_key') : null,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:2000', $this->knownHost(...)],
            'keys.p256dh' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{87}=?$/'],
            'keys.auth' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{22}(==)?$/'],
        ]);
        $user = $request->user();

        // 同じ端末で別の人がログインしたら、その人の届け先に変える
        PushSubscription::updateOrCreate(
            ['endpoint_hash' => PushSubscription::hash($validated['endpoint'])],
            [
                'user_id' => $user->id,
                'endpoint' => $validated['endpoint'],
                'public_key' => $validated['keys']['p256dh'],
                'auth_token' => $validated['keys']['auth'],
            ],
        );

        $keep = PushSubscription::where('user_id', $user->id)
            ->latest('updated_at')
            ->latest('id')
            ->limit(self::LIMIT_PER_USER)
            ->pluck('id');
        PushSubscription::where('user_id', $user->id)->whereNotIn('id', $keep)->delete();

        return response()->json(['message' => '通知をオンにしました。'], 201);
    }

    public function destroy(Request $request)
    {
        $validated = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);

        PushSubscription::where('user_id', $request->user()->id)
            ->where('endpoint_hash', PushSubscription::hash($validated['endpoint']))
            ->delete();

        return response()->json(['message' => '通知をオフにしました。']);
    }

    /** 自分の端末に、ためしに送る */
    public function test(Request $request, PushService $push)
    {
        $sent = $push->send($request->user(), 'テスト通知だよ! ちゃんと届いてる?', '/mypage');

        return $sent
            ? response()->json(['message' => '送信しました。', 'sent' => $sent])
            : response()->json(['message' => '通知を送れませんでした。'], 503);
    }

    private function knownHost(string $attribute, mixed $value, Closure $fail): void
    {
        $url = is_string($value) ? parse_url($value) : false;
        $host = strtolower($url['host'] ?? '');
        $known = collect(self::HOSTS)->contains(fn ($name) => $host === $name || str_ends_with($host, ".{$name}"));

        if (! $known || ($url['scheme'] ?? '') !== 'https' || isset($url['port']) || isset($url['user'])) {
            $fail('通知の届け先が正しくありません。');
        }
    }
}
