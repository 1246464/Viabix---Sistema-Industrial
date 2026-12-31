let anviSuggestionTimer = null;
let anviSuggestionMap = new Map();
let efficiencyChart = null;
let riskReturnChart = null;
let suggestionController = null;
let suggestionVersion = 0;
let analysisController = null;
let analysisVersion = 0;
let analysisPendingId = null;
let analysisPendingPromise = null;

let portfolioVersion = 0;

function formatarData(dataStr) {
    if (!dataStr) return 'N/A';
    const data = new Date(dataStr + 'T00:00:00');
    return data.toLocaleDateString('pt-BR');
}

function obterClasseScore(score) {
    if (score == null) return '';
    if (score >= 80) return 'score-high';
    if (score >= 60) return 'score-medium';
    return 'score-low';
}

function formatarMoeda(valor) {
    if (valor == null) return 'Sem dados';
    return Number(valor || 0).toLocaleString('pt-BR', {
        style: 'currency',
        currency: 'BRL'
    });
}

function formatarPercentual(valor) {
    if (valor == null) return 'Sem dados';
    return `${Number(valor || 0).toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 })}%`;
}

function escapeHtml(valor) {
    return String(valor ?? '').replace(/[&<>"']/g, char => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    }[char]));
}

function formatarPayback(valor) {
    return Number(valor) > 0 ? formatarMeses(valor) : 'Indisponível';
}

function formatarMeses(valor) {
    if (valor == null) return 'Sem dados';
    return `${Number(valor || 0).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} meses`;
}

function scoreTone(score) {
    if (score < 60) return 'danger';
    if (score < 78) return 'warn';
    return '';
}

function normalizarPortfolio(lista) {
    return (Array.isArray(lista) ? lista : []).map(item => ({
        ...item, numero: String(item.numero || item.id), projetos: Number(item.projetos || 0)
    }));
}

function sugestaoParaANVI(item) {
    return {
        tone: item.decisao === 'APROVAR' ? '' : item.decisao === 'APROVAR COM RESSALVAS' ? 'warning' : 'danger',
        titulo: item.decisao,
        texto: item.numero + ' · ' + item.acao
    };
}

function renderizarPortfolio(lista, selecionada = null) {
    const dados = normalizarPortfolio(lista);
    const total = dados.length;
    const mediaScore = media(dados,'score');
    const mediaEficiencia = media(dados,'eficiencia');
    const projetos = dados.reduce((acc, item) => acc + item.projetos, 0);

    document.getElementById('portfolioTotal').textContent = total.toLocaleString('pt-BR');
    document.getElementById('portfolioScore').textContent = mediaScore?.toLocaleString('pt-BR', { maximumFractionDigits: 1 }) ?? '—';
    document.getElementById('portfolioEfficiency').textContent = formatarPercentual(mediaEficiencia);
    document.getElementById('portfolioProjects').textContent = projetos.toLocaleString('pt-BR');

    document.getElementById('anviRadarList').innerHTML = dados.slice(0, 4).map(item => `
        <button type="button" class="anvi-radar-item" data-id="${escapeHtml(item.id)}">
            <span>
                <strong>${escapeHtml(item.numero)}</strong>
                <span>${escapeHtml(item.cliente)} · ${escapeHtml(item.projeto)}</span>
            </span>
            <span class="radar-score ${scoreTone(item.score)}">${item.score}</span>
        </button>
    `).join('');

    const radar = document.getElementById('anviRadarList');
    if (!dados.length) radar.textContent = 'Nenhuma ANVI cadastrada.';
    radar.querySelectorAll?.('button[data-id]').forEach(button => {
        button.addEventListener('click', () => selecionarAnviRadar(button.dataset.id));
    });
    document.getElementById('suggestionsGrid').innerHTML = dados.slice(0, 3).map(item => {
        const sugestao = sugestaoParaANVI(item);
        return `
            <div class="suggestion-card ${sugestao.tone}">
                <small>${escapeHtml(item.cliente)}</small>
                <strong>${escapeHtml(sugestao.titulo)}</strong>
                <p>${escapeHtml(sugestao.texto)}</p>
            </div>
        `;
    }).join('');

    renderizarGraficosPortfolio(dados, selecionada);
}

function selecionarAnviRadar(numero) {
    document.getElementById('anviInput').value = numero;
    carregarAnalise();
}

function renderizarGraficosPortfolio(dados, selecionada = null) {
    const selectedScore = selecionada?.score ?? null;
    const selectedExec = selecionada?.execucao ?? null;
    const selectedPrazo = selecionada?.prazo ?? null;
    const selectedRisco = selecionada?.riscoScore ?? null;

    const efficiencyData = {
        labels: ['Score geral', 'Execução', 'Prazo', 'Risco controlado'],
        datasets: [
            {
                label: 'ANVI selecionada',
                data: [selectedScore, selectedExec, selectedPrazo, selectedRisco],
                backgroundColor: '#0a3d2e'
            },
            {
                label: 'Média do portfólio',
                data: [
                    media(dados, 'score'),
                    media(dados, 'eficiencia'),
                    media(dados,'prazo'),
                    media(dados,'riscoScore')
                ],
                backgroundColor: '#d89b2b'
            }
        ]
    };

    const riskData = {
        datasets: [{
            label: 'ANVIs',
            data: dados.filter(item => item.margem != null).map(item => ({
                x: item.risco,
                y: item.margem,
                r: Math.max(7, item.score / 7),
                numero: item.numero
            })),
            backgroundColor: 'rgba(15, 63, 47, 0.72)',
            borderColor: '#0a3d2e'
        }]
    };

    const efficiencyCtx = document.getElementById('efficiencyChart');
    const riskCtx = document.getElementById('riskReturnChart');

    if (!window.Chart || !efficiencyCtx || !riskCtx) return;

    if (efficiencyChart) {
        efficiencyChart.data = efficiencyData;
        efficiencyChart.update('none');
    } else efficiencyChart = new Chart(efficiencyCtx, {
        type: 'bar',
        data: efficiencyData,
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: { y: { min: 0, max: 100 } },
            plugins: { legend: { position: 'bottom' } }
        }
    });

    if (riskReturnChart) {
        riskReturnChart.data = riskData;
        riskReturnChart.update('none');
    } else riskReturnChart = new Chart(riskCtx, {
        type: 'bubble',
        data: riskData,
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                x: { title: { display: true, text: 'Risco' }, min: 0, max: 80 },
                y: { title: { display: true, text: 'Margem %' }, min: 0, max: 32 }
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: ctx => `${ctx.raw.numero}: margem ${formatarPercentual(ctx.raw.y)}, risco ${ctx.raw.x}`
                    }
                }
            }
        }
    });
}

