<?php

use App\Http\Middleware\AlwaysJson;
use App\Http\Middleware\ResponseHeaders;
use App\Keys\KeyServiceUnavailable;
use App\Ledger\DocumentImmutable;
use App\Ledger\DocumentRejected;
use App\Ledger\TreeRejected;
use App\Vault\IntegrityViolation;
use App\Vault\StateConflict;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Интерфейс входит по cookie сессии, запросы на изменение защищены от подделки.
        $middleware->statefulApi();
        // Страниц у сервера нет: отказ гостю всегда приходит ответом 401, а не переадресацией.
        $middleware->prepend(AlwaysJson::class);
        $middleware->append(ResponseHeaders::class);
        // Данные бюджета сервер принимает как набраны: пробелы и пустые поля разбирает расчётное ядро,
        // а черновик возвращается в точности таким, каким был сохранён.
        $budgetData = static fn (Request $request): bool => $request->is('api/budget', 'api/budget/*');
        $middleware->trimStrings(except: [$budgetData]);
        $middleware->convertEmptyStringsToNull(except: [$budgetData]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Сервер отдаёт только JSON: страниц у него нет.
        $exceptions->shouldRenderJsonWhen(fn () => true);

        // Изменение из устаревшей вкладки — обычная ситуация, а не ошибка сервера.
        // Отклонённый ввод — тоже: это ответ человеку, а в журнал суммы и названия не пишутся.
        $exceptions->dontReport([StateConflict::class, DocumentRejected::class, DocumentImmutable::class, TreeRejected::class]);

        // Ошибка базы данных пишется в журнал без значений запроса: в них бывают адреса и шифртекст.
        $exceptions->report(function (QueryException $e): void {
            Log::error('Ошибка базы данных', ['код' => $e->getCode(), 'запрос' => $e->getSql()]);
        })->stop();

        // Сервис ключей недоступен — отказ. Открытый текст и частичные записи не создаются.
        $exceptions->render(fn (KeyServiceUnavailable $e) => response()->json([
            'code' => 'keys_unavailable',
            'message' => 'Данные временно недоступны. Попробуйте позже.',
        ], 503));
        $exceptions->render(fn (StateConflict $e) => response()->json([
            'code' => 'state_conflict',
            'message' => 'Бюджет изменился в другой вкладке. Обновите страницу.',
        ], 409));
        $exceptions->render(fn (DocumentRejected $e) => response()->json([
            'code' => 'document_rejected',
            'message' => 'Документ не прошёл проверку. Ничего не записано.',
            'formErrors' => $e->formErrors,
            'violations' => $e->violations,
        ], 422));
        $exceptions->render(fn (DocumentImmutable $e) => response()->json([
            'code' => 'document_immutable',
            'message' => 'Изменить или удалить можно только последний документ.',
        ], 409));
        $exceptions->render(fn (TreeRejected $e) => response()->json([
            'code' => 'tree_rejected',
            'message' => 'Конверты не сохранены: проверьте отмеченные строки.',
            'errors' => $e->errors,
        ], 422));
        $exceptions->render(fn (IntegrityViolation $e) => response()->json([
            'code' => 'integrity',
            'message' => 'Данные бюджета не прошли проверку целостности.',
        ], 500));
    })->create();
