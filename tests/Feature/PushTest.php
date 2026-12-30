<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

class PushTest extends TestCase
{
    use RefreshDatabase;

    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $keys = VAPID::createVapidKeys();
        config(['services.webpush.public_key' => $keys['publicKey'], 'services.webpush.private_key' => $keys['privateKey']]);
        $this->withoutDefer();
    }

    private function respondWith(int ...$statuses): void
    {
        $stack = HandlerStack::create(new MockHandler(array_map(fn ($status) => new Response($status), $statuses)));
        $stack->push(Middleware::history($this->requests));
        $this->app->instance(PushService::class, new PushService(new Client(['handler' => $stack, 'http_errors' => false])));
    }

    private function device(string $name = 'a', string $host = 'https://fcm.googleapis.com/fcm/send/'): array
    {
        return ['endpoint' => $host.$name, 'keys' => [
            'p256dh' => VAPID::createVapidKeys()['publicKey'],
            'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
        ]];
    }

    private function subscribe(User $user, string $name = 'a'): void
    {
        $this->actingAs($user)->postJson('/api/push/subscriptions', $this->device($name))->assertCreated();
    }

    public function test_comment_is_pushed_to_every_device_of_the_author(): void
    {
        $this->respondWith(201, 201);
        [$author, $reader] = User::factory(2)->create();
        $this->subscribe($author, 'phone');
        $this->subscribe($author, 'pc');
        $this->subscribe($reader, 'other');
        $blog = $author->blogs()->create(['title' => '記事', 'content' => 'a', 'published_at' => now()]);

        $this->actingAs($reader)->postJson("/api/blogs/{$blog->id}/comments", ['content' => 'いいね', 'comment' => 'いいね', 'body' => 'いいね'])->assertSuccessful();

        $this->assertCount(2, $this->requests);
        $this->assertEqualsCanonicalizing(['/fcm/send/phone', '/fcm/send/pc'], array_map(fn ($r) => $r['request']->getUri()->getPath(), $this->requests));
        $request = $this->requests[0]['request'];
        $this->assertSame('aes128gcm', $request->getHeaderLine('Content-Encoding'));
        $this->assertStringStartsWith('vapid t=', $request->getHeaderLine('Authorization'));
    }

    public function test_failure_does_not_break_the_comment_and_expired_devices_are_removed(): void
    {
        $this->respondWith(410, 500);
        [$author, $reader] = User::factory(2)->create();
        $this->subscribe($author, 'gone');
        $this->subscribe($author, 'busy');
        $blog = $author->blogs()->create(['title' => '記事', 'content' => 'a', 'published_at' => now()]);

        $this->actingAs($reader)->postJson("/api/blogs/{$blog->id}/comments", ['content' => 'a', 'comment' => 'a', 'body' => 'a'])->assertSuccessful();

        $this->assertSame(['https://fcm.googleapis.com/fcm/send/busy'], PushSubscription::pluck('endpoint')->all());
        $this->assertSame(1, $author->notifications()->count());
    }

    public function test_only_known_push_services_are_accepted(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['https://web.push.apple.com/', 'https://updates.push.services.mozilla.com/wpush/v2/', 'https://db5.notify.windows.com/w/'] as $host) {
            $this->postJson('/api/push/subscriptions', $this->device('x', $host))->assertCreated();
        }
        foreach (['http://fcm.googleapis.com/', 'https://localhost/', 'https://169.254.169.254/', 'https://evilpush.apple.com.example.com/', 'https://notpush.apple.com.evil/', 'https://xfcm.googleapis.com/', 'https://fcm.googleapis.com:8080/', 'https://a@fcm.googleapis.com/'] as $host) {
            $this->postJson('/api/push/subscriptions', $this->device('x', $host))->assertUnprocessable();
        }
    }

    public function test_device_follows_the_last_user_and_only_the_owner_can_remove_it(): void
    {
        [$first, $second] = User::factory(2)->create();
        $this->subscribe($first);
        $this->subscribe($second);
        $endpoint = ['endpoint' => $this->device()['endpoint']];

        $this->assertSame([$second->id], PushSubscription::pluck('user_id')->all());
        $this->actingAs($first)->deleteJson('/api/push/subscriptions', $endpoint)->assertOk();
        $this->assertSame(1, PushSubscription::count());
        $this->actingAs($second)->deleteJson('/api/push/subscriptions', $endpoint)->assertOk();
        $this->assertSame(0, PushSubscription::count());
    }

    public function test_old_devices_are_dropped_over_the_limit(): void
    {
        $user = User::factory()->create();
        foreach (range(1, 12) as $i) {
            $this->subscribe($user, "d{$i}");
        }

        $this->assertSame(10, PushSubscription::count());
        $this->assertFalse(PushSubscription::where('endpoint', 'like', '%/d1')->exists());
    }

    public function test_test_push_and_missing_settings(): void
    {
        $this->respondWith(201);
        $user = User::factory()->create();
        $this->actingAs($user)->postJson('/api/push/test')->assertStatus(503);
        $this->subscribe($user);
        $this->postJson('/api/push/test')->assertOk()->assertJsonPath('sent', 1);
        $this->getJson('/api/push/key')->assertJsonPath('key', config('services.webpush.public_key'));

        config(['services.webpush.private_key' => null]);
        $this->getJson('/api/push/key')->assertOk()->assertJsonPath('key', null);
        $this->postJson('/api/push/test')->assertStatus(503);
    }

    public function test_guests_cannot_subscribe(): void
    {
        $this->postJson('/api/push/subscriptions', $this->device())->assertUnauthorized();
    }

    public function test_keys_are_written_once(): void
    {
        $directory = sys_get_temp_dir().'/push-keys-'.uniqid();
        mkdir($directory);
        file_put_contents("{$directory}/.env", 'APP_NAME=x');
        $this->app->useEnvironmentPath($directory);
        $this->app->loadEnvironmentFrom('.env');

        $this->artisan('push:keys')->assertSuccessful();
        $first = file_get_contents("{$directory}/.env");
        $this->artisan('push:keys')->assertSuccessful();

        $this->assertMatchesRegularExpression('/^APP_NAME=x\n\nVAPID_PUBLIC_KEY=\S{87}\nVAPID_PRIVATE_KEY=\S{43}\n$/', $first);
        $this->assertSame($first, file_get_contents("{$directory}/.env"));
        unlink("{$directory}/.env");
        rmdir($directory);
    }
}
