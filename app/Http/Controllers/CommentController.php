<?php

namespace App\Http\Controllers;

use App\Models\Blog;
use Illuminate\Http\Request;
use App\Notifications\BlogCommented;
use App\Services\LineMessageService;
use App\Models\Comment;
use App\Notifications\CommentReplied;
use App\Services\DopaService;
use App\Services\MentionService;

class CommentController extends Controller
{
    // 返信先は、名前を出すのに要るものだけ返す
    private const REPLY_TO = ['replyTo:id,user_id', 'replyTo.user:id,name'];

    public function index(Blog $blog)
    {
        $comments = $blog->comments()
            ->whereNull('parent_id')
            ->with([
                'user',
                'mentions',
                'replies.user',
                'replies.mentions',
                ...self::REPLY_TO,
                ...array_map(fn ($relation) => "replies.{$relation}", self::REPLY_TO),
            ])
            ->latest()
            ->get();

        return response()->json($comments);
    }

    public function store(
        Request $request,
        Blog $blog,
        LineMessageService $lineMessageService,
        DopaService $dopaService,
        MentionService $mentionService,
    )
    {
        $validated = $request->validate([
            'content' => ['required', 'string'],
            'parent_id' => [
                'nullable',
                'integer',
                'exists:comments,id',
            ],
            // 「@名前」で呼んだ人
            'mentions' => ['nullable', 'array', 'max:'.MentionService::MAX_PER_COMMENT],
            'mentions.*' => ['integer'],
        ]);

        $user = $request->user();
        $parent = null;

        if (!empty($validated['parent_id'])) {
            $parent = Comment::where('id', $validated['parent_id'])
                ->where('blog_id', $blog->id)
                ->firstOrFail();
        }

        // どちらがブロックしているかは伝えない
        abort_if(
            $user->hasBlockWith($blog->user) || $user->hasBlockWith($parent?->user)
                || $user->hasBlockWith($parent?->parent?->user),
            403,
            'この相手にはコメントできません。'
        );

        $comment = $user->comments()->create([
            'blog_id' => $blog->id,
            // 返信への返信も、同じ会話の中に並べる
            'parent_id' => $parent?->parent_id ?? $parent?->id,
            'reply_to_id' => $parent?->parent_id ? $parent->id : null,
            'content' => $validated['content'],
        ]);

        $mentionService->attach($comment, $user, $validated['mentions'] ?? []);

        $comment->load(['user', 'mentions', ...self::REPLY_TO]);
        $owner = $blog->user;

        if ($parent) {
            $targetUser = $parent->user;
            if ($targetUser && $targetUser->id !== $user->id) {
                $targetUser->notify(
                    new CommentReplied(
                        $blog,
                        $user,
                        $comment
                    )
                );
    
                $lineMessageService->send(
                    $targetUser->line_user_id,
                    "{$user->name}さんがあなたのコメントに返信しました！\n\n"
                    . "「{$comment->content}」\n\n"
                    . "https://dopa-log.com/blogs/{$blog->id}"
                );
            }
        } else {
            $owner = $blog->user;
    
            if ($owner && $owner->id !== $user->id) {
                $owner->notify(
                    new BlogCommented(
                        $blog,
                        $user,
                        $comment
                    )
                );
    
                $lineMessageService->send(
                    $owner->line_user_id,
                    "{$user->name}さんがあなたの記事「{$blog->title}」にコメントしました！\n\n"
                    . "「{$comment->content}」\n\n"
                    . "https://dopa-log.com/blogs/{$blog->id}"
                );
            }
        }

        // 返信やコメントの通知が届く人には、重ねて知らせない
        $mentionService->notify($comment, $blog, $user, [$parent ? $parent->user_id : $blog->user_id]);

        $dopa = $dopaService->getOrCreate($request->user());

        $dopaService->reward(
            $dopa,
            'comment_created',
            $comment
        );

        return response()->json($comment, 201);
    }

    public function destroy(Request $request, Comment $comment)
    {
        if (
            $request->user()->id !== $comment->user_id &&
            !$request->user()->isAdmin()
        ) {
            abort(403);
        }

        $comment->delete();

        return response()->json([
            'message' => 'コメントを削除しました。',
        ]);
    }
}