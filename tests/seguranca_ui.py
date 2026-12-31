"""Teste de navegador somente em homologação local."""
from equipe_local import signup, ROOT, PASSWORD
from mfa_local import otp
from playwright.sync_api import sync_playwright


def check():
    admin,key = signup('enterprise')
    with sync_playwright() as p:
        browser = p.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox'])
        ctx = browser.new_context(viewport={'width':390,'height':780})
        ctx.add_cookies([dict(name=c.name,value=c.value,url=ROOT) for c in admin.cookies])
        ctx.route('**/*',lambda r:r.continue_() if r.request.url.startswith(ROOT) else r.abort())
        page = ctx.new_page()
        page.set_default_timeout(5500)
        page.goto(ROOT+'dashboard.html')
        page.click('a[href="seguranca.html"]')
        page.fill('#senha',PASSWORD)
        page.click('form button')
        page.wait_for_selector('#segredo')
        page.fill('#codigo',otp(page.inner_text('#segredo'),-1))
        page.click('form button')
        page.wait_for_selector('pre')
        codes = page.inner_text('pre').splitlines()
        assert len(codes)==8
        ctx.clear_cookies()
        page.goto(ROOT+'login.html')
        if page.locator("[data-cookie-ack]").is_visible(): page.click("[data-cookie-ack]")
        page.fill('#login',key+'@example.test')
        page.fill('#senha',PASSWORD)
        page.wait_for_function("document.getElementById('csrfToken').value.length>0")
        page.click('#btnLogin')
        page.fill('#codigo',codes[0])
        page.click('#btnLogin')
        page.wait_for_url('**/dashboard.html')
        page.click('#integrationsLink')
        page.wait_for_selector('#canais .linha')
        assert page.locator('#canais .linha').count()==6
        page.fill('#mensagem','Teste local')
        page.click('#chat button')
        page.wait_for_selector('#conversa p')
        page.click('#onboarding')
        page.wait_for_selector('#chamados .linha')
        assert page.evaluate('document.body.scrollWidth')<=390
        browser.close()
        print('OK configuração, login web, recuperação, canais, chat e implantação')


if __name__=='__main__':
    check()
