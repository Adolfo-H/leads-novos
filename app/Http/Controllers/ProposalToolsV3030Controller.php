<?php

namespace App\Http\Controllers;

use App\Models\EcProposal;
use App\Models\User;
use App\Services\Proposals\ProposalOneDriveV3030;
use App\Services\Proposals\ProposalPricing;
use App\Services\Proposals\ProposalQuickQuoteV3030;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ProposalToolsV3030Controller extends Controller
{
    public function quote(Request $request, ProposalPricing $pricing): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && ($actor->isCommercialManager() || $actor->isCommercialSeller()), 403);
        $data = $request->validate([
            'service_codes' => ['required', 'array', 'min:1', 'max:5'],
            'service_codes.*' => ['required', 'string', 'distinct', Rule::in(ProposalPricing::ALL)],
            'price_date' => ['required', 'date_format:Y-m-d'],
            'license_status' => ['nullable', Rule::in(['ATIVO', 'NAO_ATIVO'])],
            'license_setup_waived' => ['nullable', 'boolean'],
            'recurring_basis' => ['nullable', Rule::in(['annual', 'monthly'])],
            'recurring_quantity' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'retro_total' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'dfe_cnpj_count' => ['nullable', 'integer', 'min:1', 'max:350'],
            'dfe_basis' => ['nullable', Rule::in(['annual', 'monthly'])],
            'dfe_quantity' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'nfse_cnpj_count' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'nfse_basis' => ['nullable', Rule::in(['annual', 'monthly'])],
            'nfse_quantity' => ['nullable', 'integer', 'min:1', 'max:100000000'],
        ]);
        $fields = ProposalQuickQuoteV3030::input($data);
        $result = ProposalQuickQuoteV3030::summary($fields, $pricing->quote($fields));

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function copy(Request $request, EcProposal $proposal, ProposalOneDriveV3030 $oneDrive): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isCommercialManager(), 403);
        abort_unless(ProposalOneDriveV3030::eligible($proposal), 422);
        $message = $oneDrive->attempt($actor, $proposal);

        return redirect()->route('proposals.show', $proposal)->with('proposal_ok', $message);
    }
}
