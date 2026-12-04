<?php

namespace App\Services\Proposals;

use App\Models\EcProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Independent proposals, not revisions. No remote side effects during splitting. */
final class ProposalSplitV3028
{
    public static function needsSplit(EcProposal $proposal): bool
    {
        // EC_PHPSTAN_V3030B: use serialized, cast Eloquent values, not inferred SQL scalar types.
        $attributes = $proposal->attributesToArray();
        $services = $attributes['service_codes'] ?? null;

        return ($attributes['status'] ?? null) === 'draft' && ($attributes['origin'] ?? null) !== 'imported'
            && ($attributes['parent_id'] ?? null) === null && is_array($services) && count($services) > 1;
    }

    /** Resolve only the licensing proposal of this same request and same customer. */
    public static function relatedLicense(EcProposal $proposal, bool $issued = false): ?EcProposal
    {
        $id = (int) $proposal->getAttribute('related_license_v3028');
        if ($id === 0) {
            return null;
        }
        $lic = EcProposal::query()->find($id);
        $group = (int) $proposal->getAttribute('split_group_v3028');
        $attributes = $lic?->attributesToArray() ?? [];
        if ($lic === null || $group < 1 || (int) ($attributes['split_group_v3028'] ?? 0) !== $group
            || (int) $lic->id === (int) $proposal->id || ($attributes['origin'] ?? null) === 'imported'
            || ($attributes['service_codes'] ?? null) !== ['LICENCIAMENTO']
            || (string) $lic->client_name !== (string) $proposal->client_name
            || (string) $lic->client_cnpj !== (string) $proposal->client_cnpj
            || (int) $lic->company_id !== (int) $proposal->company_id
            || (int) $lic->hubspot_company_id !== (int) $proposal->hubspot_company_id) {
            throw ValidationException::withMessages(['license_status' => 'Proposta de Licenciamento relacionada não conferida. Confira os registros do mesmo pedido.']);
        }
        $numbers = $attributes['proposal_numbers'] ?? null;
        if ($issued && (! in_array($attributes['status'] ?? null, ['issued', 'sent', 'accepted', 'partially_accepted'], true)
            || ! is_array($numbers) || ! isset($numbers['LICENCIAMENTO']) || empty($attributes['issued_on']))) {
            throw ValidationException::withMessages(['license_status' => 'Emita primeiro o Licenciamento relacionado. O Acompanhamento/Retroativas mantém a condição comercial conjunta, sem presumir licença ativa.']);
        }

        return $lic;
    }

    public static function reference(EcProposal $proposal): ?string
    {
        $lic = self::relatedLicense($proposal, true);
        if ($lic === null) {
            return null;
        }
        $attributes = $lic->attributesToArray();
        $year = substr((string) ($attributes['issued_on'] ?? ''), 0, 4);
        $numbers = $attributes['proposal_numbers'] ?? null;
        $number = is_array($numbers) ? (int) ($numbers['LICENCIAMENTO'] ?? 0) : 0;
        if (! preg_match('/^20\d{2}$/D', $year) || $number < 1) {
            throw ValidationException::withMessages(['license_status' => 'Numeração do Licenciamento relacionado inválida.']);
        }

        return 'PROPOSTA_COMERCIAL_EC_'.$year.'_'.$number.'_LICENCIAMENTO';
    }

    /** @param array<string,mixed> $values */
    public static function preserveScope(?EcProposal $proposal, array $values): void
    {
        if ($proposal === null || ! $proposal->getAttribute('split_group_v3028')) {
            return;
        }
        if (array_values(array_unique((array) ($values['service_codes'] ?? []))) !== ($proposal->attributesToArray()['service_codes'] ?? null)) {
            throw ValidationException::withMessages(['service_codes' => 'Esta proposta já foi separada por serviço. Crie um novo rascunho para outro escopo.']);
        }
        // Customer identity is shared by the related proposals; don't accidentally move one sibling.
        foreach (['client_name', 'client_cnpj', 'company_id', 'hubspot_company_id'] as $field) {
            if (trim((string) ($values[$field] ?? '')) !== trim((string) $proposal->getAttribute($field))) {
                throw ValidationException::withMessages([$field => 'A identidade do cliente deste pedido separado deve permanecer a mesma. Crie outra proposta para outro cliente.']);
            }
        }
    }