function media(lista, chave) {
    const validos = lista.filter(item => Number.isFinite(item[chave]));
    if (!validos.length) return null;
    return Number((validos.reduce((sum, item) => sum + item[chave], 0) / validos.length).toFixed(1));
}

async function atualizarInteligenciaComAnalise(data) {
    const version = ++portfolioVersion;
    const scores = data?.viabilidade?.scores_por_area || {};
    const atual = data ? {
        score: data.viabilidade?.score_geral, execucao: scores.execucao,
        prazo: scores.prazo, riscoScore: scores.risco
    } : null;
    try {
        const response = await fetch('api/dashboard_viabilidade_simple.php?portfolio=1', { cache: 'no-store' });
        if (!response.ok) throw new Error('Carteira indisponível');
        const body = await response.json();
        if (version === portfolioVersion) renderizarPortfolio(body.portfolio, atual);
    } catch (error) {
        if (version !== portfolioVersion) return;
        renderizarPortfolio([], atual);
        document.getElementById('anviRadarList').textContent = 'Não foi possível atualizar a carteira.';
    }
}

function renderizarComparacao(comparacao) {
    const container = document.getElementById('projectComparison');
    if (!comparacao?.indicadores) {
        container.textContent = 'Comparação indisponível.';
        return;
    }
    const format = (v, unit) => {
        if (v == null) return 'Sem dados';
        if (unit === 'R$') return formatarMoeda(v);
        return Number(v).toLocaleString('pt-BR', { maximumFractionDigits: 2 }) + ' ' + escapeHtml(unit);
    };
    const rows = Object.values(comparacao.indicadores).map(m =>
        '<tr><th scope="row">' + escapeHtml(m.indicador) + '</th><td>' + format(m.previsto, m.unidade) +
        '</td><td>' + format(m.realizado, m.unidade) + '</td><td>' +
        format(m.diferenca, m.unidade === '%' ? 'p.p.' : m.unidade) + '</td><td>' +
        (m.unidade === '%' ? '—' : formatarPercentual(m.desvio_pct)) + '</td></tr>'
    ).join('');
    const names = {kom:'Kick-off', ferramental:'Ferramental', cadBomFt:'CAD / BOM / FT', tryout:'Tryout', entrega:'Entrega', psw:'PSW', handover:'Handover'};
    const phases = Object.entries(comparacao.etapas || {}).map(([k, v]) =>
        '<tr><th scope="row">' + escapeHtml(names[k] || k) + '</th><td>' + formatarData(v.previsto) +
        '</td><td>' + formatarData(v.realizado) + '</td><td>' + (v.dias ?? '—') + '</td></tr>'
    ).join('');
    const trial = comparacao.tryout || {};
    const delivery = comparacao.entrega || {};
    container.innerHTML = `
        <p>Última competência <strong>${escapeHtml(comparacao.competencia || 'não informada')}</strong> · Valores mensais, exceto investimento acumulado, retorno e indicadores do lote.</p>
        <div class="comparison-scroll" tabindex="0"><table aria-label="Previsto e realizado">
          <thead><tr><th>Indicador</th><th>ANVI</th><th>Projeto</th><th>Diferença</th><th>Desvio</th></tr></thead>
          <tbody>${rows}</tbody></table></div>
        <p>O ROI anualiza o lucro do mês. O prazo de retorno usa o mesmo lucro. O Cpk mínimo padrão é 1,33 quando a ANVI não define outra meta.</p>
        <p><strong>Lote de tryout</strong> · Entrada ${format(trial.entrada,'')} · Saída ${format(trial.saida,'')} · Perdas ${format(trial.perdas,'')}</p>
        <p><strong>Entrega do projeto</strong> · Prevista ${formatarData(delivery.previsto)} · Realizada ${formatarData(delivery.realizado)}</p>
        ${phases ? '<details><summary>Ver prazos por etapa e dias de desvio</summary><div class="comparison-scroll" tabindex="0"><table><thead><tr><th>Etapa</th><th>Planejada</th><th>Concluída</th><th>Dias de desvio</th></tr></thead><tbody>' + phases + '</tbody></table></div></details>' : ''}`;
}

