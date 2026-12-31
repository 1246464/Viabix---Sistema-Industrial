const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function load(script, env = {}) {
    const context = vm.createContext(env);
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../assets/js', script), 'utf8'), context);
    return context;
}

test('projetos sem etapas ficam pendentes e respeitam o status manual', () => {
    const app = load('projects-core.js');
    assert.equal(app.calculateProjectStatus({ tasks: {} }), 'Pendente');
    assert.equal(app.calculateProjectStatus({ manualStatus: 'Cancelado' }), 'Cancelado');
    assert.equal(app.calculateProjectStatus({ tasks: { kom: { executed: '2026-01-01' } } }), 'Concluído');
});

test('trial pode contratar o plano atual e atualização manual ignora cache', async () => {
    const fields = {};
    const getElementById = id => fields[id] ??= {
        style: {}, removeAttribute() {}, classList: { remove() {}, add() {} }
    };
    const steps = [1,2,3,4].map(getElementById);
    const calls = [];
    let status = 'trial';
    const app = load('billing.js', {
        document: { getElementById, addEventListener() {}, querySelectorAll: () => steps },
        ViabixApiCore: {
            async getSubscriptionCurrent({ force }) {
                calls.push(force);
                return { _ok: true, success: true, subscription: { status, plan: { code: 'starter' } },
                    billing_providers: { default: 'manual', asaas: { enabled: true } } };
            },
            async getBillingInvoices(limit, { force }) {
                calls.push(force);
                return { _ok: true, success: true, invoices: [] };
            }
        }
    });
    await app.loadAll(true);
    assert.deepEqual(calls, [true,true]);
    assert.equal(app.getPreferredProvider(), 'manual');
    assert.doesNotMatch(fields.planGrid.innerHTML, /disabled/);
    status = 'ativa';
    await app.loadSubscription();
    assert.match(fields.planGrid.innerHTML, /disabled[^>]+>Plano atual/);
});
