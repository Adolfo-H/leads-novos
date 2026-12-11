<?php

namespace App\Services\Proposals;

use InvalidArgumentException;

/** Reviewed document terms, not a quote, an invoice or proof of acceptance/payment. */
final class NegotiatedProposalTerms
{
    public const KEY = 'negotiated_agreement_v1';

    /** @return array<string, mixed>|null */
    public static function read(mixed $evidence, mixed $documentHash): ?array
    {
        if (! is_array($evidence) || ! is_string($documentHash)) {
            return null;
        }
        try {
            $terms = self::validate($evidence[self::KEY] ?? null);

            return hash_equals($documentHash, (string) $terms['document_sha256']) ? $terms : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    public static function validate(mixed $record): array
    {
        if (! is_array($record) || ($record['version'] ?? null) !== 1) {
            throw new InvalidArgumentException('Condição negociada inválida.');
        }
        // Declare each required key explicitly so static analysis can prove its presence.
        $out = [
            'version' => 1,
            'document_sha256' => self::requiredText($record, 'document_sha256'),
            'title' => self::requiredText($record, 'title'),
            'historic_number' => self::requiredText($record, 'historic_number'),
            'revision_label' => self::requiredText($record, 'revision_label'),
            'service' => self::requiredText($record, 'service'),
            'client' => self::requiredText($record, 'client'),
            'scope' => self::requiredText($record, 'scope'),
            'contact' => self::requiredText($record, 'contact'),
            'recipient_email' => self::requiredText($record, 'recipient_email'),
            'responsible_name' => self::requiredText($record, 'responsible_name'),
            'responsible_email' => self::requiredText($record, 'responsible_email'),
            'issued_on' => self::requiredText($record, 'issued_on'),
            'reference_from' => self::requiredText($record, 'reference_from'),
            'reference_to' => self::requiredText($record, 'reference_to'),
            'tax_note' => self::requiredText($record, 'tax_note'),
            'payment_note' => self::requiredText($record, 'payment_note'),
            'after_note' => self::requiredText($record, 'after_note'),
            'dependency_note' => self::requiredText($record, 'dependency_note'),
        ];
        foreach (['title' => 500, 'client' => 220, 'contact' => 160, 'responsible_name' => 220, 'recipient_email' => 320, 'responsible_email' => 320] as $key => $limit) {
            if (strlen($out[$key]) > $limit) {
                throw new InvalidArgumentException('Campo documental muito longo: '.$key);
            }
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $out['document_sha256']) !== 1 || preg_match('/^[0-9]{1,20}$/D', $out['historic_number']) !== 1 || preg_match('/^REV[1-9][0-9]{0,3}$/D', $out['revision_label']) !== 1 || ! in_array($out['service'], ['LICENCIAMENTO', 'ACOMPANHAMENTO', 'DFE', 'NFSE'], true)) {
            throw new InvalidArgumentException('Identificação documental inválida.');
        }
        foreach (['recipient_email', 'responsible_email'] as $key) {
            if (filter_var($out[$key], FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException('E-mail documental inválido.');
            }
        }
        foreach (['issued_on', 'reference_from', 'reference_to'] as $key) {
            $date = $out[$key];
            if (preg_match('/^(20\d{2})-(\d{2})-(\d{2})$/D', $date, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new InvalidArgumentException('Data documental inválida: '.$key);
            }
        }
        if ($out['reference_from'] > $out['reference_to']) {
            throw new InvalidArgumentException('Período de referência invertido.');
        }
        $out['historic_year'] = self::requiredInteger($record, 'historic_year', 2000, 2099);
        $out['annual_quantity'] = self::requiredInteger($record, 'annual_quantity', 1, 2147483647);
        $out['monthly_quantity'] = self::requiredInteger($record, 'monthly_quantity', 1, 2147483647);
        $out['payment_days'] = self::requiredInteger($record, 'payment_days', 1, 365);
        $out['validity_days'] = self::requiredInteger($record, 'validity_days', 1, 365);
        $out['monthly_cents'] = self::requiredInteger($record, 'monthly_cents', 1, 99999999999);
        $out['total_cents'] = self::requiredInteger($record, 'total_cents', 1, 99999999999);
        $setup = $record['setup_cents'] ?? null;
        if ($setup !== null && (! is_int($setup) || $setup <= 0 || $setup > 99999999999)) {
            throw new InvalidArgumentException('Implantação inválida.');
        }
        $out['setup_cents'] = $setup;
        $references = $record['prior_documents'] ?? null;
        if (! is_array($references) || ! array_is_list($references) || count($references) > 20) {
            throw new InvalidArgumentException('Referências anteriores inválidas.');
        }
        foreach ($references as $reference) {
            if (! is_string($reference) || trim($reference) === '' || strlen($reference) > 500) {
                throw new InvalidArgumentException('Referência anterior inválida.');
            }
        }
        $out['prior_documents'] = $references;
        $rows = $record['schedule'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) < 1 || count($rows) > 120) {
            throw new InvalidArgumentException('Cronograma inválido.');
        }
        $monthly = [];
        $payments = [];
        $schedule = [];
        $total = 0;
        $setups = 0;
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new InvalidArgumentException('Linha do cronograma inválida.');
            }
            $competence = $row['competence'] ?? null;
            $payment = $row['payment_month'] ?? null;
            $kind = $row['kind'] ?? null;
            $cents = $row['cents'] ?? null;
            if (! is_string($competence) || ! is_string($payment) || ! self::validMonth($competence) || ! self::validMonth($payment) || ! is_int($cents) || $cents < 1 || $cents > 99999999999) {
                throw new InvalidArgumentException('Competência, pagamento ou valor inválido.');
            }
            if ($kind === 'monthly') {
                if ($cents !== $out['monthly_cents'] || isset($monthly[$competence])) {
                    throw new InvalidArgumentException('Mensalidade divergente ou competência duplicada.');
                }
                $monthly[$competence] = true;
            } elseif ($kind === 'implantation') {
                if (++$setups !== 1 || $cents !== $setup) {
                    throw new InvalidArgumentException('Implantação duplicada ou divergente.');
                }
            } else {
                throw new InvalidArgumentException('Natureza da cobrança inválida.');
            }
            $payments[$payment] = ($payments[$payment] ?? 0) + $cents;
            $total += $cents;
            $schedule[] = ['competence' => $competence, 'kind' => $kind, 'cents' => $cents, 'payment_month' => $payment];
        }
        if ($monthly === [] || ($setup === null ? $setups !== 0 : $setups !== 1) || $total !== $out['total_cents']) {
            throw new InvalidArgumentException('Total do cronograma ou implantação não confere.');
        }
        ksort($monthly);
        ksort($payments);
        usort($schedule, static fn (array $a, array $b): int => [$a['competence'], $a['kind']] <=> [$b['competence'], $b['kind']]);
        $out['schedule'] = $schedule;
        $out['payment_totals'] = $payments;
        $out['first_monthly'] = array_key_first($monthly);
        $out['last_monthly'] = array_key_last($monthly);

        return $out;
    }

    /** @param array<array-key, mixed> $record */
    private static function requiredText(array $record, string $key): string
    {
        $value = $record[$key] ?? null;
        if (! is_string($value) || trim($value) === '' || strlen($value) > 2000) {
            throw new InvalidArgumentException('Campo documental inválido: '.$key);
        }

        return trim($value);
    }

    /** @param array<array-key, mixed> $record */
    private static function requiredInteger(array $record, string $key, int $min, int $max): int
    {
        $value = $record[$key] ?? null;
        if (! is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException('Valor documental inválido: '.$key);
        }

        return $value;
    }

    private static function validMonth(mixed $value): bool
    {
        return is_string($value) && preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D', $value) === 1;
    }

    public static function decimal(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function money(int $cents): string
    {
        return 'R$ '.number_format(intdiv($cents, 100), 0, ',', '.').','.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function month(string $month): string
    {
        return substr($month, 5, 2).'/'.substr($month, 0, 4);
    }
}
