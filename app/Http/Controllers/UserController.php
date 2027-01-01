<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\SoundcloudLinkService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    /** プロフィールに載せられるリンクと、許可するURL（nullはhttpsなら自由） */
    private const SOCIAL_LINK_PATTERNS = [
        'x' => '#^https://((www|mobile)\.)?(x|twitter)\.com/#i',
        'instagram' => '#^https://(www\.)?instagram\.com/#i',
        'youtube' => '#^https://(((www|m)\.)?youtube\.com|youtu\.be)/#i',
        'github' => '#^https://(www\.)?github\.com/#i',
        'website' => null,
        // プレイリスト（プロフィールに公式プレーヤーで表示する）
        'spotify' => '~^https://open\.spotify\.com/(intl-[a-z-]+/)?playlist/[A-Za-z0-9]+/?(\?|\z)~',
        'apple_music' => '~^https://music\.apple\.com/[a-z]{2}/playlist/([^/?#]+/)?pl\.[A-Za-z0-9-]+/?(\?|\z)~',
        'soundcloud' => '~^https://soundcloud\.com/[\w-]+/sets/[\w-]+\z~',
    ];

    private function socialLinkRules(): array
    {
        return collect(self::SOCIAL_LINK_PATTERNS)
            ->mapWithKeys(fn ($pattern, $key) => [
                "social_links.{$key}" => [
                    'nullable',
                    'string',
                    // Apple Musicは、日本語のプレイリスト名がURLに入って長くなる
                    $key === 'apple_music' ? 'max:1000' : 'max:255',
                    'url:https',
                    ...($pattern ? ["regex:{$pattern}"] : []),
                ],
            ])
            ->all();
    }

    // ユーザー一覧
    public function index(Request $request)
    {
        $users = User::latest()->get();

        if ($request->user()?->isAdmin()) {
            $users->each->withPrivateFields();
        }

        return response()->json($users);
    }

    // ユーザー詳細
    public function show(User $user)
    {
        return response()->json($user);
    }

    // ユーザー作成（管理者だけ。一般の会員登録は register）
    public function store(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'icon' => ['nullable', 'string'],
        ]);

        $user = User::create($validated);

        return response()->json($user->withPrivateFields(), 201);
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed'],
            'icon' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp,heic,heif', 'max:5120'],
        ]);
        $iconPath = null;
        if ($request->hasFile('icon')) {
            $iconPath = $request->file('icon')->store('users/icons', 'public');
        }
    
        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'icon' => $iconPath,
        ]);
    
        Auth::login($user, true);
    
        return response()->json([
            'message' => '会員登録が完了しました。',
            'user' => $user->withPrivateFields(),
        ], 201);
    }

    // // ユーザー更新
    // public function update(Request $request, User $user)
    // {
    //     $validated = $request->validate([
    //         'name' => ['required', 'string', 'max:255'],
    //         'email' => [
    //             'required',
    //             'email',
    //             'max:255',
    //             'unique:users,email,' . $user->id,
    //         ],
    //         'password' => ['nullable', 'string', 'min:8'],
    //         'icon' => ['nullable', 'string'],
    //     ]);

    //     $user->update($validated);

    //     return response()->json($user);
    // }

    public function update(Request $request, User $user, SoundcloudLinkService $soundcloud)
    {
        if ($request->user()->id !== $user->id && !$request->user()->isAdmin()) {
            abort(403);
        }

        // 短縮URLなどをそろえてから確かめる。そろえられないものは、そのまま下の確認ではじく
        $links = $request->input('social_links');
        if (is_array($links) && is_string($links['soundcloud'] ?? null)) {
            $links['soundcloud'] = $soundcloud->playlistUrl($links['soundcloud']) ?? $links['soundcloud'];
            $request->merge(['social_links' => $links]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,' . $user->id],
            'icon' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp,heic,heif', 'max:5120'],
            'password' => ['nullable', 'string', 'confirmed', 'min:8'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:100'],
            'social_links' => ['sometimes', 'array:' . implode(',', array_keys(self::SOCIAL_LINK_PATTERNS))],
            ...$this->socialLinkRules(),
        ], [
            'bio.max' => '一言コメントは100文字以内で入力してください。',
            'social_links.spotify.regex' => 'SpotifyのプレイリストのURL（https://open.spotify.com/playlist/...）を入力してください。',
            'social_links.apple_music.regex' => 'Apple MusicのプレイリストのURL（https://music.apple.com/jp/playlist/...）を入力してください。',
            'social_links.soundcloud.regex' => 'SoundCloudの公開プレイリストのURL（https://soundcloud.com/ユーザー名/sets/...）を入力してください。',
            'social_links.*.url' => 'リンクは https:// から始まるURLで入力してください。',
            'social_links.*.regex' => 'リンクのURLが、選んだSNSのものではないようです。',
            'social_links.*.max' => 'リンクのURLが長すぎます。',
        ]);

        if (array_key_exists('social_links', $validated)) {
            // 空欄のリンクは保存しない
            $validated['social_links'] = array_filter($validated['social_links']) ?: null;
        }

        if ($request->hasFile('icon')) {
            $validated['icon'] = $request->file('icon')->store('users/icons', 'public');
        } else {
            unset($validated['icon']);
        }

        if (empty($validated['password'])) {
            unset($validated['password']);
        }

        $user->update($validated);

        return response()->json([
            'message' => 'ユーザー情報を更新しました。',
            'user' => $user->fresh()->withPrivateFields(),
        ]);
    }

    // 記事の閲覧者を見られる範囲を変える（管理者だけ）
    public function updateVisitorAccess(Request $request, User $user)
    {
        abort_unless($request->user()->isAdmin(), 403);

        $validated = $request->validate([
            'visitor_access' => ['present', 'nullable', Rule::in(User::VISITOR_ACCESS)],
        ]);

        $user->forceFill($validated)->save();

        return response()->json($user->only(['id', 'visitor_access']));
    }

    // ユーザー削除（管理者だけ）
    public function destroy(Request $request, User $user, AccountDeletionService $service)
    {
        abort_unless($request->user()->isAdmin(), 403);

        // 公開記事は「ゲスト」作として残す（消したい記事は、先に記事の管理画面で消す）
        $service->delete($user, keepBlogs: true);

        return response()->json([
            'message' => 'ユーザーを削除しました。',
        ]);
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        $request->validate(['remember' => ['sometimes', 'boolean']]);

        // 「ログインしたままにする」を選んだときは、セッションが切れても自動でログインし直す
        if (!Auth::attempt($credentials, $request->boolean('remember'))) {
            return response()->json([
                'message' => 'メールアドレスまたはパスワードが正しくありません。',
            ], 401);
        }

        $request->session()->regenerate();

        return response()->json([
            'message' => 'ログインしました。',
            'user' => Auth::user()->withPrivateFields(),
        ]);
    }

    public function logout(Request $request)
    {
        // ほかの端末のログインはそのまま残す
        Auth::guard('web')->logoutCurrentDevice();
    
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    
        return response()->json([
            'message' => 'ログアウトしました。',
        ]);
    }

    public function me(Request $request)
    {
        $user = $request->user();

        return response()->json([
            ...$user->withPrivateFields()->toArray(),
            // 一覧やコメントから、ブロックした人のものを隠すために使う
            'blocked_user_ids' => $user->blockedUsers()->pluck('users.id'),
        ]);
    }
}