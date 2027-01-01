<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlaylistTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_can_list_only_users_with_playlists(): void
    {
        $spotify = 'https://open.spotify.com/playlist/abc123';
        $apple = 'https://music.apple.com/jp/playlist/pl.u-abc';

        $both = User::factory()->create(['social_links' => ['spotify' => $spotify, 'apple_music' => $apple, 'x' => 'https://x.com/secret']]);
        $soundcloud = 'https://soundcloud.com/dopa/sets/mix';
        $one = User::factory()->create(['social_links' => ['apple_music' => $apple]]);
        $cloud = User::factory()->create(['social_links' => ['soundcloud' => $soundcloud]]);
        User::factory()->create(['social_links' => ['x' => 'https://x.com/a']]);
        User::factory()->create(['social_links' => ['spotify' => null]]);
        User::factory()->create(['social_links' => []]);
        User::factory()->create();

        $this->getJson('/api/playlists')->assertOk()->assertExactJson([
            ['id' => $cloud->id, 'name' => $cloud->name, 'icon' => null, 'links' => ['soundcloud' => $soundcloud]],
            ['id' => $one->id, 'name' => $one->name, 'icon' => null, 'links' => ['apple_music' => $apple]],
            ['id' => $both->id, 'name' => $both->name, 'icon' => null, 'links' => ['spotify' => $spotify, 'apple_music' => $apple]],
        ]);
    }

    public function test_list_is_empty_when_nobody_has_a_playlist(): void
    {
        User::factory()->create();

        $this->getJson('/api/playlists')->assertOk()->assertExactJson([]);
    }
}
