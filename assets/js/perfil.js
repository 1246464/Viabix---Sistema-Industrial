(() => {
    'use strict';
    const el = id => document.getElementById(id);
    const query = new URLSearchParams(location.search);
    const master = query.has('empresa');
    const endpoint = master ? 'api/master.php?op=panel&action=perfil&' + new URLSearchParams({
        empresa:query.get('empresa'), usuario:query.get('usuario') || ''
    }) : 'api/perfil.php';
    const token = new URLSearchParams(location.hash.slice(1)).get('confirmar');
    window.addEventListener("hashchange", () => { if (location.hash.startsWith("#confirmar=")) location.reload(); });
    let data, busy = false;
    function notice(message,error=false) {
        el('notice').classList.toggle('error',error);
        el('notice').textContent = message;
        if (message) el('notice').focus();
    }
    async function request(payload) {
        const response = await fetch(token ? 'api/perfil.php' : endpoint, {
            method:payload?'POST':'GET', cache:'no-store',
            headers:{'Content-Type':'application/json','X-CSRF-Token':data?.csrf_token || ''},
            body:payload ? JSON.stringify(payload) : undefined
        });
        if (response.status===401 && !token) location.replace(master?'master.html':'login.html');
        const result = await response.json();
        if (!result.success) throw new Error(result.message || 'Recarregue a página e tente novamente.');
        return result;
    }
    function view(name) {
        for (const type of ['usuario','empresa']) el(type).hidden = type!==name || !data[type];
        el('personal').setAttribute('aria-pressed',name==='usuario');
        el('billing').setAttribute('aria-pressed',name==='empresa');
    }
    function password() {
        const fields = el('usuario').elements;
        const show = !master && fields.email.value.trim().toLowerCase()!==(data.usuario.email || '').toLowerCase();
        el('reauth').hidden = fields.senha.disabled = !show;
        fields.senha.required = show;
        if (!show) fields.senha.value = '';
    }
    function fill(type) {
        const form = el(type), values = data[type];
        if (!values) return;
        for (const input of form.querySelectorAll('input,select')) {
            input.value = values[input.name] ?? '';
            if (input.name==='nivel') input.value = ({usuario:'Editor',visitante:'Leitor',admin:'Administrador',owner:'Titular'})[values.nivel] || values.nivel;
        }
        if (type==='usuario') password();
        if (master) form.querySelector('footer a').hidden = true;
        form.querySelector('.pending').hidden = !values.pendente;
        form.querySelector('.pending span').textContent = 'Aguardando confirmação de ' + (values.pendente || '');
    }
    async function save(type,cancelar) {
        if (busy) return;
        busy = true;
        const form = el(type);
        const payload = {tipo:type,versao:data[type].versao,cancelar};
        if (!cancelar) for (const field of form.querySelectorAll('input,select')) {
            if (!field.readOnly && !field.disabled) payload[field.name]=field.value;
        }
        document.querySelector('main').inert = true;
        let message, failed=false;
        try {
            const result = await request(payload);
            message = result.message;
            const fresh = await request();
            data[type] = fresh[type];
            data.csrf_token = fresh.csrf_token;
            el('company').textContent = fresh.empresa_nome;
            fill(type);
        } catch (e) { failed=true; message=e.message; }
        finally { busy=false; document.querySelector('main').inert=false; notice(message,failed); }
    }
    window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
    if (token) {
        history.replaceState(null,'',location.pathname);
        el('title').textContent='Verificação de e-mail';
        el('verify').hidden=false;
        el('confirm').onclick=async () => {
            el('confirm').disabled=true;
            try {
                const result=await request({confirmar:token});
                el('verify').hidden=true;
                notice(result.message);
            } catch (e) { el('confirm').disabled=false; notice(e.message,true); }
        };
        return;
    }
    if (master) {
        el('back').href='admin_saas.html?master=1';
        el('back').textContent='Voltar ao Master';
        el('title').textContent='Editar cadastro';
    }
    request().then(result => {
        data=result;
        el('company').textContent=data.empresa_nome;
        el('tabs').hidden=!(data.usuario && data.empresa);
        el('personal').onclick=()=>{notice('');view('usuario');};
        el('billing').onclick=()=>{notice('');view('empresa');};
        el('gateway').textContent=data.gateway==='asaas'?'A preferência será usada na próxima cobrança pelo Asaas.':'Modo manual. A preferência ficará salva para quando o Asaas estiver ativo.';
        el('usuario').elements.email.oninput=password;
        for (const type of ['usuario','empresa']) {
            fill(type);
            el(type).onsubmit=e=>{ e.preventDefault();save(type,false); };
            el(type).querySelector('.pending button').onclick=()=>save(type,true);
        }
        view(data.empresa && (!data.usuario || location.hash==='#cobranca')?'empresa':'usuario');
    }).catch(e=>notice(e.message,true));
})();
