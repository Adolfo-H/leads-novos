<?php

namespace App\Services\Proposals;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Simulation only: adapt monthly/annual volumes to the official calculator. */
final class ProposalQuickQuoteV3030
{
    /** @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function input(array $data): array
    {
        $services = (array) ($data['service_codes'] ?? []);
        if ($services === [] || array_diff($services, ProposalPricing::ALL) !== []) {
            throw ValidationException::withMessages(['service_codes' => 'Selecione pelo menos um serviço válido.']);
        }
        $license = (string) ($data['license_status'] ?? 'NAO_ATIVO');
        if (in_array('LICENCIAMENTO', $services, true) && $license === 'NAO_ATIVO') {
            $license = 'SERA_CONTRATADO_NESTE_PEDIDO';
        }
        $fields = [
            'service_codes' => $services,
            'price_date' => $data['price_date'],
            'license_status' => $license,
            'license_setup_waived' => in_array('LICENCIAMENTO', $services, true) && in_array($data['license_setup_waived'] ?? false, [true, 1, '1'], true),
            'license_setup_reason' => 'Simulação de isenção — não constitui aprovação comercial',
            'related_license' => false,
        ];
        if (array_intersect($services, ['LICENCIAMENTO', 'ACOMPANHAMENTO']) !== []) {
            $fields['recurring_total'] = self::annual($data, 'recurring');
        }
        if (in_array('RETROATIVAS', $services, true)) {
            $fields['retro_total'] = self::quantity($data, 'retro_total', 1, 100000000);
        }
        if (in_array('DFE', $services, true)) {
            $fields['dfe_cnpj_count'] = self::quantity($data, 'dfe_cnpj_count', 1, 350);
            // Informational only. DF-e has a fixed price per CNPJ band, not a per-document charge.
            $fields['dfe_total'] = isset($data['dfe_quantity']) ? self::annual($data, 'dfe', 0) : 0;
        }
        if (in_array('NFSE', $services, true)) {
            $fields['nfse_cnpj_count'] = self::quantity($data, 'nfse_cnpj_count', 1, 100000);
            $fields['nfse_total'] = self::annual($data, 'nfse');
        }

        return $fields;
    }

    /** @param array<string,mixed> $data */
    private static function quantity(array $data, string $key, int $minimum, int $maximum): int
    {
        $value = $data[$key] ?? null;
        if ((! is_int($value) && ! is_string($value)) || preg_match('/^[0-9]+$/D', (string) $value) !== 1 || (int) $value < $minimum || (int) $value > $maximum) {
            throw ValidationException::withMessages([$key => 'Informe uma quantidade inteira entre '.$minimum.' e '.$maximum.'.']);
        }

        return (int) $value;
    }

    /** @param array<string,mixed> $data */
    private static function annual(array $data, string $prefix, int $minimum = 1): int
    {
        $basis = $data[$prefix.'_basis'] ?? 'annual';
        if (! in_array($basis, ['annual', 'monthly'], true)) {
            throw ValidationException::withMessages([$prefix.'_basis' => 'Selecione média mensal ou total anual.']);
        }
        $quantity = self::quantity($data, $prefix.'_quantity', $minimum, $basis === 'monthly' ? intdiv(100000000, 12) : 100000000);

        return $basis === 'monthly' ? $quantity * 12 : $quantity;
    }

    /** @param array<string,mixed> $fields
     * @param  array<string,mixed>  $quote
     * @return array<string,mixed>
     */
    public static function summary(array $fields, array $quote): array
    {
        $items = [];
        $monthly = $setup = $once = 0;
        $names = ['LICENCIAMENTO' => 'Licenciamento', 'ACOMPANHAMENTO' => 'Acompanhamento', 'RETROATIVAS' => 'Consultas retroativas', 'DFE' => 'DF-e', 'NFSE' => 'NFS-e'];
        foreach ((array) $fields['service_codes'] as $service) {
            $item = $quote['items'][$service] ?? null;
            if (! is_array($item) || ! isset($names[$service])) {
                throw new RuntimeException('Resultado da calculadora incompleto.');
            }
            $m = ProposalCrmPlanV3027::cents($item['monthly'] ?? null);
            $s = ProposalCrmPlanV3027::cents($item['implementation'] ?? null);
            $o = ProposalCrmPlanV3027::cents($item['one_time'] ?? null);
            $monthly += $m;
            $setup += $s;
            $once += $o;
            $basis = match ($service) {
                'DFE' => (int) $fields['dfe_cnpj_count'].' CNPJ(s)',
                'NFSE' => (int) $item['quantity'].' NFS-e/mês · '.(int) $fields['nfse_cnpj_count'].' CNPJ(s)',
                'RETROATIVAS' => (int) $fields['retro_total'].' documentos no período',
                default => (int) $item['quantity'].' notas/mês · '.(int) $fields['recurring_total'].' em 12 meses',
            };
            $items[] = [
                'service' => $service,
                'name' => $names[$service],
                'basis' => $basis,
                'monthly' => ProposalCrmPlanV3027::money($m),
                'implementation' => ProposalCrmPlanV3027::money($s),
                'one_time' => ProposalCrmPlanV3027::money($o),
                'implementation_state' => (string) ($item['implementation_state'] ?? ($s > 0 ? 'charged' : 'not_applicable')),
                'implementation_original' => isset($item['implementation_original']) ? ProposalCrmPlanV3027::money(ProposalCrmPlanV3027::cents($item['implementation_original'])) : null,
            ];
        }
        if ($monthly !== ProposalCrmPlanV3027::cents($quote['monthly_final'] ?? null) || $setup + $once !== ProposalCrmPlanV3027::cents($quote['one_time_final'] ?? null)) {
            throw new RuntimeException('Totais individuais divergentes da calculadora oficial.');
        }

        return [
            'price_date' => $fields['price_date'],
            'monthly' => ProposalCrmPlanV3027::money($monthly),
            'implementation' => ProposalCrmPlanV3027::money($setup),
            'one_time' => ProposalCrmPlanV3027::money($once),
            'total_one_time' => ProposalCrmPlanV3027::money($setup + $once),
            'items' => $items,
        ];
    }
}
