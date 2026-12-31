<?php

namespace App\Support;

/**
 * 流入元が検索エンジンかどうかを見分ける
 */
class SearchEngines
{
    private const PATTERN = '/(^|\.)(google\.[a-z.]{2,6}|bing\.com|search\.yahoo\.co(\.jp|m)|duckduckgo\.com|ecosia\.org|search\.brave\.com)$/i';

    public static function matches(?string $referrer): bool
    {
        // gemini.google.com などは検索ではない
        return $referrer !== null
            && AiServices::fromReferrer($referrer) === null
            && preg_match('/^(mail|docs|classroom|sites|meet|chat|accounts)\.google\./i', $referrer) !== 1
            && preg_match(self::PATTERN, $referrer) === 1;
    }
}
