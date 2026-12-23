<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/** Восстановление и смена пароля. Ключи бюджета от пароля не зависят: потеря пароля не теряет бюджет. */
final class PasswordController extends Controller
{
    public const string FORGOT_MESSAGE = 'Если адрес зарегистрирован, на него отправлена ссылка для смены пароля.';

    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:254']]);
        $email = AuthController::normalize($data['email']);
        // Письмо уходит после ответа, чтобы время ответа не выдавало, есть ли такой адрес.
        defer(fn () => Password::sendResetLink(['email' => $email]));

        return response()->json(['message' => self::FORGOT_MESSAGE], 202);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:1024', PasswordRule::min(10)],
        ]);
        $status = Password::reset(
            [
                'email' => AuthController::normalize($data['email']),
                'password' => $data['password'],
                'password_confirmation' => $data['password'],
                'token' => $data['token'],
            ],
            function (User $user, string $password): void {
                $user->forceFill(['password' => Hash::make($password)])->save();
                // Все сессии завершаются: войти можно только с новым паролем.
                DB::table('sessions')->where('user_id', $user->id)->delete();
            },
        );
        if ($status !== Password::PasswordReset) {
            throw ValidationException::withMessages(['token' => ['Ссылка недействительна или устарела.']]);
        }

        return response()->json(['message' => 'Пароль изменён. Войдите с новым паролем.']);
    }

    public function change(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1024', 'current_password:web'],
            'password' => ['required', 'string', 'max:1024', PasswordRule::min(10)],
        ]);
        $user = $request->user();
        $user->forceFill(['password' => Hash::make($data['password'])])->save();
        // Остальные сессии завершаются, текущая получает новый идентификатор.
        DB::table('sessions')
            ->where('user_id', $user->id)
            ->where('id', '!=', $request->session()->getId())
            ->delete();
        $request->session()->regenerate(destroy: true);

        return response()->json(['message' => 'Пароль изменён.']);
    }
}
