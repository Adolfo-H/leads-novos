<?php

namespace App\Services\Proposals;

use Illuminate\Support\Str;
use RuntimeException;

/** Never guess a stage ID or move an already advanced/closed deal backwards. */
final class ProposalSentStageV3029
{
    /**
     * @param  array<string,mixed>  $data
     * @return array{action:string,id:string,label:string}
     */
    public static function resolve(array $data, string $current, string $configured = ''): array
    {
        if (! is_array($data['results'] ?? null) || isset($data['paging']['next'])) {
            throw new RuntimeException('Lista de etapas incompleta; nenhuma etapa foi alterada.');
        }
        $stages = [];
        $matches = [];
        foreach ($data['results'] as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null) || ! is_string($row['label'] ?? null) || ($row['archived'] ?? false)) {
                continue;
            }
            $id = $row['id'];
            if ($id === '' || isset($stages[$id])) {
                throw new RuntimeException('Identificadores de etapa inválidos ou duplicados.');
            }
            $order = filter_var($row['displayOrder'] ?? null, FILTER_VALIDATE_INT);
            $stages[$id] = ['id' => $id, 'label' => $row['label'], 'order' => $order, 'open' => in_array($row['metadata']['isClosed'] ?? null, [false, 'false'], true)];
            $label = Str::lower(trim(Str::ascii($row['label'])));
            if ($configured !== '' ? $id === $configured : in_array($label, ['proposta enviada', 'proposta enviada ao cliente', 'propostas enviadas'], true)) {
                $matches[] = $id;
            }
        }
        if (count($matches) !== 1) {
            throw new RuntimeException('Etapa Proposta enviada ausente ou ambígua nesta pipeline. Configure HUBSPOT_PROPOSAL_SENT_STAGE com o ID real da etapa.');
        }
        $target = $stages[$matches[0]];
        $from = $stages[$current] ?? null;
        if ($from === null || ! $from['open'] || ! $target['open'] || $from['order'] === false || $target['order'] === false || in_array($target['id'], ['contractsent', 'closedwon', 'closedlost', '14249606', '14249607'], true)) {
            throw new RuntimeException('Etapa atual ou destino não confirmado como aberto. Nenhuma alteração realizada.');
        }
        if ($from['id'] === $target['id']) {
            return ['action' => 'already', 'id' => $from['id'], 'label' => $from['label']];
        }
        if ($from['order'] > $target['order']) {
            return ['action' => 'preserve', 'id' => $from['id'], 'label' => $from['label']];
        }
        if ($from['order'] === $target['order']) {
            throw new RuntimeException('Etapas distintas com a mesma ordem; confira a pipeline.');
        }

        return ['action' => 'advance', 'id' => $target['id'], 'label' => $target['label']];
    }
}
