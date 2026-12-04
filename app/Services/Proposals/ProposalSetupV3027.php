<?php

namespace App\Services\Proposals;

use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ProposalSetupV3027
{
    /** @param array<string, mixed> $values
     * @return array{license_setup_waived: bool, license_setup_reason: ?string}
     */
    public static function terms(array $values): array
    {
        $waived = in_array('LICENCIAMENTO', (array) ($values['service_codes'] ?? []), true)
            && in_array($values['license_setup_waived'] ?? false, [true, 1, '1'], true);
        $reason = $waived ? trim((string) ($values['license_setup_reason'] ?? '')) : null;
        if ($waived && ($reason === '' || mb_strlen((string) $reason) > 240)) {
            throw ValidationException::withMessages(['license_setup_reason' => 'Informe o motivo da isenção de implantação (até 240 caracteres).']);
        }

        return ['license_setup_waived' => $waived, 'license_setup_reason' => $reason];
    }

    /**
     * Compare generator's per-service audit with the frozen price before storing any PDF.
     *
     * @param  array<string,mixed>  $quote
     * @param  array<string,mixed>  $generated
     * @param  list<string>  $services
     */
    public static function assertRendered(array $quote, array $generated, array $services, bool $waived): void
    {
        foreach ($services as $service) {
            $item = $quote['items'][$service] ?? null;
            $record = $generated['servicos'][$service] ?? null;
            if (! is_array($item) || ! is_array($record) || ! isset($generated['pdfs'][$service])) {
                throw new RuntimeException('Auditoria de valores do PDF incompleta: '.$service);
            }
            if (in_array($service, ['DFE', 'NFSE'], true)) {
                $values = [$record['monthly'] ?? null, $record['one_time'] ?? null, $record['implementation'] ?? null];
            } elseif ($service === 'RETROATIVAS') {
                $values = ['0.00', $record['valor_final'] ?? null, $record['implantacao_final'] ?? null];
            } else {
                $values = [$record['valor_mensal_final'] ?? null, '0.00', $service === 'LICENCIAMENTO' ? ($record['implantacao_final'] ?? null) : '0.00'];
            }
            foreach (['monthly', 'one_time', 'implementation'] as $index => $field) {
                if (ProposalCrmPlanV3027::cents($values[$index]) !== ProposalCrmPlanV3027::cents($item[$field] ?? null)) {
                    throw new RuntimeException('Valor do documento diverge da memória de cálculo: '.$service.' / '.$field);
                }
            }
            if ($service === 'LICENCIAMENTO' && $waived && (($record['implantacao_isenta'] ?? false) !== true || ProposalCrmPlanV3027::cents($values[2]) !== 0)) {
                throw new RuntimeException('PDF não confirmou implantação isenta.');
            }
        }
    }
}
