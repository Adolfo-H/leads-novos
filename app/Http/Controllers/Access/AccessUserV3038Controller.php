<?php

namespace App\Http\Controllers\Access;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Permanent logical removal: never delete the historical users row. */
final class AccessUserV3038Controller extends Controller
{
    public function __invoke(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->hasVerifiedEmail() && AccessAdminController::isApprover($actor), 403);
        $this->assertTarget($actor, $user);

        $data = $request->validate([
            'confirm_email' => ['required', 'string', 'email:rfc', 'max:254'],
            'confirm_remove' => ['required', 'accepted'],
        ]);
        $email = Str::lower(trim($data['confirm_email']));
        if ($email !== Str::lower(trim($user->email))) {
            throw ValidationException::withMessages(['confirm_email' => 'Digite exatamente o e-mail do usuário selecionado.']);
        }

        // Same lock as the ICS registration/synchronization service.
        $lock = Cache::lock('ec-agenda-user:'.$user->id, 1800);
        if (! $lock->get()) {
            return redirect()->route('access.requests.index')->with('access_error', 'A agenda deste usuário está sendo atualizada. Tente novamente após a sincronização.');
        }

        try {
            $removed = DB::transaction(function () use ($actor, $user, $email): bool {
                $locked = User::query()->whereIn('id', [$actor->id, $user->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $currentActor = $locked->get($actor->id);
                $target = $locked->get($user->id);
                abort_unless($currentActor instanceof User && $currentActor->hasVerifiedEmail() && AccessAdminController::isApprover($currentActor), 403);
                abort_unless($target instanceof User, 404);
                $this->assertTarget($currentActor, $target);
                if ($email !== Str::lower(trim($target->email))) {
                    throw ValidationException::withMessages(['confirm_email' => 'O e-mail da conta foi alterado. Atualize a página e confirme novamente.']);
                }
                if ($target->isAccessRemoved()) {
                    return false;
                }

                // Retain name, email and ID for historical associations. Never demote to seller.
                // Clearing verification also excludes the account from existing verified-owner selectors.
                $target->forceFill([
                    'commercial_role' => User::ROLE_REMOVED,
                    'email_verified_at' => null,
                    'password' => Str::random(64),
                    'remember_token' => null,
                    'two_factor_secret' => null,
                    'two_factor_recovery_codes' => null,
                    'two_factor_confirmed_at' => null,
                ])->save();

                // The filtered auth provider rejects all old sessions, including non-database stores.
                // Also purge the standard local authentication artifacts.
                DB::table('sessions')->where('user_id', $target->id)->delete();
                DB::table('password_reset_tokens')->whereRaw('LOWER(email) = ?', [$email])->delete();
                DB::table('passkeys')->where('user_id', $target->id)->delete();

                // Only local calendar credentials and imported copies of this user are removed.
                // Existing foreign keys cascade from account to calendar and events.
                DB::table('ec_agenda_accounts')->where('user_id', $target->id)->delete();

                return true;
            }, 3);
        } finally {
            $lock->release();
        }

        if ($removed) {
            Log::notice('EC_ACCESS_USER_REMOVED_V3038', ['actor_id' => $actor->id, 'user_id' => $user->id]);
        }

        return redirect()->route('access.requests.index')->with('access_success', $removed
            ? 'Usuário removido. Login bloqueado e agenda desconectada. Histórico comercial preservado.'
            : 'Este usuário já está removido.');
    }

    private function assertTarget(User $actor, User $target): void
    {
        $protectedEmail = Str::lower(trim((string) config('access_requests.approver_email')));
        abort_if($target->id === $actor->id || Str::lower(trim($target->email)) === $protectedEmail, 403, 'A conta do aprovador não pode ser removida.');
        abort_unless(in_array($target->commercial_role, [User::ROLE_MANAGER, User::ROLE_SELLER, User::ROLE_REMOVED], true), 403);
    }
}
