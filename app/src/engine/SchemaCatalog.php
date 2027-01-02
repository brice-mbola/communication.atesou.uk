<?php
declare(strict_types=1);

require_once __DIR__ . '/KnowledgeRepository.php';
require_once __DIR__ . '/RelationRegistry.php';

final class SchemaCatalog
{
    private PDO $pdo;
    private KnowledgeRepository $repository;

    public function __construct()
    {
        $this->pdo = DatabaseManager::connection();
        $this->repository = new KnowledgeRepository();
    }

    public function build(): array
    {
        $catalog = [];

        // 1. Découverte des bases, tables et colonnes autorisées.
        foreach ($this->repository->databases() as $database) {
            $catalog[$database] = [];

            foreach ($this->repository->tables($database) as $table) {
                if (table_blocked($database, $table)) continue;
                $stmt = $this->pdo->prepare(
                    'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE,
                            IS_NULLABLE, COLUMN_KEY, EXTRA
                     FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = :db
                       AND TABLE_NAME = :table
                     ORDER BY ORDINAL_POSITION'
                );

                $stmt->execute([
                    'db' => $database,
                    'table' => $table
                ]);

                $columns = [];

                foreach ($stmt->fetchAll() as $column) {
                    $name = $column['COLUMN_NAME'];

                    if (preg_match(COLUMN_SQL_SECRET, $name)) {
                        continue;
                    }

                    $columns[$name] = [
                        'type' => $column['COLUMN_TYPE'],
                        'nullable' => $column['IS_NULLABLE'] === 'YES',
                        'key' => $column['COLUMN_KEY'],
                        'extra' => $column['EXTRA']
                    ];
                }

                $catalog[$database][$table] = [
                    'columns' => $columns,
                    'relationships' => []
                ];
            }
        }

        // 2. Relations déclarées comme clés étrangères dans MySQL.
        $stmt = $this->pdo->query(
            'SELECT
                TABLE_SCHEMA,
                TABLE_NAME,
                COLUMN_NAME,
                REFERENCED_TABLE_SCHEMA,
                REFERENCED_TABLE_NAME,
                REFERENCED_COLUMN_NAME,
                CONSTRAINT_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME'
        );

        foreach ($stmt->fetchAll() as $relation) {
            $db = $relation['TABLE_SCHEMA'];
            $table = $relation['TABLE_NAME'];
            $column = $relation['COLUMN_NAME'];

            if (!isset($catalog[$db][$table]['columns'][$column])) {
                continue;
            }

            $catalog[$db][$table]['relationships'][] = [
                'column' => $column,
                'references_database' => $relation['REFERENCED_TABLE_SCHEMA'],
                'references_table' => $relation['REFERENCED_TABLE_NAME'],
                'references_column' => $relation['REFERENCED_COLUMN_NAME'],
                'constraint' => $relation['CONSTRAINT_NAME'],
                'status' => 'confirmed',
                'origin' => 'mysql_constraint',
                'evidence' => 'Clé étrangère déclarée dans MySQL.'
            ];
        }

        // 3. Relations métier documentées dans RelationRegistry.
        foreach (RelationRegistry::all() as $relation) {
            $source = $relation['source'];
            $target = $relation['target'];

            $db = $source['database'];
            $table = $source['table'];
            $column = $source['column'];

            if (!isset($catalog[$db][$table]['columns'][$column])) {
                continue;
            }

            // Ne pas dupliquer une relation déjà fournie par MySQL.
            $alreadyExists = false;

            foreach ($catalog[$db][$table]['relationships'] as $existing) {
                if (
                    $existing['column'] === $column
                    && $existing['references_database'] === $target['database']
                    && $existing['references_table'] === $target['table']
                    && $existing['references_column'] === $target['column']
                ) {
                    $alreadyExists = true;
                    break;
                }
            }

            if ($alreadyExists) {
                continue;
            }

            $catalog[$db][$table]['relationships'][] = [
                'column' => $column,
                'references_database' => $target['database'],
                'references_table' => $target['table'],
                'references_column' => $target['column'],
                'constraint' => null,
                'status' => $relation['status'],
                'origin' => 'relation_registry',
                'evidence' => $relation['evidence']
            ];
        }

        return $catalog;
    }
}