    /** @return list<EcProposal> */
    public function prepare(User $actor, EcProposal $source, ProposalWorkflow $workflow): array
    {
        abort_unless($actor->isCommercialManager(), 403);

        return DB::transaction(function () use ($actor, $source, $workflow): array {
            $source = EcProposal::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();
            if ($source->getAttribute('split_group_v3028') || ! self::needsSplit($source)) {
                throw ValidationException::withMessages(['proposal' => 'Este rascunho já foi separado ou deixou de ser um rascunho combinado. Abra os detalhes atuais.']);
            }
            if ($source->hubspot_deal_id !== null) {
                throw ValidationException::withMessages(['hubspot_deal_id' => 'Para separar vários serviços, edite o rascunho e deixe o negócio em branco. Cada serviço terá seu próprio negócio; nenhum vínculo existente será repartido.']);
            }
            if ($source->proposal_numbers || $source->documents()->exists()
                || DB::table('ec_proposal_number_ledger')->where('proposal_id', $source->id)->exists()
                || DB::table(ProposalCrmPublisherV3027::PUBLICATIONS)->where('proposal_id', $source->id)->exists()
                || ProposalCrmDecisionV309::detail((int) $source->id)['mode'] !== 'automatic') {
                throw ValidationException::withMessages(['proposal' => 'O rascunho possui numeração, documento, publicação ou decisão de vínculo comercial. Separação automática bloqueada.']);
            }
            $workflow->assertCompleteForSplitV3028($source);
            $codes = array_values(array_unique((array) ($source->attributesToArray()['service_codes'] ?? [])));
            // The license must be emitted before a related accompaniment or retroactive proposal.
            if (in_array('LICENCIAMENTO', $codes, true)) {
                $codes = array_merge(['LICENCIAMENTO'], array_diff($codes, ['LICENCIAMENTO']));
            }
            $base = $source->only([
                'client_name', 'client_contact', 'client_email', 'client_cnpj', 'client_logo_path',
                'company_id', 'hubspot_company_id', 'hubspot_deal_id', 'recurring_total', 'recurring_from', 'recurring_to',
                'retro_total', 'retro_from', 'retro_to', 'retro_deadline', 'dfe_cnpj_count', 'dfe_total', 'nfse_cnpj_count', 'nfse_total',
                'license_status', 'validity_days', 'payment_days', 'sales_responsible', 'notes', 'price_date',
                'license_setup_waived', 'license_setup_reason', 'crm_publish',
            ]);
            // date:Y-m-d casts serialize to the original date-only contract of ProposalPricing.
            $serialized = $source->attributesToArray();
            foreach (['price_date', 'recurring_from', 'recurring_to', 'retro_from', 'retro_to'] as $field) {
                $base[$field] = $serialized[$field] ?? null;
            }
            $base['service_codes'] = $codes;
            if (in_array('LICENCIAMENTO', $codes, true) && in_array('RETROATIVAS', $codes, true) && $base['license_status'] === 'NAO_ATIVO') {
                $base['license_status'] = 'SERA_CONTRATADO_NESTE_PEDIDO';
            }
            $pricing = app(ProposalPricing::class);
            $combined = $pricing->quote($base);
            $prepared = [];
            $monthly = $once = 0;
            $group = (int) $source->id;
            foreach ($codes as $code) {
                $values = array_replace($base, ['service_codes' => [$code], 'hubspot_deal_id' => null]);
                $related = in_array('LICENCIAMENTO', $codes, true) && ($code === 'ACOMPANHAMENTO'
                    || ($code === 'RETROATIVAS' && $base['license_status'] !== 'ATIVO'));
                if ($related) {
                    $values['license_status'] = 'SERA_CONTRATADO_NESTE_PEDIDO';
                } elseif (! in_array($code, ['ACOMPANHAMENTO', 'RETROATIVAS'], true)) {
                    $values['license_status'] = 'NAO_ATIVO';
                }
                $values = array_replace($values, ProposalSetupV3027::terms($values));
                foreach ([
                    'recurring_total' => ['LICENCIAMENTO', 'ACOMPANHAMENTO'], 'recurring_from' => ['LICENCIAMENTO', 'ACOMPANHAMENTO'], 'recurring_to' => ['LICENCIAMENTO', 'ACOMPANHAMENTO'],
                    'retro_total' => ['RETROATIVAS'], 'retro_from' => ['RETROATIVAS'], 'retro_to' => ['RETROATIVAS'], 'retro_deadline' => ['RETROATIVAS'],
                    'dfe_cnpj_count' => ['DFE'], 'dfe_total' => ['DFE'], 'nfse_cnpj_count' => ['NFSE'], 'nfse_total' => ['NFSE'],
                ] as $field => $applicable) {
                    if (! in_array($code, $applicable, true)) {
                        $values[$field] = null;
                    }
                }
                $quote = $pricing->quote($values + ['related_license' => $related]);
                // Every financial component must agree with the combined quote, not only the sum.
                foreach (['monthly', 'one_time', 'implementation'] as $key) {
                    if (ProposalCrmPlanV3027::cents($quote['items'][$code][$key] ?? null) !== ProposalCrmPlanV3027::cents($combined['items'][$code][$key] ?? null)) {
                        throw ValidationException::withMessages(['prices' => 'Separação alteraria valores de '.$code.'. Nenhuma proposta foi dividida.']);
                    }
                }
                $monthly += ProposalCrmPlanV3027::cents($quote['monthly_final']);
                $once += ProposalCrmPlanV3027::cents($quote['one_time_final']);
                $prepared[] = array_replace($values, [
                    'price_snapshot' => $quote, 'monthly_final' => $quote['monthly_final'], 'one_time_final' => $quote['one_time_final'],
                    'split_group_v3028' => $group, 'related_license_v3028' => $related ? $group : null, 'updated_by' => $actor->id,
                ]);
            }
            if ($monthly !== ProposalCrmPlanV3027::cents($combined['monthly_final']) || $once !== ProposalCrmPlanV3027::cents($combined['one_time_final'])) {
                throw ValidationException::withMessages(['prices' => 'A soma das propostas separadas não confere com a cotação conjunta.']);
            }
            $result = [];
            foreach ($prepared as $index => $attributes) {
                if ($index === 0) {
                    $source->forceFill($attributes)->save();
                    $p = $source;
                } else {
                    $p = EcProposal::query()->create($attributes + [
                        'public_id' => (string) Str::uuid(), 'origin' => 'new', 'status' => 'draft', 'created_by' => $source->created_by ?? $actor->id,
                    ]);
                    $workflow->event($p, $actor, 'draft_created', ['split_group' => $group]);
                }
                $workflow->event($p, $actor, 'proposal_split_v3028', ['source_id' => $group, 'original_services' => $codes, 'service' => $p->service_codes]);
                $result[] = $p;
            }

            return $result;
        }, 3);
    }

