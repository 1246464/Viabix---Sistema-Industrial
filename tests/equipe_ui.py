"""Fluxo web local com Chromium, Playwright e a mesma base de equipe_local.py."""
from playwright.sync_api import sync_playwright, expect
from equipe_local import signup, ROOT, PASSWORD

admin, key = signup()
with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox'])
    ctx = browser.new_context(locale='pt-BR',viewport={'width': 390, 'height': 844})
    ctx.add_cookies([dict(name=c.name,value=c.value,url=ROOT) for c in admin.cookies])
    ctx.route('**/*', lambda route: route.continue_() if route.request.url.startswith(ROOT) else route.abort())
    ctx.route('**/jquery-3.6.0.min.js', lambda route: route.fulfill(
        path='/usr/share/javascript/jquery/jquery.min.js', content_type='application/javascript'))
    page = ctx.new_page()
    page.set_default_timeout(5500)
    errors = []
    page.on('pageerror',lambda exc: errors.append(str(exc)))
    page.goto(ROOT+'dashboard.html')
    page.click('#manageTeam')
    expect(page.locator('#teamQuota')).to_contain_text('1 de 3')
    for i in (1,2):
        page.click('#teamNew')
        page.fill('#teamForm [name=nome]', 'Usuário '+str(i))
        page.fill('#teamForm [name=email]', key+str(i)+'@example.test')
        page.fill('#teamForm [name=senha]', PASSWORD)
        page.click('#teamForm [type=submit]')
        expect(page.locator('#teamQuota')).to_contain_text(str(i+1)+' de 3')
    expect(page.locator('#teamNew')).to_be_disabled()
    assert page.locator('#team').evaluate('e=>e.scrollWidth<=e.clientWidth+1')
    page.on('dialog',lambda d:d.accept())
    page.locator('.team-person').filter(has_text='Usuário 2').get_by_text('Desativar').click()
    expect(page.locator('#teamNew')).to_be_enabled()
    page.click('#teamClose')
    ctx.clear_cookies()
    page.goto(ROOT+'login.html')
    page.wait_for_function('document.querySelector("#csrfToken").value.length > 0')
    page.fill('#login', key+'1@example.test')
    page.fill('#senha',PASSWORD)
    page.click('#btnLogin')
    page.wait_for_url('**/dashboard.html*')
    expect(page.locator('#userName')).to_contain_text('Usuário 1')
    expect(page.locator('#manageTeam')).to_be_hidden()
    expect(page.locator('#billingButton')).to_be_hidden()
    expect(page.locator('#adminButton')).to_be_hidden()
    page.goto(ROOT+'Controle_de_projetos/index.php')
    expect(page.locator('#addProjectBtn')).to_have_count(0)
    expect(page.locator('#saveProjectBtn')).to_have_count(0)
    assert not errors, errors
    print('OK: dashboard em tela estreita, cota, cadastro, login por e-mail e acesso de leitura.')
    browser.close()
