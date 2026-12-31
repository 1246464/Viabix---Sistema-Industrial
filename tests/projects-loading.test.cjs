const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const pending = [];
let renders = 0;
let timer;
const context = {
    console: { log() {}, warn() {}, error() {} },
    document: { getElementById: () => null, addEventListener() {} },
    window: { location: { search: '' } }, projects: [{ id: 999 }], nextProjectId: 1,
    updateProjectsTable() { renders++; }, updateSummary() {},
    abrirProjetoInicialDaUrl() {},
    setTimeout(fn) { timer = fn; return 1; }, clearTimeout() {},
    URLSearchParams,
    $() { return { ajaxSend() { return this; }, ajaxComplete() { return this; } }; }
};
context.$.ajax = options => pending.push(options);
vm.createContext(context);
for (const file of ['projects-api.js', 'projects-control.js']) {
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../assets/js', file), 'utf8'), context);
}
context.autoUpdateTaskStatuses = () => {};
context.loadProjectsFromMySQL();
assert.equal(pending.length, 1);
assert.equal(pending[0].data.limit, 100);
pending.shift().success({ success: true, total_pages: 2, data: Array.from({ length: 100 }, (_, i) => ({ id: i + 1 })) });
assert.equal(context.projects[0].id, 999, 'Não publicar página parcial');
assert.equal(pending[0].data.page, 2);
pending.shift().success({ success: true, total_pages: 2, data: [{ id: 101, apqp: [] }] });
assert.equal(context.projects.length, 101, 'Carregar além do limite inicial');
assert.equal(renders, 1, 'Renderizar uma vez por carga completa');
assert.equal(context.nextProjectId, 102);
assert.equal(Array.isArray(context.projects[100].apqp), false);
context.loadProjectsFromMySQL();
pending.shift().success({ success: true, total_pages: 2, data: [{ id: 1 }] });
pending.shift().error({ status: 500 }, 'error', 'offline');
assert.equal(context.projects.length, 101, 'Preservar dados quando página seguinte falhar');
context.loadProjectsFromMySQL();
context.loadProjectsFromMySQL();
context.loadProjectsFromMySQL();
assert.equal(pending.length, 1, 'Não sobrepor cargas');
pending.shift().success({ success: true, total_pages: 1, data: [] });
assert.equal(pending.length, 1, 'Executar uma atualização pendente');
pending.shift().success({ success: true, total_pages: 1, data: [] });
assert.equal(pending.length, 0);
let projectLoads = 0;
let leaderLoads = 0;
context.loadProjectsFromMySQL = () => projectLoads++;
context.loadLeadersFromMySQL = () => leaderLoads++;
for (let i = 0; i < 100; i++) context.scheduleRealtimeRefresh(false);
context.scheduleRealtimeRefresh(true);
timer();
assert.equal(leaderLoads, 1, 'Agrupar eventos de líderes e projetos');
assert.equal(projectLoads, 0);
context.scheduleRealtimeRefresh(false);
timer();
assert.equal(projectLoads, 1);
console.log('OK: paginação, publicação atômica, falhas, concorrência e agrupamento SSE.');

context.setProjectSaveStatus = () => {};
const january = { competencia: '2026-01', custo_real: 900 };
const december = { competencia: '2025-12', custo_real: 1300 };
const history = { '2026-01': january, '2025-12': december };
const project = {
    id: 123, projectVersion: 3, realizado: december, historicoMensal: history,
    realizadoSemCompetencia: { custo_real: 600 }
};
context.saveProjectToMySQL(project);
const save = pending.shift();
assert.deepEqual(JSON.parse(save.data.project), { id: 123, projectVersion: 3, realizado: december });
save.success({ success: true, projectVersion: 4, realizado: january, historicoMensal: history,
    realizadoSemCompetencia: project.realizadoSemCompetencia });
assert.equal(project.realizado.competencia, '2026-01', 'Editar dezembro mantém janeiro como o mais recente');

const cost = { dataset: { real: 'custo_real' } };
const select = { replaceChildren() {}, add() {} };
const date = { dataset: {} };
const elements = { savedMonths: select, real_competencia: date, measurementHint: {} };
context.document.getElementById = id => elements[id];
context.document.querySelectorAll = () => [cost];
context.Option = class {};
context.confirm = () => false;
vm.runInContext(fs.readFileSync(path.join(__dirname, '../assets/js/projects-forms.js'), 'utf8'), context);
context.prepararHistoricoMensal(project);
assert.equal(date.value, '2026-01');
assert.equal(cost.value, 900);
select.value = '';
select.onchange();
assert.equal(cost.value, '', 'Novo mês começa sem os valores de janeiro');
select.value = 'legacy';
select.onchange();
assert.equal(cost.value, 600, 'Recuperar medição sem data');
date.value = '2025-11';
date.onchange();
date.value = '2025-10';
date.onchange();
assert.equal(date.dataset.assignLegacy, '1');
assert.equal(cost.value, 600);
cost.value = 500;
cost.oninput();
select.value = '2025-12';
select.onchange();
assert.equal(date.value, '2025-10', 'Cancelar troca mantém mês');
assert.equal(cost.value, 500, 'Cancelar troca mantém edição');
context.confirm = () => true;
select.value = '2025-12';
select.onchange();
assert.equal(cost.value, 1300);
assert.equal(date.dataset.assignLegacy, '0');
console.log('OK: seleção, valores sem data, alterações pendentes e envio de um único mês.');
