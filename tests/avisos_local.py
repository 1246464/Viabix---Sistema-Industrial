"""Cobertura com usuários fictícios no banco isolado de master_local.py."""
from playwright.sync_api import expect
from equipe_local import ROOT, TEAM, login, member, signup
import time

box = ROOT+'api/avisos.php'
publish = ROOT+'api/master.php?op=panel&action=comunicados'


def ui(page, tenant):
    page.click('#comunicadosLink')
    expect(page.locator('#firebaseProject')).to_contain_text('desativado')
    page.select_option('[name=empresa]' , tenant)
    expect(page.locator('#person')).to_be_visible()
    page.fill('[name=titulo]', 'Nova funcionalidade')
    page.fill('[name=mensagem]', 'Confira <b>as novidades</b> no painel.')
    page.select_option('[name=prioridade]', '3')
    page.click('#review')
    expect(page.locator('#audience')).to_contain_text('1 destinatário')
    assert page.locator('#sample b').count()==0
    page.click('#publish')
    expect(page.locator('#status')).to_contain_text('publicado para 1')
    assert page.evaluate('document.body.scrollWidth <= innerWidth+1')
    page.goto(ROOT+'dashboard.html')
    if page.locator('[data-cookie-ack]').is_visible(): page.click('[data-cookie-ack]')
    expect(page.locator('#unread')).to_have_text('2')
    page.click('#bell')
    expect(page.locator('#newsItems h3').first).to_have_text('Nova funcionalidade')
    page.locator('#newsItems button').first.click()
    expect(page.locator('#unread')).to_have_text('1')
    page.click('#readAll')
    expect(page.locator('#unread')).to_be_hidden()
    page.click('#newsClose')
    page.goto(ROOT+'admin_saas.html?master=1')
    expect(page.locator('#logoutMaster')).to_be_visible()


