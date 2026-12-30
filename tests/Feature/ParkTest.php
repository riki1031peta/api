<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ParkTest extends TestCase
{
    use RefreshDatabase;

    private function writer(array $attributes = [], bool $published = true): User
    {
        $user = User::factory()->create($attributes);
        $user->dopa()->create(['name' => '秘密のドパ名', 'level' => 5, 'stage' => '1', 'type' => 'normal', 'experience' => 1700]);
        $user->blogs()->create(['title' => '記事', 'content' => 'a', 'published_at' => $published ? now() : null]);

        return $user;
    }

    public function test_only_participating_writers_are_listed(): void
    {
        $user = $this->writer();
        $user->blogs()->create(['title' => '秘密の下書き', 'content' => 'b']);
        $this->writer(['allow_dopa_talks' => false]);
        $this->writer([], false);
        User::factory()->create();

        $response = $this->getJson('/api/park/dopas')->assertOk()->assertExactJson([[
            'id' => $user->id,
            'name' => $user->name,
            'stage' => '1',
            'type' => 'normal',
            'blogs' => [['id' => $user->blogs()->published()->value('id'), 'title' => '記事']],
        ]]);

        $this->assertStringNotContainsString('秘密', json_encode($response->json(), JSON_UNESCAPED_UNICODE));
    }

    public function test_each_writer_has_at_most_five_latest_blogs(): void
    {
        foreach ([$this->writer(), $this->writer()] as $user) {
            foreach (range(1, 7) as $i) {
                $user->blogs()->create(['title' => "新しい{$i}", 'content' => 'a', 'published_at' => now()->addMinutes($i)]);
            }
        }

        foreach ($this->getJson('/api/park/dopas')->assertOk()->assertJsonCount(2)->json() as $dopa) {
            $this->assertSame(['新しい7', '新しい6', '新しい5', '新しい4', '新しい3'], array_column($dopa['blogs'], 'title'));
        }
    }
}
