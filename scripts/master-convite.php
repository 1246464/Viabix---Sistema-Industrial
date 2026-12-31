<?php
// CLI do operador. Recebe apenas um resumo SHA-256 de um convite de alta entropia.
// Não substitui uma conta ou convite existente.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/../api/config.php';
$digest = trim(stream_get_contents(STDIN));
if (!preg_match('/^[a-f0-9]{64}$/D', $digest)) exit(2);
mfaKey();
$pdo->beginTransaction();
$stmt = $pdo->prepare('INSERT INTO plataforma_master (id,convite,expira) VALUES(1,?,?)
    ON DUPLICATE KEY UPDATE id=id');
$stmt->execute([$digest,time()+72*3600]);
$row = $pdo->query('SELECT convite,expira FROM plataforma_master WHERE id=1')->fetch();
if (!$row || !hash_equals($digest,(string)$row['convite']) || $row['expira'] <= time()) {
    $pdo->rollBack();
    fwrite(STDERR, "Já existe outro cadastro ou convite. Nenhuma alteração.\n");
    exit(3);
}
if ($stmt->rowCount() === 1) $pdo->exec("INSERT INTO plataforma_auditoria(evento) VALUES ('convite')");
$pdo->commit();
echo "Convite Master pendente de ativação.\n";