    /** The split is committed before any PDF or CRM request. Each sibling can be resumed separately. */
    public function emit(User $actor, EcProposal $source, ProposalWorkflow $workflow): string
    {
        $members = $this->prepare($actor, $source, $workflow);
        $messages = [];
        foreach ($members as $member) {
            try {
                $issued = $workflow->issue($actor, $member);
                $message = 'Proposta #'.$issued->id.' ('.implode(', ', (array) $issued->service_codes).'): PDF emitido.';
                $publisher = app(ProposalCrmPublisherV3027::class);
                if ($publisher->eligible($issued)) {
                    try {
                        $message .= ' '.$publisher->publish($actor, $issued);
                    } catch (Throwable) {
                        $message .= ' Publicação HubSpot pendente; confira nos detalhes.';
                    }
                }
                $messages[] = $message;
            } catch (ValidationException $e) {
                $messages[] = 'Proposta #'.$member->id.' pendente: '.$e->getMessage().' Abra o grupo e confira os registros restantes.';
                break;
            } catch (Throwable $e) {
                report($e);
                $messages[] = 'Emissão interrompida na proposta #'.$member->id.'. Confira seu estado e continue individualmente, sem criar outro rascunho.';
                break;
            }
        }

        return count($members).' propostas independentes no pedido. '.implode(' ', $messages);
    }
}
