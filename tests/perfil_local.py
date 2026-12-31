"""Servidor local de equipe_local com sendmail_path capturando o último e-mail em PERFIL_EML."""
import os, re, requests
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
from equipe_local import ROOT, TEAM, PASSWORD, signup, member, login

url = ROOT+'api/perfil.php'


def last_token():
    return re.search(r'#confirmar=([0-9a-f]{64})', Path(os.environ['PERFIL_EML']).read_text()).group(1)


def payload(section, kind, **changes):
    keys=['nome','email'] if kind=='usuario' else ['nome_fantasia','razao_social','cnpj','telefone','metodo','email_financeiro']
    body={k:section[k] or '' for k in keys}
    body.update(changes)
    return dict(tipo=kind,versao=section['versao'],**body)


def run():
    admin,key=signup('enterprise')
    other,other_key=signup('starter')
    initial=admin.get(url).json()
    company=initial['empresa']
    billing=payload(company,'empresa',metodo='PIX',telefone='11988887777',cnpj='04.252.011/0001-10')
    assert admin.post(url,json=dict(billing,metodo='cash')).status_code==422
    assert admin.post(url,json=dict(billing,cnpj='11111111111111')).status_code==422
    assert admin.post(url,json=dict(billing,tenant_id='outro')).status_code==403
    assert requests.get(url).status_code==401
    for role in ('visitante','usuario'):
        user=member(key+role,role)
        uid=admin.post(ROOT+TEAM,json=user).json()['id']
        client,_=login(user['email'])
        d=client.get(url).json()
        assert d['empresa'] is None and d['usuario']['nivel']==role
        assert client.post(url,json=billing).status_code==403
        assert client.post(url,json=payload(d['usuario'],'usuario',nivel='admin')).status_code==403
        assert client.post(url,json=payload(d['usuario'],'usuario',nome='Nome editado')).ok
    new='novo'+user['email']
    assert admin.put(ROOT+TEAM,json=dict(id=uid,nome='Editado',email=new,nivel=role)).ok
    token=last_token()
    assert client.get(url).json()['usuario']['email']==user['email']
    assert requests.post(url,json=dict(confirmar=token)).ok
    assert requests.post(url,json=dict(confirmar=token)).status_code==410
    assert not login(user['email'])[1]['success'] and login(new)[1]['success']
    assert admin.post(url,json=dict(billing,email_financeiro='financeiro'+new)).ok
    token=last_token()
    current=admin.get(url).json()['empresa']
    assert current['metodo']=='PIX' and current['email_financeiro']==company['email_financeiro']
    assert admin.post(url,json=billing).status_code==409
    assert admin.post(url,json=dict(tipo='empresa',versao=current['versao'],cancelar=True)).ok
    assert requests.post(url,json=dict(confirmar=token)).status_code==410
    assert other.get(url).json()['empresa']['metodo']=='UNDEFINED'
    invoice=admin.post(ROOT+'api/checkout_create.php',json=dict(plan_code='enterprise',provider='manual',cycle='mensal'))
    assert invoice.ok and invoice.json()['invoice']['metodo_preferido']=='PIX',invoice.text[:180]
    personal=payload(initial['usuario'],'usuario',email=other_key+'@example.test',senha=PASSWORD)
    assert admin.post(url,json=personal).status_code==409
    assert admin.post(url,json=dict(personal,senha='errada')).status_code==403
    with sync_playwright() as pw:
        browser=pw.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox'])
        ctx=browser.new_context(viewport=dict(width=390,height=844))
        ctx.add_cookies([dict(name=c.name,value=c.value,url=ROOT) for c in admin.cookies])
        ctx.route('**/*',lambda r:r.continue_() if r.request.url.startswith(ROOT) else r.abort())
        page=ctx.new_page()
        page.set_default_timeout(4000)
        page.goto(ROOT+'perfil.html#cobranca')
        expect(page.locator('select')).to_have_value('PIX')
        assert page.evaluate('document.body.scrollWidth<=innerWidth')
        page.select_option('select','BOLETO')
        page.click('#empresa footer button')
        expect(page.locator('#notice')).to_contain_text('salvas')
        page.click('#personal')
        page.fill('[name=email]','novo'+initial['usuario']['email'])
        page.fill('[name=senha]',PASSWORD)
        page.click('#usuario footer button')
        expect(page.locator('#notice')).to_contain_text('Enviamos')
        assert admin.get(url).json()['usuario']['email']==initial['usuario']['email']
        page.goto(ROOT+'perfil.html#confirmar='+last_token())
        page.click('#confirm')
        expect(page.locator('#notice')).to_contain_text('confirmado')
        browser.close()
    assert admin.get(url).json()['usuario']['email']=='novo'+initial['usuario']['email']
    print('OK perfil, privacidade, equipe, cobrança, checkout local, confirmação, cancelamento, celular e conflito')


if __name__=='__main__':
    run()
