<?php
declare(strict_types=1);

require_once __DIR__ . '/SchemaCatalog.php';

final class BusinessQueryEngine
{
    private PDO $pdo;
    private array $catalog;

    public function __construct()
    {
        $this->pdo = DatabaseManager::connection();
        $this->catalog = (new SchemaCatalog())->build();
    }

    private function id(string $value): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $value)) {
            throw new InvalidArgumentException('Identifiant SQL invalide.');
        }

        return '`' . $value . '`';
    }

    public function catalogue(): array
    {
        $tables = [];
        $relations = [];

        foreach ($this->catalog as $database => $items) {
            foreach ($items as $table => $metadata) {
                $tables[] = [
                    'schema' => $database,
                    'table' => $table,
                    'columns' => array_keys($metadata['columns'])
                ];

                foreach ($metadata['relationships'] as $relation) {
                    if ($relation['status'] !== 'confirmed'
                        || table_blocked($relation['references_database'], $relation['references_table'])) {
                        continue;
                    }

                    $relations[] = [
                        'source_schema' => $database,
                        'source_table' => $table,
                        'source_column' => $relation['column'],
                        'target_schema' => $relation['references_database'],
                        'target_table' => $relation['references_table'],
                        'target_column' => $relation['references_column']
                    ];
                }
            }
        }

        return [
            'tables' => $tables,
            'relations' => $relations
        ];
    }

    private function columnExists(
        string $database,
        string $table,
        string $column
    ): bool {
        return isset($this->catalog[$database][$table]['columns'][$column]);
    }

    private function confirmedRelation(
        array $left,
        array $right
    ): bool {
        foreach ($this->catalog as $database => $tables) {
            foreach ($tables as $table => $metadata) {
                foreach ($metadata['relationships'] as $relation) {
                    if ($relation['status'] !== 'confirmed') {
                        continue;
                    }

                    $forward =
                        $left === [
                            $database,
                            $table,
                            $relation['column']
                        ]
                        && $right === [
                            $relation['references_database'],
                            $relation['references_table'],
                            $relation['references_column']
                        ];

                    $reverse =
                        $right === [
                            $database,
                            $table,
                            $relation['column']
                        ]
                        && $left === [
                            $relation['references_database'],
                            $relation['references_table'],
                            $relation['references_column']
                        ];

                    if ($forward || $reverse) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function references(array $from, string $column, array $to, string $target): bool
    {
        foreach ($this->catalog[$from['schema']][$from['table']]['relationships'] as $r) {
            if ($r['status'] === 'confirmed' && $r['column'] === $column
                && $r['references_database'] === $to['schema']
                && $r['references_table'] === $to['table']
                && $r['references_column'] === $target) {
                return true;
            }
        }
        return false;
    }

    private function resolveField(string $field, array $aliases): array
    {
        $parts = explode('.', $field);

        if (count($parts) !== 2) {
            throw new RuntimeException('Champ SQL mal formé.');
        }

        [$alias, $column] = $parts;

        if (!isset($aliases[$alias])) {
            throw new RuntimeException('Alias SQL inconnu.');
        }

        $table = $aliases[$alias];

        if (!$this->columnExists(
            $table['schema'],
            $table['table'],
            $column
        )) {
            throw new RuntimeException('Colonne SQL non autorisée.');
        }

        return [$alias, $column, $table];
    }

    public function validate(array $plan): array
    {
        $operation = $plan['operation'] ?? null;

        if (!in_array($operation, ['count', 'sum', 'avg', 'list'], true)) {
            throw new RuntimeException('Opération non autorisée.');
        }

        $tables = $plan['tables'] ?? [];

        if (!is_array($tables) || count($tables) < 1 || count($tables) > 5) {
            throw new RuntimeException('Nombre de tables invalide.');
        }

        $aliases = [];

        foreach ($tables as $table) {
            if (!is_array($table)) {
                throw new RuntimeException('Déclaration de table invalide.');
            }

            $database = (string)($table['schema'] ?? '');
            $name = (string)($table['table'] ?? '');
            $alias = (string)($table['alias'] ?? '');

            DatabaseManager::validateDatabase($database);

            if (
                !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,30}$/', $alias)
                || isset($aliases[$alias])
                || !isset($this->catalog[$database][$name])
            ) {
                throw new RuntimeException('Table ou alias non autorisé.');
            }

            $aliases[$alias] = [
                'schema' => $database,
                'table' => $name
            ];
        }

        $joins = $plan['joins'] ?? [];

        if (!is_array($joins) || count($joins) > 4) {
            throw new RuntimeException('Nombre de jointures invalide.');
        }

        $validatedJoins = [];
        $connected = [array_key_first($aliases) => true];

        foreach ($joins as $join) {
            if (!is_array($join)) {
                throw new RuntimeException('Jointure mal formée.');
            }

            [$la, $lc, $lt] = $this->resolveField(
                (string)($join['left'] ?? ''),
                $aliases
            );

            [$ra, $rc, $rt] = $this->resolveField(
                (string)($join['right'] ?? ''),
                $aliases
            );

            if ($la === $ra || !$this->confirmedRelation(
                [$lt['schema'], $lt['table'], $lc],
                [$rt['schema'], $rt['table'], $rc]
            )) {
                throw new RuntimeException(
                    'Jointure refusée : relation non confirmée.'
                );
            }

            $validatedJoins[] = [
                'left' => $la . '.' . $lc,
                'right' => $ra . '.' . $rc
            ];
        }

        if (count($aliases) > 1 && count($validatedJoins) !== count($aliases) - 1) {
            throw new RuntimeException('Le plan doit relier toutes les tables.');
        }

        // Vérifie que toutes les tables sont réellement connectées.
        $changed = true;

        while ($changed) {
            $changed = false;

            foreach ($validatedJoins as $join) {
                [$leftAlias] = explode('.', $join['left'], 2);
                [$rightAlias] = explode('.', $join['right'], 2);

                if (isset($connected[$leftAlias]) && !isset($connected[$rightAlias])) {
                    $connected[$rightAlias] = true;
                    $changed = true;
                } elseif (isset($connected[$rightAlias]) && !isset($connected[$leftAlias])) {
                    $connected[$leftAlias] = true;
                    $changed = true;
                }
            }
        }

        if (count($connected) !== count($aliases)) {
            throw new RuntimeException('Jointure incomplète ou tables isolées.');
        }

        $column = $plan['column'] ?? null;

        if (in_array($operation, ['sum', 'avg'], true)) {
            if (!is_string($column)) {
                throw new RuntimeException('Colonne de calcul absente.');
            }

            $this->resolveField($column, $aliases);
        }

        // Une somme ne doit pas répéter une ligne : depuis la table additionnée,
        // chaque jointure doit aller vers la table référencée (plusieurs vers un).
        if (in_array($operation, ['sum', 'avg'], true)) {
            $reached = [explode('.', $column)[0] => true];
            do {
                $grown = false;
                foreach ($validatedJoins as $join) {
                    foreach ([[$join['left'], $join['right']], [$join['right'], $join['left']]] as [$from, $to]) {
                        [$fa, $fc] = explode('.', $from);
                        [$ta, $tc] = explode('.', $to);
                        if (isset($reached[$fa]) && !isset($reached[$ta])
                            && $this->references($aliases[$fa], $fc, $aliases[$ta], $tc)) {
                            $reached[$ta] = $grown = true;
                        }
                    }
                }
            } while ($grown);
            if (count($reached) !== count($aliases)) {
                throw new RuntimeException('Somme refusée : la jointure compterait des montants plusieurs fois.');
            }
        }

        $fields = $plan['fields'] ?? [];

        if ($operation === 'list') {
            if (!is_array($fields) || !$fields || count($fields) > 12) {
                throw new RuntimeException('Champs de liste invalides.');
            }

            foreach ($fields as $field) {
                if (!is_string($field)) {
                    throw new RuntimeException('Champ de liste invalide.');
                }

                $this->resolveField($field, $aliases);
            }
        } else {
            $fields = [];
        }

        $filters = $plan['filters'] ?? [];

        if (!is_array($filters) || count($filters) > 12) {
            throw new RuntimeException('Filtres invalides.');
        }

        $validatedFilters = [];

        foreach ($filters as $filter) {
            if (!is_array($filter)) {
                throw new RuntimeException('Filtre mal formé.');
            }

            $field = (string)($filter['field'] ?? '');
            $operator = $filter['operator'] ?? null;

            $this->resolveField($field, $aliases);

            if (!in_array(
                $operator,
                ['eq', 'contains', 'gt', 'gte', 'lt', 'lte', 'between'],
                true
            )) {
                throw new RuntimeException('Opérateur non autorisé.');
            }

            if (!array_key_exists('value', $filter)
                || (!is_scalar($filter['value']) && $filter['value'] !== null)) {
                throw new RuntimeException('Valeur de filtre invalide.');
            }

            if ($operator === 'between' &&
                (!array_key_exists('value2', $filter)
                || (!is_scalar($filter['value2']) && $filter['value2'] !== null))) {
                throw new RuntimeException('Bornes invalides.');
            }

            $validatedFilters[] = [
                'field' => $field,
                'operator' => $operator,
                'value' => $filter['value'],
                'value2' => $filter['value2'] ?? null
            ];
        }

        $primary = reset($aliases);

        return [
            '_sql_engine' => true,
            'operation' => $operation,
            'tables' => $aliases,
            'joins' => $validatedJoins,
            'column' => $column,
            'fields' => $fields,
            'filters' => $validatedFilters,
            'limit' => max(1, min(30, (int)($plan['limit'] ?? 10))),
            'schema' => $primary['schema'],
            'table' => $primary['table']
        ];
    }

    public function execute(array $plan): array
    {
        if (empty($plan['_sql_engine'])) {
            throw new RuntimeException('Plan SQL non validé.');
        }

        $aliases = $plan['tables'];
        $firstAlias = array_key_first($aliases);
        $first = $aliases[$firstAlias];

        $from = $this->id($first['schema']) . '.' .
            $this->id($first['table']) . ' AS ' . $this->id($firstAlias);

        $joined = [$firstAlias => true];
        $pending = $plan['joins'];

        while ($pending) {
            $progress = false;

            foreach ($pending as $index => $join) {
                [$la, $lc] = explode('.', $join['left'], 2);
                [$ra, $rc] = explode('.', $join['right'], 2);

                if (isset($joined[$la]) && !isset($joined[$ra])) {
                    $newAlias = $ra;
                    $newColumn = $rc;
                    $oldAlias = $la;
                    $oldColumn = $lc;
                } elseif (isset($joined[$ra]) && !isset($joined[$la])) {
                    $newAlias = $la;
                    $newColumn = $lc;
                    $oldAlias = $ra;
                    $oldColumn = $rc;
                } else {
                    continue;
                }

                $table = $aliases[$newAlias];

                $from .= ' INNER JOIN ' .
                    $this->id($table['schema']) . '.' .
                    $this->id($table['table']) . ' AS ' .
                    $this->id($newAlias) . ' ON ' .
                    $this->id($oldAlias) . '.' .
                    $this->id($oldColumn) . ' = ' .
                    $this->id($newAlias) . '.' .
                    $this->id($newColumn);

                $joined[$newAlias] = true;
                unset($pending[$index]);
                $progress = true;
            }

            if (!$progress) {
                throw new RuntimeException('Impossible de construire les jointures SQL.');
            }
        }

        $where = [];
        $params = [];

        foreach ($plan['filters'] as $filter) {
            [$alias, $column] = explode('.', $filter['field'], 2);
            $field = $this->id($alias) . '.' . $this->id($column);
            $operator = $filter['operator'];
            $value = $filter['value'];

            if ($operator === 'eq' && $value === null) {
                $where[] = $field . ' IS NULL';
                continue;
            }

            // Colonne date et heure comparée à un jour : le jour entier compte.
            $meta = $this->catalog[$aliases[$alias]['schema']][$aliases[$alias]['table']]['columns'][$column];
            $isDay = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v);
            if (preg_match('/^(datetime|timestamp)/i', $meta['type']) && $isDay($value)) {
                $next = fn(string $d) => (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d');
                $bounds = match ($operator) {
                    'eq' => [['>=', $value], ['<', $next($value)]],
                    'between' => $isDay($filter['value2']) ? [['>=', $value], ['<', $next($filter['value2'])]] : null,
                    'lte' => [['<', $next($value)]],
                    'gt' => [['>=', $next($value)]],
                    default => null,
                };
                if ($bounds) {
                    foreach ($bounds as [$sign, $bound]) {
                        $p = ':p' . count($params);
                        $where[] = $field . ' ' . $sign . ' ' . $p;
                        $params[$p] = $bound;
                    }
                    continue;
                }
            }

            $placeholder = ':p' . count($params);

            if ($operator === 'contains') {
                $where[] = $field . ' LIKE ' . $placeholder;
                $params[$placeholder] = '%' . str_replace(
                    ['\\', '%', '_'],
                    ['\\\\', '\\%', '\\_'],
                    (string)$value
                ) . '%';
            } elseif ($operator === 'between') {
                $second = ':p' . (count($params) + 1);
                $where[] = $field . ' BETWEEN ' . $placeholder . ' AND ' . $second;
                $params[$placeholder] = $value;
                $params[$second] = $filter['value2'];
            } else {
                $sqlOperator = [
                    'eq' => '=',
                    'gt' => '>',
                    'gte' => '>=',
                    'lt' => '<',
                    'lte' => '<='
                ][$operator];

                $where[] = $field . ' ' . $sqlOperator . ' ' . $placeholder;
                $params[$placeholder] = $value;
            }
        }

        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $operation = $plan['operation'];

        if ($operation === 'count') {
            $select = 'COUNT(*)';
        } elseif (in_array($operation, ['sum', 'avg'], true)) {
            [$alias, $column] = explode('.', $plan['column'], 2);
            $field = $this->id($alias) . '.' . $this->id($column);
            $select = strtoupper($operation) . '(' . $field . ')';
        } else {
            $selectParts = [];

            foreach ($plan['fields'] as $fieldName) {
                [$alias, $column] = explode('.', $fieldName, 2);
                $selectParts[] = $this->id($alias) . '.' .
                    $this->id($column) . ' AS ' .
                    $this->id($alias . '__' . $column);
            }

            $select = implode(', ', $selectParts);
        }

        if ($operation === 'list') {
            $countSql = 'SELECT COUNT(*) FROM ' . $from . $whereSql;
            $countStmt = $this->pdo->prepare($countSql);
            $countStmt->execute($params);
            $total = (int)$countStmt->fetchColumn();

            $sql = 'SELECT ' . $select . ' FROM ' . $from .
                $whereSql . ' LIMIT ' . (int)$plan['limit'];

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            $rows = [];

            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $safe = [];

                foreach ($row as $key => $value) {
                    $safe[str_replace('__', '.', $key)] = $value;
                }

                $rows[] = $safe;
            }

            return [
                'operation' => 'list',
                'value' => $total,
                'rows' => $rows,
                'scanned' => $total
            ];
        }

        $sql = 'SELECT ' . $select . ' AS result_value FROM ' .
            $from . $whereSql;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();

        $result = [
            'operation' => $operation,
            'value' => $value,
            'rows' => [],
            'scanned' => 0
        ];

        if (in_array($operation, ['sum', 'avg'], true)) {
            [$alias, $column] = explode('.', $plan['column'], 2);

            $countSql = 'SELECT COUNT(' .
                $this->id($alias) . '.' . $this->id($column) .
                ') FROM ' . $from . $whereSql;

            $countStmt = $this->pdo->prepare($countSql);
            $countStmt->execute($params);
            $result['numeric_count'] = (int)$countStmt->fetchColumn();
        }

        return $result;
    }
}