function renderizarPrioridades(decisao) {
    const container = document.getElementById('prioridadesContainer');
    const prioridades = Array.isArray(decisao?.prioridades) ? decisao.prioridades : [];
    const incompletos = Array.isArray(decisao?.dados_incompletos) ? decisao.dados_incompletos : [];

    if (!prioridades.length && !incompletos.length) {
        container.innerHTML = '<p class="text-muted mb-0">Nenhum ponto crítico identificado nos critérios atuais.</p>';
        return;
    }

    const itens = prioridades.map(item => `
        <div class="priority-item">
            <span class="priority-badge ${item.prioridade === 'Alta' ? 'alta' : ''}">${escapeHtml(item.prioridade || 'Média')}</span>
            <div>
                <div class="priority-title">${escapeHtml(item.area)} · ${escapeHtml(item.titulo)}</div>
                <p class="priority-action">${escapeHtml(item.acao)}</p>
            </div>
        </div>
    `);

    if (incompletos.length) {
        itens.push(`
            <div class="priority-item">
                <span class="priority-badge">Dados</span>
                <div>
                    <div class="priority-title">Informações incompletas</div>
                    <p class="priority-action">Completar: ${escapeHtml(incompletos.join(', '))}.</p>
                </div>
            </div>
        `);
    }

    container.innerHTML = itens.join('');
}

