<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Убирает аккаунты, адрес которых так и не подтвердили (F28). Бюджета у них нет:
 * он создаётся только при подтверждении адреса.
 */
final class PruneUnverifiedAccounts extends Command
{
    protected $signature = 'accounts:prune-unverified {--days=7 : сколько суток ждать подтверждения}';

    protected $description = 'Удалить аккаунты с неподтверждённым адресом старше заданного срока';

    public function handle(): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($days === false) {
            $this->error('Срок задаётся целым числом суток, не меньше одного.');

            return self::FAILURE;
        }

        $removed = DB::transaction(function () use ($days): int {
            $users = DB::table('users')
                ->whereNull('email_verified_at')
                ->where('created_at', '<', now()->subDays($days))
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('budgets')->whereColumn('budgets.user_id', 'users.id'))
                ->lockForUpdate()
                ->get(['id', 'email']);
            foreach ($users as $user) {
                DB::table('sessions')->where('user_id', $user->id)->delete();
                DB::table('password_reset_tokens')->where('email', $user->email)->delete();
                DB::table('users')->where('id', $user->id)->delete();
            }

            return $users->count();
        });
        $this->info('Удалено неподтверждённых аккаунтов: ' . $removed . '.');

        return self::SUCCESS;
    }
}