def check(master,customer):
    a,key=signup('starter')
    tenant=a.get(ROOT+'api/check_session.php').json()['tenant']['id']
    reader=member(key+'r')
    uid=a.post(ROOT+TEAM,json=reader).json()['id']
    b,_=login(reader['email'])
    c,_=signup('pro')
    def inbox(client):
        return client.get(box).json()
    def ids(client):
        return [item['id'] for item in inbox(client)['itens']]
    assert not any(item['categoria']=='Equipe' for item in inbox(b)['itens'])
    assert any(item['categoria']=='Equipe' for item in inbox(a)['itens'])
    assert a.get(publish).status_code==401
    assert a.post(box,json=dict(acao='ler',id=1),headers={'X-CSRF-Token':'invalid'}).status_code==403
    assert b.post(box,json={'acao':'publicar'}).status_code==422
    base=dict(titulo='Aviso',mensagem='Conteúdo',categoria='Evento',prioridade=2,dias=2,evento=int(time.time())+3600)
    def post(**kwargs):
        return master.post(publish,json=kwargs)
    def send(**kwargs):
        data=dict(base,**kwargs)
        preview=post(acao='prever',**data).json()
        assert preview['success'],preview
        create=dict(acao='publicar',ticket=preview['ticket'],**data)
        assert post(**dict(create,titulo='Alterado')).status_code==409
        result=post(**create).json()
        assert result['success'] and result['total']==preview['total'],result
        assert post(**create).status_code==409
        return result['id']
    assert post(acao='prever',**dict(base,evento=None)).status_code==422
    assert post(acao='prever',empresa=tenant,usuario='inexistente',**base).status_code==422
    import requests, uuid, subprocess, json
    from equipe_local import PASSWORD
    from master_local import fixture, php
    fixture('DELETE FROM push_android')
    config=ROOT+'api/master.php?op=panel&action=firebase'
    assert b.get(config).status_code==401
    assert b.get(config+'&android=1').status_code==401
    assert master.get(config+'&android=1').status_code==404
    assert master.post(config,json=dict(android={'client':[]})).status_code==422
    assert master.get(config).json()['projeto'] is None
    push=ROOT+'api/push.php'
    mobile=requests.Session()
    mobile.trust_env=False
    jwt=mobile.post(ROOT+'api/login.php', data=dict(email=reader['email'],password=PASSWORD)).json()['token']
    mobile.cookies.clear()
    data=dict(dispositivo=str(uuid.uuid4()),token='x'*100,acao='ativar')
    assert mobile.post(push,json=data).status_code==401
    assert b.post(push,json=data).status_code==403
    mobile.headers['Authorization']='Bearer '+jwt
    assert mobile.post(push,json=dict(data,token='x')).status_code==422
    assert mobile.post(push,json=data).ok
    def batch(result='ok'):
        return json.loads(subprocess.check_output([php,'-r', """
            require "api/config.php"; require "api/lib/push.php";
            if($pdo->query("SELECT DATABASE()")->fetchColumn()!=="viabix_homolog") exit(1);
            $out=[]; pushBatch(function($m) use (&$out,$argv){$out[]=$m;return $argv[1];});
            echo json_encode($out);""",result]))
    assert not batch()
    direct=send(empresa=tenant,usuario=uid)
    data['token']='y'*100
    assert mobile.post(push,json=data).ok
    delivered=batch('repetir')
    assert len(delivered)==1 and delivered[0]['data']=={'aviso':str(direct)}
    assert delivered[0]['token']==data['token'] and delivered[0]['android']['priority']=='NORMAL'
    assert not batch()
    fixture('UPDATE push_recibos SET proxima=1')
    assert batch()==delivered and not batch()
    assert direct in ids(b) and direct not in ids(a) and direct not in ids(c)
    company=send(empresa=tenant)
    assert company in ids(a) and company in ids(b) and company not in ids(c)
    group=send(perfil='admin',plano='starter')
    assert group in ids(a) and group not in ids(b) and group not in ids(c)
    everyone=send(prioridade=3)
    assert all(everyone in ids(client) for client in (a,b,c,customer))
    assert a.post(box,json=dict(acao='ler',id=direct)).ok
    assert b.post(box,json=dict(acao='ler',id=everyone)).ok
    assert b.post(box,json=dict(acao='ler',id=everyone)).ok
    rows={x['id']:x for x in master.get(publish).json()['itens']}
    assert rows[everyone]['leituras']==1 and rows[direct]['leituras']==0
    assert a.put(ROOT+TEAM,json=dict(id=uid,nivel='admin',nome='Teste',email=reader['email'])).ok
    privileged=send(empresa=tenant,perfil='admin')
    assert privileged in ids(b)
    assert a.put(ROOT+TEAM,json=dict(id=uid,nivel='visitante',nome='Teste',email=reader['email'])).ok
    assert privileged not in ids(b)
    assert post(acao='retirar',id=everyone).ok
    assert all(everyone not in ids(client) for client in (a,b,c,customer))
    from master_local import fixture
    fixture('UPDATE avisos SET expira=1 WHERE id='+str(int(company)))
    assert company not in ids(a)
    security=batch()
    assert len(security)==2 and all(int(m["data"]["aviso"]) not in (company,everyone,privileged) for m in security)
    urgent=send(empresa=tenant,usuario=uid,prioridade=3)
    assert [row["id"] for row in mobile.get(box+"?depois="+str(urgent-1)).json()["itens"]]==[urgent]
    assert not mobile.get(box+"?depois="+str(urgent)).json()["itens"]
    assert batch()[0]['android']['priority']=='HIGH'
    url=box+'?pendentes=1&aviso='+str(urgent)
    assert not a.get(url).json()['itens'] and len(mobile.get(url).json()['itens'])==1
    assert b.post(box,json=dict(acao='ler',id=urgent)).ok and not mobile.get(url).json()['itens']
    assert mobile.post(push,json=dict(data,acao='remover')).ok
    send(empresa=tenant,usuario=uid)
    assert not batch()
    print('OK push JWT, rotação, prioridade, isolamento, leitura, repetição e logout')
    print('OK escopos, prévia, duplicação, prioridades, leitura individual, expiração e retirada')
