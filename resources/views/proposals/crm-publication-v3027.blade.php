{{-- EC_DETAIL_V3033 --}}
{{-- EC_PROPOSAL_CRM_V3027 --}}
@if($proposal->origin !== 'imported' && ($proposal->getAttribute('license_setup_waived') || $proposal->getAttribute('crm_publish')))
    <section class="ecp-panel" aria-label="Condições especiais e publicação CRM">
        <div class="ecp-head"><h2>Condições especiais e HubSpot</h2></div>
        @if($proposal->getAttribute('license_setup_waived'))
            <div class="ecp-note ecp-spaced"><strong>Implantação de Licenciamento: isenta (R$ 0,00).</strong><br>Motivo registrado: {{ $proposal->getAttribute('license_setup_reason') }}. Mensalidade e demais serviços mantêm a precificação oficial.</div>
        @endif
        @if($proposal->getAttribute('crm_publish') && !$proposal->parent_id)
            @if(in_array($proposal->status, ['draft','generation_failed','generating'], true))
                <p class="ecp-sub">Publicação programada para depois da geração do PDF: criar negócio se não houver um selecionado, lançar os itens de linha, preencher o valor anual e anexar o PDF individual. Não envia e-mail nem confirma aceite.</p>
            @else
                @php
                    $pub3027 = \Illuminate\Support\Facades\DB::table('ec_proposal_crm_publications_v3027')->where('proposal_id', $proposal->id)->first();
                    $steps3027 = $pub3027 ? \Illuminate\Support\Facades\DB::table('ec_proposal_crm_steps_v3027')->where('publication_id', $pub3027->id)->orderBy('id')->get() : collect();
                    $portal3027 = (string) config('services.hubspot.portal_id', '');
                    $pdfNote3032 = $steps3027->firstWhere('step', 'pdf_note_v3032');
                    $pdfEligible3032 = \App\Services\Proposals\ProposalCrmAttachmentV3032::individual($proposal);
                @endphp
                <div class="ecp-note ecp-spaced"><strong>{{ $pub3027?->state === 'complete' ? ($pub3027->error ? 'Itens publicados · conferência pendente' : 'Publicado no HubSpot') : 'Publicação pendente de confirmação' }}</strong>
                    @if($pub3027?->error)<p>{{ $pub3027->error }}</p>@endif
                    @if($pub3027?->error && str_contains($pub3027->error, '403'))
                        <p><strong>Permissões:</strong> confira <code>crm.objects.line_items.read</code> e <code>crm.objects.line_items.write</code> no aplicativo HubSpot do Prospector. Após liberar, continue a publicação no mesmo negócio.</p>
                    @endif
                    @if($proposal->status === 'sent')
                        <p>O andamento Enviada ao cliente solicita a etapa Proposta enviada na pipeline real. A verificação não retrocede etapas posteriores.</p>
                    @endif
                    @if($pub3027?->deal_external_id && ctype_digit($portal3027))
                        <a class="ecp-btn" href="https://app.hubspot.com/contacts/{{ $portal3027 }}/record/0-3/{{ $pub3027->deal_external_id }}" target="_blank" rel="noopener noreferrer">Abrir negócio no HubSpot</a>
                    @endif
                </div>
                @if($steps3027->isNotEmpty())
                    <dl class="ecp-facts">@foreach($steps3027 as $step3027)<div><dt>{{ match($step3027->step) {'deal'=>'Negócio','pdf_file_v3032'=>'Arquivo PDF privado','pdf_note_v3032'=>'Anexo PDF no negócio',default=>str_replace(['_monthly','_setup','_once','_'],[' · mensalidade',' · implantação',' · avulso',' '], $step3027->step)} }}</dt><dd>{{ match($step3027->state) {'complete'=>'Confirmado','sending'=>'Enviado · conferir resposta','rejected'=>'Recusado · corrigir configuração',default=>'Pendente'} }} @if($step3027->remote_id) · #{{ $step3027->remote_id }} @endif</dd></div>@endforeach</dl>
                @endif
                {{-- EC_CRM_PDF_V3032 --}}
                @if($pdfEligible3032)
                    <div class="ecp-note ecp-spaced"><strong>PDF oficial no HubSpot</strong>
                        @if(!config('proposal_crm_v3027.attach_pdf'))
                            <p>Anexos automáticos desabilitados neste servidor.</p>
                        @elseif($pdfNote3032?->state === 'complete' && !$pdfNote3032->error)
                            <p>PDF confirmado na seção Anexos do negócio correspondente.</p>
                        @elseif($pdfNote3032)
                            <p>Anexo pendente de confirmação. {{ $pdfNote3032->error ?? 'Use Verificar PDF para continuar.' }}</p>
                        @else
                            <p>Ainda não conferido. Propostas anteriores não são enviadas automaticamente; use Verificar PDF apenas se desejar conferir ou anexar este documento.</p>
                        @endif
                    </div>
                @endif
                @if($canManage && in_array($proposal->status,['issued','sent'],true))
                    <form method="POST" action="{{ route('proposals.crm-publish-v3027',$proposal) }}" class="ecp-spaced">@csrf
                        <label class="choice"><input type="checkbox" name="confirm_publish" value="1" required>Confirmo verificar a publicação no negócio (valores, itens, PDF e etapa, quando aplicável), sem reemitir documentos.</label>
                        <button class="ecp-btn ecp-btn-primary" type="submit" style="margin-top:10px">{{ $pub3027?->state === 'complete' ? 'Verificar valor e itens no HubSpot' : 'Verificar / continuar publicação' }}</button>
                        @if($pdfEligible3032 && config('proposal_crm_v3027.attach_pdf'))
                            <button class="ecp-btn" type="submit" name="confirm_attach_pdf" value="1" style="margin-top:10px">Verificar / anexar PDF no HubSpot</button>
                        @endif
                    </form>
                @endif
                {{-- EC_DEAL_AMOUNT_V3031 --}}
                {{-- EC_ANNUAL_AMOUNT_V3031B --}}
                <details class="ecp-disclosure ecp-spaced ecpd-advanced-v3033"><summary>Regras de publicação e segurança</summary><div>
                <p class="ecp-sub ecp-spaced">Valor do negócio: total comercial padrão de 12 meses (12 mensalidades + pagamentos únicos). Valores antigos iguais ao subtotal da V30.31 podem ser corrigidos na conferência; outros valores já preenchidos são preservados.</p>
                <p class="ecp-sub ecp-spaced">Cada nova proposta individual tem seu próprio negócio e itens de linha. Propostas combinadas já emitidas antes da V30.28 conservam o vínculo anterior. Itens de origem desconhecida não são sobrescritos. Respostas incertas de criação não são repetidas automaticamente.</p>
                </div></details>
            @endif
        @elseif($proposal->parent_id)
            <p class="ecp-sub">Revisões não criam novos negócios ou itens automaticamente.</p>
        @endif
    </section>
@endif
