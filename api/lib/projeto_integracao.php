<?php
require_once __DIR__ . '/projeto_metricas.php';

final class ProjetoInvalido extends RuntimeException {}

const PROJETO_MEDICOES = ['custo_real','volume_real','receita_real','lucro_liquido_real','investimento_real'];

function projetoCompetencia($month): bool
{
    return is_string($month) && preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[012])$/D', $month) === 1;
}

function projetoTemMedicao(array $actual): bool
{
    foreach (PROJETO_MEDICOES as $field) {
        if (projetoNumero($actual[$field] ?? null) !== null) return true;
    }
    return false;
}

// O histórico fica em projetos.dados. O campo realizado continua sendo a última
// competência cronológica, inclusive para leitores que só conhecem uma medição.
function projetoDados(array $row): array
{
    $data = json_decode($row['dados'] ?? '', true) ?: [];
    $history = $data['historicoMensal'] ?? [];
    $real = json_decode($row['dados_financeiros_reais'] ?? '', true);
    // Importar a medição anterior sem executar uma migração destrutiva.
    foreach ([$data['realizado'] ?? null, $real] as $entry) {
        if (!is_array($entry) || !projetoTemMedicao($entry)) continue;
        $month = $entry['competencia'] ?? null;
        if (projetoCompetencia($month)) {
            $history[$month] = $entry;
        } else {
            $data['realizadoSemCompetencia'] = $entry;
        }
    }
    ksort($history, SORT_STRING);
    $data['historicoMensal'] = $history;
    $data['realizado'] = $history ? end($history) : ($data['realizadoSemCompetencia'] ?? $real ?? $data['realizado'] ?? []);
    if (!empty($row['anvi_id'])) $data['anviId'] = $row['anvi_id'];
    return $data;
}

// Usar somente o histórico lido sob FOR UPDATE. Um formulário antigo ou uma
// edição de tarefas não pode apagar nem substituir os demais meses do projeto.
function projetoSalvarMedicao(array &$data, array $stored): void
{
    $history = $stored['historicoMensal'] ?? [];
    $legacy = $stored['realizadoSemCompetencia'] ?? null;
    $entry = $data['realizado'] ?? [];
    $assignLegacy = ($data['atribuirCompetencia'] ?? false) === true;
    unset($data['atribuirCompetencia'], $data['realizadoSemCompetencia']);
    if (!is_array($entry)) throw new ProjetoInvalido('Medição inválida.', 422);
    $month = $entry['competencia'] ?? '';
    if ($month !== '' && !projetoCompetencia($month)) {
        throw new ProjetoInvalido('Mês de referência inválido.', 422);
    }
    $fields = array_intersect_key($entry, array_flip(PROJETO_MEDICOES));
    foreach ($fields as $field => $value) {
        if ($value === null || $value === '') {
            $fields[$field] = null;
            continue;
        }
        $v = projetoNumero($value);
        if ($v === null || ($field !== 'lucro_liquido_real' && $v < 0)
            || ($field === 'volume_real' && floor($v) != $v)) {
            throw new ProjetoInvalido('Confira os valores realizados e a quantidade de peças.', 422);
        }
        $fields[$field] = round($v, 2);
    }
    if ($month !== '' && projetoTemMedicao($fields)) {
        if ($assignLegacy && isset($history[$month])) {
            throw new ProjetoInvalido('Esse mês já tem medição. Escolha outro para o registro sem data.', 409);
        }
        $previous = $history[$month] ?? ($assignLegacy ? $legacy : null) ?? [];
        $history[$month] = array_replace($previous, $entry, $fields, ['competencia'=>$month]);
        if ($assignLegacy) $legacy = null;
    } elseif ($month !== '') {
        throw new ProjetoInvalido('Informe ao menos uma medição para o mês selecionado.', 422);
    } elseif (projetoTemMedicao($fields)) {
        if ($history) throw new ProjetoInvalido('Informe o mês de referência da medição.', 422);
        $legacy = array_replace($legacy ?? [], $entry, $fields);
    }
    if ($legacy) $data['realizadoSemCompetencia'] = $legacy;
    ksort($history, SORT_STRING);
    $data['historicoMensal'] = $history;
    $data['realizado'] = $history ? end($history) : ($legacy ?? $stored['realizado'] ?? []);
}

// Nunca associar pelo número isolado durante a leitura. Ele é compartilhado pelas revisões.
function projetoChaveSql(): string
{
    $keys = viabixHasColumn('projetos', 'anvi_id') ? ["NULLIF(anvi_id, '')"] : [];
    foreach (['anviId', 'sourceContext.anviId'] as $path) {
        $keys[] = "NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(dados, '$.$path')), 'null'), '')";
    }
    return 'COALESCE(' . implode(', ', $keys) . ')';
}

function projetoDaRevisao(PDO $pdo, string $tenant, array $anvi): ?array
{
    $key = projetoChaveSql();
    $query = $pdo->prepare("SELECT * FROM projetos WHERE tenant_id = ? AND ($key = ? OR ($key IS NULL AND id = ?)) LIMIT 2");
    $query->execute([$tenant, $anvi['id'], $anvi['projeto_id'] ?? 0]);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 1) return null;
    $row = $rows[0];
    if (!empty($anvi['projeto_id']) && (int)$anvi['projeto_id'] !== (int)$row['id']) return null;
    if (!projetoAnviId(projetoDados($row)) && viabixHasColumn('anvis', 'projeto_id')) {
        $count = $pdo->prepare('SELECT COUNT(*) FROM anvis WHERE tenant_id = ? AND projeto_id = ?');
        $count->execute([$tenant, $row['id']]);
        if ((int)$count->fetchColumn() !== 1) return null;
    }
    return $row;
}

