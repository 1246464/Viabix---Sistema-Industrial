"""Rodar na raiz do projeto com banco descartável viabix_homolog e servidor de equipe_local."""
import os
import subprocess
from equipe_local import ROOT, signup
from planos_local import PANEL
from central_ui import dashboard, open_control, sync_playwright


def fixture(code, tenant):
    subprocess.run([os.environ.get('PHP_BIN', 'php'), '-r', '''
        require "api/config.php";
        if ($pdo->query("SELECT DATABASE()")->fetchColumn() !== "viabix_homolog") exit(1);
        $id = $argv[1];
        $update = function ($fields) use ($pdo,$id) {
            $pdo->prepare("UPDATE subscriptions SET $fields WHERE tenant_id=?")->execute([$id]);
        };
    ''' + code, tenant], check=True)


def main():
    client, _ = signup('enterprise')
    session = lambda: client.get(ROOT+'api/check_session.php').json()
    tenant = session()['tenant']['id']

    def check(enabled):
        data = session()
        assert data['features']['api'] == enabled and bool(data['paineis']) == enabled
        result = client.get(PANEL)
        assert result.status_code == (200 if enabled else 403)
        if enabled:
            assert result.json()['paineis'] == data['paineis'] and len(data['paineis']) == 10

    check(True)
    fixture("""$s = viabixGetCurrentSubscriptionRecord($id);
        $s['id'] = '00000000-0000-0000-0000-000000000201';
        $s['tenant_id'] = '00000000-0000-0000-0000-000000000001';
        $s['status'] = 'ativa';
        $s['trial_iniciado_em'] = $s['inicio_vigencia'] = '2020-01-01 00:00:00';
        $s['trial_ate'] = '2020-01-15 00:00:00';
        $s['fim_vigencia'] = '2020-01-31 00:00:00';
        if (viabixFimEfetivo($s) !== null) exit(2);
        $s['tenant_id'] = $id;
        if (viabixFimEfetivo($s) === null) exit(3);""", tenant)
    fixture("""$update("trial_iniciado_em='2020-01-01',trial_ate='2020-01-15',fim_vigencia='2020-01-15'");""", tenant)
    check(False)
    fixture("""$pdo->prepare("UPDATE tenants SET status='ativo' WHERE id=?")->execute([$id]);
        $update("status='ativa'");""", tenant)
    check(True)
    assert client.get(ROOT+'api/subscription_current.php').json()['subscription']['ends_at'] is None
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox'])
        page = dashboard(browser, client, 12)
        open_control(page, 'api')
        page.context.close()
        fixture("""$update("cancelar_ao_final=1");""", tenant)
        check(False)
        page = dashboard(browser, client, 2)
        assert not page.locator('#integrationsLink').is_visible()
        browser.close()
    for fields, expected in [
        ("cancelar_ao_final=0,gateway_subscription_id='teste'", False),
        ("gateway_subscription_id=NULL,fim_vigencia='2020-01-31'", False),
        ("fim_vigencia=DATE_ADD(NOW(), INTERVAL 2 DAY)", True),
        ("fim_vigencia=NULL", True),
    ]:
        fixture(f'$update("{fields}");', tenant)
        check(expected)
    fixture("""$update("fim_vigencia=trial_ate");
        $pdo->prepare("INSERT INTO invoices(tenant_id,subscription_id,status,valor_total,valor_pago,vencimento_em)
            SELECT tenant_id,id,'paga',100,100,NOW() FROM subscriptions WHERE tenant_id=?")->execute([$id]);""", tenant)
    check(False)
    print('OK ativação manual, Central, API, teste vencido, cancelamento, gateway, contrato e fatura paga')


if __name__ == '__main__':
    main()
