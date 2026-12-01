<?php

namespace App\Http\Controllers;

use App\Models\EcProposal;
use App\Models\User;
use App\Services\Proposals\ProposalCommercialStatusV30;
use App\Services\Proposals\ProposalListActionsV308;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ProposalListActionsV308Controller extends Controller
{
    public function archive(Request $request, EcProposal $proposal, ProposalListActionsV308 $actions): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isCommercialManager(), 403);
        $data = $request->validate([
            'operation' => ['required', Rule::in(['archive', 'restore'])],
            'return_status' => ['nullable', 'string', Rule::in([...array_keys(ProposalCommercialStatusV30::LABELS), 'all', 'archived', 'no_hubspot']) /* EC_CRM_DECISION_V309 */],
        ]);
        $archive = $data['operation'] === 'archive';
        $actions->setArchived($actor, $proposal, $archive);
        $status = $data['return_status'] ?? '';

        return redirect()->route('proposals.index', ['hist_status' => $status, 'status' => $status === '' ? 'all' : $status])->with('proposal_ok', $archive
            ? 'Proposta retirada da lista ativa. Documentos e numeração preservados. Consulte Arquivadas para restaurar.'
            : 'Proposta restaurada na listagem ativa. Situação comercial preservada.');
    }
}
