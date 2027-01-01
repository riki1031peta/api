<?php

namespace App\Services;

use App\Exceptions\DopaTalkUnavailable;
use App\Models\Blog;
use App\Models\DopaChatMessage;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** 飼い主の記事を読んで育ったドパと、飼い主とのおしゃべり */
class DopaChatService
{
    public const MAX_LENGTH = 300;
    public const DAILY_LIMIT_PER_USER = 20;

    /** 1人分として残しておくやりとりの数 */
    private const KEEP = 100;
    /** 話の流れとしてAIに渡す、直前のやりとりの数 */
    private const HISTORY = 10;
    /** ドパが覚えている記事の数 */
    private const MEMORY = 30;
    /** そのうち、中身までくわしく思い出す記事の数 */
    private const DETAILED = 4;

    private const CARE_WORDS = '/死にた|しにたい|消えたい|消えてしまいたい|自殺|自傷|リスカ|リストカット|生きるのがつら|生きるのが辛|生きてたくない|生きていたくない/u';

    public function __construct(
        private DopaService $dopaService,
        private GeminiService $gemini,
    ) {}

    public function overview(User $user): array
    {
        $dopa = $this->dopaService->getOrCreate($user);

        return [
            'dopa' => [
                ...$dopa->only(['name', 'level', 'stage', 'type']),
                'stage_name' => $this->dopaService->stageName($dopa->stage),
            ],
            'read_blogs' => $user->blogs()->published()->count(),
            'messages' => $this->messages($user)->with('blog')->latest('id')->limit(self::KEEP)->get()
                ->reverse()->values()->map(fn ($message) => $this->toArray($message)),
            'daily_limit' => self::DAILY_LIMIT_PER_USER,
            'remaining' => $this->remaining($user),
        ];
    }

    /** @return array{messages: list<array>, remaining: int} */
    public function send(User $user, string $text): array
    {
        // 連打や複数タブで、同時にAIを呼ばないようにする
        $lock = Cache::lock("dopa-chat:{$user->id}", 90);

        if (!$lock->get()) {
            throw new DopaTalkUnavailable('いま考え中です。少し待ってください。', 429);
        }

        try {
            return $this->reply($user, $text);
        } finally {
            $lock->release();
        }
    }

    public function forget(User $user): void
    {
        $this->messages($user)->delete();
    }

    private function reply(User $user, string $text): array
    {
        $needsCare = preg_match(self::CARE_WORDS, $text) === 1;

        try {
            $answer = $this->ask($user, $text);
        } catch (DopaTalkUnavailable $e) {
            // つらい気持ちを打ち明けた人を、回数切れやエラーの文で追い返さない
            if (!$needsCare) {
                throw $e;
            }
            $answer = [
                'reply' => '話してくれてありがとう。ひとりで抱えなくていいよ。いまは、下の相談先で人に話を聞いてもらってほしいな。',
                'blog_id' => null,
                'care' => true,
            ];
        }

        // ドパが返事をできたときだけ、両方まとめて残す
        $saved = DB::transaction(fn () => [
            DopaChatMessage::create(['user_id' => $user->id, 'from_dopa' => false, 'content' => $text]),
            DopaChatMessage::create([
                'user_id' => $user->id,
                'from_dopa' => true,
                'content' => $answer['reply'],
                'blog_id' => $answer['blog_id'],
                'care' => $needsCare || $answer['care'],
            ]),
        ]);

        $this->dropOldMessages($user);

        return [
            'messages' => array_map(fn ($message) => $this->toArray($message), $saved),
            'remaining' => $this->remaining($user),
        ];
    }

