// =========================================
// SISTEMA DE AUTENTICAÇÃO E USUÁRIOS (MySQL via PHP)
// =========================================
let usuarioAtual = null;

function redirecionarParaLoginCentral() {
    const retorno = `${window.location.pathname.split('/').pop()}${window.location.search || ''}`;
    window.location.href = `login.html?redirect=${encodeURIComponent(retorno)}`;
}

// Verificar sessão ao carregar a página
async function verificarSessao() {
    try {
        const data = await ViabixApiCore.checkSession({ force: true, ttlMs: 0 });
        const autenticado = ViabixApiCore.isAuthenticatedSession(data);

        if (autenticado) {
            usuarioAtual = data.user;
            document.getElementById('mainSystem').style.display = 'block';
            atualizarInterfaceUsuario();
            setTimeout(() => {
                calculateArea();
                updateAllCalculations();
                carregarANVIs();
                updateDateTime();
            }, 500);
        } else {
            document.getElementById('mainSystem').style.display = 'none';
            redirecionarParaLoginCentral();
        }
    } catch (e) {
        console.error('Erro ao verificar sessao:', e);
        document.getElementById('mainSystem').style.display = 'none';
        redirecionarParaLoginCentral();
    }
}

async function fazerLogout() {
    try {
        await ViabixApiCore.logout();
    } catch (e) {
        console.error('Erro no logout:', e);
    }
    usuarioAtual = null;
    document.getElementById('mainSystem').style.display = 'none';
    window.location.href = 'login.html';
}

function atualizarInterfaceUsuario() {
    if (!usuarioAtual) return;

    document.getElementById('userNameDisplay').textContent = usuarioAtual.nome;
    document.getElementById('userAvatar').textContent = usuarioAtual.nome.charAt(0).toUpperCase();

    const roleBadge = document.getElementById('userRoleBadge');
    if (usuarioAtual.nivel === 'admin') {
        roleBadge.textContent = 'Admin';
        roleBadge.style.background = '#d4a017';
    } else if (usuarioAtual.nivel === 'usuario') {
        roleBadge.textContent = 'Usuário';
        roleBadge.style.background = '#2e7d32';
    } else {
        roleBadge.textContent = 'Visitante';
        roleBadge.style.background = '#757575';
    }

    // Aplicar permissões baseadas no nível
    aplicarPermissoes(usuarioAtual.nivel);
}

function aplicarPermissoes(nivel) {
    // Implementar lógica de permissões (ex: desabilitar botões para visitantes)
    const acoesRestritas = document.querySelectorAll('.btn-primary, .btn-success, .btn-danger, .btn-warning');
    if (nivel === 'visitante') {
        acoesRestritas.forEach(btn => {
            if (btn.textContent.includes('Salvar') || btn.textContent.includes('Novo') || btn.textContent.includes('Excluir')) {
                btn.disabled = true;
                btn.title = 'Ação restrita para visitantes';
            }
        });
    } else {
        acoesRestritas.forEach(btn => btn.disabled = false);
    }
}
