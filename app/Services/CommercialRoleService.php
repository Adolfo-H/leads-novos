<?php

namespace App\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class CommercialRoleService
{
    public function changeRole(
        User $actor,
        User $target,
        string $role,
    ): User {
        // EC_TEAM_AGENDA_V3035: o perfil vendedor não pode mais ser atribuído.
        if ($role !== User::ROLE_MANAGER) {
            throw new DomainException(
                'O perfil comercial único é Gestor.'
            );
        }

        return DB::transaction(
            function () use (
                $actor,
                $target,
                $role,
            ): User {
                /*
                 * Actor e target são bloqueados
                 * sempre na mesma ordem.
                 *
                 * Isso evita trabalhar com um
                 * papel comercial que tenha sido
                 * alterado enquanto a operação
                 * estava sendo iniciada.
                 */
                $ids =
                    collect([
                        (int) $actor->id,
                        (int) $target->id,
                    ])
                        ->unique()
                        ->sort()
                        ->values()
                        ->all();

                $lockedUsers =
                    User::query()
                        ->whereKey(
                            $ids
                        )
                        ->orderBy(
                            'id'
                        )
                        ->lockForUpdate()
                        ->get()
                        ->keyBy(
                            'id'
                        );

                /** @var User|null $lockedActor */
                $lockedActor =
                    $lockedUsers->get(
                        $actor->id
                    );

                /** @var User|null $lockedTarget */
                $lockedTarget =
                    $lockedUsers->get(
                        $target->id
                    );

                if (
                    ! $lockedActor
                    || ! $lockedTarget
                ) {
                    throw new DomainException(
                        'Usuário comercial não encontrado.'
                    );
                }

                if (
                    ! $lockedActor
                        ->isCommercialManager()
                ) {
                    throw new DomainException(
                        'Somente gestores podem alterar perfis comerciais.'
                    );
                }

                // EC_ACCESS_USERS_V3038: no implicit revival through the legacy role service.
                if ($lockedTarget->isAccessRemoved()) {
                    throw new DomainException('Acesso removido não pode ser reativado por esta operação.');
                }

                if (
                    $lockedTarget
                        ->email_verified_at
                    === null
                ) {
                    throw new DomainException(
                        'Somente usuários verificados podem receber perfil comercial.'
                    );
                }

                if (
                    $lockedTarget
                        ->commercial_role
                    === $role
                ) {
                    return $lockedTarget;
                }

                $lockedTarget
                    ->forceFill([
                        'commercial_role' => $role,
                    ])
                    ->save();

                return $lockedTarget
                    ->refresh();
            }
        );
    }
}
