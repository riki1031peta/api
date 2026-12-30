<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

class GeneratePushKeys extends Command
{
    protected $signature = 'push:keys';

    protected $description = 'プッシュ通知の鍵を作って.envに書き込む（最初に1回だけ）';

    public function handle(): int
    {
        $path = $this->laravel->environmentFilePath();

        if (! is_file($path) || ! is_writable($path)) {
            $this->error('.envに書き込めません。');

            return self::FAILURE;
        }

        // 鍵を変えると、登録済みの端末すべてに届かなくなる
        if (preg_match('/^VAPID_(PUBLIC|PRIVATE)_KEY=\S/m', file_get_contents($path))) {
            $this->warn('鍵はもう設定されています。何も変更していません。');

            return self::SUCCESS;
        }

        $keys = VAPID::createVapidKeys();
        file_put_contents(
            $path,
            "\n\nVAPID_PUBLIC_KEY={$keys['publicKey']}\nVAPID_PRIVATE_KEY={$keys['privateKey']}\n",
            FILE_APPEND | LOCK_EX,
        );
        $this->info('鍵を.envに書き込みました。');

        return self::SUCCESS;
    }
}
