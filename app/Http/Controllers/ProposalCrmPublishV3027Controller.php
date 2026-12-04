<?php

namespace App\Http\Controllers;

use App\Models\EcProposal;
use App\Models\User;
use App\Services\Proposals\ProposalCrmPublisherV3027;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ProposalCrmPublishV3027Controller extends Controller
{
    public function __invoke(Request $request, EcProposal $proposal, ProposalCrmPublisherV3027 $publisher): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isCommercialManager(), 403);
        abort_unless($publisher->eligible($proposal), 422);
        $request->validate(['confirm_publish' => ['accepted']]);

        $message = $publisher->publish($actor, $proposal, $request->boolean('confirm_attach_pdf'));
        if ($proposal->status === 'sent') {
            $message = trim($message.' '.$publisher->syncSent($actor, $proposal));
        }

        return redirect()->route('proposals.show', $proposal)->with('proposal_ok', $message);
    }
}
