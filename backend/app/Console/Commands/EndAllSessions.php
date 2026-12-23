<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Завершает все сессии и гасит неиспользованные ссылки смены пароля.
 *
 * Нужна после восстановления копии базы: вместе с копией возвращаются сессии, которые
 * владельцы успели завершить, и ссылки, которые успели устареть. Все входят заново.
 */
final class EndAllSessions extends Command
{
    protected $signature = 'sessions:end-all';

    protected $description = 'Завершить все сессии и отменить ссылки смены пароля';

    public function handle(): int
    {
        $sessions = DB::table('sessions')->delete();
        $links = DB::table('password_reset_tokens')->delete();
        $this->info(sprintf('Сессий завершено: %d. Ссылок смены пароля отменено: %d.', $sessions, $links));

        return self::SUCCESS;
    }
}
