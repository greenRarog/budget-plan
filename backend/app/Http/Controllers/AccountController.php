<?php

namespace App\Http\Controllers;

use App\Account\AccountEraser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Удаление аккаунта самим владельцем (R02). */
final class AccountController extends Controller
{
    public function destroy(Request $request, AccountEraser $eraser): JsonResponse
    {
        // Удаление подтверждается паролем: открытой вкладки на чужом компьютере недостаточно.
        $request->validate([
            'current_password' => ['required', 'string', 'max:1024', 'current_password:web'],
        ]);

        $eraser->erase($request->user());

        Auth::guard('web')->logout();
        // Новая пустая сессия не должна нести номер удалённого аккаунта.
        Auth::forgetGuards();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Аккаунт и все его данные удалены.']);
    }
}
