<?php

namespace App\Http\Controllers;

use App\Models\DopaTalk;
use App\Models\User;
use App\Services\DopaService;
use App\Services\DopaTalkService;
use Illuminate\Http\Request;

class DopaTalkController extends Controller
{
    private const RELATIONS = ['starter', 'partner', 'starterBlog', 'partnerBlog'];

    public function __construct(private DopaService $dopaService) {}

    /** みんなの会話（未ログインでも見られる） */
    public function index()
    {
        return DopaTalk::visible()
            ->with(self::RELATIONS)
            ->latest('id')
            ->paginate(20)
            ->through(fn ($talk) => $this->toArray($talk));
    }

    public function show(int $id)
    {
        return response()->json($this->toArray(
            DopaTalk::visible()->with(self::RELATIONS)->findOrFail($id)
        ));
    }

    /** 自分のドパを、相手のドパと話させる */
    public function store(Request $request, User $user, DopaTalkService $service)
    {
        $talk = $service->start($request->user(), $user);

        return response()->json($this->toArray($talk->load(self::RELATIONS)), 201);
    }

    /** 登場する2人と管理者が削除できる */
    public function destroy(Request $request, DopaTalk $dopaTalk)
    {
        abort_unless($dopaTalk->involves($request->user()) || $request->user()->isAdmin(), 403);

        $dopaTalk->erase();

        return response()->noContent();
    }

    private function toArray(DopaTalk $talk): array
    {
        return [
            'id' => $talk->id,
            'created_at' => $talk->created_at,
            'starter' => $this->speaker($talk->starter, $talk->starter_stage, $talk->starter_type),
            'partner' => $this->speaker($talk->partner, $talk->partner_stage, $talk->partner_type),
            'messages' => $talk->messages,
            'conclusion' => $talk->conclusion,
            'topics' => collect([$talk->starterBlog, $talk->partnerBlog])
                ->filter(fn ($blog) => $blog && !$blog->isDraft())
                ->map(fn ($blog) => $blog->only(['id', 'title']))
                ->values(),
        ];
    }

    private function speaker(User $user, string $stage, string $type): array
    {
        return [
            ...$user->only(['id', 'name']),
            'stage' => $stage,
            'stage_name' => $this->dopaService->stageName($stage),
            'type' => $type,
        ];
    }
}
