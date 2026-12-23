<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * У сервера нет страниц: на любой запрос он отвечает как на запрос данных.
 *
 * Без этого гость, открывший адрес сервера прямо в браузере (например, ссылку на PDF),
 * получал бы не отказ «нужно войти», а ошибку сервера: штатная проверка входа пыталась
 * бы отправить его на страницу входа, которой здесь нет.
 */
final class AlwaysJson
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
