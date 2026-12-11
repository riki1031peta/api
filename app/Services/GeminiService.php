<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class GeminiService
{
    public function recommend(string $message, array $blogs): array
    {
        $prompt = <<<PROMPT
            あなたはブログサイト「dopa-log」の記事推薦AIです。

            ユーザーの今の気分・テンション・発言内容を読み取り、
            候補記事の中から「今この人が読むとよさそうな記事」を必ず1つ選んでください。
            200文字程度のコメントも添えるようにしてください。

            ユーザーの発言:
            {$message}

            候補記事:
            PROMPT;

        foreach ($blogs as $blog) {
            $prompt .= "\n"
                . "ID: {$blog['id']}\n"
                . "タイトル: {$blog['title']}\n"
                . "カテゴリ: {$blog['category']}\n"
                . "本気度: {$blog['seriousness']}\n"
                . "内容: {$blog['content']}\n";
        }

        $response = Http::retry(
            3,
            function (int $attempt) {
                return 1000 * (2 ** ($attempt - 1));
            },
            throw: false
        )->withHeaders([
            'x-goog-api-key' => config('services.gemini.api_key'),
        ])->post(
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent',
            [
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'responseSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'blog_id' => [
                                'type' => 'integer',
                            ],
                            'message' => [
                                'type' => 'string',
                            ],
                        ],
                        'required' => [
                            'blog_id',
                            'message',
                        ],
                    ],
                ],
            ]
        );

        $response->throw();

        $text = $response->json(
            'candidates.0.content.parts.0.text'
        );

        return json_decode($text, true);
    }

    public function commentOnBlog($blog): string
    {
        $content = mb_substr(strip_tags($blog->content), 0, 3000);

        $prompt = <<<PROMPT
        あなたはブログサイト「dopa-log」のAI読者です。
        以下の記事を読んで、投稿者に対するコメントを1つ書いてください。

        ルール:
        - 日本語で自然にコメントする
        - 200文字程度
        - 記事の具体的な内容に触れる
        - 毎回同じような定型文にしない
        - 上から目線にしない
        - 「AIとして」などとは言わない
        - 真面目な記事なら内容に合わせて真面目に返す
        - ブラックジョークや軽い下ネタを許可するが、相手を傷つけるような表現は避ける
        - アドバイスできそうな内容はアドバイスを添える
        - 「Today's DOPAKINS POINT」と言ってサイトに点数をつける。0から100点以内で。低い点も容赦なくつける

        タイトル:
        {$blog->title}

        カテゴリ:
        {$blog->category?->name}

        本文:
        {$content}
        PROMPT;

        $response = Http::retry(
            3,
            1000,
            throw: false
        )->withHeaders([
            'x-goog-api-key' => config('services.gemini.api_key'),
        ])->post(
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent',
            [
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt],
                        ],
                    ],
                ],
            ]
        );

        $response->throw();

        return trim(
            $response->json('candidates.0.content.parts.0.text')
        );
    }

    public function embedBlog($blog): array
    {
        $content = html_entity_decode(
            strip_tags($blog->content),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );

        $text = "記事タイトル: {$blog->title}\n\n本文:\n{$content}";

        // 長すぎる記事はひとまず文字数を制限
        $text = mb_substr($text, 0, 12000);

        $response = Http::retry(3, 1000, throw: false)
            ->withHeaders([
                'x-goog-api-key' => config('services.gemini.api_key'),
            ])
            ->post(
                'https://generativelanguage.googleapis.com/v1beta/models/gemini-embedding-2:embedContent',
                [
                    'content' => [
                        'parts' => [
                            ['text' => $text],
                        ],
                    ],
                    'output_dimensionality' => 768,
                ]
            );

        $response->throw();

        $embedding = $response->json('embedding.values');

        if (!is_array($embedding) || count($embedding) !== 768) {
            throw new \RuntimeException('Gemini embeddingの取得に失敗しました。');
        }

        return $embedding;
    }
}