<?php
if (!defined('VIABIX_APP')) exit;

// Cada destinatário pertence à empresa de origem mesmo se o usuário mudar de conta.
function avisoAutomatico(string $tenant, ?string $usuario, string $tipo, string $titulo, string $texto, int $prioridade=1): void {
    global $pdo;
    $local=!$pdo->inTransaction();
    try {
        if ($local) $pdo->beginTransaction();
        mfaQuery("INSERT INTO avisos(origem,titulo,mensagem,categoria,prioridade,publico,perfil,criado,expira)
            VALUES ('sistema',?,?,?,?,?,?,?,?)",[$titulo,$texto,$tipo,$prioridade,$usuario===null?'Administração':'Pessoal',
            $usuario===null?'admin':'',time(),time()+90*86400]);
        $id=$pdo->lastInsertId();
        if ($usuario!==null) {
            mfaQuery('INSERT INTO avisos_entregas(aviso_id,tenant_id,usuario_id) VALUES(?,?,?)',[$id,$tenant,$usuario]);
        } else {
            $admins=mfaQuery('SELECT id,nivel FROM usuarios WHERE tenant_id=? AND ativo=1',[$tenant])->fetchAll(PDO::FETCH_ASSOC);
            foreach ($admins as $a) if (viabixNormalizeUserLevel($a['nivel'])==='admin') {
                mfaQuery('INSERT INTO avisos_entregas(aviso_id,tenant_id,usuario_id) VALUES(?,?,?)',[$id,$tenant,$a['id']]);
            }
        }
        if ($local) $pdo->commit();
    } catch (Throwable $e) {
        if ($local && $pdo->inTransaction()) $pdo->rollBack();
        if (!$local && !$pdo->inTransaction()) throw $e;
        error_log('Falha no aviso automático de '.$tipo.' ('.$e->getCode().')');
    }
}
