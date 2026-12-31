const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function formulario() {
    const campos = new Map();
    function campo(id) {
        if (!campos.has(id)) campos.set(id, {
            value: '', textContent: '', style: {}, querySelector: () => null, querySelectorAll: () => []
        });
        return campos.get(id);
    }
    const app = vm.createContext({
        console: { log() {}, error(...args) { throw new Error(args.join(' ')); } },
        document: { getElementById: campo, querySelector: () => null, querySelectorAll: () => [] },
        window: {}, setTimeout() {}, crypto: require('node:crypto'), limparVinculoAnvi() {}, renderizarDesenhos() {}, desenhosANVI: []
    });
    for (const nome of ['utils', 'ui-helpers', 'calculations', 'data-io', 'new-form']) {
        const arquivo = path.join(__dirname, '../assets/js/anvi-' + nome + '.js');
        vm.runInContext(fs.readFileSync(arquivo, 'utf8'), app, { filename: arquivo });
    }
    campo('monthlyVolume').value = '10';
    campo('regimeTributario').value = 'lucro-real';
    campo('totalMateriaPrima').value = '100';
    app.window.totalCustosFixos = 100;
    function simular(preco, investimento = 1000) {
        campo('precoBaseAtual').textContent = app.formatMoney(preco);
        campo('precoSugeridoDestaque').textContent = app.formatMoney(preco);
        campo('resumoTotalInvestimento').textContent = app.formatMoney(investimento);
        app.updatePontoEquilibrioAnaliseCorrigido();
        app.updateDRECompleto();
        app.atualizarPainelCapacidade();
    }
    return { app, campo, simular };
}

test('o resumo salvo preserva decimais de percentuais, meses e moeda brasileira', () => {
    const { app, campo, simular } = formulario();
    app.updateAllCalculations = () => simular(110);
    const resumo = app.capturarResumoFinanceiroPadronizado();
    assert.equal(campo('dreLucroLiquido').textContent, 'R$ 76,00');
    assert.equal(resumo.investimentos.investimento_total, 1000);
    assert.equal(resumo.indicadores.margem_liquida_pct, 6.91);
    assert.equal(resumo.indicadores.roi_pct, 91.2);
    assert.equal(resumo.indicadores.payback_meses, 13.2);
    assert.deepEqual(Array.from(resumo.alertas, a => a.tipo), ['margem_baixa']);
    assert.equal(app.parseMoneyFromText('R$ 1.234.567,89'), 1234567.89);
    assert.equal(app.parseMoneyFromText('-12,34%'), -12.34);
    assert.equal(app.parseMoneyFromText('-12.34%'), -12.34);
});

test('prejuízo no lucro real não gera imposto negativo nem retorno imediato', () => {
    const { campo, simular } = formulario();
    simular(90);
    assert.equal(campo('dreTotalImpostosLucro').textContent, 'R$ 0,00');
    assert.equal(campo('dreLucroLiquido').textContent, 'R$ -100,00');
    assert.equal(campo('dreROI').textContent, '-120.0%');
    assert.equal(campo('drePayback').textContent, 'Sem retorno');
    assert.equal(campo('paybackCalculado').textContent, 'Sem retorno');
    assert.doesNotMatch(campo('validacoesCapacidade').innerHTML, /Payback rápido|ROI adequado/);
    simular(100);
    assert.equal(campo('drePayback').textContent, 'Sem retorno');
    simular(110, 0);
    assert.equal(campo('drePayback').textContent, 'Não se aplica');
    assert.doesNotMatch(campo('validacoesCapacidade').innerHTML, /Payback rápido/);
});

test('ponto de equilíbrio permanece coerente no resumo, memorial e DRE', () => {
    const { app, campo, simular } = formulario();
    for (const preco of [90, 100]) {
        simular(preco);
        app.updateMemorialCalculationsCorrigidoFinal();
        assert.equal(campo('drePE').textContent, 'Inatingível');
        assert.equal(campo('resumoPontoEquilibrioValor').textContent, 'Inatingível');
        assert.equal(campo('calcPontoEquilibrioQtd').textContent, '∞');
        assert.equal(campo('calcPontoEquilibrioValor').textContent, '∞');
    }
    simular(110);
    assert.equal(campo('drePE').textContent, '10 unidades');
    assert.equal(campo('calcPontoEquilibrioQtd').textContent, '10');
    assert.equal(campo('resumoPontoEquilibrioValor').textContent, 'R$ 1.100,00');
});

test('alíquotas zeradas são respeitadas no preço, no memorial e na DRE', () => {
    const { app, campo } = formulario();
    campo('regimeTributario').value = 'reforma-2027';
    for (const imposto of ['CBS', 'IBS', 'IRPJ', 'CSLL']) campo('aliquota' + imposto).value = '0';
    campo('margemLucroMarkup').value = '20';
    app.updateResumoFinanceiro();
    app.updatePrecoSugeridoCorrigidoComIRPJCSLL();
    app.updateMemorialCalculationsCorrigidoFinal();
    app.updateDRECompleto();
    assert.equal(campo('precoBaseAtual').textContent, 'R$ 125,00');
    assert.equal(campo('calcPrecoBase').textContent, '125.00');
    assert.equal(campo('dreLucroLiquido').textContent, 'R$ 250,00');
});

test('reabrir uma análise preserva as alíquotas de PIS e COFINS salvas', () => {
    const { app, campo } = formulario();
    app.restaurarTodosDados({ configuracoes: {
        regimeTributario: 'lucro-real', regimePisCofins: 'nao-cumulativo',
        aliquotaPIS: 0, aliquotaCOFINS: '2.5'
    } });
    assert.equal(String(campo('aliquotaPIS').value), '0');
    assert.equal(campo('aliquotaCOFINS').value, '2.5');
    campo('materiaPrimaTable').querySelectorAll = () => [{ querySelector: campo }];
    campo('.qty-input').value = '1';
    campo('.unit-price-input').value = '100';
    app.updateMateriaisComCredito('materiaPrimaTable', 'totalMateriaPrima');
    assert.equal(campo('totalMateriaPrima').value, '97.50');
});

