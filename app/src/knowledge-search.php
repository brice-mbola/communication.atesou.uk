<?php
declare(strict_types=1);

/**
 * ATESOU IA - Recherche locale dans la base de connaissances.
 *
 * Aucune connexion fournisseur IA.
 * Aucune écriture dans les bases.
 * Aucune modification des conversations.
 */

function knowledge_search_normalize(string $value): string
{
    $value = mb_strtolower($value, 'UTF-8');

    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($converted !== false) {
            $value = $converted;
        }
    }

    return $value;
}

function knowledge_search_tokens(string $query): array
{
    $normalized = knowledge_search_normalize($query);

    preg_match_all('/[\p{L}\p{N}]{2,}/u', $normalized, $matches);

    $stopWords = [
        'les','des','une','un','dans','pour','avec','sur','par',
        'est','sont','qui','que','quoi','comment','combien',
        'quel','quelle','quels','quelles','mon','ma','mes',
        'notre','nos','vos','votre','aux','du','de','la','le',
        'et','ou','mais','donc','car','plus','moins','faire',
        'fais','moi','donne','montre','peux','tu','nous'
    ];

    $tokens = [];

    foreach ($matches[0] as $token) {
        if (!in_array($token, $stopWords, true)) {
            $tokens[] = $token;
        }
    }

    return array_values(array_unique($tokens));
}


/**
 * Etend les termes avec des synonymes métier ATESOU.
 */
function knowledge_search_expand_terms(array $tokens): array
{
    $synonyms = [
        'camion' => ['camions', 'vehicule', 'vehicules', 'poids', 'lourd'],
        'camions' => ['camion', 'vehicule', 'vehicules'],
        'vehicule' => ['vehicules', 'camion', 'camions'],
        'voyage' => ['voyages', 'trajet', 'trajets', 'transport'],
        'voyages' => ['voyage', 'trajet', 'trajets'],
        'produit' => ['produits', 'article', 'articles', 'marchandise'],
        'produits' => ['produit', 'article', 'articles'],
        'article' => ['articles', 'produit', 'produits'],
        'caisse' => ['tresorerie', 'encaissement', 'decaissement'],
        'paddy' => ['riz', 'rizicole', 'usinage', 'decorticage'],
        'paiement' => ['paiements', 'versement', 'versements'],
        'fournisseur' => ['fournisseurs', 'tiers'],
        'client' => ['clients', 'tiers'],
        'employe' => ['employes', 'personnel', 'salarie'],
    ];

    $expanded = $tokens;

    foreach ($tokens as $token) {
        foreach (($synonyms[$token] ?? []) as $synonym) {
            $expanded[] = $synonym;
        }
    }

    return array_values(array_unique($expanded));
}

function knowledge_search_blocked_table(string $schema, string $table): bool
{
    $blocked = [
        'actionnaires.audit_log',
        'actionnaires.login_attempts',
        'actionnaires.users',
        'gestion.users',
        'gestion.parametres',
        'transport.transport_gps_devices'
    ];

    return in_array($schema.'.'.$table, $blocked, true);
}

function knowledge_search_blocked_column(string $column): bool
{
    return (bool)preg_match(
        '/password|passwd|pwd|mdp|secret|token|hash|api[_-]?key|private[_-]?key|credential|auth|login|device_unique_id/i',
        $column
    );
}

/**
 * Recherche les enregistrements pertinents.
 *
 * @return array Résultats locaux et contexte borné.
 */
