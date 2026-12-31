"""Banco descartável viabix_homolog. Não executar em dados reais."""
import os, subprocess, json
from planos_local import ROOT, signup, project, PANEL, PROJECT, post

php = os.environ.get('PHP_BIN','php')


def check():
    client,_ = signup('pro')
    before = client.get(PANEL).json()
    tenant = before['tenant']
    project(client,'Teste cota')
    current = client.get(PANEL).json()
    assert current['uso'] > before['uso'] and current['limite']==50000000000
    inject = """require 'api/config.php';
    if ($pdo->query('SELECT DATABASE()')->fetchColumn()!=='viabix_homolog') exit(1);
    $pdo->prepare("INSERT INTO armazenamento_conta VALUES (?,'teste','cota',50000000000)")->execute([$argv[1]]);"""
    subprocess.run([php,'-r',inject,tenant],check=True)
    response = client.post(ROOT+PROJECT,data=dict(action='saveProject',project=json.dumps(dict(
        projectName='Sem espaço',cliente='Teste',tasks={},status='Pendente'))))
    assert response.status_code==413,response.text[:180]
    assert len(client.get(PANEL+'?recurso=projetos').json()['data'])==1
    assert post(client,'mensagem','','Preciso de ajuda').json()['success']
    subprocess.run([php,'scripts/atendimento.php','responder',tenant],input=b'Resposta teste',check=True)
    assert client.get(PANEL+'?chat=1').json()['mensagens'][-1]['mensagem']=='Resposta teste'
    other,_ = signup('enterprise')
    assert not other.get(PANEL+'?chat=1').json()['mensagens']
    assert other.get(PANEL).json()['limite']==500000000000
    print('OK limite, reversão, chat e isolamento')


if __name__=='__main__':
    check()
