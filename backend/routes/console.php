<?php

use Illuminate\Support\Facades\Schedule;

// Служебные команды лежат в app/Console/Commands:
//   keys:rotate, keys:reencrypt     — смена ключей;
//   budgets:verify                  — проверка, что бюджеты читаются;
//   deletions:apply                 — повтор удалений после восстановления копии;
//   sessions:end-all                — завершение всех сессий после восстановления копии;
//   accounts:prune-unverified       — уборка неподтверждённых аккаунтов.
// Расписание работает, если раз в минуту запускается php artisan schedule:run.
Schedule::command('accounts:prune-unverified')->daily();
