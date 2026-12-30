<?php

namespace App\Services;

use App\Exceptions\DopaTalkUnavailable;
use App\Models\Blog;
use App\Models\DopaTalk;
use App\Models\User;
use App\Notifications\DopaTalked;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class DopaTalkService
{
    private const DAILY_LIMIT_PER_USER = 3;

    /** ネタの候補にする最近の記事数 */
    private const TOPIC_CANDIDATES = 10;

    public function __construct(
        private DopaService $dopaService,
        private GeminiService $gemini,
    ) {}

    public function start(User $starter, User $partner): DopaTalk
    {
        // 連打や複数タブで、同時にAIを呼ばないようにする
        $lock = Cache::lock("dopa-talk:{$starter->id}", 90);

        if (!$lock->get()) {
            throw new DopaTalkUnavailable('いま別の会話を作っています。少し待ってください。', 429);
        }

        try {
            return $this->create($starter, $partner);
        } finally {
            $lock->release();
        }
    }

    private function create(User $starter, User $partner): DopaTalk
    {
        $starterBlog = $this->pickTopic($starter);
        $partnerBlog = $this->pickTopic($partner);

        $this->ensureCanTalk($starter, $partner, $starterBlog, $partnerBlog);
        $this->ensureWithinLimits($starter, $partner);

        $starterDopa = $this->dopaService->getOrCreate($starter);
        $partnerDopa = $this->dopaService->getOrCreate($partner);

        try {
            $talk = $this->gemini->dopaTalk(
                ['stage' => $starterDopa->stage, 'blog' => $starterBlog],
                ['stage' => $partnerDopa->stage, 'blog' => $partnerBlog],
            );
        } catch (\Throwable $e) {
            Log::warning('ドパの会話の生成に失敗', ['error' => $e->getMessage()]);

            throw new DopaTalkUnavailable('ドパたちの会話がまとまりませんでした。時間をおいて試してください。', 502);
        }

        $dopaTalk = DopaTalk::create([
            'starter_id' => $starter->id,
            'partner_id' => $partner->id,
            'starter_stage' => $starterDopa->stage,
            'starter_type' => $starterDopa->type,
            'partner_stage' => $partnerDopa->stage,
            'partner_type' => $partnerDopa->type,
            'starter_blog_id' => $starterBlog->id,
            'partner_blog_id' => $partnerBlog->id,
            'messages' => $talk['messages'],
            'conclusion' => $talk['conclusion'],
        ]);

        $partner->notify(new DopaTalked($dopaTalk, $starter));

        return $dopaTalk;
    }

    private function pickTopic(User $user): ?Blog
    {
        return $user->blogs()
            ->published()
            ->latest('published_at')
            ->limit(self::TOPIC_CANDIDATES)
            ->get()
            ->shuffle()
            ->first();
    }

    private function ensureCanTalk(User $starter, User $partner, ?Blog $starterBlog, ?Blog $partnerBlog): void
    {
        $reason = match (true) {
            $starter->id === $partner->id => '自分のドパとは話せません。',
            !$starter->allow_dopa_talks => 'マイページで「ドパの会話に参加する」をオンにしてください。',
            // ブロックされていることが分からないように、参加していない人と同じ理由を返す
            !$partner->allow_dopa_talks || $starter->hasBlockWith($partner) => 'このドパは会話に参加していません。',
            !$starterBlog => '記事を1本公開すると、ドパが話せるようになります。',
            !$partnerBlog => '相手がまだ記事を公開していないので、話のネタがありません。',
            default => null,
        };

        if ($reason) {
            throw new DopaTalkUnavailable($reason);
        }
    }

    private function ensureWithinLimits(User $starter, User $partner): void
    {
        // 日付の区切りは日本時間。削除した会話も数える
        $today = Carbon::today('Asia/Tokyo')->setTimezone(config('app.timezone'));
        $talks = fn () => DopaTalk::withTrashed()->where('created_at', '>=', $today);

        $reason = match (true) {
            $talks()->involving($starter)->involving($partner)->exists()
                => 'この2匹は今日もう話しました。また明日!',
            $talks()->where('starter_id', $starter->id)->count() >= self::DAILY_LIMIT_PER_USER
                => '今日はもう' . self::DAILY_LIMIT_PER_USER . '回話しました。また明日!',
            $talks()->count() >= config('services.gemini.dopa_talk_daily_limit')
                => '今日はドパたちが話し疲れました。また明日!',
            default => null,
        };

        if ($reason) {
            throw new DopaTalkUnavailable($reason, 429);
        }
    }
}
