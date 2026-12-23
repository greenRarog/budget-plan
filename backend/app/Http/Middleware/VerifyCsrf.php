<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/**
 * Защита от подделки запросов. В отличие от стандартной, не отключается в автотестах:
 * тесты проходят ту же проверку, что и браузер.
 */
final class VerifyCsrf extends PreventRequestForgery
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