    private function ask(User $user, string $text): array
    {
        if ($this->remaining($user) <= 0) {
            throw new DopaTalkUnavailable('今日はもう' . self::DAILY_LIMIT_PER_USER . '回話しました。また明日!', 429);
        }
        if ((int) Cache::get($this->key('all'), 0) >= config('services.gemini.dopa_chat_daily_limit')) {
            throw new DopaTalkUnavailable('今日はドパたちが話し疲れました。また明日!', 429);
        }

        $dopa = $this->dopaService->getOrCreate($user);
        $history = $this->messages($user)->latest('id')->limit(self::HISTORY)->get()->reverse()->values();
        $blogs = $user->blogs()->published()->latest('published_at')->limit(self::MEMORY)->get();

        // AIを呼んだ時点で費用がかかるので、サイト全体の回数は失敗しても戻さない
        $this->count('all');

        try {
            $answer = $this->gemini->dopaChat(
                $dopa,
                $this->recall($blogs, $history->where('from_dopa', false)->pluck('content')->take(-2)->push($text)->implode(' ')),
                $history->map(fn ($message) => ['from_dopa' => $message->from_dopa, 'text' => $message->content])->all(),
                $text,
            );
        } catch (\Throwable $e) {
            Log::warning('ドパとの会話の生成に失敗', ['error' => $e->getMessage()]);

            throw new DopaTalkUnavailable('ドパがうまく返事できませんでした。もう一度話しかけてみてください。', 502);
        }

        $this->count("user:{$user->id}");

        return [
            ...$answer,
            'blog_id' => $blogs->contains('id', $answer['blog_id']) ? $answer['blog_id'] : null,
        ];
    }

    /**
     * 飼い主の記事を、AIに渡す形にする。
     * 話の内容に近い記事と、いちばん新しい記事だけは、くわしく渡す。
     *
     * @param  Collection<int, Blog>  $blogs  新しい順
     */
    private function recall(Collection $blogs, string $talk): array
    {
        $talkParts = $this->parts($talk);
        $texts = $blogs->mapWithKeys(fn ($blog) => [$blog->id => $this->plainText($blog)]);

        $detailed = $blogs
            ->map(fn ($blog) => [
                'id' => $blog->id,
                // 題名に合う言葉は、本文より重く見る
                'score' => count(array_intersect_key($talkParts, $this->parts($texts[$blog->id])))
                    + 3 * count(array_intersect_key($talkParts, $this->parts($blog->title))),
            ])
            ->where('score', '>', 0)
            ->sortByDesc('score')
            ->take(self::DETAILED - 1)
            ->pluck('id')
            ->push($blogs->first()?->id);

        return $blogs->map(fn ($blog) => [
            'id' => $blog->id,
            'タイトル' => $blog->title,
            '公開日' => $blog->published_at->timezone('Asia/Tokyo')->format('Y-m-d'),
            '本文' => mb_substr($texts[$blog->id], 0, $detailed->contains($blog->id) ? 2000 : 150),
        ])->all();
    }

    private function plainText(Blog $blog): string
    {
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $blog->content ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * 文章を2文字ずつに分ける。どの文にも出てくる、ひらがなだけの部分は使わない。
     *
     * @return array<string, true>
     */
    private function parts(string $text): array
    {
        $letters = mb_str_split(mb_strtolower(mb_convert_kana($text, 'asKV')));
        $parts = [];

        for ($i = 0; $i < count($letters) - 1; $i++) {
            $part = $letters[$i] . $letters[$i + 1];
            if (preg_match('/^[\p{L}\p{N}ー]{2}$/u', $part) && !preg_match('/^\p{Hiragana}{2}$/u', $part)) {
                $parts[$part] = true;
            }
        }

        return $parts;
    }

    private function messages(User $user)
    {
        return DopaChatMessage::where('user_id', $user->id);
    }

    private function dropOldMessages(User $user): void
    {
        $oldest = $this->messages($user)->latest('id')->skip(self::KEEP - 1)->value('id');

        if ($oldest) {
            $this->messages($user)->where('id', '<', $oldest)->delete();
        }
    }

    private function remaining(User $user): int
    {
        return max(0, self::DAILY_LIMIT_PER_USER - (int) Cache::get($this->key("user:{$user->id}"), 0));
    }

    /** 会話を消しても回数が戻らないように、やりとりとは別に数える */
    private function count(string $name): void
    {
        Cache::add($this->key($name), 0, now()->addDays(2));
        Cache::increment($this->key($name));
    }

    /** 日付の区切りは日本時間 */
    private function key(string $name): string
    {
        return 'dopa-chat-count:' . Carbon::now('Asia/Tokyo')->toDateString() . ":{$name}";
    }

    private function toArray(DopaChatMessage $message): array
    {
        $blog = $message->blog;

        return [
            'id' => $message->id,
            'from_dopa' => $message->from_dopa,
            'text' => $message->content,
            'care' => (bool) $message->care,
            // あとで下書きに戻した記事は出さない
            'blog' => $blog && !$blog->isDraft() ? $blog->only(['id', 'title']) : null,
            'created_at' => $message->created_at,
        ];
    }
}
