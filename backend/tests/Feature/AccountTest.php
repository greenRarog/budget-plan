<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\PasswordController;
use App\Models\Budget;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Регистрация, подтверждение email, вход, восстановление и смена пароля (R02, F28). */
final class AccountTest extends TestCase
{
    public function testRegistrationStoresOnlyEmailAndPasswordHash(): void
    {
        Notification::fake();
        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        $response = $this->postJson('/api/register', ['email' => '  Owner@Example.test ', 'password' => self::PASSWORD]);

        $response->assertStatus(202)->assertExactJson(['message' => AuthController::REGISTERED_MESSAGE]);
        $user = User::query()->sole();
        self::assertSame('owner@example.test', $user->email);
        self::assertNull($user->email_verified_at);
        self::assertNotSame(self::PASSWORD, $user->password);
        self::assertTrue(Hash::check(self::PASSWORD, $user->password));
        self::assertSame(
            ['id', 'email', 'email_verified_at', 'password', 'created_at', 'updated_at'],
            array_keys((array) DB::table('users')->first()),
        );
        Notification::assertSentTo($user, VerifyEmail::class);
        // До подтверждения бюджета нет вовсе.
        self::assertSame(0, Budget::query()->count());
    }

    public function testRegistrationAnswerDoesNotRevealTakenAddress(): void
    {
        $this->verified('owner@example.test');
        Notification::fake();

        $taken = $this->postJson('/api/register', ['email' => 'OWNER@example.test', 'password' => 'another long password']);
        $free = $this->postJson('/api/register', ['email' => 'free@example.test', 'password' => 'another long password']);

        self::assertSame($free->status(), $taken->status());
        self::assertSame($free->json(), $taken->json());
        self::assertSame(2, User::query()->count());
        // Пароль занятого аккаунта не изменился, письмо ему не ушло.
        $owner = User::query()->where('email', 'owner@example.test')->sole();
        self::assertTrue(Hash::check(self::PASSWORD, $owner->password));
        Notification::assertNotSentTo($owner, VerifyEmail::class);
    }

