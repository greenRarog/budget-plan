<?php

namespace Tests\Feature;

use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Сервер за обратным прокси. Адрес посетителя и https берутся из заголовков X-Forwarded-*
 * только тогда, когда запрос пришёл с доверенного адреса прокси. Проверяется по ограничению
 * «20 действий входа в минуту с одного сетевого адреса»: оно и страдает, если адрес определён неверно.
 */
final class TrustedProxyTest extends TestCase
{
    private const string PROXY = '172.30.60.2';
    private const string STRANGER = '172.30.60.77';
    private const array FORWARDED = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'budget.example.test'];

    public function testWithoutTrustedProxyTheForwardedAddressIsIgnored(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->attempt($i, self::PROXY)->assertStatus(422);
        }
        // Заголовок называет каждый раз новый адрес, но все попытки сочтены за одним сетевым адресом.
        $this->attempt(20, self::PROXY)->assertStatus(429);
    }

    public function testBehindTrustedProxyEveryVisitorHasOwnLimit(): void
    {
        config(['trustedproxy.proxies' => [self::PROXY]]);

        for ($i = 0; $i <= 25; $i++) {
            $this->attempt($i, self::PROXY)->assertStatus(422);
        }
        // Один и тот же посетитель по-прежнему ограничен.
        for ($i = 0; $i < 20; $i++) {
            $this->attempt(100 + $i, self::PROXY, '203.0.113.200')->assertStatus(422);
        }
        $this->attempt(200, self::PROXY, '203.0.113.200')->assertStatus(429);
    }

    public function testForwardedAddressFromAStrangerIsIgnored(): void
    {
        config(['trustedproxy.proxies' => [self::PROXY]]);

        for ($i = 0; $i < 20; $i++) {
            $this->attempt($i, self::STRANGER)->assertStatus(422);
        }
        // Сосед по сети подставил заголовок сам: ему не верят.
        $this->attempt(20, self::STRANGER)->assertStatus(429);
    }

    public function testHttpsAndHostAreTakenFromTheTrustedProxy(): void
    {
        config(['trustedproxy.proxies' => [self::PROXY]]);

        $this->withServerVariables(['REMOTE_ADDR' => self::PROXY])->get('/sanctum/csrf-cookie', self::FORWARDED)->assertNoContent();

        // От этого зависят ссылки в письмах: они должны вести на https и на внешний адрес.
        self::assertSame('https://budget.example.test', request()->getSchemeAndHttpHost());
    }

    public function testHttpsAndHostFromAStrangerAreIgnored(): void
    {
        config(['trustedproxy.proxies' => [self::PROXY]]);

        $this->withServerVariables(['REMOTE_ADDR' => self::STRANGER])->get('/sanctum/csrf-cookie', self::FORWARDED)->assertNoContent();

        self::assertFalse(request()->isSecure());
        self::assertNotSame('budget.example.test', request()->getHost());
    }

    /** Попытка входа с несуществующим адресом почты: каждый раз новым, чтобы не сработал лимит по адресу почты. */
    private function attempt(int $number, string $remote, ?string $visitor = null): TestResponse
    {
        $this->withServerVariables(['REMOTE_ADDR' => $remote]);
        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        return $this->postJson(
            '/api/login',
            ['email' => "nobody{$number}@example.test", 'password' => 'wrong password 1'],
            ['X-Forwarded-For' => $visitor ?? '203.0.113.' . ($number % 100 + 1)],
        );
    }
}
