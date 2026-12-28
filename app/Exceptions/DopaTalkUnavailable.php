<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/** 会話を始められない理由を、そのまま画面に返す */
class DopaTalkUnavailable extends Exception
{
    public function __construct(string $message, private int $status = 422)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], $this->status);
    }

    public function report(): bool
    {
        return true; // 想定内なのでログには残さない
    }
}
