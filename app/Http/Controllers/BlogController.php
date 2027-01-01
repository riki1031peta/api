<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Blog;
use Intervention\Image\Laravel\Facades\Image;
use App\Models\User;
use App\Services\LineMessageService;
use App\Services\BlogSlideService;
use App\Services\GeminiService;
use App\Services\DopaService;
use Illuminate\Support\Facades\Log;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Http\Request;

class BlogController extends Controller
{
    use AuthorizesRequests;

    /** 一覧に必要な項目 */
    private const LIGHT_COLUMNS = ['id', 'user_id', 'category_id', 'title', 'author', 'thumbnail', 'views', 'published_at'];

    private const EXCERPT_LENGTH = 100;

    /**
     * ブログ作成
     */
    public function store(
        Request $request,  
        LineMessageService $lineMessageService,
        GeminiService $geminiService,
        BlogSlideService $slideService,
        DopaService $dopaService,
    )
    {
        \Log::info('BLOG STORE', [
            'user_id' => $request->user()?->id,
            'all' => $request->except('thumbnail'),
            'has_thumbnail' => $request->hasFile('thumbnail'),
            'thumbnail' => $request->file('thumbnail')?->getClientOriginalName(),
        ]);
    
        $isDraft = $request->boolean('draft');

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => [$isDraft ? 'nullable' : 'required', 'string'],
            'draft' => ['nullable', 'boolean'],
            'author' => ['nullable', 'string', 'max:100'],
            'thumbnail' => [
                'nullable',
                'mimetypes:image/jpeg,image/png,image/webp,image/heic,image/heif',
                'max:5120',
            ],
            'category' => 'nullable|string|max:50',
            'seriousness' => 'nullable|integer|min:1|max:5',
            'category_id' => 'nullable|exists:categories,id',
        ]);

        \Log::info('BLOG STORE VALIDATE OK');
    
        $thumbnailPath = null;
    
        if ($request->hasFile('thumbnail')) {
            \Log::info('BLOG STORE IMAGE START');
            $filename = Str::uuid() . '.webp';
            $path = 'blogs/' . $filename;
            $image = Image::decode($request->file('thumbnail'));
            \Log::info('BLOG STORE IMAGE DECODE OK');
            $encoded = $image->encodeUsingFileExtension(
                'webp',
                quality: 80
            );
            \Log::info('BLOG STORE IMAGE ENCODE OK');
            Storage::disk('public')->put($path, $encoded);
            \Log::info('BLOG STORE IMAGE SAVE OK', [
                'path' => $path,
            ]);
        
            $thumbnailPath = $path;
        }
    
        $user = $request->user();

        \Log::info('BLOG STORE BEFORE CREATE', [
            'user_id' => $user?->id,
        ]);

        $blog = $user->blogs()->create([
            'title' => $validated['title'],
            'content' => $validated['content'] ?? '',
            'author' => $validated['author'] ?? null,
            'thumbnail' => $thumbnailPath,
            'category_id' => $validated['category_id'] ?? null,
            'seriousness' => $validated['seriousness'] ?? null,
            'published_at' => $isDraft ? null : now(),
        ]);

        \Log::info('BLOG STORE CREATE OK', [
            'blog_id' => $blog->id,
        ]);

        if (!$isDraft) {
            $this->announce($blog, $user, $lineMessageService, $geminiService, $dopaService);
            $slideService->generateLater($blog);
        }

        return response()->json($blog, 201);
    }

    /**
     * 公開時の処理（LINE通知・AIコメント・ドパの経験値）。
     * 下書き保存では呼ばず、公開したときに1回だけ呼ぶ。
     */
    private function announce(
        Blog $blog,
        User $user,
        LineMessageService $lineMessageService,
        GeminiService $geminiService,
        DopaService $dopaService,
    ): void
    {
        $users = User::whereNotNull('line_user_id')
            ->where('id', '!=', $user->id)
            ->whereDoesntHave('blockedUsers', fn ($query) => $query->whereKey($user->id))
            ->whereDoesntHave('blockers', fn ($query) => $query->whereKey($user->id))
            ->get();

        foreach ($users as $targetUser) {
            $lineMessageService->send(
                $targetUser->line_user_id,
                "{$user->name}さんがブログを投稿しました！\n"
                . "「{$blog->title}」\n\n"
                . "https://dopa-log.com/blogs/{$blog->id}"
            );
        }

        $blog->load('category');

        try {
            $aiComment = $geminiService->commentOnBlog($blog);

            $aiUser = User::where('email', 'ai@dopa-log.com')->first();

            if ($aiUser && $aiComment) {
                $blog->comments()->create([
                    'user_id' => $aiUser->id,
                    'content' => $aiComment,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('AIコメント生成失敗', [
                'blog_id' => $blog->id,
                'error' => $e->getMessage(),
            ]);
        }

        $dopa = $dopaService->getOrCreate($user);

        $dopaService->reward(
            $dopa,
            'blog_created',
            $blog
        );
    }

    /**
     * 自分の下書き一覧
     */
    public function drafts(Request $request)
    {
        return $request->user()
            ->blogs()
            ->whereNull('published_at')
            ->with('category')
            ->latest('updated_at')
            ->get();
    }

    public function index(Request $request)
    {
        $query = Blog::published()->with(['user', 'category']);

        if ($request->filled('q')) {
            $keyword = $request->input('q');
    
            $query->where(function ($q) use ($keyword) {
                $q->where('title', 'like', "%{$keyword}%")
                  ->orWhere('content', 'like', "%{$keyword}%");
            });
        }
    
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->input('category_id'));
        }

        // 一覧に並べるだけの画面には、本文を付けずに返す（excerptは、本文の冒頭だけ付ける）
        $view = $request->query('view');

        if (in_array($view, ['light', 'excerpt'], true)) {
            return $query
                ->setEagerLoads([])
                ->with(['user:id,name', 'category:id,name,color'])
                ->latest('published_at')
                ->get([...self::LIGHT_COLUMNS, ...($view === 'excerpt' ? ['content'] : [])])
                ->map(fn (Blog $blog) => [
                    ...$blog->only(self::LIGHT_COLUMNS),
                    'user' => $blog->user?->only(['id', 'name']),
                    'category' => $blog->getRelationValue('category')?->only(['id', 'name', 'color']),
                    ...($view === 'excerpt' ? ['excerpt' => mb_substr($blog->plainText(), 0, self::EXCERPT_LENGTH)] : []),
                ]);
        }

        return $query->latest('published_at')->get();
    }

    /**
     * 公開している記事の本文（文章だけ）。一覧の画面で、本文まで検索するときに読み込む
     */
    public function texts()
    {
        return Blog::published()
            ->get(['id', 'content'])
            ->map(fn (Blog $blog) => ['id' => $blog->id, 'text' => $blog->plainText()]);
    }

    /**
     * ブログ詳細
     */
    public function show(Request $request, Blog $blog)
    {
        if (!$blog->isDraft()) {
            $blog->addView();
        }
    
        $blog->refresh();
        $blog->load(['user', 'category']);
        $blog->loadCount('favorites');
    
        $isFavorited = false;
    
        if ($request->user()) {
            $isFavorited = $blog->favorites()
                ->where('user_id', $request->user()->id)
                ->exists();
        }
    
        return response()->json([
            ...$blog->toArray(),
            'favorites_count' => $blog->favorites_count,
            'is_favorited' => $isFavorited,
        ]);
    }

    /**
     * ブログ更新
     */
    public function update(
        Request $request,
        Blog $blog,
        LineMessageService $lineMessageService,
        GeminiService $geminiService,
        BlogSlideService $slideService,
        DopaService $dopaService,
    )
    {
        $this->authorize('update', $blog);

        // draft=0 が明示されたときだけ公開する。公開済みの記事は下書きに戻さない
        $isPublishing = $blog->isDraft()
            && $request->has('draft')
            && !$request->boolean('draft');
        $isDraft = $blog->isDraft() && !$isPublishing;

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => [$isDraft ? 'nullable' : 'required', 'string'],
            'draft' => ['nullable', 'boolean'],
            'author' => ['nullable', 'string', 'max:100'],
            // 'thumbnail' => [
            //     'nullable',
            //     'mimes:jpeg,png,jpg,webp,heic,heif',
            //     'max:5120',
            // ],
            'thumbnail' => [
                'nullable',
                'mimetypes:image/jpeg,image/png,image/webp,image/heic,image/heif',
                'max:5120',
            ],
            'category' => 'nullable|string|max:50',
            'seriousness' => 'nullable|integer|min:1|max:5',
            'category_id' => 'nullable|exists:categories,id',
        ]);

        if ($request->hasFile('thumbnail')) {
            $filename = Str::uuid() . '.webp';
            $path = 'blogs/' . $filename;
            $image = Image::decode($request->file('thumbnail'));

            $encoded = $image->encodeUsingFileExtension(
                'webp',
                quality: 80
            );
            Storage::disk('public')->put($path, $encoded);
            if ($blog->thumbnail) {
                Storage::disk('public')->delete($blog->thumbnail);
            }
            $validated['thumbnail'] = $path;
        }
    

        unset($validated['draft']);
        $validated['content'] ??= '';

        if ($isPublishing) {
            $validated['published_at'] = now();
        }

        $blog->update($validated);

        if ($isPublishing) {
            $this->announce($blog, $request->user(), $lineMessageService, $geminiService, $dopaService);
        }

        // 公開したときと、公開中の記事の題名や本文を直したとき
        if (! $blog->isDraft() && ($isPublishing || $blog->wasChanged(['title', 'content']))) {
            $slideService->generateLater($blog);
        }

        return response()->json($blog);
    }

    /**
     * ブログ削除
     */
    public function destroy(Blog $blog)
    {
        $this->authorize('delete', $blog);

        if ($blog->thumbnail) {
            Storage::disk('public')->delete($blog->thumbnail);
        }

        $video = $blog->reelRequest?->video_path;

        $blog->delete();

        if ($video) {
            Storage::disk('public')->delete($video);
        }

        return response()->json([
            'message' => '記事を削除しました。'
        ], 200);
    }
}