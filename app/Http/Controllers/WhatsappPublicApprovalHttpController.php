<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Contacts\WhatsappCompanyPhoneApproval;
use App\Services\Contacts\WhatsappCompanyQuickResearch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Native form submission; the existing approval service enforces source and company integrity. */
final class WhatsappPublicApprovalHttpController extends Controller
{
    public function __invoke(Request $request, WhatsappCompanyPhoneApproval $approval, WhatsappCompanyQuickResearch $research): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isCommercialManager(), 403);
        $input = $request->input('wa89_company');
        $name = is_string($input) ? trim(mb_substr($input, 0, 150)) : '';
        $returnTo = route('contacts.whatsapp', ['aba' => 'company', 'wa_empresa' => $name]).'#wa12-company';
        try {
            $data = $request->validate([
                'wa89_run_id' => ['required', 'integer', 'min:1'],
                'wa89_company' => ['required', 'string', 'min:3', 'max:150'],
                'wa89_phones' => ['required', 'array', 'min:1', 'max:120'],
                'wa89_phones.*' => ['required', 'string', 'regex:/^55[1-9][0-9]{9,10}$/D', 'distinct'],
                'wa89_target' => ['required', 'string', 'regex:/^(hubspot|local):[1-9][0-9]{0,17}$/D'],
                'wa89_note' => ['nullable', 'string', 'max:300'],
                'wa89_confirm' => ['accepted'],
            ], [
                'wa89_phones.required' => 'Selecione pelo menos um telefone encontrado.',
                'wa89_target.required' => 'Escolha o cadastro da empresa.',
                'wa89_confirm.accepted' => 'Confirme as fontes e a associação antes de salvar.',
            ]);
            $run = DB::table('whatsapp_company_web_runs_v87')->where('id', (int) $data['wa89_run_id'])->first(['id', 'company_label', 'target_key', 'status']);
            if ($run === null || $run->status !== 'completed' || $research->keyFor($name) !== $run->target_key) {
                throw ValidationException::withMessages(['wa89_selection' => 'Pesquisa inválida ou ainda não concluída. Atualize os resultados antes de salvar.']);
            }
            $name = (string) $run->company_label;
            $returnTo = route('contacts.whatsapp', ['aba' => 'company', 'wa_empresa' => $name]).'#wa12-company';
            /** @var list<string> $phones */
            $phones = array_values($data['wa89_phones']);
            $out = $approval->approve($actor, $name, (string) $run->target_key, (int) $run->id,
                (string) $data['wa89_target'], $phones, (string) ($data['wa89_note'] ?? ''));
        } catch (ValidationException $error) {
            return redirect()->to($returnTo)->withErrors($error->errors())->withInput($request->only(['wa89_phones', 'wa89_target', 'wa89_note', 'wa89_confirm', 'wa89_run_id']));
        } catch (Throwable $error) {
            report($error);

            return redirect()->to($returnTo)->withErrors(['wa89_selection' => 'Não foi possível salvar os vínculos. Confira os logs do Laravel.'])->withInput($request->only(['wa89_phones', 'wa89_target', 'wa89_note', 'wa89_confirm', 'wa89_run_id']));
        }

        return redirect()->to($returnTo)->with('wa89_saved', $out['created'].' vínculo(s) novo(s) criado(s); '.$out['already'].' já existia(m). Números e fontes preservados no Prospector.');
    }
}
