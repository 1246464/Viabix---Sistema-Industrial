// A mesma série calculada no servidor alimenta o diagnóstico e o painel da ANVI.
window.ViabixHistorico = (() => {
    const number = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 2 });
    const money = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
    const month = iso => iso ? iso.slice(5) + '/' + iso.slice(0, 4) : '—';
    function show(value, unit) {
        if (value == null) return '—';
        if (unit === 'R$') return money.format(value);
        return number.format(value) + (unit === '%' ? '%' : ' ' + unit);
    }
    function add(parent, type, text) {
        const node = document.createElement(type);
        if (text != null) node.textContent = text;
        parent.append(node);
        return node;
    }
    function table(parent, caption, headers) {
        const scroll = add(parent, 'div');
        scroll.className = 'monthly-scroll';
        scroll.tabIndex = 0;
        const el = add(scroll, 'table');
        el.setAttribute('aria-label', caption);
        const header = add(add(el, 'thead'), 'tr');
        for (const label of headers) add(header,'th',label).scope = 'col';
        return el;
    }
    function row(section, title, metric) {
        const tr = add(section, 'tr');
        add(tr, 'th', title).scope = 'row';
        add(tr, 'td', show(metric.previsto, metric.unidade));
        add(tr, 'td', show(metric.realizado, metric.unidade));
        add(tr, 'td', show(metric.diferenca, metric.unidade === '%' ? 'p.p.' : metric.unidade));
        add(tr, 'td', metric.unidade === '%' ? '—' : show(metric.desvio_pct, '%'));
        return tr;
    }
    function render(container, comparison) {
        container.replaceChildren();
        const series = comparison?.historico;
        const total = series?.acumulado;
        if (comparison?.sem_competencia) {
            add(container, 'p', 'Há uma medição sem data. Atribua um mês no Controle de Projetos para incluí-la nos totais.').className = 'monthly-notice';
        }
        if (!total) {
            add(container, 'p', 'Nenhum mês registrado para esta revisão. Informe o realizado no Controle de Projetos.');
            return;
        }
        const months = series.mensal;
        const period = month(months[0].competencia) + ' a ' + month(total.ate);
        add(container, 'p', period + ' · ' + total.meses + (total.meses === 1 ? ' mês registrado' : ' meses registrados'));
        if (series.meses_sem_lancamento || series.meses_incompletos) {
            add(container, 'p', 'Meses sem lançamento no intervalo · ' + series.meses_sem_lancamento +
                '  |  Meses com medição parcial · ' + series.meses_incompletos +
                '. Cada indicador usa só os meses com dados comparáveis.').className = 'monthly-notice';
        }
        const label = add(container, 'label', 'Indicador ');
        const filter = add(label, 'select');
        filter.className = 'monthly-metric';
        for (const [key, metric] of Object.entries(total.indicadores)) {
            filter.add(new Option(metric.indicador, key));
        }
        const area = add(container, 'div');
        area.setAttribute('aria-live', 'polite');
        const headings = ['ANVI', 'Projeto', 'Diferença', 'Desvio'];
        function draw() {
            area.replaceChildren();
            const key = filter.value;
            const columns = ['Mês', ...headings, 'ANVI até o mês', 'Projeto até o mês', 'Diferença acumulada', 'Desvio acumulado'];
            const el = table(area, 'Comparação mensal', columns);
            const body = add(el,'tbody');
            for (const m of months) {
                const skipped = m.meses_sem_lancamento_antes;
                if (skipped) {
                    const cell = add(add(body,'tr'),'td', skipped === 1 ? '1 mês sem lançamento' : skipped + ' meses sem lançamento');
                    cell.colSpan = columns.length;
                    cell.className = 'monthly-notice';
                }
                const tr = row(body, month(m.competencia), m.indicadores[key]);
                const cum = m.acumulado.indicadores[key];
                add(tr, 'td', show(cum.previsto, cum.unidade));
                add(tr, 'td', show(cum.realizado, cum.unidade));
                add(tr, 'td', show(cum.diferenca, cum.unidade === '%' ? 'p.p.' : cum.unidade));
                add(tr, 'td', cum.unidade === '%' ? '—' : show(cum.desvio_pct, '%'));
            }
        }
        filter.onchange = draw;
        draw();
        add(container,'h3','Acumulado até ' + month(total.ate));
        const summary = table(container, 'Comparação acumulada', ['Indicador', ...headings, 'Meses usados']);
        const body = add(summary,'tbody');
        for (const [key, metric] of Object.entries(total.indicadores)) {
            const tr = row(body,metric.indicador,metric);
            add(tr,'td',key === 'investimento' ? month(total.investimento_em) : metric.meses_medidos + ' / ' + total.meses);
        }
        add(container, 'p', 'A previsão mensal vem da revisão vinculada. O traço indica valor indisponível. Margem e custo por peça usam os totais dos mesmos meses. O ROI e o prazo de retorno usam o lucro médio mensal e o último saldo de investimento informado.');
    }

    let refresh = 0;
    async function loadDiagnosis() {
        const version = ++refresh;
        const select = document.getElementById('monthlyRevision');
        const output = document.getElementById('diagnosisMonthly');
        const previous = select.value;
        select.disabled = true;
        output.textContent = 'Carregando histórico…';
        try {
            const response = await fetch('api/dashboard_viabilidade_simple.php?portfolio=1', {cache:'no-store'});
            if (!response.ok) throw new Error();
            const {portfolio} = await response.json();
            if (version !== refresh) return;
            select.replaceChildren();
            for (const item of portfolio.filter(p => p.projetos)) {
                select.add(new Option([item.numero,item.projeto,item.cliente].filter(Boolean).join(' · '),item.id));
            }
            if (!select.options.length) {
                output.textContent = 'Nenhuma revisão com projeto vinculado.';
                return;
            }
            if (previous && Array.from(select.options).some(o => o.value === previous)) select.value = previous;
            select.disabled = false;
            let request = 0;
            select.onchange = async () => {
                const id = select.value;
                const seq = ++request;
                output.textContent = 'Calculando o comparativo…';
                try {
                    const report = await fetch('api/dashboard_viabilidade_simple.php?anvi_id=' + encodeURIComponent(id), {cache:'no-store'});
                    if (!report.ok) throw new Error();
                    const data = await report.json();
                    if (seq === request && version === refresh) render(output, data.comparacao);
                } catch {
                    if (seq === request && version === refresh) output.textContent = 'Não foi possível consultar esta revisão.';
                }
            };
            await select.onchange();
        } catch {
            if (version === refresh) output.textContent = 'Não foi possível carregar os projetos. Atualize o diagnóstico.';
        }
    }
    return {render, loadDiagnosis};
})();
