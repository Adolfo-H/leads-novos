<?php

namespace App\Services\Proposals;

use App\Models\EcProposal;
use RuntimeException;

/** Maps the frozen issued price snapshot, not the editable catalog or current taxes. */
final class ProposalCrmPlanV3027
{
    private const NAMES = ['LICENCIAMENTO' => 'Licenciamento', 'ACOMPANHAMENTO' => 'Acompanhamento', 'RETROATIVAS' => 'Consultas retroativas', 'DFE' => 'DF-e', 'NFSE' => 'NFS-e'];

    public static function cents(mixed $value): int
    {
        if ((! is_string($value) && ! is_int($value)) || preg_match('/^(\d{1,12})(?:\.(\d{1,2})0*)?$/D', (string) $value, $m) !== 1) {
            throw new RuntimeException('Valor monetário do snapshot inválido.');
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    public static function money(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * EC_ANNUAL_AMOUNT_V3031B: standard first-year contract value.
     * Twelve monthly charges plus one-time charges; all amounts in integer cents.
     *
     * @param  array<array-key, mixed>  $items
     */
    public static function dealAmountV3031(array $items, mixed $monthly, mixed $once): string
    {
        $monthlyCents = 0;
        $onceCents = 0;
        foreach ($items as $item) {
            if (! is_array($item) || ($item['quantity'] ?? null) !== '1') {
                throw new RuntimeException('Quantidade do plano incompatível com o valor do negócio.');
            }
            $price = self::cents($item['price'] ?? null);
            if ($price <= 0) {
                throw new RuntimeException('Item sem valor positivo no plano.');
            }
            $frequency = $item['recurringbillingfrequency'] ?? '';
            if ($frequency === 'monthly') {
                $monthlyCents += $price;
            } elseif ($frequency === '') {
                $onceCents += $price;
            } else {
                throw new RuntimeException('Frequência de cobrança não prevista no plano.');
            }
        }
        if ($items === [] || $monthlyCents !== self::cents($monthly) || $onceCents !== self::cents($once)) {
            throw new RuntimeException('Total dos itens não confere com os valores da proposta emitida.');
        }

        return self::money($monthlyCents * 12 + $onceCents);
    }

    /** Only migrate the exact legacy subtotal of a previously started publication. */
    public static function amountActionV3031(mixed $current, string $expected, ?string $legacy = null): string
    {
        $target = self::cents($expected);
        if ($current === null || $current === '') {
            return 'fill';
        }
        $currentCents = self::cents($current);
        if ($currentCents === $target) {
            return 'keep';
        }
        if ($legacy !== null && $currentCents === self::cents($legacy)) {
            return 'upgrade';
        }

        throw new RuntimeException('Valor do negócio diferente do total anual e do subtotal anterior autorizado. Valor existente preservado; confira manualmente.');
    }

    /** @return array{name:string,description:string,items:array<string,array<string,string>>} */
    public static function build(EcProposal $proposal): array
    {
        $quote = $proposal->getAttribute('price_snapshot');
        $numbers = $proposal->getAttribute('proposal_numbers');
        $services = $proposal->getAttribute('service_codes');
        $public = (string) $proposal->getAttribute('public_id');
        $issued = $proposal->getAttribute('issued_on');
        $year = $issued instanceof \DateTimeInterface ? $issued->format('Y') : substr((string) $issued, 0, 4);
        if (! is_array($quote) || ! is_array($numbers) || ! is_array($services) || $services === [] || ! preg_match('/^20\d{2}$/D', $year) || ! preg_match('/^[a-f0-9-]{36}$/iD', $public)) {
            throw new RuntimeException('Proposta sem numeração ou memória de cálculo emitida.');
        }
        $items = [];
        $refs = [];
        $monthly = 0;
        $once = 0;
        foreach ($services as $code) {
            if (! is_string($code) || ! isset(self::NAMES[$code], $numbers[$code], $quote['items'][$code]) || ! ctype_digit((string) $numbers[$code])) {
                throw new RuntimeException('Serviço ou número não identificado no snapshot.');
            }
            $item = $quote['items'][$code];
            if (! is_array($item)) {
                throw new RuntimeException('Memória de cálculo inválida.');
            }
            $ref = 'EC '.$year.'/'.(string) $numbers[$code];
            $refs[] = $ref.' — '.self::NAMES[$code];
            $m = self::cents($item['monthly'] ?? null);
            $s = self::cents($item['implementation'] ?? null);
            $o = self::cents($item['one_time'] ?? null);
            if ($code === 'LICENCIAMENTO' && (bool) $proposal->getAttribute('license_setup_waived') && $s !== 0) {
                throw new RuntimeException('Snapshot incompatível com a isenção de implantação.');
            }
            $monthly += $m;
            $once += $s + $o;
            $basis = 'Base de cálculo: '.(string) ($item['quantity'] ?? 'não informada').($code === 'DFE' ? ' CNPJs' : ($code === 'RETROATIVAS' ? ' documentos do período' : ' documentos/mês')).'.';
            $lineNote = ' Pagamento: '.(int) $proposal->payment_days.' dias corridos, conforme proposta emitida.';
            if ($code === 'LICENCIAMENTO' && (bool) $proposal->getAttribute('license_setup_waived')) {
                $lineNote .= ' Implantação isenta: '.(string) $proposal->getAttribute('license_setup_reason').'.';
            }
            if (is_string($quote['related_license_reference'] ?? null)) {
                $lineNote .= ' Licenciamento previsto na proposta relacionada '.$quote['related_license_reference'].'.';
            }
            if (trim((string) $proposal->notes) !== '') {
                $lineNote .= ' Observações: '.mb_substr((string) $proposal->notes, 0, 1000);
            }
            foreach (['monthly' => $m, 'setup' => $s, 'once' => $o] as $kind => $cents) {
                if ($cents === 0) {
                    continue;
                }
                $label = match ($kind) {
                    'monthly' => 'Mensalidade',
                    'setup' => 'Implantação',
                    default => self::NAMES[$code],
                };
                if (count($services) > 1 && $kind !== 'once') {
                    $label .= ' — '.self::NAMES[$code];
                }
                $props = [
                    'name' => $label,
                    'description' => $ref.' — '.self::NAMES[$code].'. '.$basis.' Valor final com tributos incorporados.'.$lineNote,
                    'hs_sku' => 'EC-'.$public.'-'.$code.'-'.$kind,
                    'quantity' => '1',
                    'price' => self::money($cents),
                ];
                if ($kind === 'monthly') {
                    $props['recurringbillingfrequency'] = 'monthly';
                }
                // One-time is represented by an absent recurringbillingfrequency, not "one_time".
                $items[$code.'_'.$kind] = $props;
            }
        }
        if ($items === [] || $monthly !== self::cents($quote['monthly_final'] ?? null) || $once !== self::cents($quote['one_time_final'] ?? null) || $monthly !== self::cents($proposal->getAttribute('monthly_final')) || $once !== self::cents($proposal->getAttribute('one_time_final'))) {
            throw new RuntimeException('Itens e totais congelados não conferem. Nenhum negócio será publicado.');
        }
        $description = implode("\n", $refs)."\nCliente: ".$proposal->client_name."\nMensalidades: R$ ".self::money($monthly)."\nValores pontuais: R$ ".self::money($once)."\nValores finais com tributos. Validade: ".(int) $proposal->validity_days.' dias; pagamento: '.(int) $proposal->payment_days.' dias corridos.';
        if ((bool) $proposal->getAttribute('license_setup_waived')) {
            $description .= "\nImplantação de licenciamento isenta: ".(string) $proposal->getAttribute('license_setup_reason');
        }
        if (trim((string) $proposal->notes) !== '') {
            $description .= "\nObservações da proposta: ".(string) $proposal->notes;
        }
        if (is_string($quote['related_license_reference'] ?? null)) {
            $description .= "\nLicenciamento previsto na proposta relacionada: ".$quote['related_license_reference'];
        }
        $description .= "\nReferência Prospector: ".$public;
        $name = implode(' + ', array_map(fn ($code) => 'EC '.$year.'/'.(string) $numbers[$code], $services)).' — '.implode(' + ', array_map(fn ($code) => self::NAMES[$code], $services)).' — '.$proposal->client_name;

        return ['name' => mb_substr($name, 0, 240), 'description' => $description, 'items' => $items];
    }
}