function renderizarDecisao(data) {
    const decisao = data.decisao || {};
    const viab = data.viabilidade || {};
    const indicadores = data.indicadores_financeiros || {};
    const scoreClass = decisao.tom === 'danger' ? 'score-low' : obterClasseScore(viab.score_geral);
    const decisionMain = document.getElementById('decisionMain');
    const tom = decisao.tom || 'success';
    const statusClass = viab.status === 'VIÁVEL'
        ? 'status-viavel'
        : (viab.status === 'PARCIAL' || viab.status === 'VIÁVEL COM RESSALVAS' ? 'status-atencao' : 'status-inviavel');

    decisionMain.className = `decision-main ${tom === 'danger' ? 'danger' : (tom === 'warning' ? 'warning' : '')}`;
    document.getElementById('decisaoStatus').textContent = decisao.status || viab.status || '-';
    document.getElementById('decisaoResumo').textContent = decisao.resumo || viab.recomendacao || '';
    document.getElementById('decisaoProximaAcao').textContent = decisao.proxima_acao || viab.recomendacao || '';
    document.getElementById('scoreBadge').className = `score-badge compact ${scoreClass}`;
    document.getElementById('scoreBadge').textContent = viab.score_geral ?? '-';
    document.getElementById('viabilidadeStatus').innerHTML = `<strong class="${statusClass}">${escapeHtml(viab.status || '-')}</strong>`;
    document.getElementById('metricMargem').textContent = formatarPercentual(indicadores.margem_esperada_pct);
    document.getElementById('metricRoi').textContent = formatarPercentual(indicadores.roi_esperado_pct);
    document.getElementById('metricPayback').textContent = formatarPayback(indicadores.payback_meses);
    renderizarProjetoVinculado(data.projeto_vinculado);
    renderizarPrioridades(decisao);
}

function renderizarProjetoVinculado(projeto) {
    const panel = document.getElementById('linkedProjectPanel');
    if (!panel) return;

    if (!projeto) {
        panel.classList.remove('visible');
        return;
    }

    const progresso = Math.max(0, Math.min(100, Number(projeto.progresso || 0)));
    panel.classList.add('visible');
    document.getElementById('linkedProjectName').textContent = projeto.nome || `Projeto #${projeto.id}`;
    document.getElementById('linkedProjectStatus').textContent = `Status: ${projeto.status || '-'}`;
    document.getElementById('linkedProjectLeader').textContent = `Líder: ${projeto.lider || '-'}`;
    document.getElementById('linkedProjectTasks').textContent = `Tarefas: ${Number(projeto.tarefas_concluidas || 0)}/${Number(projeto.tarefas_total || 0)}`;
    document.getElementById('linkedProjectLate').textContent = `Em atraso ${Number(projeto.tarefas_atrasadas || 0)} · Concluídas com atraso ${Number(projeto.concluidas_com_atraso || 0)}`;
    document.getElementById('linkedProjectProgressBar').style.width = `${progresso}%`;
    document.getElementById('linkedProjectProgressText').textContent = `${progresso.toLocaleString('pt-BR', { maximumFractionDigits: 1 })}% concluído · Pontualidade ${formatarPercentual(projeto.pontualidade_pct)}`;

    const link = document.getElementById('linkedProjectUrl');
    if (projeto.url) {
        link.href = projeto.url;
        link.style.display = 'inline-flex';
    } else {
        link.style.display = 'none';
    }
}

function renderizarSugestoesANVI(lista) {
    const datalist = document.getElementById('anviSuggestions');
    anviSuggestionMap = new Map();
    const fragment = document.createDocumentFragment();

    (Array.isArray(lista) ? lista : []).forEach(item => {
        const value = item.nome || item.numero || item.id;
        if (!value) return;

        const option = document.createElement('option');
        const detalhes = [item.revisao ? `Rev. ${item.revisao}` : '', item.cliente, item.projeto]
            .filter(Boolean)
            .join(' · ');
        option.value = value;
        option.label = detalhes ? `${item.nome} · ${detalhes}` : item.nome;
        fragment.appendChild(option);
        anviSuggestionMap.set(value, item);
    });
    datalist.replaceChildren(fragment);
}

