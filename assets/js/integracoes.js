(() => {
    'use strict';
    const selected = new URLSearchParams(location.search).get('painel');
    const panel = selected === 'auditoria' ? 'relatorio' : selected;
    const sections = [...document.querySelectorAll('main section[data-painel]')];
    if (window.top !== window && panel) document.body.classList.add('embedded');
    const el = id => document.getElementById(id);
    const make = (tag, text) => {
        const node = document.createElement(tag);
        node.textContent = text;
        return node;
    };
    let enterprise, page, until, rows, columns, version = 0;
    const hidden = new Set();
    async function request(query = '', body) {
        const data = await ViabixApiCore.request('api/integracoes.php' + query, body ? {method:'POST', body} : {});
        if (!data.success) throw new Error(data.message);
        return data;
    }
    function run(fn) {
        return async event => {
            event?.preventDefault();
            el('aviso').textContent = '';
            const button = event?.submitter || event?.currentTarget;
            if (button) button.disabled = true;
            try { await fn(); }
            catch (e) { el('aviso').textContent = e.message; }
            finally { if (button && !['anterior','proxima'].includes(button.id)) button.disabled = false; }
        };
    }
    function line(id, text, label, action) {
        const div = make('div', text);
        div.className = 'linha';
        if (action) {
            const button = make('button', label);
            button.onclick = run(action);
            div.append(button);
        }
        el(id).append(div);
    }
    function syncFilter() {
        el('filtro').hidden = !enterprise || el('recurso').value !== 'projetos';
    }
    async function load() {
        const data = await request();
        enterprise = data.enterprise;
        el('empresa').textContent = data.empresa + ' · ' + data.plano;
        const allowed = new Set(data.paineis);
        if (panel && !allowed.has(selected)) {
            document.querySelector('main').hidden = true;
            throw new Error('Esta função não está disponível para a sua conta.');
        }
        sections.forEach(node => {
            const key = node.dataset.painel;
            const enabled = allowed.has(key) || (key === 'relatorio' && allowed.has('auditoria'));
            node.hidden = !enabled || !!(panel && key !== panel);
        });
        for (const id of ['escopo', 'recurso']) {
            const select = el(id);
            const previous = select.value;
            select.replaceChildren(...options.filter(o => data.recursos.includes(o.value)).map(o => o.cloneNode(true)));
            if (data.recursos.includes(previous)) select.value = previous;
        }
        el('escopo').onchange();
        el('csv').hidden = !data.exportacao;
        el('sso').hidden = !data.permite_sso;
        syncFilter();
        el('ips').value = data.ips;
        el('ip').textContent = 'Seu IP atual é ' + data.ip;
        el('sso').textContent = data.sso ? 'Entrada SSO em /api/sso.php' : 'SSO aguarda configuração do provedor.';
        el('destino').textContent = data.destino ? 'Destino cadastrado no servidor.' : 'Solicite o cadastro do destino HTTPS e segredo ao operador do servidor.';
        el('inscrever').hidden = !data.destino;
        el('evento').replaceChildren(...data.eventos.map(name => new Option(name,name)));
        for (const id of ['chaves','hooks','chamados']) el(id).replaceChildren();
        el('uso').textContent = 'Dados de ANVIs e projetos · ' + (data.uso/1e6).toLocaleString('pt-BR') +
            ' MB de ' + data.limite/1e9 + ' GB';
        el('gerente').textContent = enterprise ? 'Gerente da conta · ' + (data.gerente || 'Aguardando designação') : '';
        el('onboarding').textContent = enterprise ? 'Solicitar implantação completa' : 'Solicitar uma sessão de implantação';
        const uptime = data.disponibilidade;
        el('sla').textContent = uptime?.amostras > 0 ?
            'Disponibilidade observada em 30 dias · ' + uptime.percentual + '% em ' + uptime.amostras + ' medições por minuto' : '';
        el('canais').replaceChildren();
        for (const [id,channel] of Object.entries(data.canais)) {
            const active = data.ativos.find(item => item.canal === id);
            const status = !channel.configurado ? 'Aguardando configuração' : active ?
                'Ativo · falhas consecutivas ' + active.tentativas : 'Disponível';
            line('canais',channel.nome + ' · ' + status,active ? 'Desconectar' : 'Conectar',
                active || channel.configurado ? () => {
                    if (active || confirm('Permitir o envio de ID e nome de novos projetos para ' + channel.nome + '?')) {
                        return change(active ? 'desconectar' : 'conectar',id);
                    }
                } : null);
        }
        for (const k of data.chaves) line('chaves', k.nome + ' · ' + k.escopo + ' · expira em ' + k.expira + ' UTC',
            'Revogar', () => { if (confirm('Revogar esta chave agora?')) return change('revogar', k.id); });
        for (const h of data.hooks) line('hooks', h.evento + ' · falhas consecutivas ' + h.tentativas,
            'Remover', () => change('remover','',h.evento));
        for (const c of data.chamados) line('chamados', '#' + c.id + ' ' + c.assunto + ' · ' +
            (c.resposta ? 'Resposta em ' + c.respondido + ' — ' + c.resposta : 'Prazo ' + c.prazo));
        document.querySelector('main').hidden = false;
    }
    function conceal() {
        el('token').textContent = '';
        el('segredo').hidden = true;
    }
    async function change(acao, id = '', valor = '') {
        const result = await request('', {acao,id,valor});
        if (acao === 'revogar') conceal();
        if (result.chave) {
            el('token').textContent = result.chave;
            el('segredo').hidden = false;
        }
        el('aviso').textContent = 'Alteração salva.';
        await load();
        if (acao === 'area' && !panel) await report(1);
    }
    function matrix() {
        const keys = columns.filter(key => !hidden.has(key));
        return [keys, ...rows.map(row => keys.map(k => typeof row[k] === 'object' && row[k] ?
            JSON.stringify(row[k]) : String(row[k] ?? '')))];
    }
    function render() {
        const table = document.createElement('table');
        const cells = matrix();
        el('csv').disabled = !cells[0].length;
        cells.forEach((values,i) => table.insertRow().append(...values.map(v => make(i ? 'td' : 'th', v))));
        el('tabela').replaceChildren(rows.length ? table : 'Nenhum registro encontrado.');
    }
    async function report(number, paging = false) {
        const ticket = ++version;
        const query = new URLSearchParams({recurso:el('recurso').value,page:number,area:el('filtro').hidden ? '' : el('filtro').value});
        if (paging && until != null) query.set('ate',until);
        el('csv').disabled = el('anterior').disabled = el('proxima').disabled = true;
        for (const id of ['tabela','pagina','colunas']) el(id).replaceChildren();
        const data = await request('?' + query);
        if (ticket !== version) return;
        page = data.page;
        until = data.ate;
        rows = data.data;
        columns = [...new Set(rows.flatMap(Object.keys))];
        el('pagina').textContent = 'Página ' + page;
        el('anterior').disabled = page === 1;
        el('proxima').disabled = !data.next;
        if (enterprise) for (const key of columns) {
            const label = make('label',key);
            const box = document.createElement('input');
            box.type = 'checkbox';
            box.checked = !hidden.has(key);
            box.onchange = () => {
                if (box.checked) hidden.delete(key); else hidden.add(key);
                render();
            };
            label.prepend(box);
            el('colunas').append(label);
        }
        render();
    }
    el('csv').onclick = () => {
        const quote = value => '"' + (/^\s*[=+@-]/.test(value) ? "'" : '') + value.replaceAll('"','""') + '"';
        const csv = matrix().map(row => row.map(quote).join(';')).join('\r\n');
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob(['\ufeff',csv], {type:'text/csv;charset=utf-8'}));
        link.download = 'viabix-' + el('recurso').value + '-' + page + '.csv';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href),10000);
    };
    const options = [...el('recurso').options];
    el('escopo').innerHTML = el('recurso').innerHTML;
    el('escopo').onchange = () => el('url').textContent = new URL('api/v1/index.php?recurso=' + el('escopo').value,location.href).href;
    el('escopo').onchange();
    el('ocultar').onclick = conceal;
    window.addEventListener('pagehide',conceal);
    el('recurso').onchange = run(() => { hidden.clear(); syncFilter(); return report(1); });
    el('consulta').onsubmit = run(() => report(1));
    el('anterior').onclick = run(() => report(page - 1,true));
    el('proxima').onclick = run(() => report(page + 1,true));
    el('gerar').onsubmit = run(() => change('gerar',el('escopo').value,el('nome').value));
    el('area').onsubmit = run(() => change('area',el('projeto').value,el('setor').value));
    el('rede').onsubmit = run(() => change('rede','',el('ips').value));
    el('inscrever').onsubmit = run(() => change('inscrever','',el('evento').value));
    el('chamado').onsubmit = run(() => change('chamado','',el('assunto').value));
    async function chat() {
        const data = await request('?chat=1');
        const target = el('conversa');
        const nodes = data.mensagens.map(m => make('p',m.criado + ' · ' + m.autor + ' — ' + m.mensagem));
        if (nodes.map(n => n.textContent).join('') !== target.textContent) {
            target.replaceChildren(...nodes);
            target.scrollTop = target.scrollHeight;
        }
    }
    el('onboarding').onclick = run(() => change('onboarding'));
    el('chat').onsubmit = run(async () => {
        await request('',{acao:'mensagem',valor:el('mensagem').value});
        el('mensagem').value = '';
        await chat();
    });
    run(async () => {
        if (selected === 'auditoria') el('recurso').value = 'auditoria';
        await load();
        if (!panel || panel === 'relatorio') await report(1);
        if (panel && panel !== 'chat') return;
        await chat();
        setInterval(() => {
            if (!document.hidden && el('conversa').getBoundingClientRect().top < innerHeight) chat().catch(error => {
                el('aviso').textContent = error.message;
            });
        },15000);
    })();
})();
