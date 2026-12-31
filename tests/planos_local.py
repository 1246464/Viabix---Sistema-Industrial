"""Executar apenas com banco local descartável migrado e servidor local de equipe_local."""
from equipe_local import signup, session, member, login, ROOT, TEAM, PROJECT
import json

PANEL = ROOT+'api/integracoes.php'
API = ROOT+'api/v1/index.php'


def post(client, action, key='', value=''):
    return client.post(PANEL, json=dict(acao=action, id=key, valor=value))


def project(client, name):
    payload = dict(projectName=name, cliente='Teste', tasks={}, status='Pendente')
    result = client.post(ROOT+PROJECT, data=dict(action='saveProject',project=json.dumps(payload))).json()
    assert result['success'], result
    return result['insertId']


def check():
    starter, _ = signup()
    pro, name = signup('pro')
    ent, _ = signup('enterprise')
    assert starter.get(PANEL).status_code == 403
    assert post(starter,'gerar','anvis','teste').status_code == 403
    reader = member(name+'r')
    assert pro.post(ROOT+TEAM,json=reader).json()['success']
    client, result = login(reader['email'])
    assert result['success'] and client.get(PANEL).status_code == 403
    assert pro.post(PANEL,json=dict(acao='gerar',id='anvis',valor='CSRF'),headers={'X-CSRF-Token':'invalid'}).status_code == 403
    assert post(pro,'area','1','Teste').status_code == 403
    assert post(pro,'rede').status_code == 403
    assert post(ent,'rede','','192.0.2.1').status_code == 422
    assert post(ent,'rede','','127.0.0.1').json()['success']
    assert post(ent,'rede').json()['success']
    assert post(pro,'chamado','','Apoio técnico').json()['success']
    assert pro.get(PANEL).json()['chamados'][0]['assunto'] == 'Apoio técnico'
    assert not ent.get(PANEL).json()['chamados']
    project(pro, 'Pro Teste')
    pid = project(ent, 'Empresa Teste')
    assert post(ent,'area',pid,'Sul').json()['success']
    external = session()
    assert external.get(API).status_code == 401
    assert external.get(ROOT+'api/sso.php',headers={'Remote-User': name+'@example.test',
        'OIDC-CLAIM-iss':'https://id.example.test','OIDC-CLAIM-email-verified':'true'}).status_code == 403
    for admin in (pro,ent):
        for scope in ['projetos','anvis','auditoria','indicadores']:
            token = post(admin,'gerar',scope,'BI').json()['chave']
            info = admin.get(PANEL).json()
            assert token not in str(info)
            kid = info['chaves'][0]['id']
            other = pro if admin == ent else ent
            assert post(other,'revogar',kid).status_code == 404
            external.headers['Authorization'] = 'Bearer '+token
            assert external.get(API+'?recurso=outro').status_code == 403
            url = API+'?recurso='+scope
            response = external.get(url)
            assert response.status_code == 200, (scope,response.text[:200])
            rows = response.json()['data']
            if scope == 'projetos':
                assert len(rows) == 1 and rows[0]['nome'] == ('Pro Teste' if admin == pro else 'Empresa Teste')
                if admin == ent:
                    assert external.get(url+'&area=Sul').json()['data'][0]['area'] == 'Sul'
                    assert not external.get(url+'&area=Norte').json()['data']
                else:
                    assert external.get(url+'&area=Sul').status_code == 403
            if scope == 'auditoria':
                assert ('ip_address' in rows[0]) == (admin == ent)
                first = external.get(url+'&limit=1').json()
                assert first['next'] == 2
                second = external.get(url+'&limit=1&page=2&ate='+str(first['ate'])).json()
                assert second['data'][0]['id'] < first['data'][0]['id']
            assert external.get(url+'&limit=101').status_code == 422
            assert post(admin,'revogar',kid).json()['success']
            assert external.get(url).status_code == 401
    print('OK planos, permissões, isolamento, chaves, relatórios, áreas, suporte e rede')


if __name__ == '__main__':
    check()
