<?php

namespace App\Http\Controllers;

use App\Models\Blog;
use App\Models\Comment;
use App\Models\DopaTalk;
use App\Models\Report;
use App\Models\User;
use App\Notifications\ReportReceived;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    private const MODELS = [
        'blog' => Blog::class,
        'comment' => Comment::class,
        'user' => User::class,
        'dopa_talk' => DopaTalk::class,
    ];

    public function store(Request $request)
    {
        $validated = $request->validate([
            'target_type' => ['required', Rule::in(array_keys(self::MODELS))],
            'target_id' => ['required', 'integer'],
            'reason' => ['required', Rule::in(Report::REASONS)],
            'detail' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $request->user();
        $target = $this->describe($validated['target_type'], $validated['target_id']);

        abort_if($target['target_user_id'] === $user->id, 422, '自分のものは通報できません。');

        // 同じものをもう一度通報したときは、前の通報を新しい内容にして、未対応に戻す
        $report = Report::updateOrCreate(
            [
                'reporter_id' => $user->id,
                'target_type' => $validated['target_type'],
                'target_id' => $validated['target_id'],
            ],
            [
                'reason' => $validated['reason'],
                'detail' => $validated['detail'] ?? null,
                'handled_at' => null,
                ...$target,
            ],
        );

        if ($report->wasRecentlyCreated) {
            Notification::send(User::where('role', 'admin')->get(), new ReportReceived);
        }

        return response()->json(['message' => '通報を受け付けました。'], 201);
    }

    /** 通報の一覧（管理者だけ） */
    public function index(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);

        $handled = $request->boolean('handled');

        $page = Report::query()
            ->when($handled, fn ($query) => $query->whereNotNull('handled_at'), fn ($query) => $query->whereNull('handled_at'))
            ->with(['reporter:id,name', 'targetUser:id,name'])
            ->latest('updated_at')
            ->paginate(20);

        // もう消されている投稿には、画面で削除ボタンを出さない
        $existing = $page->getCollection()
            ->groupBy('target_type')
            ->map(fn ($reports, $type) => self::MODELS[$type]::whereKey($reports->pluck('target_id'))->pluck('id')->all());

        return $page->through(fn (Report $report) => [
            ...$report->toArray(),
            'target_exists' => in_array($report->target_id, $existing[$report->target_type], true),
        ]);
    }

    /** 対応済みにする・未対応に戻す（管理者だけ） */
    public function update(Request $request, Report $report)
    {
        abort_unless($request->user()->isAdmin(), 403);

        $validated = $request->validate(['handled' => ['required', 'boolean']]);

        $report->timestamps = false;
        $report->update(['handled_at' => $validated['handled'] ? now() : null]);

        return response()->noContent();
    }

    /** 通報されたものの、書いた人・内容の控え・ページの場所 */
    private function describe(string $type, int $id): array
    {
        return match ($type) {
            'blog' => $this->describeBlog(Blog::published()->findOrFail($id)),
            'comment' => $this->describeComment(Comment::findOrFail($id)),
            'user' => $this->describeUser(User::findOrFail($id)),
            'dopa_talk' => $this->describeTalk(DopaTalk::visible()->findOrFail($id)),
        };
    }

    private function describeBlog(Blog $blog): array
    {
        $text = html_entity_decode(strip_tags($blog->content), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return [
            'target_user_id' => $blog->user_id,
            'snapshot' => $blog->title . "\n" . Str::limit(trim($text), 1000),
            'url' => "/blogs/{$blog->id}",
        ];
    }

    private function describeComment(Comment $comment): array
    {
        return [
            'target_user_id' => $comment->user_id,
            'snapshot' => Str::limit($comment->content, 2000),
            'url' => "/blogs/{$comment->blog_id}",
        ];
    }

    private function describeUser(User $user): array
    {
        return [
            'target_user_id' => $user->id,
            'snapshot' => trim("{$user->name}\n{$user->bio}"),
            'url' => "/users/{$user->id}",
        ];
    }

    private function describeTalk(DopaTalk $talk): array
    {
        return [
            // AIが作ったもので、書いた人はいない
            'target_user_id' => null,
            'snapshot' => collect($talk->messages)->pluck('text')->push("結論：{$talk->conclusion}")->implode("\n"),
            'url' => "/dopa-talks/{$talk->id}",
        ];
    }
}
