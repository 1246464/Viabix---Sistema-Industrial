'use strict';

window.ativarEquipe = function () {
    const el = id => document.getElementById(id);
    const dialog = el('team');
    const form = el('teamForm');
    const fields = form.elements;
    const labels = { admin: 'Administrador', usuario: 'Editor', visitante: 'Leitor', owner: 'Titular' };
    const hints = {
        visitante: 'Pode consultar projetos e ANVIs. Não pode criar, editar ou excluir.',
        usuario: 'Pode consultar, criar e editar projetos e ANVIs. Não pode excluir ou gerenciar a equipe.',
        admin: 'Pode gerenciar a equipe, a assinatura e os registros desta empresa.'
    };
    let editing = null;
    let busy = false;

    function notice(message, error = false) {
        el('teamNotice').textContent = message;
        el('teamNotice').classList.toggle('error', error);
    }

    function reset() {
        editing = null;
        form.reset();
        form.hidden = true;
    }

    function edit(person) {
        reset();
        notice('');
        editing = person;
        el('teamEditTitle').textContent = person ? 'Editar usuário' : 'Novo usuário';
        fields.nome.value = person?.nome || '';
        fields.email.value = person?.email || '';
        fields.nivel.value = person?.nivel || 'visitante';
        fields.nivel.onchange();
        fields.senha.required = !person;
        fields.senha.placeholder = person ? 'Em branco mantém a senha' : 'Mínimo de 8 caracteres';
        form.hidden = false;
        fields.nome.focus();
    }

    function button(label, action) {
        const node = document.createElement('button');
        node.type = 'button';
        node.textContent = label;
        node.onclick = action;
        return node;
    }

    function personRow(person, team) {
        const row = document.createElement('div');
        row.className = 'team-person';
        const info = document.createElement('div');
        const name = document.createElement('strong');
        name.textContent = person.nome + (person.id === team.atual ? ' (você)' : '');
        const email = document.createElement('p');
        email.textContent = person.email || person.login;
        const role = document.createElement('small');
        role.textContent = (labels[person.nivel] || person.nivel) + (person.ativo ? ' · Ativo' : ' · Inativo');
        info.append(name, email, role);
        row.append(info);
        if (!person.protegido) {
            const actions = document.createElement('div');
            actions.className = 'team-actions';
            const toggle = button(person.ativo ? 'Desativar' : 'Reativar', () => {
                if (confirm(toggle.textContent + ' o acesso de ' + person.nome + '?')) {
                    save('PATCH', { id: person.id, ativo: person.ativo ? 0 : 1 });
                }
            });
            toggle.disabled = !person.ativo && !team.quota.allowed;
            actions.append(button('Editar', () => edit(person)), toggle);
            if (!person.ativo) actions.append(button('Excluir', () => {
                if (confirm('Excluir definitivamente ' + person.nome + '?')) save('DELETE', { id: person.id });
            }));
            row.append(actions);
        }
        return row;
    }

    async function refresh() {
        el('teamNew').disabled = true;
        const data = await ViabixApiCore.request('api/usuarios.php?equipe=1', { dedupe: false });
        if (!data.success) throw new Error(data.message || 'Não foi possível abrir a equipe.');
        const q = data.quota;
        el('teamAccount').textContent = data.empresa || 'Minha empresa';
        el('teamQuota').textContent = (q.plan_name || 'Sem plano') + ' · ' + q.used +
            (q.limit == null ? '' : ' de ' + q.limit) + ' usuários ativos';
        el('teamHint').textContent = !q.plan_code ? 'Verifique a assinatura da conta.' : q.allowed ?
            'O administrador também ocupa uma vaga.' : 'Limite atingido. Desative um usuário para liberar uma vaga.';
        el('teamNew').disabled = !q.allowed;
        el('teamList').replaceChildren(...data.usuarios.map(person => personRow(person, data)));
    }

    async function save(method, body) {
        if (busy) return;
        busy = true;
        dialog.querySelector('section').inert = true;
        try {
            const data = await ViabixApiCore.request('api/usuarios.php', { method, body });
            if (data.success) {
                reset();
                ViabixApiCore.clearCache('dashboard:stats');
                carregarEstatisticas();
            }
            notice(data.message, !data.success);
            if (data.success || data.quota) await refresh();
        } catch (e) {
            notice('Confira a conexão e reabra a equipe para verificar os dados.', true);
        } finally {
            busy = false;
            dialog.querySelector('section').inert = false;
        }
    }

    form.onsubmit = event => {
        event.preventDefault();
        const body = Object.fromEntries(new FormData(form));
        if (editing) body.id = editing.id;
        save(editing ? 'PUT' : 'POST', body);
    };
    fields.nivel.onchange = () => { el('roleHint').textContent = hints[fields.nivel.value]; };
    el('teamCancel').onclick = reset;
    el('teamNew').onclick = () => edit(null);
    el('teamClose').onclick = () => dialog.close();
    dialog.onclose = reset;
    el('manageTeam').hidden = false;
    el('manageTeam').onclick = async () => {
        el('teamList').replaceChildren();
        notice('Carregando equipe…');
        dialog.showModal();
        try {
            await refresh();
            notice('');
        } catch (e) {
            notice(e.message, true);
        }
    };
    if (location.hash === '#equipe') el('manageTeam').click();
};
