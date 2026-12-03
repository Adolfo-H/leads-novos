<?php

namespace App\Http\Controllers;

use App\Models\EcProposal;
use App\Models\User;
use App\Services\Proposals\ProposalIndividualDecisionV3018;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ProposalIndividualDecisionV3018Controller extends Controller
{
    public function store(Request $request, EcProposal $proposal, ProposalIndividualDecisionV3018 $decisions): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isCommercialManager(), 403);
        $data = $request->validate([
            'individual_state' => ['required', 'string', Rule::in(array_keys(ProposalIndividualDecisionV3018::OPTIONS))],
            'individual_reason' => ['required', 'string', 'min:8', 'max:1500'],
        ]);
        $decisions->set($actor, $proposal, (string) $data['individual_state'], (string) $data['individual_reason']);

        return redirect()->route('proposals.show', $proposal)->with('proposal_ok', 'Situação individual registrada. O vínculo, o negócio no HubSpot e as demais propostas não foram alterados.');
    }
}
