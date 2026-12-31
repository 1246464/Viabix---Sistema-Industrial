"""Uso com banco viabix_homolog e servidor local. Nenhum pedido sai para o fornecedor."""
from planos_local import signup, PANEL, project, post
import json, os, subprocess, time

php = os.environ.get('PHP_BIN','php')
address = 'http://127.0.0.1:7364/api/integracoes.php'
names = ['trello','asana','notion','clickup','todoist','jira']
cfg = dict(destino='AB123',key='abc123',token='fake_token',site='teste',email='teste@example.test')


def check():
    pro,_ = signup('pro')
    ent,_ = signup('enterprise')
    ids = [c.get(PANEL).json()['tenant'] for c in [pro,ent]]
    data = {i:dict(canais={n:cfg for n in names}) for i in ids}
    env = dict(os.environ,VIABIX_INTEGRACOES=json.dumps(data))
    server = subprocess.Popen([php,'-S','127.0.0.1:7364'],env=env,stderr=subprocess.DEVNULL)
    try:
        for _ in range(50):
            time.sleep(.05)
            if server.poll() is not None:
                raise RuntimeError('Servidor indisponível')
            try:
                pro.get(address,timeout=1)
                break
            except OSError:
                continue
        assert pro.post(address,json=dict(acao='conectar',id='jira')).status_code==403
        for client,channels in [(pro,names[:-1]),(ent,names)]:
            project(client,'Anterior')
            for channel in channels:
                res = client.post(address,json=dict(acao='conectar',id=channel))
                assert res.json()['success'],res.text[:100]
            panel = client.get(address)
            assert len(panel.json()['ativos'])==len(channels) and cfg['token'] not in panel.text
        project(pro,'Projeto Pro')
        project(ent,'Projeto Enterprise')
        result = subprocess.run([php,'tests/canais_mock.php',*ids],env=env,check=True,capture_output=True,text=True)
        assert 'OK seis' in result.stdout,result.stdout
        print(result.stdout)
        for client in [pro,ent]:
            for item in client.get(address).json()['ativos']:
                assert post(client,'desconectar',item['canal']).json()['success']
            assert not client.get(address).json()['ativos']
    finally:
        server.terminate()
        server.wait()


if __name__=='__main__':
    check()
