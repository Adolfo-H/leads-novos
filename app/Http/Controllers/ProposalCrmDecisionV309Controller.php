<?php

namespace App\Http\Controllers;

use App\Models\EcProposal;
use App\Models\User;
use App\Services\Proposals\ProposalCrmDecisionV309;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ProposalCrmDecisionV309Controller extends Controller
{
    public function none(Request $request, EcProposal $proposal, ProposalCrmDecisionV309 $decisions): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isCommercialManager(), 403);
        $request->validate(['confirm_no_deal' => ['accepted']]);
        $decisions->markNone($actor, $proposal);

        return redirect()->route('proposals.show', $proposal)->with('proposal_ok', 'Registrado: sem negócio no HubSpot. A situação formal, os documentos e os registros anteriores foram preservados.');
    }
}