async function buscarSugestoesANVI(termo = '') {
    const version = ++suggestionVersion;
    if (suggestionController) suggestionController.abort();
    suggestionController = new AbortController();
    try {
        const response = await fetch(`api/anvis_sugestoes.php?q=${encodeURIComponent(termo)}&limit=15`, {
            signal: suggestionController.signal
        });
        if (version !== suggestionVersion) return;
        if (response.status === 401) {
            window.location.href = 'login.html';
            return;
        }
        const data = response.ok ? await response.json() : null;
        if (version === suggestionVersion && data?.success) {
            // Autocomplete não fornece indicadores; não substituir gráficos da análise.
            renderizarSugestoesANVI(data.data || []);
        }
    } catch (error) {
        if (error.name !== 'AbortError') console.error('Erro ao buscar sugestões:', error);
    }
}

function renderizarIndicadoresFinanceiros(indicadores, alertas) {
    const container = document.getElementById('indicadoresFinanceiros');
    const alertasContainer = document.getElementById('alertasFinanceiros');
    const itens = [
        ['Margem esperada', formatarPercentual(indicadores?.margem_esperada_pct)],
        ['Custo total', formatarMoeda(indicadores?.custo_total)],
        ['Preço sugerido', formatarMoeda(indicadores?.preco_sugerido)],
        ['Payback', formatarPayback(indicadores?.payback_meses)],
        ['ROI', formatarPercentual(indicadores?.roi_esperado_pct)],
        ['Desvio estimado x realizado', formatarPercentual(indicadores?.desvio_estimado_realizado_pct)]
    ];

    container.innerHTML = itens.map(([label, valor]) => `
        <div class="financial-metric">
            <small>${label}</small>
            <strong>${valor}</strong>
        </div>
    `).join('');

    const listaAlertas = Array.isArray(alertas) ? alertas : [];
    alertasContainer.innerHTML = listaAlertas.length
        ? listaAlertas.map(alerta => `
            <div class="financial-alert ${alerta.severidade === 'critico' ? 'critico' : ''}">
                <strong>${alerta.severidade === 'critico' ? 'Crítico' : 'Atenção'}:</strong>
                ${escapeHtml(alerta.mensagem)}
            </div>
        `).join('')
        : indicadores.desvio_estimado_realizado_pct == null ? '<div class="financial-alert">Desvio indisponível. Confira os custos previstos e realizados.</div>'
        : '<div class="financial-alert"><strong>OK:</strong> sem alertas financeiros relevantes para os critérios atuais.</div>';
}

function renderizarComparativoRevisoes(comparativo) {
    const container = document.getElementById('comparativoRevisoes');

    if (!comparativo || !comparativo.variacoes) {
        container.innerHTML = '<p class="text-muted mb-0">Nenhuma revisão anterior encontrada para comparação.</p>';
        return;
    }

    const variacoes = comparativo.variacoes;
    const linhas = [
        ['Margem', formatarPercentual(variacoes.margem_esperada_pct), variacoes.margem_esperada_pct],
        ['Custo total', formatarMoeda(variacoes.custo_total), variacoes.custo_total],
        ['Preço sugerido', formatarMoeda(variacoes.preco_sugerido), variacoes.preco_sugerido],
        ['Payback', variacoes.payback_meses == null ? 'Indisponível' : formatarMeses(variacoes.payback_meses), variacoes.payback_meses],
        ['ROI', formatarPercentual(variacoes.roi_esperado_pct), variacoes.roi_esperado_pct]
    ];

    const classeTendencia = (label, valor) => {
        const numero = Number(valor || 0);
        if (numero === 0) return 'trend-neutral';
        if (label === 'Custo total' || label === 'Payback') {
            return numero < 0 ? 'trend-up' : 'trend-down';
        }
        return numero > 0 ? 'trend-up' : 'trend-down';
    };

    container.innerHTML = `
        <p class="text-muted">Comparando Rev. ${escapeHtml(comparativo.revisao_atual)} com Rev. ${escapeHtml(comparativo.revisao_anterior)}</p>
        <div class="financial-grid">
            ${linhas.map(([label, valor, bruto]) => `
                <div class="financial-metric">
                    <small>${escapeHtml(label)}</small>
                    <strong class="${classeTendencia(label, bruto)}">${valor}</strong>
                </div>
            `).join('')}
        </div>
    `;
}

