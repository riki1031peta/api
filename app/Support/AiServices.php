<?php

namespace App\Support;

/**
 * アナリティクスで見分けるAIサービスの一覧
 */
class AiServices
{
    /** 流入元のホスト名（サブドメインも含む）か、utm_source の値 */
    private const REFERRERS = [
        'chatgpt.com' => 'ChatGPT',
        'chat.openai.com' => 'ChatGPT',
        'chatgpt' => 'ChatGPT',
        'openai' => 'ChatGPT',
        'perplexity.ai' => 'Perplexity',
        'perplexity' => 'Perplexity',
        'gemini.google.com' => 'Gemini',
        'gemini' => 'Gemini',
        'copilot.microsoft.com' => 'Copilot',
        'copilot.com' => 'Copilot',
        'copilot' => 'Copilot',
        'claude.ai' => 'Claude',
        'claude' => 'Claude',
        'grok.com' => 'Grok',
        'chat.mistral.ai' => 'Mistral',
        'meta.ai' => 'Meta AI',
        'chat.deepseek.com' => 'DeepSeek',
        'genspark.ai' => 'Genspark',
        'felo.ai' => 'Felo',
    ];

    /**
     * 記事を読みに来るときに名乗る名前
     * answer: 質問に答えるため / search: AIの検索に載せるため / training: 学習のため
     */
    public const BOTS = [
        'ChatGPT-User' => ['ChatGPT', 'answer'],
        'OAI-SearchBot' => ['ChatGPT', 'search'],
        'GPTBot' => ['ChatGPT', 'training'],
        'Claude-User' => ['Claude', 'answer'],
        'Claude-SearchBot' => ['Claude', 'search'],
        'ClaudeBot' => ['Claude', 'training'],
        'Perplexity-User' => ['Perplexity', 'answer'],
        'PerplexityBot' => ['Perplexity', 'search'],
        'MistralAI-User' => ['Mistral', 'answer'],
        'DuckAssistBot' => ['DuckDuckGo', 'answer'],
        'meta-externalfetcher' => ['Meta AI', 'answer'],
        'meta-externalagent' => ['Meta AI', 'training'],
    ];

    public static function fromReferrer(?string $referrer): ?string
    {
        $host = strtolower($referrer ?? '');

        foreach (self::REFERRERS as $name => $service) {
            if ($host === $name || (str_contains($name, '.') && str_ends_with($host, ".{$name}"))) {
                return $service;
            }
        }

        return null;
    }
}
