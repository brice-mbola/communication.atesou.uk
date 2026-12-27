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
