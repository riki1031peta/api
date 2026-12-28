<?php

namespace App\Http\Controllers;

use App\Models\Category;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    private const MESSAGES = [
        'name.required' => 'カテゴリ名を入力してください。',
        'name.max' => 'カテゴリ名は50文字以内で入力してください。',
        'name.unique' => '同じ名前のカテゴリがすでにあります。',
        'color.regex' => '色の指定が正しくありません。',
    ];

    public function index(Request $request)
    {
        return Category::query()
            ->withCount(['blogs' => fn ($query) => $query->published()])
            // 下書きの件数は管理者だけに返す
            ->when(
                $request->user()?->isAdmin(),
                fn ($query) => $query->withCount(['blogs as drafts_count' => fn ($blogs) => $blogs->whereNull('published_at')])
            )
            ->orderBy('id')
            ->get();
    }

    public function store(Request $request)
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $validated = $request->validate([
            'name' => 'required|string|max:50|unique:categories,name',
            'color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ], self::MESSAGES);

        return Category::create($validated);
    }

    public function update(Request $request, Category $category)
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $validated = $request->validate([
            'name' => 'required|string|max:50|unique:categories,name,' . $category->id,
            'color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ], self::MESSAGES);

        $category->update($validated);

        return $category;
    }

    public function destroy(Request $request, Category $category)
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $category->delete();

        return response()->noContent();
    }
}
