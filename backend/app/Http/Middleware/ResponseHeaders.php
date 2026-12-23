<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Ответы сервера нельзя сохранять ни в браузере, ни на промежуточных узлах. */
final class ResponseHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Адрес страницы (в том числе подписанная ссылка из письма) не передаётся дальше.
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
