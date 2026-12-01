<?php

namespace App\Http\Controllers;

use App\Models\EcProposal;
use App\Models\User;
use App\Services\HubSpotWebhookMirrorSyncService;
use App\Services\Proposals\ProposalActivityV305;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class HistoricalProposalCrmController extends Controller
{
    public function confirm(Request $request, EcProposal $proposal): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isCommercialManager(), 403);
        abort_unless($proposal->origin === 'imported', 422);
        $data = $request->validate([
            'company_external_id' => ['required', 'string', 'regex:/^[0-9]{1,20}$/D'],
            'deal_external_id' => ['required', 'string', 'max:500'],
            'refresh_mirror' => ['nullable', 'boolean'],
            'confirm_crm' => ['accepted'],
        ]);
        // EC_CRM_DECISION_V309: an explicit historical link may use any actual association.
        $dealExternal = ProposalActivityV305::dealId((string) $data['deal_external_id'], (string) config('services.hubspot.portal_id', ''));
        if ($dealExternal === null) {
            throw ValidationException::withMessages(['deal_external_id' => 'Informe o ID ou o link de um negócio da conta HubSpot configurada.']);
        }
        $data['deal_external_id'] = $dealExternal;
        if ($request->boolean('refresh_mirror')) {
            try {
                app(HubSpotWebhookMirrorSyncService::class)->refreshDealForProposalV305($dealExternal);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['deal_external_id' => 'Não foi possível atualizar o negócio no espelho. Confira o ID ou tente novamente.']);
            }
        }
        DB::transaction(function () use ($proposal, $data, $actor): void {
            $p = EcProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            abort_unless($p->origin === 'imported', 422);
            $meta = DB::table('ec_proposal_history_metadata')->where('proposal_id', $p->id)->lockForUpdate()->first();
            abort_if($meta === null, 422, 'Metadados históricos indisponíveis.');
            $company = DB::table('hubspot_companies')->where('hubspot_id', $data['company_external_id'])->first();
            $deal = DB::table('hubspot_deals')->where('hubspot_id', $data['deal_external_id'])->first();
            if ($company === null || $deal === null) {
                throw ValidationException::withMessages(['deal_external_id' => 'Empresa ou negócio não consta do espelho local do HubSpot.']);
            }
            $links = DB::table('hubspot_company_deal')->where('hubspot_deal_id', $deal->id)->get();
            $own = $links->firstWhere('hubspot_company_id', $company->id);
            if ($own === null) {
                throw ValidationException::withMessages(['deal_external_id' => 'A empresa não está associada a esse negócio no espelho do HubSpot. Confira os IDs ou marque Atualizar negócio antes de vincular.']);
            }
            $evidence = json_decode((string) $meta->evidence, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($evidence)) {
                $evidence = [];
            }
            $previous = ['company_id' => $p->hubspot_company_id, 'deal_id' => $p->hubspot_deal_id, 'metadata_company_id' => $meta->crm_company_id, 'metadata_deal_id' => $meta->crm_deal_id, 'crm_match' => $meta->crm_match];
            $stage = (string) ($deal->stage_label ?? '');
            $accepted = in_array(mb_strtoupper(Str::ascii($stage)), ['ACEITE DA PROPOSTA', 'CONTRATO ASSINADO', 'INICIO DO TESTE', 'NEGOCIO FECHADO'], true);
            $evidence['crm_v4'] = ['version' => 4, 'manual' => true, 'match' => 'manual_confirmed', 'company_reason' => 'manager_review', 'company_candidates' => [(int) $company->id], 'deal_candidates' => [(int) $deal->id], 'generic_candidate' => null];
            DB::table('ec_proposals')->where('id', $p->id)->update([
                'hubspot_company_id' => $company->id,
                'hubspot_deal_id' => $deal->id,
                'updated_by' => $actor->id,
                'updated_at' => now('UTC'),
            ]);
            DB::table('ec_proposal_history_metadata')->where('proposal_id', $p->id)->update([
                'crm_company_id' => $company->id,
                'crm_deal_id' => $deal->id,
                'crm_stage' => $stage !== '' ? $stage : null,
                'crm_match' => 'manual_confirmed',
                'commercial_status' => $accepted ? 'accepted_crm' : 'sent_history',
                'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'updated_at' => now('UTC'),
            ]);
            DB::table('ec_proposal_events')->insert([
                'proposal_id' => $p->id,
                'event' => 'historical_crm_link_confirmed',
                'metadata' => json_encode(['previous' => $previous, 'company_id' => $company->id, 'deal_id' => $deal->id, 'stage' => $stage], JSON_THROW_ON_ERROR),
                'actor_id' => $actor->id,
                'created_at' => now('UTC'),
            ]);
        });

        return redirect()->route('proposals.show', $proposal)->with('history_crm_success', 'Vínculo comercial confirmado no Prospector. Nenhum dado remoto foi alterado.');
    }
}
