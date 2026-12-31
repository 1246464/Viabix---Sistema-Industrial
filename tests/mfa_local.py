"""Servidor e banco locais descartáveis de equipe_local, com VIABIX_MFA_KEY de teste."""
import base64, hmac, time
from equipe_local import signup, session, login, PASSWORD, ROOT


def otp(key, delta=0):
    step = int(time.time())//30 + delta
    digest = hmac.digest(base64.b32decode(key),step.to_bytes(8,'big'),'sha1')
    i = digest[-1] & 15
    return f'{(int.from_bytes(digest[i:i+4],"big") & 0x7fffffff) % 1000000:06}'


def check():
    url = ROOT+'api/seguranca.php'
    admin,name = signup('pro')
    email = name+'@example.test'
    old, data = login(email)
    bearer = session()
    bearer.headers['Authorization'] = 'Bearer '+data['token']

    def change(action,code=''):
        return admin.post(url,json=dict(acao=action,senha=PASSWORD,codigo=code)).json()

    def mobile(code):
        return session().post(ROOT+'api/login.php',data=dict(email=email,password=PASSWORD,codigo=code)).json()

    secret = change('iniciar')['segredo']
    assert not change('confirmar','000')['success']
    used = otp(secret,-1)
    codes = change('confirmar',used)['codigos']
    assert len(set(codes)) == 8
    assert old.get(url).status_code == bearer.get(url).status_code == 401
    assert admin.get(url).json()['ativo']
    missing = login(email)[1]
    assert missing['requires_2fa'] and 'token' not in missing
    assert not mobile(used)['success']
    now = otp(secret)
    result = mobile(now)
    assert result['success']
    bearer.headers['Authorization'] = 'Bearer '+result['token']
    assert bearer.get(url).json()['ativo']
    assert not mobile(now)['success']
    assert mobile(codes[0])['success'] and not mobile(codes[0])['success']
    assert admin.get(url).json()['restantes']==7
    assert change('desativar',codes[1])['success']
    assert bearer.get(url).status_code==401
    assert login(email)[1]['success']
    print('OK 2FA, sessão, JWT, Android HTTP, TOTP, recuperação e desativação')


if __name__ == '__main__':
    check()
