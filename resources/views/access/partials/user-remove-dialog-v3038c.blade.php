{{-- Native dialog: outside the table scroll, with the original V30.38b POST and explicit confirmation. --}}
<style>
#ec-access-remove-v3038c{max-width:min(460px,calc(100vw - 24px));width:100%;margin:auto;border-radius:16px;padding:24px;background:#fff;color:#15374a;border:1px solid #d9e4eb;box-shadow:0 18px 60px #09243b26;font-size:14px}
#ec-access-remove-v3038c::backdrop{background:#102c4380}
html.dark #ec-access-remove-v3038c{background:#172a38;color:#e2eff5;border-color:#364d5b;color-scheme:dark}
#ec-access-remove-v3038c h2{font-size:20px;font-weight:750;margin:0 0 8px;line-height:1.3}
#ec-access-remove-v3038c p{margin:8px 0;overflow-wrap:anywhere;line-height:1.55;font-size:13px}
#ec-access-remove-v3038c label{display:block;margin-top:12px;font-size:13px}
#ec-access-remove-v3038c input[type=email]{display:block;width:100%;box-sizing:border-box;margin-top:6px;padding:10px;border:1px solid #90a5b2;border-radius:8px;background:transparent;color:inherit}
#ec-access-remove-v3038c .ec-remove-check{display:flex;align-items:flex-start;gap:8px}
#ec-access-remove-v3038c .ec-remove-buttons{display:flex;justify-content:flex-end;flex-wrap:wrap;gap:8px;margin-top:18px}
#ec-access-remove-v3038c button{cursor:pointer;font-weight:650;font-size:13px;padding:9px 14px;border:1px solid #90a5b2;border-radius:8px;background:transparent;color:inherit}
#ec-access-remove-v3038c button[type=submit]{background:#a12b3f;color:white;border-color:#a12b3f}
#ec-access-remove-v3038c :is(button,input):focus-visible{outline:2px solid #00877b;outline-offset:2px}
</style>
<dialog id="ec-access-remove-v3038c" aria-labelledby="ec-remove-title-v3038c" aria-describedby="ec-remove-warning-v3038c">
    <h2 id="ec-remove-title-v3038c">Remover acesso?</h2>
    <p><strong id="ec-remove-name-v3038c"></strong><br><span id="ec-remove-email-v3038c"></span></p>
    <p id="ec-remove-warning-v3038c">O usuário perderá o login, as sessões e as conexões locais de agenda. O histórico comercial será preservado. Não há reativação por esta tela.</p>
    <form method="POST" id="ec-remove-form-v3038c">
        @csrf
        <label for="ec-remove-confirm-v3038c">Digite o e-mail da conta selecionada<input id="ec-remove-confirm-v3038c" name="confirm_email" type="email" required maxlength="254" autocomplete="off"></label>
        <label class="ec-remove-check"><input type="checkbox" name="confirm_remove" value="1" required> Confirmo a remoção permanente do acesso.</label>
        <div class="ec-remove-buttons"><button type="button" id="ec-remove-cancel-v3038c">Cancelar</button><button type="submit" id="ec-remove-submit-v3038c" disabled>Remover acesso</button></div>
    </form>
</dialog>
<script>
(function () {
    const root = document.getElementById('ec-access-v60');
    const dialog = document.getElementById('ec-access-remove-v3038c');
    if (!root || !dialog || dialog.dataset.initialized === '1') return;
    dialog.dataset.initialized = '1';
    const form = document.getElementById('ec-remove-form-v3038c');
    const input = document.getElementById('ec-remove-confirm-v3038c');
    const submit = document.getElementById('ec-remove-submit-v3038c');
    let summary = null;
    root.addEventListener('click', (event) => {
        const trigger = event.target.closest?.('[data-ec-remove-user-v3038c]');
        if (!trigger || dialog.open) return;
        form.reset();
        form.action = trigger.dataset.removeUrl;
        document.getElementById('ec-remove-name-v3038c').textContent = trigger.dataset.removeName;
        document.getElementById('ec-remove-email-v3038c').textContent = trigger.dataset.removeEmail;
        const menu = trigger.closest('details');
        summary = menu?.querySelector('summary');
        if (menu) menu.open = false;
        submit.disabled = false;
        dialog.showModal();
        input.focus();
    });
    document.getElementById('ec-remove-cancel-v3038c').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        form.reset();
        form.removeAttribute('action');
        submit.disabled = true;
        summary?.focus();
    });
    form.addEventListener('submit', (event) => {
        if (!dialog.open || !form.hasAttribute('action')) event.preventDefault();
    });
})();
</script>
