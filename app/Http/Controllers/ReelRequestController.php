<?php

namespace App\Http\Controllers;

use App\Models\Blog;
use App\Models\BlogSlide;
use App\Models\ReelRequest;
use App\Models\User;
use App\Notifications\ReelRequestReceived;
use App\Notifications\ReelRequestUpdated;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ReelRequestController extends Controller
{
    use AuthorizesRequests;

    /** 動画の大きさの上限（KB） */
    private const MAX_VIDEO_KB = 30720;

    /** この記事の申請のようす（書いた人と管理者だけ） */
    public function show(Blog $blog)
    {
        $this->authorize('update', $blog);

        return response()->json(['request' => $this->forAuthor($blog->reelRequest)]);
    }

    /** 動画化を申請する。見送りや対応済のあとは、もう一度申請できる */
    public function store(Request $request, Blog $blog)
    {
        $this->authorize('update', $blog);
        abort_if($blog->isDraft(), 422, '公開してから申請できます。');

        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        $reel = ReelRequest::firstOrNew(['blog_id' => $blog->id]);
        abort_if($reel->exists && in_array($reel->status, ['pending', 'working'], true), 409, 'もう申請しています。');

        $reel->fill([
            'status' => 'pending',
            'note' => $validated['note'] ?? null,
            'requested_at' => now(),
        ])->save();

        Notification::send(
            User::where('role', 'admin')->whereKeyNot($request->user()->id)->get(),
            new ReelRequestReceived($blog),
        );

        return response()->json(['request' => $this->forAuthor($reel)], 201);
    }

    /** 申請を取り消す（作り始める前だけ） */
    public function destroy(Blog $blog)
    {
        $this->authorize('update', $blog);

        $reel = $blog->reelRequest;
        abort_if($reel?->status !== 'pending', 409, '作り始めているため、取り消せません。');

        // 前に作った動画がリールに出ているときは、その状態に戻す
        if ($reel->video_published_at) {
            $reel->update(['status' => 'done', 'note' => null]);
        } else {
            $reel->delete();

            if ($reel->video_path) {
                Storage::disk('public')->delete($reel->video_path);
            }
        }

        return response()->json(['request' => $this->forAuthor($reel->exists ? $reel : null)]);
    }

    /** 申請の一覧（管理者だけ） */
    public function index(Request $request)
    {
        $this->adminOnly($request);

        $validated = $request->validate(['status' => ['required', Rule::in(ReelRequest::STATUSES)]]);
        // これから作るものは古い順、終わったものは新しい順
        $isOpen = in_array($validated['status'], ['pending', 'working'], true);

        $page = ReelRequest::where('status', $validated['status'])
            ->with(['blog.user:id,name', 'blog.category:id,name'])
            ->orderBy($isOpen ? 'requested_at' : 'updated_at', $isOpen ? 'asc' : 'desc')
            ->orderBy('id')
            ->paginate(20);

        return response()->json([
            ...$page->through(fn (ReelRequest $reel) => $this->forAdmin($reel))->toArray(),
            'counts' => (object) ReelRequest::groupBy('status')->selectRaw('status, count(*) as total')->pluck('total', 'status')->all(),
        ]);
    }

    /** ステータスを変える（管理者だけ） */
    public function update(Request $request, ReelRequest $reelRequest)
    {
        $this->adminOnly($request);

        $validated = $request->validate(['status' => ['required', Rule::in(ReelRequest::STATUSES)]]);
        $changed = $reelRequest->status !== $validated['status'];
        $reelRequest->update($validated);

        if ($changed && $validated['status'] === 'declined') {
            $this->tellAuthor($request, $reelRequest);
        }

        return response()->json($this->forAdmin($reelRequest));
    }

    /** できた動画を入れる（管理者だけ）。まだリールには出さない */
    public function storeVideo(Request $request, ReelRequest $reelRequest)
    {
        $this->adminOnly($request);

        $request->validate([
            'video' => ['required', 'file', 'mimetypes:video/mp4', 'max:'.self::MAX_VIDEO_KB],
        ]);

        $disk = Storage::disk('public');
        $path = $disk->putFileAs('reels', $request->file('video'), Str::uuid().'.mp4');
        abort_if($path === false, 500, '動画を保存できませんでした。');

        $old = $reelRequest->video_path;
        $reelRequest->update([
            'video_path' => $path,
            'video_published_at' => null,
            'content_hash' => BlogSlide::hashOf($reelRequest->blog),
            'status' => 'working',
        ]);

        if ($old) {
            $disk->delete($old);
        }

        return response()->json($this->forAdmin($reelRequest), 201);
    }

    /** 確認した動画を、リールに出す（管理者だけ） */
    public function publish(Request $request, ReelRequest $reelRequest)
    {
        $this->adminOnly($request);
        abort_if(! $reelRequest->video_path, 422, '動画がまだありません。');

        $isNew = ! $reelRequest->video_published_at;
        $reelRequest->update(['status' => 'done', 'video_published_at' => $reelRequest->video_published_at ?? now()]);

        if ($isNew) {
            $this->tellAuthor($request, $reelRequest);
        }

        return response()->json($this->forAdmin($reelRequest));
    }

    /** 動画を消して、リールを文字のスライドに戻す（管理者だけ） */
    public function destroyVideo(Request $request, ReelRequest $reelRequest)
    {
        $this->adminOnly($request);

        $path = $reelRequest->video_path;
        $reelRequest->update([
            'video_path' => null,
            'video_published_at' => null,
            'content_hash' => null,
            'status' => $reelRequest->status === 'done' ? 'working' : $reelRequest->status,
        ]);

        if ($path) {
            Storage::disk('public')->delete($path);
        }

        return response()->json($this->forAdmin($reelRequest));
    }

    private function adminOnly(Request $request): void
    {
        abort_unless($request->user()->isAdmin(), 403);
    }

    private function tellAuthor(Request $request, ReelRequest $reel): void
    {
        $author = $reel->blog->user;

        if ($author && $author->id !== $request->user()->id) {
            $author->notify(new ReelRequestUpdated($reel));
        }
    }

    private function forAuthor(?ReelRequest $reel): ?array
    {
        return $reel ? [
            ...$reel->only(['status', 'note', 'requested_at']),
            'has_video' => $reel->video_published_at !== null,
        ] : null;
    }

    private function forAdmin(ReelRequest $reel): array
    {
        $blog = $reel->blog;

        return [
            ...$reel->only(['id', 'status', 'note', 'requested_at', 'video_path', 'video_published_at']),
            'is_outdated' => $reel->content_hash !== null && $reel->content_hash !== BlogSlide::hashOf($blog),
            'blog' => [
                ...$blog->only(['id', 'title', 'content', 'thumbnail', 'author']),
                // 下書きに戻した記事は、管理者にはページを開けない
                'is_published' => ! $blog->isDraft(),
                'category' => $blog->getRelationValue('category')?->name,
                'user' => $blog->user?->only(['id', 'name']),
            ],
        ];
    }
}