    public function testWeakPasswordAndBadEmailAreRejected(): void
    {
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
        // Сообщения приходят по-русски: интерфейс показывает их как есть.
        $this->postJson('/api/register', ['email' => 'owner@example.test', 'password' => 'short'])
            ->assertStatus(422)->assertJsonPath('errors.password.0', 'Поле «Пароль» должно быть не короче 10 знаков.');
        $this->postJson('/api/register', ['email' => 'not-an-email', 'password' => self::PASSWORD])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'Введите настоящий адрес почты.');
        $this->postJson('/api/register', ['email' => '', 'password' => ''])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'Заполните поле «Email».');
        self::assertSame(0, User::query()->count());
    }

    public function testVerificationLinkOpensTheBudgetOnce(): void
    {
        $user = $this->registered('owner@example.test');
        $url = $this->verificationUrl($user);

        $this->get($url)->assertRedirect(config('app.frontend_url') . '/login?verified=ok');
        $this->get($url)->assertRedirect(config('app.frontend_url') . '/login?verified=ok');

        self::assertNotNull($user->refresh()->email_verified_at);
        self::assertSame(1, Budget::query()->where('user_id', $user->id)->count());
    }

    public function testForgedOrExpiredVerificationLinkDoesNothing(): void
    {
        $user = $this->registered('owner@example.test');
        $url = $this->verificationUrl($user);

        $this->get($url . 'x')->assertRedirect(config('app.frontend_url') . '/login?verified=expired');
        $this->get(str_replace(sha1($user->email), sha1('other@example.test'), $url))
            ->assertRedirect(config('app.frontend_url') . '/login?verified=expired');
        // Ссылка с верной подписью, но выписанная на другой адрес.
        $foreign = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id, 'hash' => sha1('other@example.test'),
        ]);
        $this->get($foreign)->assertRedirect(config('app.frontend_url') . '/login?verified=expired');
        // Ссылка на несуществующий аккаунт.
        $unknown = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => '00000000-0000-4000-8000-000000000000', 'hash' => sha1($user->email),
        ]);
        $this->get($unknown)->assertRedirect(config('app.frontend_url') . '/login?verified=expired');
        $this->travel(61)->minutes();
        $this->get($url)->assertRedirect(config('app.frontend_url') . '/login?verified=expired');

        self::assertNull($user->refresh()->email_verified_at);
        self::assertSame(0, Budget::query()->count());
    }

    public function testLoginLogoutAndProfile(): void
    {
        $this->verified('owner@example.test');

        $this->getJson('/api/me')->assertStatus(401);
        $this->login('owner@example.test', 'wrong password 1')
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'Неверный email или пароль.');
        $this->getJson('/api/me')->assertStatus(401);
        $sessionBefore = $this->cookies()[config('session.cookie')];
        $this->login('Owner@Example.test')
            ->assertOk()->assertExactJson(['email' => 'owner@example.test', 'emailVerified' => true]);
        // При входе сессия получает новый идентификатор.
        self::assertNotSame($sessionBefore, $this->cookies()[config('session.cookie')]);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('email', 'owner@example.test');
        // Другой браузер без cookie остаётся гостем.
        $this->browser('other')->getJson('/api/me')->assertStatus(401);

        $stolen = $this->browser('default')->cookies();
        self::assertSame(1, DB::table('sessions')->whereNotNull('user_id')->count());
        $this->postJson('/api/logout')->assertOk();
        // Новая пустая сессия этого браузера уже ничьим номером не подписана — сразу, а не со следующего запроса.
        self::assertSame(0, DB::table('sessions')->whereNotNull('user_id')->count());
        $this->getJson('/api/me')->assertStatus(401);
        // Старые cookie после выхода не работают.
        $this->browser('thief');
        foreach ($stolen as $name => $value) {
            $this->withUnencryptedCookie($name, $value);
        }
        $this->getJson('/api/me')->assertStatus(401);
    }

    public function testLoginErrorIsTheSameForUnknownAddress(): void
    {
        $this->verified('owner@example.test');

        $wrongPassword = $this->login('owner@example.test', 'wrong password 1');
        $unknown = $this->login('nobody@example.test', 'wrong password 1');
        $wrongPassword->assertStatus(422);

        self::assertSame($wrongPassword->status(), $unknown->status());
        self::assertSame($wrongPassword->json(), $unknown->json());
    }

    public function testLoginAttemptsAreLimited(): void
    {
        $this->verified('owner@example.test');

        for ($i = 0; $i < 5; $i++) {
            $this->login('owner@example.test', 'wrong password 1')->assertStatus(422);
        }
        $this->login('owner@example.test')->assertStatus(429);
        // Другой адрес с той же сети не заблокирован.
        $this->login('nobody@example.test')->assertStatus(422);
        // Через минуту вход снова возможен.
        $this->travel(61)->seconds();
        $this->login('owner@example.test')->assertOk();
    }

    public function testAccessTokensAreNotAccepted(): void
    {
        $this->withHeader('Authorization', 'Bearer made-up-token')->getJson('/api/me')->assertStatus(401);
    }

    public function testChangingRequestsNeedTheAntiForgeryToken(): void
    {
        $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();

        // Запрос с cookie, но без метки — так выглядит подделка с чужого сайта.
        $this->sendCsrfToken = false;
        $this->postJson('/api/logout')->assertStatus(419);
        $this->putJson('/api/budget/settings', ['stateVersion' => 1, 'timezone' => 'UTC', 'atmDenominations' => [500]])
            ->assertStatus(419);
        $this->sendCsrfToken = true;
        $this->getJson('/api/me')->assertOk();

        // Запрос не с адреса интерфейса сессию не получает вовсе.
        $this->withHeader('Origin', 'http://evil.example.test')->getJson('/api/me')->assertStatus(401);
    }

    public function testForgotPasswordAnswerDoesNotRevealTheAddress(): void
    {
        $owner = $this->verified('owner@example.test');
        Notification::fake();

        $known = $this->postJson('/api/forgot-password', ['email' => 'owner@example.test']);
        $unknown = $this->postJson('/api/forgot-password', ['email' => 'nobody@example.test']);

        $known->assertStatus(202)->assertExactJson(['message' => PasswordController::FORGOT_MESSAGE]);
        self::assertSame($known->json(), $unknown->json());
        self::assertSame($known->status(), $unknown->status());
        Notification::assertSentTo($owner, ResetPassword::class);
        Notification::assertCount(1);
    }

    public function testPasswordResetEndsAllSessionsAndKeepsTheBudget(): void
    {
        $owner = $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();
        $before = $this->getJson('/api/budget')->assertOk()->json();
        // Вторая сессия того же владельца на другом устройстве.
        $this->browser('phone')->login('owner@example.test')->assertOk();
        self::assertSame(2, DB::table('sessions')->where('user_id', $owner->id)->count());
        $this->browser('default');

        Notification::fake();
        $this->postJson('/api/forgot-password', ['email' => 'owner@example.test'])->assertStatus(202);
        $token = null;
        Notification::assertSentTo($owner, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });

        $this->postJson('/api/reset-password', ['token' => 'wrong', 'email' => 'owner@example.test', 'password' => 'brand new password'])
            ->assertStatus(422)->assertJsonValidationErrors('token');
        $this->postJson('/api/reset-password', ['token' => $token, 'email' => 'owner@example.test', 'password' => 'brand new password'])
            ->assertOk();

        self::assertSame(0, DB::table('sessions')->where('user_id', $owner->id)->count());
        // Сессия этого браузера тоже завершена, поэтому метка защиты от подделки запрашивается заново.
        $this->postJson('/api/reset-password', ['token' => $token, 'email' => 'owner@example.test', 'password' => 'third long password'])
            ->assertStatus(419);
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
        // Ссылка одноразовая.
        $this->postJson('/api/reset-password', ['token' => $token, 'email' => 'owner@example.test', 'password' => 'third long password'])
            ->assertStatus(422);

        $this->getJson('/api/me')->assertStatus(401);
        $this->browser('phone')->getJson('/api/budget')->assertStatus(401);
        $this->browser('default');
        $this->login('owner@example.test')->assertStatus(422);
        $this->login('owner@example.test', 'brand new password')->assertOk();
        // Потеря пароля не означает потери бюджета: ключи от пароля не зависят.
        self::assertSame($before, $this->getJson('/api/budget')->assertOk()->json());
    }

    public function testChangingPasswordNeedsTheCurrentOneAndEndsOtherSessions(): void
    {
        $owner = $this->verified('owner@example.test');
        $this->browser('phone')->login('owner@example.test')->assertOk();
        $this->browser('default')->login('owner@example.test')->assertOk();

        $this->putJson('/api/password', ['current_password' => 'not the current one', 'password' => 'brand new password'])
            ->assertStatus(422)->assertJsonPath('errors.current_password.0', 'Текущий пароль указан неверно.');
        $this->putJson('/api/password', ['current_password' => self::PASSWORD, 'password' => 'brand new password'])
            ->assertOk();

        self::assertTrue(Hash::check('brand new password', $owner->refresh()->password));
        // Текущая сессия продолжает работать, вторая завершена.
        $this->getJson('/api/budget')->assertOk();
        self::assertSame(1, DB::table('sessions')->where('user_id', $owner->id)->count());
        $this->browser('phone')->getJson('/api/budget')->assertStatus(401);
    }

    public function testVerificationMailCanBeRequestedAgainOnlyWhileUnverified(): void
    {
        $user = $this->registered('owner@example.test');
        $this->login('owner@example.test')->assertOk()->assertJsonPath('emailVerified', false);
        Notification::fake();
        $this->postJson('/api/email/verification-notification')->assertStatus(202);
        Notification::assertSentTo($user, VerifyEmail::class);

        $this->browser('second')->verified('second@example.test');
        $this->login('second@example.test')->assertOk();
        Notification::fake();
        $this->postJson('/api/email/verification-notification')->assertStatus(202);
        Notification::assertNothingSent();
    }
}
