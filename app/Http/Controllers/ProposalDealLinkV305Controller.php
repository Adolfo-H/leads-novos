<?php

// EC_PROPOSAL_ACTIVITY_V305

namespace App\Http\Controllers;

use App\Models\EcProposal;
use App\Models\User;
use App\Services\Proposals\ProposalActivityV305;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class ProposalDealLinkV305Controller extends Controller
{
    public function link(Request $request, EcProposal $proposal, ProposalActivityV305 $activity): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isCommercialManager(), 403);
        abort_if($proposal->origin === 'imported' || $proposal->status === 'generating', 422);
        $data = $request->validate([
            'deal_external_id' => ['nullable', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'],
            'deal_lookup' => ['nullable', 'string', 'max:500'],
            'company_external_id' => ['nullable', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'],
            'confirm_link' => ['accepted'],
            'confirm_secondary' => ['nullable', 'boolean'], // EC_CRM_DECISION_V309
        ]);
        $selected = trim((string) ($data['deal_external_id'] ?? ''));
        $lookup = trim((string) ($data['deal_lookup'] ?? ''));
        if (($selected === '') === ($lookup === '')) {
            throw ValidationException::withMessages(['deal_lookup' => 'Escolha um negócio na lista ou informe o ID/link, não ambos.']);
        }
        $id = ProposalActivityV305::dealId($lookup !== '' ? $lookup : $selected, (string) config('services.hubspot.portal_id', ''));
        if ($id === null) {
            throw ValidationException::withMessages(['deal_lookup' => 'Informe o ID externo numérico ou o link de negócio da conta HubSpot configurada.']);
        }
        $companyId = $data['company_external_id'] ?? null;
        $activity->link($actor, $proposal, $id, is_string($companyId) ? $companyId : null, $lookup !== '', $request->boolean('confirm_secondary'));

        return redirect()->route('proposals.show', $proposal)->with('proposal_ok', 'Negócio vinculado a esta versão da proposta. Nenhuma alteração foi enviada ao HubSpot.');
    }
}
