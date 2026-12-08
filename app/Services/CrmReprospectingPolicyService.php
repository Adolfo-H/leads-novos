<?php

namespace App\Services;

use App\Models\CompanyCrmCheck;
use Carbon\CarbonImmutable;

final class CrmReprospectingPolicyService
{
    public function __construct(
        private readonly LeadOperationalClassificationService $classification,
    ) {}

    /**
     * @return array{
     *     eligible: bool,
     *     reason: string,
     *     message: string,
     *     cooldown_days: int,
     *     last_activity_at: string|null,
     *     next_allowed_at: string|null
     * }
     */
    public function evaluate(
        CompanyCrmCheck $crm
    ): array {
        $cooldownDays =
            max(
                1,
                (int) config(
                    'prospector.crm.reprospecting_after_days',
                    90
                )
            );

        $lastActivityAt =
            $this->classification->lastCommercialActivityAt(
                $crm
            );

        /*
         * Se não conseguimos determinar quando
         * aconteceu a última atividade comercial,
         * não liberamos automaticamente.
         */
        if ($lastActivityAt === null) {
            return [
                'eligible' => false,

                'reason' => 'activity_date_unknown',

                'message' => 'Não há data suficiente para '
                    .'liberar reprospecção automática.',

                'cooldown_days' => $cooldownDays,

                'last_activity_at' => null,

                'next_allowed_at' => null,
            ];
        }

        $nextAllowedAt =
            $lastActivityAt
                ->addDays(
                    $cooldownDays
                );

        $eligible =
            CarbonImmutable::now()
                ->greaterThanOrEqualTo(
                    $nextAllowedAt
                );

        return [
            'eligible' => $eligible,

            'reason' => $eligible
                    ? 'cooldown_elapsed'
                    : 'cooldown_active',

            'message' => $eligible
                    ? 'Empresa liberada para reprospecção.'
                    : 'Empresa prospectada recentemente. '
                        .'Aguarde o prazo de reprospecção.',

            'cooldown_days' => $cooldownDays,

            'last_activity_at' => $lastActivityAt
                ->toIso8601String(),

            'next_allowed_at' => $nextAllowedAt
                ->toIso8601String(),
        ];
    }
}
