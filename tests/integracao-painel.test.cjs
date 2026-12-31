const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function load(file) {
    const fields = {};
    const input = id => fields[id] ??= {
        dataset: {}, value: '', innerHTML: '', textContent: '', appendChild() {}, addEventListener() {}
    };
    const context = vm.createContext({
        document: { getElementById: input, createElement: () => ({}), addEventListener() {} },
        window: {}
    });
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../assets/js/', file), 'utf8'), context);
    return {context, input};
}

test('a carteira vazia não recebe exemplos e as médias preservam o zero', () => {
    const {context, input} = load('dashboard-viabilidade.js');
    context.renderizarPortfolio([]);
    assert.equal(input('portfolioTotal').textContent, '0');
    context.renderizarPortfolio([{id:'A_00', numero:'A',score:0, projetos:1, eficiencia:0}]);
    assert.equal(input('portfolioTotal').textContent, '1');
    assert.equal(input('portfolioProjects').textContent, '1');
    assert.equal(context.media([{v:null},{v:0},{v:40}], 'v'), 20);
    assert.doesNotMatch(input('anviRadarList').innerHTML, /DEMO/);
    assert.match(input('anviRadarList').innerHTML, /data-id="A_00"/);
});

test('a comparação discrimina falta de informação e desvio de custo', () => {
    const {context, input} = load('dashboard-viabilidade.js');
    context.renderizarComparacao({indicadores:{
        custo:{indicador:'Custo mensal', unidade:'R$',previsto:1000,realizado:1400,diferenca:400,desvio_pct:40},
        volume:{indicador:'Produção mensal', unidade:'peças',previsto:100,realizado:null}
    }});
    const html = input('projectComparison').innerHTML;
    assert.match(html, /40,0%/);
    assert.match(html, /1\.400,00/);
    assert.match(html, /Sem dados/);
});

test('duas revisões do mesmo número conservam IDs distintos ao editar o projeto', () => {
    const {context, input} = load('projects-forms.js');
    context.renderProjectAnviSuggestions(['00','01'].map(rev => ({
        numero:'A', revisao:rev, nome:'A Rev. '+rev, id:'A_'+rev
    })));
    for (const rev of ['01','00']) {
        input('anviNumber').value = 'A Rev. '+rev;
        context.syncSelectedProjectAnvi();
        assert.equal(input('anviId').value, 'A_'+rev);
    }
    input('anviNumber').value = '';
    context.syncSelectedProjectAnvi();
    assert.equal(input('anviId').value, '');
});