function renderizarAnalise(analise) {
    const container = document.getElementById('analiseContainer');
    let html = '';

    if (analise.financeiro) {
        const fin = analise.financeiro;
        html += `
            <div class="analise-item financeiro">
                <div class="row align-items-center">
                    <div class="col-md-3 text-center">
                        <div class="score-badge ${obterClasseScore(fin.score)}">${fin.score ?? '—'}</div>
                    </div>
                    <div class="col-md-9">
                        <h4>Financeiro</h4>
                        <p><strong>Investimento:</strong> ${formatarMoeda(fin.investimento)}</p>
                        <p><strong>ROI Esperado:</strong> ${formatarPercentual(fin.roi_esperado)}</p>
                        <p><strong>Payback:</strong> ${formatarPayback(fin.payback_meses)}</p>
                        <p><strong>Margem:</strong> ${formatarPercentual(fin.margem)}</p>
                    </div>
                </div>
            </div>
        `;
    }

    if (analise.planejamento) {
        const plan = analise.planejamento;
        const detalhesProjeto = plan.origem === 'projeto_vinculado'
            ? `
                <p><strong>Origem:</strong> Projeto vinculado</p>
                <p><strong>Progresso:</strong> ${formatarPercentual(plan.progresso_projeto)}</p>
                <p><strong>Tarefas concluídas:</strong> ${Number(plan.tarefas_concluidas || 0).toLocaleString('pt-BR')}</p>
                <p><strong>Tarefas atrasadas:</strong> ${Number(plan.tarefas_atrasadas || 0).toLocaleString('pt-BR')}</p>
                <p><strong>Pontualidade:</strong> ${formatarPercentual(plan.pontualidade_pct)}</p>
            `
            : '';
        html += `
            <div class="analise-item planejamento">
                <div class="row align-items-center">
                    <div class="col-md-3 text-center">
                        <div class="score-badge ${obterClasseScore(plan.score)}">${plan.score ?? '—'}</div>
                    </div>
                    <div class="col-md-9">
                        <h4>Planejamento</h4>
                        <p><strong>Fases:</strong> ${Number(plan.fases || 0).toLocaleString('pt-BR')}</p>
                        <p><strong>Duração:</strong> ${formatarMeses(plan.duracao_meses)}</p>
                        ${detalhesProjeto}
                    </div>
                </div>
            </div>
        `;
    }

    if (analise.qualidade) {
        const qual = analise.qualidade;
        html += `
            <div class="analise-item qualidade">
                <div class="row align-items-center">
                    <div class="col-md-3 text-center">
                        <div class="score-badge ${obterClasseScore(qual.score)}">${qual.score ?? '—'}</div>
                    </div>
                    <div class="col-md-9">
                        <h4>Qualidade</h4>
                        <p>Fases do APQP completas ${Number(qual.fases_completas || 0)}/7 · Respostas negativas ${Number(qual.apqp_nao || 0)}</p>
                        <p>Características medidas ${Number(qual.cpk_medido || 0)} · Abaixo do Cpk mínimo ${Number(qual.cpk_abaixo || 0)}</p>
                    </div>
                </div>
            </div>
        `;
    }

    if (analise.execucao) {
        const exec = analise.execucao;
        html += `
            <div class="analise-item planejamento">
                <div class="row align-items-center">
                    <div class="col-md-3 text-center">
                        <div class="score-badge ${obterClasseScore(exec.score)}">${exec.score ?? '—'}</div>
                    </div>
                    <div class="col-md-9">
                        <h4>Execução</h4>
                        <p><strong>Progresso:</strong> ${formatarPercentual(exec.progresso)}</p>
                        <p><strong>Tarefas:</strong> ${Number(exec.tarefas_concluidas || 0).toLocaleString('pt-BR')}/${Number(exec.tarefas_total || 0).toLocaleString('pt-BR')}</p>
                        <p><strong>Pendentes:</strong> ${Number(exec.tarefas_pendentes || 0).toLocaleString('pt-BR')}</p>
                    </div>
                </div>
            </div>
        `;
    }

    if (analise.prazo) {
        const prazo = analise.prazo;
        html += `
            <div class="analise-item qualidade">
                <div class="row align-items-center">
                    <div class="col-md-3 text-center">
                        <div class="score-badge ${obterClasseScore(prazo.score)}">${prazo.score ?? '—'}</div>
                    </div>
                    <div class="col-md-9">
                        <h4>Prazo</h4>
                        <p><strong>Pontualidade:</strong> ${formatarPercentual(prazo.pontualidade_pct)}</p>
                        <p><strong>Tarefas atrasadas:</strong> ${Number(prazo.tarefas_atrasadas || 0).toLocaleString('pt-BR')}</p>
                        <p><strong>Ação:</strong> ${escapeHtml(prazo.acao || '-')}</p>
                    </div>
                </div>
            </div>
        `;
    }

    if (analise.risco) {
        const risco = analise.risco;
        html += `
            <div class="analise-item financeiro">
                <div class="row align-items-center">
                    <div class="col-md-3 text-center">
                        <div class="score-badge ${obterClasseScore(risco.score)}">${risco.score}</div>
                    </div>
                    <div class="col-md-9">
                        <h4>Risco</h4>
                        <p><strong>Nível:</strong> ${escapeHtml(risco.nivel || '-')}</p>
                        <p><strong>Alertas financeiros:</strong> ${Number(risco.alertas_financeiros || 0).toLocaleString('pt-BR')}</p>
                        <p><strong>Dados incompletos:</strong> ${(risco.dados_incompletos || []).length ? escapeHtml((risco.dados_incompletos || []).join(', ')) : 'nenhum'}</p>
                    </div>
                </div>
            </div>
        `;
    }

    if (analise.recursos) {
        const rec = analise.recursos;
        html += `
            <div class="analise-item recursos">
                <div class="row align-items-center">
                    <div class="col-md-3 text-center">
                        <div class="score-badge ${obterClasseScore(rec.score)}">${rec.score ?? '—'}</div>
                    </div>
                    <div class="col-md-9">
                        <h4>Recursos</h4>
                        <p>Previstos na ANVI · ${escapeHtml(rec.previstos?.join(', ') || 'Sem dados')}</p>
                        <p>Utilizados no tryout · ${escapeHtml(rec.utilizados?.join(', ') || 'Sem dados')}</p>
                        <p>Faltantes · ${escapeHtml(rec.faltantes?.join(', ') || '—')} · Adicionais · ${escapeHtml(rec.extras?.join(', ') || '—')}</p>
                    </div>
                </div>
            </div>
        `;
    }
    container.innerHTML = html;
}

