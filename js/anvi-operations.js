(function (global) {
    'use strict';

    function mount(deps) {
        const api = deps.api || global.ViabixApiCore;
        const state = {
            id: null,
            versao: 1,
            bloqueada: false,
            timerBloqueio: null,
            ultimaVerificacao: null
        };

        function notify(message, type) {
            if (typeof deps.mostrarNotificacao === 'function') {
                deps.mostrarNotificacao(message, type);
            }
        }

        function currentUser() {
            return typeof deps.getUsuarioAtual === 'function' ? deps.getUsuarioAtual() : null;
        }

        function buildAnviPayload() {
            const anviNumber = document.getElementById('anviNumber').value;
            const revisaoANVI = document.getElementById('revisaoANVI').value;
            const anviData = deps.capturarTodosDados();

            const editando = state.id && state.numero === anviNumber && state.revisao === revisaoANVI;
            anviData.id = editando ? state.id : crypto.randomUUID();
            anviData.operacao = editando ? 'editar' : 'criar';
            anviData.numero = anviNumber;
            anviData.revisao = revisaoANVI;
            anviData.cliente = document.getElementById('client').value;
            anviData.projeto = document.getElementById('project').value;
            anviData.produto = document.getElementById('productDescription').value;
            anviData.volumeMensal = document.getElementById('monthlyVolume').value;
            anviData.dataANVI = document.getElementById('dataANVI').value;
            anviData.status = document.getElementById('statusAprovacao').value;
            if (editando) anviData.versao = state.versao;

            return { anviData, anviNumber, revisaoANVI };
        }

        function ensureCanEdit(actionLabel) {
            const user = currentUser();
            if (!user) {
                alert(actionLabel === 'salvar' ? 'Voce precisa estar logado para salvar.' : 'Voce precisa estar logado.');
                return false;
            }

            if (user.nivel === 'visitante') {
                alert(actionLabel === 'excluir' ? 'Visitantes nao podem excluir ANVIs.' : 'Visitantes nao podem salvar ANVIs.');
                return false;
            }

            return true;
        }

        async function salvarANVI() {
            if (!ensureCanEdit('salvar')) return false;

            if (typeof deps.getRateioBloqueado === 'function' && deps.getRateioBloqueado()) {
                alert('Nao e possivel salvar com percentuais de rateio > 100%. Ajuste os custos indiretos antes de salvar.');
                return false;
            }

            const anviNumber = document.getElementById('anviNumber').value;
            const revisaoANVI = document.getElementById('revisaoANVI').value;

            if (!anviNumber || !revisaoANVI) {
                alert('Por favor, preencha o No ANVI e a Revisao antes de salvar.');
                return false;
            }

            const { anviData } = buildAnviPayload();
            if (deps.getMarkupInvalido?.()) {
                alert('Ajuste a soma dos impostos e da margem para menos de 100% antes de salvar.');
                return false;
            }

            try {
                const result = await api.saveAnvi(anviData);

                if (result._httpStatus === 409) {
                    if (result.current_version && confirm('A versão desta ficha mudou. Descartar alterações e recarregar?')) {
                        await abrirANVI(anviData.id);
                    } else {
                        notify(result.message || 'Confira o número e a revisão.', 'warning');
                    }
                    return false;
                } else if (result.success) {
                    if (state.id && state.id !== anviData.id) await desbloquearANVI(state.id);
                    state.id = result.id || anviData.id;
                    state.numero = anviNumber;
                    state.revisao = revisaoANVI;
                    state.versao = result.versao;
                    carregarANVIs();
                    notify(`ANVI ${anviNumber} Rev. ${revisaoANVI} salva com sucesso!`, 'success');

                    if (typeof deps.verificarVinculoComProjeto === 'function') {
                        await deps.verificarVinculoComProjeto();
                    }
                    return true;
                } else {
                    const detalheErro = result.error_id ? `\nCódigo do erro: ${result.error_id}` : '';
                    alert((result.message || 'Erro ao salvar ANVI') + detalheErro);
                    return false;
                }
            } catch (e) {
                console.error('Erro ao salvar ANVI:', e);
                alert('Erro de conexao com o servidor');
                return false;
            }
        }

        async function carregarANVIs() {
            try {
                const db = [];
                let page = 1;
                while (true) {
                    const result = await api.listAnvis(page);
                    if (!result._ok || !Array.isArray(result.data)) throw new Error(result.message || 'Página inválida');
                    db.push(...result.data);
                    if (page >= (result.total_pages || 1)) break;
                    page++;
                }

                renderDirectoryTable(db);
                renderMasterTable(db);
            } catch (e) {
                console.error('Erro ao carregar ANVIs:', e);
                notify(`Erro ao carregar ANVIs: ${e.message}`, 'error');
            }
        }

        function renderDirectoryTable(db) {
            const dirANVI = document.getElementById('dirANVI');
            if (!dirANVI) return;

            const anvis = Object.values(db);
            if (anvis.length === 0) {
                dirANVI.innerHTML = `
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">
                            <i class="fas fa-database fa-2x mb-2 d-block"></i>
                            Nenhuma ANVI salva ainda. Preencha os dados e clique em "Salvar ANVI".
                        </td>
                    </tr>`;
                return;
            }

            dirANVI.innerHTML = anvis.map(anvi => `
                <tr>
                    <td>${anvi.numero || ''}</td>
                    <td>${anvi.revisao || ''}</td>
                    <td>${anvi.cliente || ''}</td>
                    <td>${anvi.projeto || ''}</td>
                    <td>${anvi.dataANVI || anvi.data_anvi || ''}</td>
                    <td>
                        <button class="btn btn-sm btn-primary me-1" onclick="abrirANVI('${anvi.id}')">
                            <i class="fas fa-folder-open"></i> Abrir
                        </button>
                        <button class="btn btn-sm btn-success me-1" onclick="gerarPDFANVI('${anvi.id}')">
                            <i class="fas fa-file-pdf"></i> PDF
                        </button>
                        <button class="btn btn-sm btn-danger" onclick="excluirANVI('${anvi.id}')">
                            <i class="fas fa-trash"></i>
                        </button>
                    </td>
                </tr>`).join('');
        }

        function renderMasterTable(db) {
            const masterANVI = document.getElementById('masterANVI');
            if (!masterANVI) return;

            const anvis = Object.values(db);
            if (anvis.length === 0) {
                masterANVI.innerHTML = `
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">
                            <i class="fas fa-inbox fa-2x mb-2 d-block"></i>
                            Nenhuma ANVI disponivel na lista mestra.
                        </td>
                    </tr>`;
                return;
            }

            masterANVI.innerHTML = anvis.map(anvi => {
                const dataCriacao = new Date(anvi.data_criacao || anvi.timestamps?.dataCriacao);
                const dataFormatada = isNaN(dataCriacao) ? '—' : dataCriacao.toLocaleDateString('pt-BR');
                const badgeClass = anvi.status === 'aprovada' ? 'bg-success' :
                    anvi.status === 'aprovada-condicional' ? 'bg-warning' :
                    anvi.status === 'em-andamento' ? 'bg-info' : 'bg-secondary';

                return `
                    <tr>
                        <td>${anvi.numero || ''}</td>
                        <td>${anvi.revisao || ''}</td>
                        <td>${anvi.cliente || ''}</td>
                        <td>${anvi.projeto || ''}</td>
                        <td>${anvi.produto || ''}</td>
                        <td><span class="badge ${badgeClass}">${anvi.status || 'N/A'}</span></td>
                        <td>${dataFormatada}</td>
                    </tr>`;
            }).join('');
        }

        async function abrirANVI(anviId) {
            if (state.id && state.id !== anviId) {
                await desbloquearANVI(state.id);
            }

            try {
                const anvi = await api.getAnviById(anviId);
                if (!anvi._ok) throw new Error('Erro ao carregar ANVI');

                const bloqueado = await bloquearANVI(anviId);
                const user = currentUser();

                if (!bloqueado && user && user.nivel !== 'visitante') {
                    await abrirANVISomenteLeitura(anviId);
                    return;
                }

                aplicarAnviNaTela(anvi);

                state.id = anviId;
                state.versao = anvi.versao || 1;

                const dadosTab = document.getElementById('dados-tab');
                if (dadosTab) dadosTab.click();

                setTimeout(() => {
                    deps.updateAllCalculations();
                    global.updateAnviSummary?.();
                    deps.validarConsistenciaGeral();
                }, 500);

                notify(`ANVI ${anvi.numero} Rev. ${anvi.revisao} carregada com sucesso!`, 'success');

                if (typeof deps.verificarVinculoComProjeto === 'function') {
                    setTimeout(() => deps.verificarVinculoComProjeto(), 600);
                }
            } catch (e) {
                console.error('Erro ao abrir ANVI:', e);
                alert('Erro ao carregar ANVI do servidor');
            }
        }

        function aplicarAnviNaTela(anvi) {
            state.numero = anvi.numero;
            state.revisao = anvi.revisao;
            deps.restaurarTodosDados(anvi);
            if (Array.isArray(anvi.desenhos)) {
                deps.setDesenhos(anvi.desenhos);
            } else {
                deps.setDesenhos([]);
            }

            document.getElementById('anviNumber').value = anvi.numero || '';
            document.getElementById('revisaoANVI').value = anvi.revisao || '';
            document.getElementById('client').value = anvi.cliente || '';
            document.getElementById('project').value = anvi.projeto || '';
            document.getElementById('productDescription').value = anvi.produto || '';
            document.getElementById('monthlyVolume').value = anvi.volume_mensal || anvi.volumeMensal || 1000;
            document.getElementById('dataANVI').value = anvi.data_anvi || anvi.dataANVI || '';
            document.getElementById('statusAprovacao').value = anvi.status || '';
        }

        async function abrirANVISomenteLeitura(id) {
            try {
                const anvi = await api.getAnviById(id);
                if (!anvi._ok) throw new Error('Erro ao carregar ANVI');

                aplicarAnviNaTela(anvi);
                await deps.verificarVinculoComProjeto?.();
                document.querySelectorAll('input, select, textarea, button').forEach(el => {
                    if (!el.classList.contains('btn-outline-primary') &&
                        !el.classList.contains('btn-info') &&
                        !el.classList.contains('btn-warning')) {
                        el.disabled = true;
                    }
                });

                notify('Modo somente leitura ativado', 'info');
            } catch (e) {
                console.error('Erro ao abrir ANVI:', e);
            }
        }

        async function excluirANVI(anviId) {
            if (!ensureCanEdit('excluir')) return;

            if (!confirm('Tem certeza que deseja excluir esta ANVI? Esta acao nao pode ser desfeita.')) {
                return;
            }

            try {
                const result = await api.deleteAnviById(anviId);

                if (result.success) {
                    carregarANVIs();
                    notify('ANVI excluida com sucesso!', 'success');
                } else {
                    alert(result.message || 'Erro ao excluir ANVI');
                }
            } catch (e) {
                console.error('Erro ao excluir ANVI:', e);
                alert('Erro de conexao com o servidor');
            }
        }

        async function limparBloqueiosAntigos() {
            try {
                const result = await api.updateAnviLock(null, 'limpar_bloqueios');
                if (result._ok) {
                    console.log('Bloqueios antigos limpos');
                }
            } catch (e) {
                console.error('Erro ao limpar bloqueios:', e);
            }
        }

        async function bloquearANVI(id) {
            if (!id) return false;

            try {
                const data = await api.updateAnviLock(id, 'bloquear');

                if (data.success) {
                    state.id = id;
                    state.bloqueada = true;

                    if (state.timerBloqueio) {
                        clearInterval(state.timerBloqueio);
                    }

                    state.timerBloqueio = setInterval(() => {
                        renovarBloqueioANVI(id);
                    }, 5 * 60 * 1000);

                    return true;
                }

                notify(data.message || 'ANVI bloqueada por outro usuario', 'warning');
                if (data.bloqueado_por) {
                    mostrarModalBloqueio(data.bloqueado_por, data.bloqueado_em);
                }
                return false;
            } catch (e) {
                console.error('Erro ao bloquear ANVI:', e);
                return false;
            }
        }

        async function renovarBloqueioANVI(id) {
            if (!id || !state.bloqueada) return;

            try {
                await api.updateAnviLock(id, 'bloquear');
            } catch (e) {
                console.error('Erro ao renovar bloqueio:', e);
            }
        }

        async function desbloquearANVI(id) {
            if (!id || !state.bloqueada) return;

            if (state.timerBloqueio) {
                clearInterval(state.timerBloqueio);
                state.timerBloqueio = null;
            }

            try {
                await api.updateAnviLock(id, 'desbloquear');
            } catch (e) {
                console.error('Erro ao desbloquear ANVI:', e);
            } finally {
                if (state.id === id) {
                    state.id = null;
                    state.bloqueada = false;
                }
            }
        }

        function mostrarModalBloqueio(usuario, data) {
            const dataFormatada = data ? new Date(data).toLocaleString('pt-BR') : 'agora';
            const modalExistente = document.getElementById('bloqueioModal');
            if (modalExistente) modalExistente.remove();

            const modalHtml = `
                <div class="modal fade" id="bloqueioModal" tabindex="-1">
                    <div class="modal-dialog">
                        <div class="modal-content">
                            <div class="modal-header" style="background: #ff8f00; color: white;">
                                <h5 class="modal-title"><i class="fas fa-lock me-2"></i>ANVI BLOQUEADA</h5>
                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <p><strong>${usuario}</strong> esta editando esta ANVI desde ${dataFormatada}.</p>
                                <p>Voce pode abrir no modo somente leitura ou aguardar.</p>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                                <button type="button" class="btn btn-primary" onclick="abrirANVISomenteLeitura('${state.id}')">
                                    <i class="fas fa-eye me-2"></i>Abrir somente leitura
                                </button>
                            </div>
                        </div>
                    </div>
                </div>`;

            document.body.insertAdjacentHTML('beforeend', modalHtml);
            new bootstrap.Modal(document.getElementById('bloqueioModal')).show();
        }

        return {
            salvarANVI,
            carregarANVIs,
            abrirANVI,
            abrirANVISomenteLeitura,
            excluirANVI,
            limparBloqueiosAntigos,
            bloquearANVI,
            renovarBloqueioANVI,
            desbloquearANVI,
            mostrarModalBloqueio,
            getState() {
                return state;
            }
        };
    }

    global.ViabixAnviOperations = { mount };
})(window);
