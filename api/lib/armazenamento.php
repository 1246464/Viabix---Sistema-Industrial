<?php
if (!defined('VIABIX_APP')) exit;

function armazenamentoLimite(string $plan): int {
    return (['starter'=>5,'pro'=>50,'enterprise'=>500][$plan] ?? 5)*1000000000;
}

function armazenamentoTotal(string $tenant, bool $lock=false): int {
    global $pdo;
    $query = $pdo->prepare('SELECT COALESCE(SUM(bytes),0) FROM armazenamento_conta WHERE tenant_id=?'.($lock?' FOR UPDATE':''));
    $query->execute([$tenant]);
    return (int)$query->fetchColumn();
}

// Contabilizar no mesmo commit da gravação. Uma conta acima da cota ainda pode reduzir dados.
function armazenamentoAtualizar(string $tenant,string $table,string $id,bool $delete=false): void {
    global $pdo;
    if (!$tenant || !$pdo->inTransaction()) throw new LogicException('Gravação sem transação da conta');
    $column = match($table) {
        'anvis'=>'dados_financeiros',
        'projetos'=>'dados_financeiros_reais'
    };
    $args = [$tenant,$table,$id];
    $pdo->prepare('SELECT id FROM tenants WHERE id=? FOR UPDATE')->execute([$tenant]);
    if ($delete) {
        $pdo->prepare('DELETE FROM armazenamento_conta WHERE tenant_id=? AND tipo=? AND registro=?')->execute($args);
        return;
    }
    $get = $pdo->prepare("SELECT COALESCE(OCTET_LENGTH(dados),0)+COALESCE(OCTET_LENGTH($column),0)
        FROM $table WHERE tenant_id=? AND id=?");
    $get->execute([$tenant,$id]);
    $size = $get->fetchColumn();
    if ($size===false) throw new RuntimeException('Registro ausente na medição');
    $get = $pdo->prepare('SELECT bytes FROM armazenamento_conta WHERE tenant_id=? AND tipo=? AND registro=? FOR UPDATE');
    $get->execute($args);
    $previous = (int)$get->fetchColumn();
    $pdo->prepare('INSERT INTO armazenamento_conta VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE bytes=VALUES(bytes)')
        ->execute([...$args,$size]);
    if ($size>$previous && armazenamentoTotal($tenant,true)>armazenamentoLimite(viabixGetTenantContext($tenant)['plan_code'])) {
        $pdo->rollBack();
        http_response_code(413);
        exit(json_encode(['success'=>false,'message'=>'Limite de armazenamento atingido. Reduza os dados ou altere o plano.']));
    }
}