// A linha da revisão é o ponto de serialização para os dois caminhos de criação.
function projetoPrepararVinculo(PDO $pdo, string $tenant, int $id, array &$data): void
{
    $key = array_key_exists('anviId', $data) ? trim((string)$data['anviId']) : projetoAnviId($data);
    $number = trim((string)($data['anviNumber'] ?? ''));
    // O formulário web distingue uma referência livre de uma revisão selecionada.
    $manual = array_key_exists('anviId', $data) && ($data['sourceContext']['source'] ?? null) === 'manual';
    if ($key === '' && ($number === '' || $manual)) {
        unset($data['sourceContext']['anviId'], $data['sourceContext']['anviRevision']);
        $data['anviId'] = $data['anviRevision'] = null;
        return;
    }
    viabixRequireTenantScopedTable('anvis', $tenant);
    $where = $key !== '' ? 'id = ?' : 'numero = ?';
    $params = [$tenant, $key !== '' ? $key : $number];
    if ($key === '' && !empty($data['anviRevision'])) {
        $where .= ' AND revisao = ?';
        $params[] = $data['anviRevision'];
    }
    $link = viabixHasColumn('anvis', 'projeto_id') ? 'projeto_id' : 'NULL AS projeto_id';
    $stmt = $pdo->prepare("SELECT id, numero, revisao, produto, projeto, volume_mensal, $link FROM anvis
        WHERE tenant_id = ? AND $where LIMIT 2 FOR UPDATE");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 1) throw new ProjetoInvalido('Selecione uma ANVI e sua revisão na lista.', 422);
    $anvi = $rows[0];
    $other = $pdo->prepare('SELECT id FROM projetos WHERE tenant_id = ? AND id <> ? AND ' . projetoChaveSql() . ' = ? LIMIT 1 FOR UPDATE');
    $other->execute([$tenant, $id, $anvi['id']]);
    if ((!empty($anvi['projeto_id']) && (int)$anvi['projeto_id'] !== $id) || $other->fetchColumn()) {
        throw new ProjetoInvalido('Esta revisão já está vinculada a outro projeto.', 409);
    }
    if (isset($data['sourceContext']['anviId']) && $data['sourceContext']['anviId'] !== $anvi['id']) {
        unset($data['sourceContext']['dataFimPrevista'], $data['sourceContext']['dataInicio']);
    }
    $data['anviId'] = $anvi['id'];
    $data['anviNumber'] = $anvi['numero'];
    $data['anviRevision'] = $anvi['revisao'];
    $data['sourceContext'] = array_replace($data['sourceContext'] ?? [], [
        'source' => 'anvi', 'anviId' => $anvi['id'], 'anviNumber' => $anvi['numero'], 'anviRevision' => $anvi['revisao'],
        'produto' => $anvi['produto'] ?? '', 'projeto' => $anvi['projeto'] ?? '',
        'volumeMensal' => $anvi['volume_mensal'] ?? null,
    ]);
}

function projetoSincronizarAnvi(PDO $pdo, string $tenant, int $id, ?string $key): void
{
    if (!viabixHasColumn('anvis', 'projeto_id')) return;
    $pdo->prepare("UPDATE anvis SET projeto_id = NULL WHERE tenant_id = ? AND projeto_id = ? AND id <> ?")
        ->execute([$tenant, $id, $key ?? '']);
    if ($key) {
        $pdo->prepare('UPDATE anvis SET projeto_id = ? WHERE tenant_id = ? AND id = ?')
            ->execute([$id, $tenant, $key]);
    }
}

function projetoGravar(PDO $pdo, string $tenant, int $id, array &$data, string $actor): int
{
    projetoPrepararVinculo($pdo, $tenant, $id, $data);
    $real = $data['realizado'] ?? [];
    $fields = ['dados' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
    $columns = [
        'nome' => trim($data['projectName']), 'cliente' => $data['cliente'] ?? null,
        'status' => $data['manualStatus'] ?? $data['status'] ?? 'Pendente',
        'codigo' => trim((string)($data['codigo'] ?? '')) ?: null,
        'anvi_id' => $data['anviId'], 'atualizado_por' => $actor,
        'progresso' => projetoPrazos($data)['progresso'],
        'dados_financeiros_reais' => $real ? json_encode($real, JSON_THROW_ON_ERROR) : null,
    ];
    if (!$id) $columns['criado_por'] = $actor;
    foreach (['segmento','modelo','processo','fase','observacoes'] as $col) $columns[$col] = $data[$col] ?? null;
    foreach ($columns as $col => $value) {
        if (viabixHasColumn('projetos', $col)) $fields[$col] = $value;
    }
    if ($id) {
        $assignments = implode(' = ?, ', array_keys($fields)) . ' = ?';
        $pdo->prepare("UPDATE projetos SET $assignments WHERE id = ? AND tenant_id = ?")
            ->execute([...array_values($fields), $id, $tenant]);
    } else {
        $fields['tenant_id'] = $tenant;
        $names = implode(', ', array_keys($fields));
        $values = implode(', ', array_fill(0, count($fields), '?'));
        $pdo->prepare("INSERT INTO projetos ($names) VALUES ($values)")->execute(array_values($fields));
        $id = (int)$pdo->lastInsertId();
    }
    armazenamentoAtualizar($tenant,'projetos',(string)$id);
    projetoSincronizarAnvi($pdo, $tenant, $id, $data['anviId']);
    return $id;
}
