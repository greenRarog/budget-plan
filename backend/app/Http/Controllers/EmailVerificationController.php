<?php

namespace App\Http\Controllers;

use App\Keys\KeyServiceUnavailable;
use App\Models\User;
use App\Vault\BudgetVault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Подтверждение email. До него бюджет закрыт и даже не создан (R02). */
final class EmailVerificationController extends Controller
{
    /** Переход по ссылке из письма. Ссылка подписана и действует ограниченное время. */
    public function verify(Request $request, string $id, string $hash, BudgetVault $vault): RedirectResponse
    {
        if (!$request->hasValidSignature()) {
            return $this->back('expired');
        }
        $user = User::query()->find($id);
        if ($user === null || !hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return $this->back('expired');
        }

        try {
            // Бюджет с ключом и отметка о подтверждении появляются вместе или не появляются вовсе.
            DB::transaction(function () use ($user, $vault): void {
                $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                if (!$locked->hasVerifiedEmail()) {
                    $vault->create($locked);
                    $locked->markEmailAsVerified();
                }
            });
        } catch (KeyServiceUnavailable $exception) {
            report($exception);

            return $this->back('retry');
        }

        return $this->back('ok');
    }

    public function resend(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        return response()->json(['message' => 'Письмо отправлено, если адрес ещё не подтверждён.'], 202);
    }

    private function back(string $result): RedirectResponse
    {
        return redirect()->away(config('app.frontend_url') . '/login?verified=' . $result);
    }
}
