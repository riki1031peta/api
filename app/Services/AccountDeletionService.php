<?php

namespace App\Services;

use App\Models\Blog;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AccountDeletionService
{
    public const GUEST_NAME = 'ゲスト';

    public function isLastAdmin(User $user): bool
    {
        return $user->isAdmin() && User::where('role', 'admin')->whereKeyNot($user->id)->doesntExist();
    }

    /**
     * アカウントと、その人にひもづくものを消す。
     * コメント・いいね・ブックマーク・ドパ・会話・通知の登録は、外部キーで一緒に消える。
     *
     * @param  bool  $keepBlogs  公開記事を「ゲスト」作として残すか
     */
    public function delete(User $user, bool $keepBlogs): void
    {
        $files = DB::transaction(function () use ($user, $keepBlogs) {
            // 下書きは誰も開けなくなるため、いつも消す
            $deleted = $user->blogs()->when($keepBlogs, fn ($query) => $query->whereNull('published_at'))->get();
            Blog::whereKey($deleted->modelKeys())->delete();

            // updated_at は記事の更新日として見せているため、変えない
            Blog::withoutTimestamps(fn () => $user->blogs()->update([
                'user_id' => null,
                'author' => self::GUEST_NAME,
            ]));

            $user->notifications()->delete();
            // ほかの人に届いた通知にも、この人の名前が入っている
            DatabaseNotification::where('data->user_id', $user->id)->delete();
            DB::table(config('session.table'))->where('user_id', $user->id)->delete();

            $icon = $user->icon;
            $user->delete();

            return $this->contentImages($deleted)
                ->merge($deleted->pluck('thumbnail'))
                ->push($icon)
                ->filter()
                ->unique()
                ->values();
        });

        // 途中で失敗したときに画像だけ消えないように、最後に消す
        Storage::disk('public')->delete($files->all());
    }

    /** 本文に入れた画像のうち、残っているほかの記事では使われていないもの */
    private function contentImages(Collection $blogs): Collection
    {
        return $blogs
            ->flatMap(function (Blog $blog) {
                preg_match_all('#blogs/content/[0-9a-f-]{36}\.webp#', $blog->content, $matches);

                return $matches[0];
            })
            ->unique()
            ->reject(fn (string $path) => Blog::where('content', 'like', "%{$path}%")->exists());
    }
}
