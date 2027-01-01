"""Exclusivo para o banco descartável viabix_homolog e servidor local."""
import os, subprocess, hashlib, secrets
from playwright.sync_api import sync_playwright, expect
from equipe_local import signup, ROOT, session
from mfa_local import otp

php = os.environ.get('PHP_BIN','php')
api = ROOT+'api/master.php'
panel = api+'?op=panel&action='


def fixture(sql):
    subprocess.run([php,'-r','''require "api/config.php";
        if($pdo->query("SELECT DATABASE()")->fetchColumn()!=="viabix_homolog") exit(1);
        $pdo->exec($argv[1]);''',sql],check=True)


def run():
    fixture('DELETE FROM plataforma_master')
    customer, name = signup('enterprise')
    before = customer.get(ROOT+'api/check_session.php').json()
    email, invite, password = name+'@example.test',secrets.token_hex(32),secrets.token_hex(18)
    digest = hashlib.sha256((email+'\n'+invite).encode()).hexdigest()
    provision = lambda: subprocess.run([php,'scripts/master-convite.php'],input=digest,text=True)
    provision().check_returncode()
    assert customer.get(panel+'overview').status_code==401
    assert customer.get(ROOT+'api/admin_saas.php?action=overview').status_code==403
    assert customer.post(api+'?op=prepare',json=dict(email=email,convite=invite)).status_code==403
    with sync_playwright() as pw:
        browser=pw.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox'])
        ctx=browser.new_context(viewport=dict(width=390,height=844))
        ctx.route('**/*',lambda r:r.continue_() if r.request.url.startswith(ROOT) else r.abort())
        ctx.add_cookies([dict(name=c.name,value=c.value,url=ROOT) for c in customer.cookies])
        page=ctx.new_page()
        page.set_default_timeout(6000)
        page.on('pageerror',lambda error: print(str(error)[:120]))
        page.on('response',lambda r: print(r.status,r.url.split('action=')[-1][:22]) if r.status>=400 else None)
        page.goto(ROOT+'master.html')
        page.click('#mode')
        page.fill('#email',email)
        page.fill('#invite',invite)
        page.click('#submit')
        expect(page.locator('#secret')).to_be_visible()
        key=page.locator('#secret').text_content()
        code=otp(key,-1)
        page.fill('#password',password)
        page.fill('#otp',code)
        page.click('#submit')
        expect(page.locator('#logoutMaster')).to_be_visible()
        page.fill('#searchInput',name)
        page.locator('[data-op=detail]').first.click()
        expect(page.locator('#planSelect')).to_be_visible()
        assert ctx.request.get(panel+'overview').ok
        assert ctx.request.post(panel+'update_status',data={}).status==403
        after=ctx.request.get(ROOT+'api/check_session.php').json()
        for state in (before,after): state['user'].pop('ultimo_acesso',None)
        for k in ('user','tenant','subscription','features'):
            assert before[k]==after[k],(k,[v for v in before[k] if before[k][v]!=after[k][v]])
        import avisos_local
        avisos_local.ui(page,before['tenant']['id'])
        page.click('#logoutMaster')
        page.wait_for_url('**/master.html')
        assert ctx.request.get(panel+'overview').status==401
        browser.close()
    assert provision().returncode==3
    master=session()
    def submit(action,**params):
        master.headers['X-CSRF-Token']=master.get(api).json()['csrf_token']
        return master.post(api+'?op='+action,json=dict(email=email,**params))
    assert submit('prepare',convite=invite).status_code==403
    assert submit('login',senha=password,codigo=code).status_code==403
    assert submit('login',senha=password,codigo=otp(key)).ok
    assert not master.get(ROOT+'api/check_session.php').json()['logado']
    other,_=signup('starter')
    target=other.get(ROOT+'api/check_session.php').json()['tenant']['id']
    master.headers['X-CSRF-Token']=master.get(api).json()['csrf_token']
    assert master.get(panel+'remetente').ok
    assert master.post(panel+'remetente',json=dict(remetente=email,chave='invalida')).status_code==422
    assert customer.get(panel+'remetente').status_code==401
    from perfil_local import payload
    profile=panel+'perfil&empresa='+target
    company=master.get(profile).json()['empresa']
    assert master.post(profile,json=payload(company,'empresa',nome_fantasia='Empresa corrigida')).ok
    assert other.get(ROOT+'api/check_session.php').json()['tenant']['nome']=='Empresa corrigida'
    uid=other.get(ROOT+'api/check_session.php').json()['user']['id']
    person=profile+'&usuario='+str(uid)
    user=master.get(person).json()['usuario']
    assert master.post(person,json=payload(user,'usuario',nome='Nome corrigido')).ok
    assert other.get(ROOT+'api/check_session.php').json()['user']['nome']=='Nome corrigido'
    assert master.get(panel+'perfil&empresa='+before['tenant']['id']+'&usuario='+str(uid)).status_code==404
    r=master.post(panel+'update_status',json=dict(tenant_id=target,tenant_status='ativo',subscription_status='ativa'))
    assert r.ok and r.json()['success'],r.status_code
    assert other.get(ROOT+'api/check_session.php').json()['subscription']['status']=='ativa'
    assert customer.get(ROOT+'api/check_session.php').json()['subscription']==before['subscription']
    avisos_local.check(master,customer)
    fixture('UPDATE plataforma_master SET ativo=0')
    assert master.get(panel+'overview').status_code==401
    print('OK convite, ativação, 2FA, sessão isolada, CSRF, painel, gestão, logout e revogação')


if __name__=='__main__':
    run()
