<?php
declare(strict_types=1);

/**
 * ATESOU Knowledge Engine V2.
 * PlanBuilder -> Validator -> exécution locale -> mise en forme locale.
 * Le fournisseur reçoit la question et les noms de tables et colonnes,
 * jamais les lignes métier. Aucun SQL venant du modèle n'est exécuté.
 */
require_once __DIR__.'/knowledge-search.php';

/** Une réponse locale ne part jamais chez un fournisseur (habilitation max : 2). */
const SENSITIVITY_LOCAL = 3;

/** Demande chiffrée ou liste ET vocabulaire métier : les deux sont requis. */
function knowledge_engine_is_business_question(string $question): bool
{
    if (envv('COMM_ENGINE', '1') !== '1') return false;
    $q = knowledge_search_normalize($question);
    return preg_match('/\b(combien|nombre|total|somme|moyenne|liste|lister|affiche|afficher|montant|solde|repartition|historique)\b/u', $q) === 1
        && preg_match('/\b(voyages?|camions?|etapes?|transactions?|produits?|clients?|fournisseurs?|employes?|paies?|paiements?|actionnaires?|caisse|recettes?|depenses?|fret|paddy)\b/u', $q) === 1;
}

function knowledge_engine_catalogue(): array
{
    $rows = db()->query("
        SELECT id, source_schema, source_table, allowed_columns, last_sync_at
        FROM knowledge_sources
        WHERE search_enabled=1 AND sync_status='success'
        ORDER BY source_schema, source_table
    ")->fetchAll();

    $catalogue = [];
    foreach ($rows as $row) {
        if (table_blocked($row['source_schema'], $row['source_table'])) continue;
        $columns = array_values(array_filter(json_list($row['allowed_columns']), 'column_storable'));
        if (!$columns) continue;
        $catalogue[] = [
            'id' => (int)$row['id'], 'schema' => $row['source_schema'],
            'table' => $row['source_table'], 'columns' => $columns,
            'synced_at' => (string)$row['last_sync_at'],
        ];
    }
    return $catalogue;
}

/**
 * Comptage direct sans IA, uniquement si la question ne contient RIEN d'autre
 * qu'une demande de comptage : le moindre filtre passe par le PlanBuilder.
 */
function knowledge_engine_fast_count(string $question, array $catalogue): ?array
{
    $q = knowledge_search_normalize($question);
    if (!preg_match('/\b(combien|nombre)\b/u', $q)) return null;

    $targets = [
        'voyages?' => 'transport.transport_voyages',
        'camions?' => 'transport.transport_camions',
        'etapes?' => 'transport.transport_etapes',
        'transactions?' => 'gestion.transactions',
        'produits?' => 'gestion.produits',
        'employes?' => 'employes.employes',
        'paies?' => 'employes.paies',
        'actionnaires?' => 'actionnaires.shareholders',
    ];
    $wanted = [];
    foreach ($targets as $pattern => $key) {
        $q = preg_replace('/\b'.$pattern.'\b/u', ' ', $q, -1, $n);
        if ($n) $wanted[] = $key;
    }
    $rest = preg_replace('/\b(combien|nombre|total|de|d|des|les|le|la|l|y|a|t|il|avons|nous|avez|vous|on|en|au|et|sont|enregistres?|enregistrements?|est|quel)\b|[^\p{L}\p{N}]+/u', ' ', $q);
    if (!$wanted || trim($rest) !== '') return null;

    $available = [];
    foreach ($catalogue as $s) $available[$s['schema'].'.'.$s['table']] = $s;

    $lines = [];
    foreach ($wanted as $key) {
        if (!isset($available[$key])) return null;
        $stmt = db()->prepare('SELECT COUNT(*) FROM knowledge_records WHERE source_id=?');
        $stmt->execute([$available[$key]['id']]);
        $lines[] = '- '.$key.' : '.(int)$stmt->fetchColumn().' enregistrement(s), copie du '.$available[$key]['synced_at'];
    }
    return ['answer' => "Comptage local, sans filtre :\n\n".implode("\n", $lines)];
}

function knowledge_engine_plan_prompt(array $catalogue): string
{
    $tables = array_map(fn($s) => ['schema'=>$s['schema'], 'table'=>$s['table'], 'columns'=>$s['columns']], $catalogue);
    return "Tu es le PlanBuilder de la base métier ATESOU.\n".
        "Tu ne réponds pas à l'utilisateur, tu construis uniquement un plan JSON.\n".
        "N'invente jamais de table ni de colonne. Opérations : count, sum, avg, list.\n".
        "Filtres : eq, contains, gt, gte, lt, lte, between (avec value et value2).\n".
        "Une seule table, sans jointure. Si la demande exige une jointure ou ne peut pas être ".
        "exprimée avec ces filtres, réponds {\"unsupported\":\"raison\"}. N'ignore jamais une condition.\n".
        "Dates au format AAAA-MM-JJ. Date du jour : ".date('Y-m-d').".\n".
        "Réponds uniquement en JSON, format :\n".
        '{"operation":"count","schema":"s","table":"t","column":null,"fields":[],"filters":[{"column":"c","operator":"eq","value":"v"}],"limit":10}'.
        "\n\nCATALOGUE AUTORISE :\n".json_encode($tables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function knowledge_engine_validate_plan(array $plan, array $catalogue): array
{
    if (isset($plan['unsupported'])) throw new DomainException('Question non prise en charge (jointure ou condition complexe).');

    $operation = $plan['operation'] ?? null;
    if (!in_array($operation, ['count','sum','avg','list'], true)) throw new DomainException('Opération non autorisée.');

    $source = null;
    foreach ($catalogue as $item) {
        if ($item['schema'] === ($plan['schema'] ?? null) && $item['table'] === ($plan['table'] ?? null)) $source = $item;
    }
    if (!$source) throw new DomainException('Table absente du catalogue autorisé.');

    $columns = $source['columns'];
    $column = $plan['column'] ?? null;
    if (in_array($operation, ['sum','avg'], true) && !in_array($column, $columns, true)) {
        throw new DomainException('Colonne de calcul non autorisée.');
    }

    $fields = [];
    if ($operation === 'list') {
        $fields = !empty($plan['fields']) && is_array($plan['fields']) ? $plan['fields'] : array_slice($columns, 0, 6);
        foreach ($fields as $f) {
            if (!in_array($f, $columns, true)) throw new DomainException('Colonne de liste non autorisée.');
        }
    }

    $filters = $plan['filters'] ?? [];
    if (!is_array($filters) || count($filters) > 8) throw new DomainException('Filtres invalides.');
    $valid = [];
    foreach ($filters as $f) {
        if (!is_array($f) || !in_array($f['column'] ?? null, $columns, true)
            || !in_array($f['operator'] ?? null, ['eq','contains','gt','gte','lt','lte','between'], true)
            || !is_scalar($f['value'] ?? null)
            || ($f['operator'] === 'between' && !is_scalar($f['value2'] ?? null))) {
            throw new DomainException('Filtre non autorisé.');
        }
        $valid[] = ['column'=>$f['column'], 'operator'=>$f['operator'], 'value'=>$f['value'], 'value2'=>$f['value2'] ?? null];
    }

    return [
        'source_id'=>$source['id'], 'schema'=>$source['schema'], 'table'=>$source['table'],
        'synced_at'=>$source['synced_at'], 'operation'=>$operation, 'column'=>$column,
        'fields'=>$fields, 'filters'=>$valid, 'limit'=>max(1, min(30, (int)($plan['limit'] ?? 10))),
    ];
}

/** Compare deux valeurs ; une borne "AAAA-MM-JJ" couvre la journée entière. */
function knowledge_engine_compare(mixed $actual, mixed $expected): int
{
    if (is_numeric($actual) && is_numeric($expected)) return (float)$actual <=> (float)$expected;
    $a = knowledge_search_normalize((string)$actual);
    $b = knowledge_search_normalize((string)$expected);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $b) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]/', $a)) $a = substr($a, 0, 10);
    return strcmp($a, $b) <=> 0;
}

function knowledge_engine_matches_filter(mixed $actual, array $filter): bool
{
    if ($actual === null || !is_scalar($actual)) return false;
    if ($filter['operator'] === 'contains') {
        return str_contains(knowledge_search_normalize((string)$actual), knowledge_search_normalize((string)$filter['value']));
    }
    $c = knowledge_engine_compare($actual, $filter['value']);
    return match ($filter['operator']) {
        'eq' => $c === 0,
        'gt' => $c > 0,
        'gte' => $c >= 0,
        'lt' => $c < 0,
        'lte' => $c <= 0,
        'between' => $c >= 0 && knowledge_engine_compare($actual, $filter['value2']) <= 0,
        default => false,
    };
}

function knowledge_engine_execute(array $plan): array
{
    $stmt = db()->prepare('SELECT data_json FROM knowledge_records WHERE source_id=?');
    $stmt->execute([$plan['source_id']]);
    $matched = $numeric = $scanned = 0;
    $sum = 0.0;
    $rows = [];

    while ($record = $stmt->fetch()) {
        if (++$scanned > 100000) throw new DomainException('Demande trop volumineuse.');
        $row = json_decode((string)$record['data_json'], true);
        if (!is_array($row)) continue;
        foreach ($plan['filters'] as $f) {
            if (!knowledge_engine_matches_filter($row[$f['column']] ?? null, $f)) continue 2;
        }
        $matched++;
        if (in_array($plan['operation'], ['sum','avg'], true) && is_numeric($row[$plan['column']] ?? null)) {
            $sum += (float)$row[$plan['column']];
            $numeric++;
        }
        if ($plan['operation'] === 'list' && count($rows) < $plan['limit']) {
            $rows[] = array_intersect_key($row, array_flip($plan['fields']));
        }
    }
    return compact('matched', 'numeric', 'sum', 'rows');
}

function knowledge_engine_format(array $plan, array $r): string
{
    $fmt = fn(float $v) => number_format($v, 2, ',', ' ');
    $head = match ($plan['operation']) {
        'count' => 'Nombre : '.$r['matched'],
        'sum' => $r['numeric'] ? 'Somme de '.$plan['column'].' : '.$fmt($r['sum']) : 'Aucune valeur numérique à additionner.',
        'avg' => $r['numeric'] ? 'Moyenne de '.$plan['column'].' : '.$fmt($r['sum'] / $r['numeric']).' ('.$r['numeric'].' valeurs)' : 'Aucune valeur numérique pour la moyenne.',
        'list' => $r['matched'].' résultat(s), '.count($r['rows']).' affiché(s).',
    };
    $lines = [$head];
    foreach ($r['rows'] as $i => $row) {
        $parts = [];
        foreach ($row as $k => $v) if (is_scalar($v)) $parts[] = $k.' : '.$v;
        $lines[] = ($i + 1).'. '.implode(' | ', $parts);
    }
    // Les filtres sont affichés pour que l'utilisateur puisse contrôler le résultat.
    $filters = array_map(fn($f) => $f['column'].' '.$f['operator'].' '.$f['value'].($f['operator'] === 'between' ? ' et '.$f['value2'] : ''), $plan['filters']);
    $lines[] = '';
    $lines[] = 'Source : '.$plan['schema'].'.'.$plan['table'].', copie du '.$plan['synced_at'];
    $lines[] = 'Filtres : '.($filters ? implode(' ; ', $filters) : 'aucun');
    return implode("\n", $lines);
}

/** Produit une réponse locale sous la même forme qu'une réponse de fournisseur. */
function knowledge_engine_answer(string $question, string $preferred = ''): array
{
    $started = microtime(true);
    $result = ['id'=>'local', 'label'=>'ATESOU · calcul local', 'level'=>SENSITIVITY_LOCAL, 'usage'=>null, 'failed'=>0];
    try {
        $catalogue = knowledge_engine_catalogue();
        $fast = knowledge_engine_fast_count($question, $catalogue);
        if ($fast) {
            $result['text'] = $fast['answer'];
        } else {
            $messages = [
                ['role'=>'system', 'content'=>knowledge_engine_plan_prompt($catalogue)],
                ['role'=>'user', 'content'=>$question],
            ];
            // Les noms de colonnes sont internes : habilitation 1 au minimum.
            $r = call_with_fallback(provider_order($preferred), fn(int $c) => [$messages, 1], max_output_tokens(), 1);
            $result['usage'] = $r;
            $result['failed'] = $r['failed'];
            $json = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($r['text']));
            $plan = json_decode((string)$json, true);
            if (!is_array($plan)) throw new DomainException('Plan illisible.');
            $plan = knowledge_engine_validate_plan($plan, $catalogue);
            $result['text'] = knowledge_engine_format($plan, knowledge_engine_execute($plan));
        }
    } catch (Throwable $e) {
        error_log('[ATESOU engine] '.mb_substr($e->getMessage(), 0, 250));
        $reason = $e instanceof DomainException ? ' '.$e->getMessage() : '';
        $result['text'] = 'Je n\'ai pas pu établir un résultat fiable, aucun chiffre n\'est donc affiché.'.$reason;
    }
    $result['latency_ms'] = (int)round((microtime(true) - $started) * 1000);
    return $result;
}
