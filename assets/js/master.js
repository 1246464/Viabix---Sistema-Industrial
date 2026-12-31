(() => {
    const el = id => document.getElementById(id);
    const panel = 'admin_saas.html?master=1';
    let op = 'login', csrf;
    if (self !== top) return;
    function change(next) {
        op = next;
        const first = next === 'prepare', login = next === 'login';
        el('title').textContent = login ? 'Acesso Master' : 'Ativar conta Master';
        el('intro').textContent = login ? 'Administração geral da plataforma' :
            first ? 'Use o e-mail e o convite fornecidos para a administração da plataforma.' : 'Configure a autenticação em dois fatores.';
        el('invitation').hidden = !first;
        el('invite').disabled = login;
        el('email').readOnly = next === 'activate';
        el('credentials').hidden = el('otp').disabled = el('password').disabled = first;
        el('passLabel').textContent = login ? 'Senha Master' : 'Nova senha Master (mínimo de 14 caracteres)';
        el('password').autocomplete = login ? 'current-password' : 'new-password';
        el('setup').hidden = next !== 'activate';
        el('submit').textContent = login ? 'Entrar no painel' : first ? 'Configurar autenticador' : 'Ativar e entrar';
        el('mode').textContent = login ? 'Primeiro acesso com convite' : 'Voltar ao login';
        el('message').textContent = '';
    }
    el('mode').onclick = () => {
        el('access').reset();
        el('secret').textContent = '';
        change(op === 'login' ? 'prepare' : 'login');
    };
    el('access').onsubmit = async event => {
        event.preventDefault();
        if (!csrf || el('submit').disabled) return;
        el('mode').disabled = el('submit').disabled = true;
        el('message').textContent = '';
        try {
            const response = await fetch('api/master.php?op='+op, {method:'POST',
                headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
                body:JSON.stringify({email:el('email').value,convite:el('invite').value,
                    senha:el('password').value,codigo:el('otp').value})});
            const data = await response.json();
            if (!data.success) throw new Error(data.message || 'Recarregue a página.');
            if (op === 'prepare') {
                el('secret').textContent = data.secret;
                change('activate');
            } else {
                el('access').reset();
                el('secret').textContent = '';
                location.replace(panel);
            }
        } catch (e) { el('message').textContent = e.message; }
        finally { el('mode').disabled = el('submit').disabled = false; }
    };
    window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
    fetch('api/master.php',{cache:'no-store'}).then(r => r.json()).then(data => {
        if (data.authenticated) return location.replace(panel);
        csrf = data.csrf_token;
        el('submit').disabled = !csrf;
    }).catch(() => el('message').textContent = 'Recarregue a página para iniciar uma sessão.');
})();
