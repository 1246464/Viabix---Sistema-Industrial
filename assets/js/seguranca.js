(() => {
    const el = selector => document.querySelector(selector);
    const url = 'api/seguranca.php';
    const form = el('form');
    let acao;
    const error = e => { el('#erro').textContent = e.message; };
    async function request(options) {
        const data = await ViabixApiCore.request(url,options);
        if (!data.success) throw new Error(data.message);
        return data;
    }
    async function load() {
        const {ativo,restantes} = await request();
        acao = ativo ? 'desativar' : 'iniciar';
        el('#estado').textContent = ativo ? 'Ativa · ' + restantes + ' códigos de recuperação disponíveis' :
            'Ative a proteção com um aplicativo autenticador no celular.';
        el('button').textContent = ativo ? 'Desativar proteção' : 'Configurar autenticador';
        el('#verificar').hidden = !ativo;
        form.hidden = false;
    }
    form.onsubmit = async event => {
        event.preventDefault();
        el('button').disabled = true;
        el('#erro').textContent = '';
        try {
            const result = await request({method:'POST',body:{acao,senha:el('#senha').value,codigo:el('#codigo').value}});
            if (acao === 'iniciar') {
                acao = 'confirmar';
                el('#segredo').textContent = result.segredo;
                el('#configurar').hidden = el('#verificar').hidden = false;
                el('button').textContent = 'Confirmar e ativar';
                el('#codigo').focus();
            } else if (acao === 'confirmar') {
                form.reset();
                el('#segredo').textContent = '';
                form.hidden = true;
                el('#estado').textContent = 'Proteção ativada';
                el('pre').textContent = result.codigos.join('\n');
                el('section').hidden = false;
            } else location.reload();
        } catch (e) { error(e); }
        finally { el('button').disabled = false; }
    };
    window.addEventListener('pagehide', () => {
        form.reset();
        el('#segredo').textContent = el('pre').textContent = '';
    });
    window.addEventListener('pageshow', e => { if (e.persisted) location.reload(); });
    load().catch(error);
})();
