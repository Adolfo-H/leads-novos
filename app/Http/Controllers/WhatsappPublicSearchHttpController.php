<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Contacts\WhatsappCompanyQuickResearch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Native POST/redirect/GET for public company research; independent of Livewire transport. */
final class WhatsappPublicSearchHttpController extends Controller
{
    public function __invoke(Request $request, WhatsappCompanyQuickResearch $research): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isCommercialManager(), 403);
        $returnTo = route('contacts.whatsapp', ['aba' => 'company']).'#wa12-company';
        $input = $request->input('wa88_name');
        $old = ['wa88_name' => is_string($input) ? mb_substr($input, 0, 150) : ''];

        try {
            $fields = $request->validate([
                'wa88_name' => ['required', 'string', 'min:3', 'max:150'],
            ], [
                'wa88_name.required' => 'Informe o nome da empresa.',
                'wa88_name.min' => 'Informe pelo menos três caracteres.',
                'wa88_name.max' => 'O nome deve ter até 150 caracteres.',
                'wa88_name.string' => 'Informe um nome de empresa válido.',
            ]);
            if (! Schema::hasTable('whatsapp_company_web_runs_v87') || ! Schema::hasTable('whatsapp_company_web_findings_v87')) {
                throw ValidationException::withMessages(['wa88_name' => 'A estrutura da pesquisa pública está indisponível. Confira as migrations do projeto.']);
            }
            $name = trim((string) $fields['wa88_name']);
            // This is the existing public research path, including deduplication and queue dispatch.
            $research->start($actor, $name);
        } catch (ValidationException $error) {
            return redirect()->to($returnTo)->withErrors($error->errors())->withInput($old);
        } catch (Throwable $error) {
            report($error);

            return redirect()->to($returnTo)->withErrors(['wa88_name' => 'Não foi possível registrar a pesquisa. Confira a fila e os logs do Laravel.'])->withInput($old);
        }

        return redirect()->to(route('contacts.whatsapp', ['aba' => 'company', 'wa_empresa' => $name]).'#wa12-company');
    }
}