function knowledge_search(string $query, array $options = []): array
{
    if (!function_exists('db')) {
        throw new RuntimeException('Connexion locale indisponible.');
    }

    $query = trim($query);

    if ($query === '' || mb_strlen($query, 'UTF-8') > 500) {
        throw new InvalidArgumentException('Question vide ou trop longue.');
    }

    $tokens = knowledge_search_tokens($query);
    $tokens = knowledge_search_expand_terms($tokens);

    if (!$tokens) {
        return [
            'query' => $query,
            'count' => 0,
            'results' => [],
            'context' => '',
            'message' => 'Aucun terme de recherche exploitable.'
        ];
    }

    $maxResults = max(1, min(10, (int)($options['max_results'] ?? 6)));
    $maxContextChars = max(1000, min(10000, (int)($options['max_context_chars'] ?? 6000)));

    $pdo = db();

    $sources = $pdo->query("
        SELECT id, source_schema, source_table, allowed_columns,
               provider_enabled
        FROM knowledge_sources
        WHERE search_enabled = 1
          AND sync_status = 'success'
        ORDER BY source_schema, source_table
    ")->fetchAll();

    $candidates = [];
    $scanned = 0;
    $maxScan = 5000;

    foreach ($sources as $source) {
        $schema = (string)$source['source_schema'];
        $table = (string)$source['source_table'];

        if (knowledge_search_blocked_table($schema, $table)) {
            continue;
        }

        $allowed = json_decode((string)$source['allowed_columns'], true);

        if (!is_array($allowed) || !$allowed) {
            continue;
        }

        $allowed = array_values(array_filter(
            $allowed,
            fn($column) =>
                is_string($column)
                && preg_match('/^[a-zA-Z0-9_]+$/', $column)
                && !knowledge_search_blocked_column($column)
        ));

        if (!$allowed) {
            continue;
        }

        $stmt = $pdo->prepare("
            SELECT source_key, data_json
            FROM knowledge_records
            WHERE source_id = ?
            LIMIT " . ($maxScan - $scanned)
        );

        if ($scanned >= $maxScan) {
            break;
        }

        $stmt->execute([(int)$source['id']]);

        while ($record = $stmt->fetch()) {
            $scanned++;

            $data = json_decode((string)$record['data_json'], true);

            if (!is_array($data)) {
                continue;
            }

            $safeData = [];
            $fieldScores = [];
            $matchedTerms = [];

            foreach ($allowed as $column) {
                if (!array_key_exists($column, $data)) {
                    continue;
                }

                $value = $data[$column];

                if (!is_scalar($value) || $value === null) {
                    continue;
                }

                $safeData[$column] = $value;
                $normalizedValue = knowledge_search_normalize((string)$value);

                if ($normalizedValue === '') {
                    continue;
                }

                foreach ($tokens as $token) {
                    if (str_contains($normalizedValue, $token)) {
                        $weight = in_array(
                            $column,
                            ['nom','full_name','designation','immatriculation','libelle','motif','description'],
                            true
                        ) ? 3 : 1;

                        $fieldScores[$column] =
                            ($fieldScores[$column] ?? 0) + $weight;

                        $matchedTerms[$token] = true;
                    }
                }
            }

            $score = array_sum($fieldScores);

            // Le nom de la table apporte un indice métier.
            // Exemple : "voyage" doit privilégier transport_voyages.
            $tableText = knowledge_search_normalize(
                str_replace('_', ' ', $schema.' '.$table)
            );

            foreach ($tokens as $token) {
                if (str_contains($tableText, $token)) {
                    $score += 20;
                    $matchedTerms[$token] = true;
                    $fieldScores['__table__'] = 20;
                }
            }

            if ($score <= 0) {
                continue;
            }

            $candidates[] = [
                'schema' => $schema,
                'table' => $table,
                'provider_enabled' => (int)$source['provider_enabled'],
                'source_key' => (string)$record['source_key'],
                'score' => $score,
                'matched_terms' => array_keys($matchedTerms),
                'matched_fields' => array_keys($fieldScores),
                'data' => $safeData
            ];
        }
    }

    usort($candidates, static function ($a, $b) {
        return $b['score'] <=> $a['score'];
    });

    $results = array_slice($candidates, 0, $maxResults);

    $context = "DONNEES LOCALES ATESOU - RESULTATS DE RECHERCHE\n";
    $context .= "Question : ".$query."\n\n";

    foreach ($results as $index => $result) {
        $block = "RESULTAT ".($index + 1)."\n";
        $block .= "Source : ".$result['schema'].".".$result['table']."\n";
        $block .= "Champs correspondants : ".implode(', ', $result['matched_fields'])."\n";
        $block .= "Données : ".json_encode(
            $result['data'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        )."\n\n";

        if (mb_strlen($context.$block, 'UTF-8') > $maxContextChars) {
            break;
        }

        $context .= $block;
    }

    return [
        'query' => $query,
        'count' => count($results),
        'scanned' => $scanned,
        'results' => $results,
        'context' => $results ? $context : '',
        'provider_enabled' => false
    ];
}


/**
 * Prépare uniquement les résultats dont la table est explicitement autorisée.
 * Les champs personnels et identifiants internes sont exclus.
 */
function knowledge_provider_context(array $searchResult, int $maxChars = 6000): string
{
    $maxChars = max(1000, min(10000, $maxChars));

    $blockedFields = '/phone|telephone|email|address|adresse|photo|salary|salaire|'
        .'reference|login|user_id|created_by|updated_by|annule_par|valide_par|'
        .'cree_par|convoyeur_id|device_unique_id|password|passwd|pwd|mdp|'
        .'secret|token|hash|api[_-]?key|private[_-]?key|credential|auth/i';

    $context = "DONNEES METIER ATESOU AUTORISEES\n";
    $included = 0;

    foreach (($searchResult['results'] ?? []) as $result) {
        if ((int)($result['provider_enabled'] ?? 0) !== 1) {
            continue;
        }

        $safeData = [];

        foreach (($result['data'] ?? []) as $column => $value) {
            if (!is_string($column) || preg_match($blockedFields, $column)) {
                continue;
            }

            if (!is_scalar($value) || $value === null) {
                continue;
            }

            $safeData[$column] = $value;
        }

        if (!$safeData) {
            continue;
        }

        $block = "Source : "
            .($result['schema'] ?? '').'.'.($result['table'] ?? '')."\n";

        $block .= "Données : ".json_encode(
            $safeData,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        )."\n\n";

        if (mb_strlen($context.$block, 'UTF-8') > $maxChars) {
            break;
        }

        $context .= $block;
        $included++;
    }

    return $included > 0 ? $context : '';
}

/* ============================================================
 * ATESOU_KNOWLEDGE_ENGINE_V2
 * PlanBuilder -> Validator -> LocalExecutor -> LocalFormatter
 * Le fournisseur ne reçoit jamais les lignes métier.
 * ============================================================ */

function knowledge_engine_is_business_question(string $question): bool
{
    $q = knowledge_search_normalize($question);

    return (bool)preg_match(
        '/\b(combien|total|somme|moyenne|nombre|liste|lister|' .
        'affiche|afficher|montant|chiffre|quantite|quantité|' .
        'historique|repartition|répartition|solde|recette|depense|dépense|' .
        'voyage|voyages|camion|camions|caisse|produit|produits|' .
        'employe|employes|employés|paiement|paiements|fret|paddy|riz|' .
        'client|clients|fournisseur|fournisseurs|transaction|transactions)\b/u',
        $q
    );
}

function knowledge_engine_catalogue(): array
{
    $rows = db()->query("
        SELECT id, source_schema, source_table, allowed_columns
        FROM knowledge_sources
        WHERE search_enabled=1 AND sync_status='success'
        ORDER BY source_schema, source_table
    ")->fetchAll(PDO::FETCH_ASSOC);

    $catalogue = [];

    foreach ($rows as $row) {
        $schema = (string)$row['source_schema'];
        $table = (string)$row['source_table'];

        if (knowledge_search_blocked_table($schema, $table)) {
            continue;
        }

        $columns = json_decode((string)$row['allowed_columns'], true);
        if (!is_array($columns)) {
            continue;
        }

        $columns = array_values(array_filter($columns, static function ($column) {
            return is_string($column)
                && preg_match('/^[A-Za-z0-9_]+$/', $column)
                && !knowledge_search_blocked_column($column);
        }));

        if (!$columns) {
            continue;
        }

        $catalogue[] = [
            'id' => (int)$row['id'],
            'schema' => $schema,
            'table' => $table,
            'columns' => $columns
        ];
    }

    return $catalogue;
}

/**
 * Le PlanBuilder ne reçoit que la question et les métadonnées.
 * Aucun data_json, source_key ou enregistrement métier n'est transmis.
 */
function knowledge_engine_build_plan(
    string $question,
    array $catalogue,
    array $providers,
    array $keys,
    int $userId,
    int $conversationId
): array {
    $relations = db()->query("
        SELECT s.source_schema, s.source_table, r.source_column,
               r.target_schema, r.target_table, r.target_column
        FROM knowledge_relationships r
        INNER JOIN knowledge_sources s ON s.id=r.source_id
        ORDER BY s.source_schema, s.source_table
    ")->fetchAll(PDO::FETCH_ASSOC);

    $schemaText = json_encode([
        'tables' => $catalogue,
        'relations' => $relations
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $system = <<<'SYS'
Tu es le PlanBuilder de la base métier ATESOU.
Tu ne réponds pas à l'utilisateur. Tu construis uniquement un plan JSON.
Tu ne dois jamais inventer une table ou une colonne.
Tu ne reçois aucune ligne métier.
Opérations autorisées : count, sum, avg, list.
Filtres autorisés : eq, contains, gt, gte, lt, lte, between.
Une seule table par plan dans cette première version.
N'utilise pas de jointure.
Pour count, la colonne peut être null.
Pour sum et avg, choisis une colonne numérique autorisée.
Pour list, choisis les colonnes utiles.
Si la demande nécessite une jointure, retourne {"unsupported":"join"}.
Réponds exclusivement en JSON, sans Markdown.
Format :
{
 "operation":"count|sum|avg|list",
 "schema":"nom_schema",
 "table":"nom_table",
 "column":null,
 "fields":[],
 "filters":[{"column":"colonne","operator":"eq","value":"valeur"}],
 "limit":10
}
SYS;

    $user = "QUESTION UTILISATEUR :\n".$question.
        "\n\nCATALOGUE ET RELATIONS AUTORISES :\n".$schemaText;

    $errors = [];

    foreach (provider_order() as $id) {
        if (empty($keys[$id])) {
            continue;
        }

        $started = microtime(true);

        try {
            $raw = call_provider(
                $providers[$id],
                $keys[$id],
                [
                    ['role'=>'system','content'=>$system],
                    ['role'=>'user','content'=>$user]
                ],
                700
            );

            $elapsed = (int)round((microtime(true)-$started)*1000);

            // Accepte un éventuel bloc JSON Markdown, sans l'exécuter.
            $raw = trim($raw);
            $raw = preg_replace('/^```(?:json)?\s*/i', '', $raw);
            $raw = preg_replace('/\s*```$/', '', $raw);

            $plan = json_decode($raw, true);

            if (!is_array($plan)) {
                throw new RuntimeException('Le plan retourné n’est pas un JSON valide.');
            }

            record_api_usage(
                $userId,
                $conversationId,
                $id,
                $providers[$id],
                $elapsed
            );

            $plan['_planner_provider'] = $id;
            $plan['_planner_latency_ms'] = $elapsed;

            return $plan;

        } catch (Throwable $e) {
            $errors[] = $id.': '.mb_substr($e->getMessage(), 0, 180);
            error_log('[ATESOU PlanBuilder] '.$id.' : '.$e->getMessage());
        }
    }

    throw new RuntimeException(
        'Impossible de construire un plan métier valide. '.
        implode(' | ', $errors)
    );
}

function knowledge_engine_validate_plan(array $plan, array $catalogue): array
{
    if (isset($plan['unsupported'])) {
        throw new RuntimeException(
            'Cette question nécessite une jointure qui n’est pas encore activée.'
        );
    }

    $operation = (string)($plan['operation'] ?? '');
    if (!in_array($operation, ['count','sum','avg','list'], true)) {
        throw new RuntimeException('Opération métier non autorisée.');
    }

    $source = null;

    foreach ($catalogue as $item) {
        if (
            $item['schema'] === ($plan['schema'] ?? null)
            && $item['table'] === ($plan['table'] ?? null)
        ) {
            $source = $item;
            break;
        }
    }

    if (!$source || knowledge_search_blocked_table(
        (string)$plan['schema'],
        (string)$plan['table']
    )) {
        throw new RuntimeException('Table absente du catalogue autorisé.');
    }

    $columns = $source['columns'];
    $column = $plan['column'] ?? null;

    if (in_array($operation, ['sum','avg'], true)) {
        if (!is_string($column) || !in_array($column, $columns, true)) {
            throw new RuntimeException('Colonne de calcul non autorisée.');
        }
    }

    $fields = $plan['fields'] ?? [];

    if ($operation === 'list') {
        if (!is_array($fields) || !$fields) {
            $fields = array_slice($columns, 0, 6);
        }

        foreach ($fields as $field) {
            if (!is_string($field) || !in_array($field, $columns, true)) {
                throw new RuntimeException('Colonne de liste non autorisée.');
            }
        }
    } else {
        $fields = [];
    }

    $filters = $plan['filters'] ?? [];

    if (!is_array($filters) || count($filters) > 8) {
        throw new RuntimeException('Filtres invalides.');
    }

    $validatedFilters = [];

    foreach ($filters as $filter) {
        if (!is_array($filter)) {
            throw new RuntimeException('Filtre mal formé.');
        }

        $filterColumn = $filter['column'] ?? null;
        $operator = $filter['operator'] ?? null;

        if (
            !is_string($filterColumn)
            || !in_array($filterColumn, $columns, true)
            || !in_array($operator, ['eq','contains','gt','gte','lt','lte','between'], true)
            || !array_key_exists('value', $filter)
            || (!is_scalar($filter['value']) && $filter['value'] !== null)
        ) {
            throw new RuntimeException('Filtre non autorisé.');
        }

        if ($operator === 'between') {
            if (
                !array_key_exists('value2', $filter)
                || (!is_scalar($filter['value2']) && $filter['value2'] !== null)
            ) {
                throw new RuntimeException('Bornes de période invalides.');
            }
        }

        $validatedFilters[] = [
            'column' => $filterColumn,
            'operator' => $operator,
            'value' => $filter['value'],
            'value2' => $filter['value2'] ?? null
        ];
    }

    return [
        'source_id' => $source['id'],
        'schema' => $source['schema'],
        'table' => $source['table'],
        'operation' => $operation,
        'column' => $column,
        'fields' => $fields,
        'filters' => $validatedFilters,
        'limit' => max(1, min(30, (int)($plan['limit'] ?? 10)))
    ];
}

function knowledge_engine_matches_filter($actual, array $filter): bool
{
    $expected = $filter['value'];
    $operator = $filter['operator'];

    if ($actual === null) {
        return false;
    }

    if ($operator === 'contains') {
        return str_contains(
            knowledge_search_normalize((string)$actual),
            knowledge_search_normalize((string)$expected)
        );
    }

    if ($operator === 'eq') {
        if (is_numeric($actual) && is_numeric($expected)) {
            return (float)$actual === (float)$expected;
        }
        return (string)$actual === (string)$expected;
    }

    if ($operator === 'between') {
        if (
            is_numeric($actual)
            && is_numeric($expected)
            && is_numeric($filter['value2'])
        ) {
            $a = (float)$actual;
            $min = (float)$expected;
            $max = (float)$filter['value2'];
        } else {
            $a = (string)$actual;
            $min = (string)$expected;
            $max = (string)$filter['value2'];
        }

        return $a >= $min && $a <= $max;
    }

    if (!is_numeric($actual) || !is_numeric($expected)) {
        $a = (string)$actual;
        $b = (string)$expected;
    } else {
        $a = (float)$actual;
        $b = (float)$expected;
    }

    return match ($operator) {
        'gt' => $a > $b,
        'gte' => $a >= $b,
        'lt' => $a < $b,
        'lte' => $a <= $b,
        default => false
    };
}

/**
 * Exécuteur local : lit uniquement knowledge_records.
 * Il n'exécute jamais du SQL fourni par le modèle.
 */
function knowledge_engine_execute(array $plan): array
{
    $stmt = db()->prepare("
        SELECT data_json
        FROM knowledge_records
        WHERE source_id=?
    ");
    $stmt->execute([(int)$plan['source_id']]);

    $matched = [];
    $scanned = 0;
    $maxRows = 100000;

    while ($record = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (++$scanned > $maxRows) {
            throw new RuntimeException(
                'Limite de sécurité atteinte : demande trop volumineuse.'
            );
        }

        $row = json_decode((string)$record['data_json'], true);
        if (!is_array($row)) {
            continue;
        }

        $valid = true;

        foreach ($plan['filters'] as $filter) {
            if (!array_key_exists($filter['column'], $row)
                || !knowledge_engine_matches_filter(
                    $row[$filter['column']],
                    $filter
                )) {
                $valid = false;
                break;
            }
        }

        if ($valid) {
            $matched[] = $row;
        }
    }

    $operation = $plan['operation'];

    if ($operation === 'count') {
        return [
            'operation'=>'count',
            'value'=>count($matched),
            'rows'=>[],
            'scanned'=>$scanned
        ];
    }

    if (in_array($operation, ['sum','avg'], true)) {
        $values = [];

        foreach ($matched as $row) {
            $value = $row[$plan['column']] ?? null;
            if (is_numeric($value)) {
                $values[] = (float)$value;
            }
        }

        $sum = array_sum($values);
        $count = count($values);

        return [
            'operation'=>$operation,
            'value'=>$operation === 'sum'
                ? $sum
                : ($count ? $sum / $count : null),
            'numeric_count'=>$count,
            'rows'=>[],
            'scanned'=>$scanned
        ];
    }

    $fields = $plan['fields'];
    $rows = [];

    foreach (array_slice($matched, 0, $plan['limit']) as $row) {
        $safe = [];

        foreach ($fields as $field) {
            if (array_key_exists($field, $row)) {
                $safe[$field] = $row[$field];
            }
        }

        $rows[] = $safe;
    }

    return [
        'operation'=>'list',
        'value'=>count($matched),
        'rows'=>$rows,
        'scanned'=>$scanned
    ];
}

function knowledge_engine_format(array $plan, array $result): string
{
    $source = $plan['schema'].'.'.$plan['table'];

    if ($result['operation'] === 'count') {
        return "Résultat ATESOU : **".$result['value']."** enregistrement(s) dans `".$source."`.\n\nCalcul effectué localement.";
    }

    if ($result['operation'] === 'sum') {
        if ($result['numeric_count'] === 0) {
            return "Aucune valeur numérique exploitable trouvée dans `".$source."`.";
        }

        return "Total calculé : **".
            number_format((float)$result['value'], 2, ',', ' ').
            "** (colonne `".$plan['column']."`, source `".$source."`).\n\nCalcul effectué localement.";
    }

    if ($result['operation'] === 'avg') {
        if ($result['value'] === null) {
            return "Aucune valeur numérique exploitable pour calculer cette moyenne.";
        }

        return "Moyenne calculée : **".
            number_format((float)$result['value'], 2, ',', ' ').
            "** (colonne `".$plan['column']."`, source `".$source."`).\n\nValeurs prises en compte : ".$result['numeric_count'].".";
    }

    if (!$result['rows']) {
        return "Aucun enregistrement correspondant n'a été trouvé dans `".$source."`.";
    }

    $answer = "Résultats trouvés : **".$result['value']."**.\n\n";
    $answer .= "Voici les ".count($result['rows'])." premier(s) résultat(s) :\n";

    foreach ($result['rows'] as $index => $row) {
        $answer .= "\n".($index + 1).". ";
        $parts = [];

        foreach ($row as $field => $value) {
            if ($value !== null && is_scalar($value)) {
                $parts[] = $field." : ".(string)$value;
            }
        }

        $answer .= implode(" | ", $parts);
    }

    return $answer."\n\nDonnées lues localement depuis `".$source."`.";
}
/**
 * Comptage direct local pour les demandes simples sans filtre.
 * Ne consulte que le catalogue autorisé et knowledge_records.
 * Retourne null si la question nécessite une interprétation plus complexe.
 */
function knowledge_engine_fast_count(string $question, array $catalogue): ?array
{
    $q = knowledge_search_normalize($question);

    if (!preg_match('/\b(combien|nombre|total)\b/u', $q)) {
        return null;
    }

    // Les questions avec filtres ou périodes restent traitées par le PlanBuilder.
    if (preg_match(
        '/\b(actif|active|inactif|inactive|annule|annulee|annules|valide|validee|paye|payee|impaye|impayee|statut|type|date|aujourd|hier|demain|semaine|mois|annee|periode|entre|depuis|avant|apres|inferieur|moins|plus|dont|avec|sans|par|pour|selon)\b/u',
        $q
    ) || preg_match('/\b(?:19|20)\d{2}\b/u', $q)) {
        return null;
    }

    $targets = [
        'voyages?'       => ['transport', 'transport_voyages', 'voyages'],
        'camions?'       => ['transport', 'transport_camions', 'camions'],
        'etapes?'        => ['transport', 'transport_etapes', 'étapes'],
        'transactions?'  => ['gestion', 'transactions', 'transactions'],
        'produits?'      => ['gestion', 'produits', 'produits'],
        'clients?'       => ['gestion', 'tiers', 'clients'],
        'fournisseurs?'  => ['gestion', 'tiers', 'fournisseurs'],
        'employ[eé]s?'   => ['employes', 'employes', 'employés'],
        'paies?'         => ['employes', 'paies', 'paies'],
        'actionnaires?'  => ['actionnaires', 'shareholders', 'actionnaires']
    ];

    $requested = [];

    foreach ($targets as $pattern => $target) {
        if (preg_match('/\b'.$pattern.'\b/u', $q)) {
            $key = $target[0].'.'.$target[1];
            $requested[$key] = $target;
        }
    }

    if (!$requested) {
        return null;
    }

    if (
        isset($requested['gestion.tiers'])
        && preg_match('/\bclients?\b/u', $q)
        && preg_match('/\bfournisseurs?\b/u', $q)
    ) {
        return null;
    }

    $available = [];

    foreach ($catalogue as $source) {
        $key = $source['schema'].'.'.$source['table'];
        $available[$key] = $source;
    }

    $lines = [];
    $verified = 0;

    foreach ($requested as $key => [$schema, $table, $label]) {
        if (
            knowledge_search_blocked_table($schema, $table)
            || !isset($available[$key])
        ) {
            $lines[] = '- '.$label.' : **non vérifiable** (source absente du catalogue autorisé ou non synchronisée).';
            continue;
        }

        $stmt = db()->prepare(
            'SELECT COUNT(*) FROM knowledge_records WHERE source_id = ?'
        );
        $stmt->execute([(int)$available[$key]['id']]);
        $count = (int)$stmt->fetchColumn();

        $lines[] = '- '.ucfirst($label).' : **'.$count.'** enregistrement(s) (`'.$key.'`).';
        $verified++;
    }

    if ($verified === 0) {
        return null;
    }

    return [
        'answer' =>
            "Résultats ATESOU — comptages locaux :\n\n"
            .implode("\n", $lines)
            ."\n\nCalcul effectué localement depuis `knowledge_records`, sans appel à un fournisseur IA.",
        'count' => $verified,
        'multiple' => count($requested) > 1
    ];
}

function knowledge_engine_dispatch(
    string $question,
    int $userId,
    int $conversationId,
    array $providers,
    array $keys
): array {
    $started = microtime(true);
    $catalogue = knowledge_engine_catalogue();

    // Voie rapide : comptage simple effectué intégralement en local.
    $fastResult = knowledge_engine_fast_count($question, $catalogue);

    if ($fastResult !== null) {
        $elapsed = (int)round((microtime(true)-$started)*1000);
        $answer = $fastResult['answer'];

        db()->prepare("
            INSERT INTO messages(conversation_id,role,content,provider,created_at)
            VALUES(?,?,?,?,NOW())
        ")->execute([
            $conversationId,
            'assistant',
            $answer,
            'local'
        ]);

        db()->prepare("
            UPDATE conversations SET updated_at=NOW() WHERE id=?
        ")->execute([$conversationId]);

        return [
            'answer'=>$answer,
            'provider'=>'local',
            'provider_label'=>'ATESOU IA · comptage local direct',
            'conversation_id'=>$conversationId,
            'latency_ms'=>$elapsed,
            'fallback_used'=>false,
            'memory_summary_updated'=>false
        ];
    }

    $rawPlan = knowledge_engine_build_plan(
        $question,
        $catalogue,
        $providers,
        $keys,
        $userId,
        $conversationId
    );

    $plan = knowledge_engine_validate_plan($rawPlan, $catalogue);
    $result = knowledge_engine_execute($plan);
    $answer = knowledge_engine_format($plan, $result);

    $elapsed = (int)round((microtime(true)-$started)*1000);

    // La réponse est enregistrée une seule fois.
    db()->prepare("
        INSERT INTO messages(conversation_id,role,content,provider,created_at)
        VALUES(?,?,?,?,NOW())
    ")->execute([
        $conversationId,
        'assistant',
        $answer,
        'local'
    ]);

    db()->prepare("
        UPDATE conversations SET updated_at=NOW() WHERE id=?
    ")->execute([$conversationId]);

    return [
        'answer'=>$answer,
        'provider'=>'local',
        'provider_label'=>'ATESOU IA · moteur métier local',
        'conversation_id'=>$conversationId,
        'latency_ms'=>$elapsed,
        'fallback_used'=>false,
        'memory_summary_updated'=>false
    ];
}
