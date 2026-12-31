"""Central de Controles. Somente com o servidor local e o banco de testes."""
from playwright.sync_api import sync_playwright, expect
from equipe_local import ROOT, TEAM, signup, member, login


def dashboard(browser, client, count, width=390):
    ctx = browser.new_context(viewport=dict(width=width, height=850))
    ctx.add_cookies([dict(name=c.name,value=c.value,url=ROOT) for c in client.cookies])
    ctx.route('**/*',lambda r:r.continue_() if r.request.url.startswith(ROOT) else r.abort())
    page = ctx.new_page()
    page.set_default_timeout(5000)
    page.goto(ROOT+'dashboard.html')
    expect(page.locator('#central')).to_be_visible()
    expect(page.locator('#central .central-item:visible')).to_have_count(count)
    expect(page.locator('#estado2fa')).to_contain_text('Ativar')
    assert page.locator('#central').evaluate('e=>e.scrollWidth<=e.clientWidth+1')
    if page.locator('[data-cookie-ack]').is_visible():
        page.click('[data-cookie-ack]')
    return page


def open_control(page,key):
    page.click(f'#central [data-painel="{key}"]')
    frame = page.frame_locator('#controlContent iframe')
    expect(frame.locator('section:visible')).to_have_count(1)
    expect(frame.locator('section:visible')).to_have_attribute('data-painel','relatorio' if key=='auditoria' else key)
    assert frame.locator('body').evaluate('e=>e.scrollWidth<=e.clientWidth+1')
    return frame


def close_control(page):
    page.click('#controlDialog button')
    expect(page.locator('#controlContent iframe')).to_have_count(0)
    assert page.url==ROOT+'dashboard.html'


def run():
    starter,_ = signup()
    pro,_ = signup('pro')
    ent,key = signup('enterprise')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox'])
        basic = dashboard(browser,starter,2)
        expect(basic.locator('#integrationsLink')).to_be_hidden()
        for role in ['visitante','usuario']:
            data = member(key+role,role)
            assert ent.post(ROOT+TEAM,json=data).json()['success']
            client,info = login(data['email'])
            assert info['success']
            user = dashboard(browser,client,1)
            expect(user.locator('#manageTeam')).to_be_hidden()
            assert client.get(ROOT+'api/integracoes.php').status_code==403
        page = dashboard(browser,pro,10)
        expect(page.locator('#central [data-enterprise]:visible')).to_have_count(0)
        f = open_control(page,'api')
        f.locator('#nome').fill('Central local')
        f.locator('#gerar button').click()
        expect(f.locator('#segredo')).to_be_visible()
        close_control(page)
        f = open_control(page,'api')
        expect(f.locator('#segredo')).to_be_hidden()
        page.once('dialog',lambda d:d.accept())
        f.locator('#chaves button').click()
        expect(f.locator('#chaves button')).to_have_count(0)
        close_control(page)
        page.goto(ROOT+'integracoes.html?painel=acesso')
        expect(page.locator('#aviso')).to_contain_text('não está disponível')
        expect(page.locator('#rede')).to_be_hidden()
        page = dashboard(browser,ent,12,1360)
        for width in (1360,390):
            page.set_viewport_size(dict(width=width,height=850))
            for item in ['api','integracoes','webhooks','relatorio','auditoria','conta','chat','chamados','areas','acesso']:
                f = open_control(page,item)
                if item=='auditoria':
                    expect(f.locator('#recurso')).to_have_value('auditoria')
                    expect(f.locator('#tabela table')).to_be_visible()
                if item=='integracoes':
                    expect(f.locator('#canais .linha')).to_have_count(6)
                close_control(page)
        browser.close()
        print('OK Central, três planos, três perfis, dez painéis, celular e computador')


if __name__=='__main__':
    run()