function renderizarCompatibilidades(compatibilidades) {
    const container = document.getElementById('compatibilidadesContainer');
    let html = '';

    if (!compatibilidades || compatibilidades.length === 0) {
        container.innerHTML = '<p class="text-muted">Nenhuma compatibilidade registrada</p>';
        return;
    }

    compatibilidades.forEach(comp => {
        const classe = comp.status === 'sem_dados' ? '' : comp.status === 'compativel' ? 'compativel' : 'incompativel';
        const icone = comp.status === 'sem_dados' ? 'minus-circle text-muted' : comp.status === 'compativel' ? 'check-circle text-success' : 'times-circle text-danger';
        
        html += `
            <div class="compatibilidade-item ${classe}">
                <div class="row align-items-center">
                    <div class="col-md-2 text-center">
                        <i class="fas fa-2x fa-${icone}"></i>
                    </div>
                    <div class="col-md-4">
                        <h5>${escapeHtml(comp.area)}</h5>
                        <p class="mb-0"><strong>Score:</strong> ${comp.score?.toLocaleString('pt-BR') ?? '—'}</p>
                    </div>
                    <div class="col-md-6">
                        <p class="mb-0">${escapeHtml(comp.detalhes)}</p>
                    </div>
                </div>
            </div>
        `;
    });
    container.innerHTML = html;
}

function exibirErro(mensagem) {
    document.getElementById('status').style.display = 'none';
    document.getElementById('errorContainer').classList.add('show');
    const anteriorVisivel = document.getElementById('resultsContainer').style.display === 'block';
    document.getElementById('errorMessage').textContent = mensagem + (anteriorVisivel ? ' A análise anterior continua exibida abaixo.' : '');
}

