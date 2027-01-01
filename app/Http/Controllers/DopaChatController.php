<?php

namespace App\Http\Controllers;

use App\Services\DopaChatService;
use Illuminate\Http\Request;

/** 自分のドパと話す */
class DopaChatController extends Controller
{
    public function __construct(private DopaChatService $chat) {}

    public function show(Request $request)
    {
        return response()->json($this->chat->overview($request->user()));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:' . DopaChatService::MAX_LENGTH],
        ]);

        return response()->json($this->chat->send($request->user(), trim($validated['message'])), 201);
    }

    public function destroy(Request $request)
    {
        $this->chat->forget($request->user());

        return response()->noContent();
    }
}
