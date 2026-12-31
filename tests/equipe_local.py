"""Executar apenas com servidor local e banco descartável de homologação."""
import json
import secrets
from concurrent.futures import ThreadPoolExecutor
import requests

ROOT = 'http://127.0.0.1:7356/'
TEAM = 'api/usuarios.php'
LEGACY = 'Controle_de_projetos/api_usuarios.php'
PROJECT = 'Controle_de_projetos/api_mysql.php'
PASSWORD = secrets.token_hex(15)


def session():
    client = requests.Session()
    client.trust_env = False
    token = client.get(ROOT + 'api/check_session.php').json()['csrf_token']
    client.headers['X-CSRF-Token'] = token
    return client


def signup(plan="starter"):
    client = session()
    key = 'm' + secrets.token_hex(7)
    data = dict(company_name=key, contact_name='Admin Teste', login=key,
                email=key+'@example.test', password=PASSWORD, plan_code=plan,
                _csrf_token=client.headers['X-CSRF-Token'])
    assert client.post(ROOT+'api/signup.php', json=data).json()['success']
    return client, key


def login(email):
    client = session()
    result = client.post(ROOT+'api/login.php', json=dict(login=email, senha=PASSWORD,
                         _csrf_token=client.headers['X-CSRF-Token'])).json()
    return client, result


def member(key, role='visitante'):
    return dict(nome='Teste', email=key+'@example.test', nivel=role, senha=PASSWORD)


def check():
    admin, key = signup()
    other, other_key = signup('pro')
    other_quota = other.get(ROOT + TEAM + '?equipe=1').json()['quota']
    assert other_quota['plan_code'] == 'pro' and other_quota['limit'] > 3
    team = lambda: admin.get(ROOT + TEAM + '?equipe=1').json()
    assert team()['quota']['used'] == 1 and team()['quota']['limit'] == 3
    assert admin.get(ROOT+'api/admin_saas.php?action=summary').status_code == 403
    assert admin.post(ROOT+TEAM, json=member(other_key)).status_code == 409
    assert admin.post(ROOT+TEAM, json=member(key+'bad','owner')).status_code == 422
    reader = member(key+'r')
    reader['tenant_id'] = other.get(ROOT+'api/check_session.php').json()['tenant']['id']
    reader['plan_code'] = 'pro'
    result = admin.post(ROOT+TEAM, json=reader)
    assert result.status_code == 200, result.text[:140]
    rid = result.json()['id']
    assert other.patch(ROOT+TEAM, json=dict(id=rid,ativo=0)).status_code == 404
    assert admin.patch(ROOT+TEAM, json=dict(id=team()['atual'],ativo=0)).status_code == 403
    r, login_result = login(reader['email'].upper())
    assert login_result['success'] and login_result['tenant']['nome'] == key
    assert login_result['subscription']['plano_codigo'] == 'starter'
    mobile = requests.Session()
    mobile.trust_env = False
    native_login = mobile.post(ROOT+'api/login.php', data=dict(email=reader['email'], password=PASSWORD)).json()
    assert native_login['user']['nivel'] == 'visitante'
    assert native_login['tenant']['id'] == login_result['tenant']['id']
    mobile.cookies.clear()
    mobile.headers['Authorization'] = 'Bearer ' + native_login['token']
    for client in (r, mobile):
        assert client.get(ROOT+TEAM).status_code == 403
        assert client.post(ROOT+PROJECT, data=dict(action='getProjects')).status_code == 200
        for act in ('saveProject','deleteProject','saveLeader','deleteLeader'):
            assert client.post(ROOT+PROJECT, data=dict(action=act, project='{}')).status_code == 403
        assert client.post(ROOT+'api/anvi.php', json={}).status_code == 403
        assert client.post(ROOT+'api/checkout_create.php', json={}).status_code == 403
    second, owner = login(key)
    assert owner['success']
    with requests.Session() as app:
        app.trust_env = False
        app.headers['Authorization'] = 'Bearer ' + owner['token']
        assert app.get(ROOT+TEAM+'?equipe=1').json()['quota']['used'] == 2
        assert app.put(ROOT+TEAM, json=dict(id=rid, nome='Ana', nivel='visitante')).status_code == 200
    assert admin.patch(ROOT+TEAM, json=dict(id=rid,ativo=0), headers={'X-CSRF-Token':None}).status_code == 403
    # Dois administradores em sessões diferentes tentam ocupar a última vaga.
    with ThreadPoolExecutor(2) as pool:
        native = pool.submit(admin.post, ROOT+TEAM, json=member(key+'x'))
        legacy = pool.submit(second.post, ROOT+LEGACY, data=dict(action='create',username=key+'y',**member(key+'y')))
        assert sorted([native.result().status_code, legacy.result().status_code]) == [200,403]
    assert team()['quota']['used'] == 3
    assert admin.patch(ROOT+TEAM, json=dict(id=rid,ativo=0)).status_code == 200
    assert not login(reader['email'])[1]['success']
    for client in (r,mobile):
        assert client.post(ROOT+PROJECT, data=dict(action='getProjects')).status_code == 401
    editor = member(key+'z','usuario')
    result = admin.post(ROOT+TEAM, json=editor)
    assert result.status_code == 200
    assert admin.patch(ROOT+TEAM, json=dict(id=rid,ativo=1)).status_code == 403
    eid = result.json()['id']
    ed, _ = login(editor['email'])
    item = json.dumps(dict(projectName='Piloto', cliente='Teste', tasks={}, status='Pendente'))
    project = ed.post(ROOT+PROJECT, data=dict(action='saveProject', project=item)).json()
    assert project['success']
    pid = project['insertId']
    assert other.post(ROOT+PROJECT, data=dict(action='getProject', projectId=pid)).status_code == 404
    assert ed.post(ROOT+PROJECT, data=dict(action='deleteProject', projectId=pid)).status_code == 403
    assert admin.put(ROOT+TEAM,json=dict(id=eid,nome='Teste',nivel='visitante')).status_code == 200
    assert ed.post(ROOT+PROJECT, data=dict(action='saveProject',project='{}')).status_code == 403
    assert admin.delete(ROOT+TEAM,json=dict(id=eid)).status_code == 200
    assert admin.patch(ROOT+TEAM,json=dict(id=rid,ativo=1)).status_code == 200
    session_reader, result = login(reader['email'])
    assert result['success']
    detail = session_reader.post(ROOT+PROJECT, data=dict(action='getProject', projectId=pid)).json()
    assert detail['data']['projectName'] == 'Piloto'
    assert team()['quota']['used'] == 3
    print('OK: e-mail, conta, plano, perfis, concorrência, sessões, JWT e reativação')


if __name__ == '__main__':
    check()
