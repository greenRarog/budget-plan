<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** Регистрация, вход и выход. Ответы не раскрывают, зарегистрирован ли адрес (F28). */
final class AuthController extends Controller
{
    public const string REGISTERED_MESSAGE = 'Если адрес свободен, на него отправлено письмо со ссылкой подтверждения.';

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:1024', Password::min(10)],
        ]);
        $email = self::normalize($data['email']);
        // Пароль хешируется в любом случае, чтобы время ответа не зависело от того, занят ли адрес.
        $hash = Hash::make($data['password']);

        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            try {
                $user = User::create(['email' => $email, 'password' => $hash]);
            } catch (UniqueConstraintViolationException) {
                $user = null;
            }
        } elseif ($user->hasVerifiedEmail()) {
            // Занятому подтверждённому адресу ничего не отправляется и ничего не меняется.
            $user = null;
        }
        if ($user !== null) {
            // Письмо уходит после ответа: его отправка не должна быть заметна по времени.
            defer(fn () => $user->sendEmailVerificationNotification());
        }

        return response()->json(['message' => self::REGISTERED_MESSAGE], 202);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'max:254'],
            'password' => ['required', 'string', 'max:1024'],
        ]);
        $credentials = ['email' => self::normalize($data['email']), 'password' => $data['password']];
        if (!Auth::guard('web')->attempt($credentials)) {
            throw ValidationException::withMessages(['email' => ['Неверный email или пароль.']]);
        }
        $request->session()->regenerate();

        return response()->json(self::profile($request->user()));
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        // Новая пустая сессия не подписывается номером вышедшего владельца.
        Auth::forgetGuards();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Вы вышли.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(self::profile($request->user()));
    }

    public static function normalize(string $email): string
    {
        return Str::lower(trim($email));
    }

    /** @return array{email: string, emailVerified: bool} */
    private static function profile(User $user): array
    {
        return ['email' => $user->email, 'emailVerified' => $user->hasVerifiedEmail()];
    }
}
