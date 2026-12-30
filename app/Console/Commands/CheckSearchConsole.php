<?php

namespace App\Console\Commands;

use App\Services\SearchConsoleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class CheckSearchConsole extends Command
{
    protected $signature = 'search-console:check';

    protected $description = 'Search Consoleとつながるか確かめる';

    public function handle(SearchConsoleService $searchConsole): int
    {
        if (! $searchConsole->isConfigured()) {
            $this->error('鍵ファイルがありません。storage/app/private/search-console.json に置いてください。');

            return self::FAILURE;
        }

        try {
            $pages = $searchConsole->check();
        } catch (\Throwable $e) {
            $this->error('つながりませんでした。');
            $this->line($e->getMessage());

            return self::FAILURE;
        }

        // 設定する前の「つながらなかった」という記録を消す
        foreach ([7, 30, 90] as $days) {
            Cache::forget("search-console:{$days}");
        }
        $this->info("つながりました！ 過去28日間に、検索に出たページは{$pages}件です。");

        return self::SUCCESS;
    }
}
