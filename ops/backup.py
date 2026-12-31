"""Cópia operacional da instância dedicada ao Via Bix. Executar fora da raiz web."""
import argparse
import fcntl
import os
from pathlib import Path
import re
import subprocess as sp
import tempfile
import time
from datetime import datetime, timezone

os.umask(0o077)
ROOT = Path(os.environ['VB_BACKUP_DIR']).resolve()
APP = Path(__file__).resolve().parents[1]
DB = os.environ['VB_DATABASE']
if not re.fullmatch('[a-zA-Z0-9_]+', DB) or ROOT.is_relative_to(APP) or ROOT.stat().st_mode & 0o077:
    raise SystemExit('Confira banco e diretório privado externo com modo 0700.')
CNF = '--defaults-file=' + os.environ['VB_DB_CNF']
KEY = os.environ['VB_RECIPIENT']
if not re.fullmatch('[0-9a-fA-F]{40,64}', KEY):
    raise SystemExit('Informe a impressão digital completa da chave GPG.')
GPG = ['gpg','--batch','--no-tty']
NAME = r'[a-zA-Z0-9_.-]+\.[0-9]{6,}'


def save(target, writer):
    """Nunca publicar arquivos parciais."""
    with tempfile.NamedTemporaryFile(dir=ROOT,delete=False) as out:
        tmp = Path(out.name)
        try:
            writer(out)
            out.flush()
            os.fsync(out.fileno())
            os.link(tmp,target)
        finally:
            tmp.unlink(missing_ok=True)


def encrypt(out, source):
    sp.run(GPG+['--trust-model','always','-r',KEY,'--encrypt'],stdin=source,stdout=out,check=True)


def full():
    name = datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%SZ') + '.sql.gpg'

    def dump(out):
        args = ['mariadb-dump',CNF,'--single-transaction','--quick','--hex-blob','--routines',
                '--events','--triggers','--master-data=2',DB]
        with sp.Popen(args,stdout=sp.PIPE) as proc:
            with proc.stdout:
                encrypt(out,proc.stdout)
            if proc.wait():
                raise RuntimeError('Falha na cópia SQL')
    save(ROOT/name,dump)
    print(name,flush=True)


def segments(name):
    pos = 0
    for item in sorted(ROOT.glob(name+'.*.part.gpg')):
        start,end = map(int,item.name[len(name)+1:].split('.')[:2])
        if start != pos or end <= start:
            raise RuntimeError('Sequência incompleta em '+name)
        yield item,end
        pos = end


def archive(progress):
    def sql(query):
        return sp.check_output(['mariadb',CNF,'-BN','-e',query],text=True).strip()
    base = Path(sql('SELECT @@log_bin_basename'))
    if not base.is_absolute() or sql('SELECT @@binlog_format') != 'ROW':
        raise RuntimeError('Ative binlog ROW na instância dedicada.')
    logs = sql('SHOW BINARY LOGS').splitlines()
    if not logs:
        raise RuntimeError('Nenhum binlog disponível.')
    # Uma linha por binlog. O cursor em memória evita reexaminar todo o arquivo a cada ciclo.
    for row in logs:
        name,length,*_ = row.split()
        if not re.fullmatch(NAME,name) or not name.startswith(base.name+'.'):
            raise RuntimeError('Nome de binlog inesperado')
        if name not in progress:
            progress[name] = max((end for _,end in segments(name)),default=0)
        pos = progress[name]
        if pos > int(length):
            raise RuntimeError('Binlog reiniciado ou truncado')
        if pos == int(length):
            continue
        with (base.parent/name).open('rb') as src:
            src.seek(pos)
            while pos < int(length):
                chunk = src.read(min(int(length)-pos,8*1024*1024))
                if not chunk:
                    raise RuntimeError('Binlog incompleto')
                end = pos+len(chunk)
                def write(out):
                    sp.run(GPG+['--trust-model','always','-r',KEY,'--encrypt'],input=chunk,stdout=out,check=True)
                save(ROOT/f'{name}.{pos:016d}.{end:016d}.part.gpg',write)
                progress[name] = pos = end


def extract(snapshot, destination, base_only=False):
    if not re.fullmatch(r'\d{8}T\d{6}Z\.sql\.gpg',snapshot):
        raise ValueError('Cópia inválida')
    destination.mkdir(mode=0o700)
    sql = destination/'base.sql'
    with sql.open('xb') as out:
        sp.run(GPG+['--decrypt',ROOT/snapshot],stdout=out,check=True)
    if base_only:
        print(sql)
        return
    with sql.open('rb') as stream:
        header = stream.read(65536).decode(errors='replace')
    match = re.search("MASTER_LOG_FILE='("+NAME+")', MASTER_LOG_POS=([0-9]+)",header)
    if not match:
        raise RuntimeError('Sem coordenada para recuperação')
    first,offset = match.groups()
    prefix,index = first.rsplit('.',1)
    expected = int(index)
    names = sorted({p.name.rsplit('.',4)[0] for p in ROOT.glob(prefix+'.*.part.gpg')})
    for name in names:
        if name < first:
            continue
        if not re.fullmatch(NAME,name) or int(name.split('.')[-1]) != expected:
            raise RuntimeError('Falta um binlog')
        with (destination/name).open('xb') as out:
            for item,end in segments(name):
                sp.run(GPG+['--decrypt',item],stdout=out,check=True)
                if out.tell()!=end:
                    raise RuntimeError('Tamanho incorreto')
            if name==first and out.tell()<int(offset):
                raise RuntimeError('Posição indisponível')
        expected += 1
    if not (destination/first).exists():
        raise RuntimeError('Binlog inicial ausente. Apenas base.sql disponível.')
    print(first,offset)


if __name__=='__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('mode',choices=['full','archive','continuous','extract'])
    parser.add_argument('--snapshot')
    parser.add_argument('--dest',type=Path)
    parser.add_argument('--base-only',action='store_true')
    args = parser.parse_args()
    if args.mode=='extract':
        extract(args.snapshot,args.dest,args.base_only)
    else:
        lock = (ROOT/('.full.lock' if args.mode=='full' else '.archive.lock')).open('a')
        fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        if args.mode=='full':
            full()
        else:
            progress = {}
            while True:
                archive(progress)
                if args.mode=='archive':
                    break
                time.sleep(10)