test('rateio de 0% não inclui o custo inteiro nem bloqueia o cálculo', () => {
    const { app, campo } = formulario();
    const linha = { querySelector: campo };
    campo('custosIndiretosTable').querySelectorAll = () => [linha];
    campo('select').value = 'fixo';
    campo('.custo-fixo-input').value = '1000';
    for (const percentual of [0, 50, 100]) {
        campo('.rateio-percent-input').value = String(percentual);
        app.updateCustosIndiretosTotalCorrigidoComBloqueio();
        assert.equal(app.window.totalCustosFixos, percentual * 10);
        assert.equal(app.window.rateioBloqueado, false);
    }
});

test('o memorial acompanha o preço do Simples e não sugere preço com markup inválido', () => {
    const { app, campo } = formulario();
    campo('regimeTributario').value = 'simples';
    campo('margemLucroMarkup').value = '14';
    app.updateResumoFinanceiro();
    app.updatePrecoSugeridoCorrigidoComIRPJCSLL();
    app.updateMemorialCalculationsCorrigidoFinal();
    assert.equal(campo('calcPrecoBase').textContent, '125.00');
    assert.equal(campo('calcMarkupValue').textContent, '1.2500');
    for (const margem of [94, 95]) {
        campo('margemLucroMarkup').value = String(margem);
        app.updatePrecoSugeridoCorrigidoComIRPJCSLL();
        app.updateMemorialCalculationsCorrigidoFinal();
        assert.equal(campo('calcMarkupValue').textContent, 'Inválido');
        assert.equal(campo('precoSugeridoDestaque').textContent, 'Indisponível');
        assert.equal(campo('calcPrecoBase').textContent, '—');
    }
});

test('a mão de obra é recalculada quando os encargos mudam para zero', () => {
    const { app, campo } = formulario();
    campo('.time-input').value = '60';
    campo('.unit-price-input').value = '100';
    campo('.qty-input').value = '1';
    for (const taxa of [80, 0]) {
        campo('encargosSociais').value = String(taxa);
        app.atualizarCalculoMaoObra({ querySelector: campo });
        assert.equal(campo('.total-price').value, (100 + taxa).toFixed(2));
    }
});

test('impostos e margem de 100% impedem o envio de um preço fictício', async () => {
    const { app, campo } = formulario();
    const avisos = [];
    let envios = 0;
    app.alert = texto => avisos.push(texto);
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../js/anvi-operations.js'), 'utf8'), app);
    campo('anviNumber').value = '01';
    campo('revisaoANVI').value = '00';
    campo('margemLucroMarkup').value = '90';
    campo('aliquotaICMS').value = '10';
    const operacoes = app.window.ViabixAnviOperations.mount({
        api: { saveAnvi() { envios++; } },
        getUsuarioAtual: () => ({ nivel: 'usuario' }),
        getMarkupInvalido: () => vm.runInContext('markupInvalido', app),
        capturarTodosDados() {
            app.updatePrecoSugeridoCorrigidoComIRPJCSLL();
            return {};
        }
    });
    assert.equal(await operacoes.salvarANVI(), false);
    assert.equal(envios, 0);
    assert.match(avisos[0], /100%/);
});

test('a ficha móvel mantém o resumo e não herda as observações da anterior', () => {
    const { app, campo } = formulario();
    campo('observacoesText').value = 'Ficha A';
    const financeiro = { custos: { custo_total_mensal: 1000 }, receitas: { lucro_liquido_mensal: -250 } };
    app.restaurarTodosDados({ financeiro });
    assert.equal(campo('observacoesText').value, '');
    assert.equal(app.capturarResumoFinanceiroPadronizado().custos.custo_total_mensal, 1000);
    assert.equal(app.capturarResumoFinanceiroPadronizado().receitas.lucro_liquido_mensal, -250);
    assert.equal(campo('avisoResumoManual').hidden, false);
    app.restaurarTodosDados({ tabelas: {}, observacoes: 'Ficha C' });
    assert.equal(campo('avisoResumoManual').hidden, true);
    assert.equal(campo('observacoesText').value, 'Ficha C');
});

test('uma nova revisão usa outro ID e só a edição reenvia a versão confirmada', async () => {
    const { app, campo } = formulario();
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../js/anvi-operations.js'), 'utf8'), app);
    const envios = [];
    const operacoes = app.window.ViabixAnviOperations.mount({
        api: {
            async saveAnvi(item) {
                envios.push(item);
                return { success: true, id: item.id, versao: (item.versao || 0) + 1 };
            },
            async listAnvis() { return { _ok: true, data: [] }; },
            async updateAnviLock() { return { success: true }; }
        },
        getUsuarioAtual: () => ({ nivel: 'usuario' }),
        capturarTodosDados: () => ({})
    });
    campo('anviNumber').value = 'A/1';
    campo('revisaoANVI').value = '00';
    assert.equal(await operacoes.salvarANVI(), true);
    assert.equal(await operacoes.salvarANVI(), true);
    campo('revisaoANVI').value = '01';
    assert.equal(await operacoes.salvarANVI(), true);
    assert.equal(envios[0].id, envios[1].id);
    assert.notEqual(envios[2].id, envios[1].id);
    assert.deepEqual(envios.map(item => item.versao), [undefined, 1, undefined]);
    assert.deepEqual(envios.map(item => item.operacao), ['criar', 'editar', 'criar']);
});
