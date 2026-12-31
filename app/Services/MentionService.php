<?php

namespace App\Services;

use App\Models\Blog;
use App\Models\Comment;
use App\Models\User;
use App\Notifications\UserMentioned;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;

/** コメントの「@名前」 */
class MentionService
{
    /** 1つのコメントで呼べる人数 */
    public const MAX_PER_COMMENT = 5;

    /** 1人が1時間に送れる、メンションの通知の数。連投で通知を送りつけられないようにする */
    private const MAX_PER_HOUR = 30;

    private const AI_EMAIL = 'ai@dopa-log.com';

    public function __construct(private LineMessageService $line) {}

    /** 名前の候補。その記事を書いた人とコメントした人を先に出す */
    public function candidates(User $user, string $search, Blog $blog): Collection
    {
        $query = $this->callable($user);

        if ($search !== '') {
            // LIKE と違い、% や _ をそのままの文字として探せる
            $query->whereRaw('instr(lower(name), lower(?)) > 0', [$search]);
        }

        $people = $blog->comments()->distinct()->pluck('user_id')->push($blog->user_id)->filter()->unique()->values()->all();

        if ($people) {
            $marks = implode(',', array_fill(0, count($people), '?'));
            $query->orderByRaw("case when id in ({$marks}) then 0 else 1 end", $people);
        }

        if ($search !== '') {
            $query->orderByRaw('instr(lower(name), lower(?))', [$search]);
        }

        return $query->orderBy('name')->orderBy('id')->limit(8)->get(['id', 'name', 'icon']);
    }

    /**
     * 選んだ人のうち、本文に「@名前」が残っている人だけを記録する。
     * ブロック関係の人は、相手に分からないように黙って除く。
     *
     * @param  array<int>  $ids
     */
    public function attach(Comment $comment, User $user, array $ids): void
    {
        $people = $this->callable($user)->whereKey($ids)->get(['id', 'name'])
            ->filter(fn (User $person) => str_contains($comment->content, "@{$person->name}"));

        $comment->mentions()->createMany(
            $people->map(fn (User $person) => ['user_id' => $person->id, 'name' => $person->name])
        );
    }

    /** @param  array<int|null>  $alreadyNotified  コメントや返信の通知が届いている人 */
    public function notify(Comment $comment, Blog $blog, User $user, array $alreadyNotified): void
    {
        // 下書きは、本人のほかは開けない
        if ($blog->isDraft()) {
            return;
        }

        $ids = $comment->mentions()->pluck('user_id')->diff($alreadyNotified);

        foreach (User::findMany($ids) as $person) {
            RateLimiter::attempt("mention:{$user->id}", self::MAX_PER_HOUR, function () use ($person, $comment, $blog, $user) {
                $person->notify(new UserMentioned($blog, $user, $comment));

                // コメントした人を待たせないように、画面に返事をしたあとで送る
                defer(fn () => $this->line->send(
                    $person->line_user_id,
                    "{$user->name}さんがコメントであなたをメンションしました！\n\n"
                    ."「{$comment->content}」\n\n"
                    ."https://dopa-log.com/blogs/{$blog->id}"
                ));
            }, 3600);
        }
    }

    private function callable(User $user): Builder
    {
        return User::query()
            ->whereKeyNot($user->id)
            ->where('email', '!=', self::AI_EMAIL)
            ->whereDoesntHave('blockedUsers', fn ($query) => $query->whereKey($user->id))
            ->whereDoesntHave('blockers', fn ($query) => $query->whereKey($user->id));
    }
}