function carregarAnalise() {
    const input = document.getElementById('anviInput').value.trim();
    const anviId = String(anviSuggestionMap.get(input)?.id || input);
    if (analysisPendingPromise && analysisPendingId === anviId) return analysisPendingPromise;
    const version = ++analysisVersion;
    if (analysisController) analysisController.abort();
    if (!input) {
        analysisPendingId = null;
        analysisPendingPromise = null;
        document.getElementById('resultsContainer').setAttribute('aria-busy', 'false');
        exibirErro('Por favor, digite um ID do ANVI válido.');
        return Promise.resolve();
    }
    analysisController = new AbortController();
    analysisPendingId = anviId;
    document.getElementById('status').textContent = 'Carregando análise... Os resultados anteriores permanecem visíveis até a atualização.';
    document.getElementById('status').style.display = 'block';
    document.getElementById('resultsContainer').setAttribute('aria-busy', 'true');
    document.getElementById('errorContainer').classList.remove('show');
    analysisPendingPromise = (async () => {
        try {
            const response = await fetch(`api/dashboard_viabilidade_simple.php?anvi_id=${encodeURIComponent(anviId)}`, {
                signal: analysisController.signal,
                cache: 'no-store'
            });
            if (version !== analysisVersion) return;
            if (response.status === 401) {
                window.location.href = 'login.html';
                return;
            }
            const data = await response.json();
            if (version !== analysisVersion) return;
            if (!response.ok || !data?.anvi) throw new Error(data?.erro || 'Não foi possível carregar a análise. Tente novamente.');
            // Hide loading and show results
            document.getElementById('status').style.display = 'none';
            document.getElementById('errorContainer').classList.remove('show');
            document.getElementById('resultsContainer').style.display = 'block';

            // Populate executive summary
            document.getElementById('anviNumero').textContent = (data.anvi.numero || data.anvi.id || 'N/A') + (data.anvi.revisao ? ' Rev. ' + data.anvi.revisao : '');
            document.getElementById('anviCliente').textContent = data.anvi.cliente || 'N/A';
            document.getElementById('anviProjeto').textContent = data.anvi.projeto || 'N/A';
            document.getElementById('anviStatus').textContent = data.anvi.status || 'N/A';
            document.getElementById('anviData').textContent = `Data ANVI: ${formatarData(data.anvi.data_anvi)}`;
            renderizarDecisao(data);
            renderizarComparacao(data.comparacao);
            window.ViabixHistorico?.render(document.getElementById('dashboardMonthly'), data.comparacao);

            renderizarIndicadoresFinanceiros(data.indicadores_financeiros || {}, data.alertas_financeiros || []);
            renderizarComparativoRevisoes(data.comparativo_revisoes || {});

            // Render analysis
            renderizarAnalise(data.analise || {});

            // Render compatibilities
            renderizarCompatibilidades(data.compatibilidades || []);

            atualizarInteligenciaComAnalise(data);
        } catch (error) {
            if (version !== analysisVersion || error.name === 'AbortError') return;
            exibirErro(error.message || 'Erro ao carregar dados. Tente novamente.');
        } finally {
            if (version === analysisVersion) {
                analysisPendingPromise = null;
                analysisPendingId = null;
                document.getElementById('status').style.display = 'none';
                document.getElementById('resultsContainer').setAttribute('aria-busy', 'false');
            }
        }
    })();
    return analysisPendingPromise;
}

// Allow Enter key to load analysis
document.getElementById('anviInput').addEventListener('keypress', function(e) {
    if (e.key === 'Enter') {
        carregarAnalise();
    }
});

document.getElementById('anviInput').addEventListener('input', function(e) {
    clearTimeout(anviSuggestionTimer);
    ++suggestionVersion;
    if (suggestionController) suggestionController.abort();
    if (anviSuggestionMap.has(e.target.value.trim())) return;
    anviSuggestionTimer = setTimeout(() => {
        buscarSugestoesANVI(e.target.value.trim());
    }, 250);
});

document.addEventListener('DOMContentLoaded', function() {
    buscarSugestoesANVI('');
    const params = new URLSearchParams(window.location.search);
    const anviId = params.get('anvi_id');
    if (anviId) {
        document.getElementById('anviInput').value = anviId;
        carregarAnalise().then(() => {
            if (portfolioVersion === 0) atualizarInteligenciaComAnalise(null);
        });
    } else {
        atualizarInteligenciaComAnalise(null);
    }
});
