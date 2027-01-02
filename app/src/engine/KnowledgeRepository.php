<?php
declare(strict_types=1);

require_once __DIR__ . '/DatabaseManager.php';
require_once __DIR__ . '/../column-policy.php';

final class KnowledgeRepository
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = DatabaseManager::connection();
    }

    private function blockedColumn(string $column): bool
    {
        return (bool) preg_match(COLUMN_SQL_SECRET, $column);
    }

    private function identifier(string $name): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            throw new InvalidArgumentException('Identifiant SQL invalide.');
        }

        return '`' . $name . '`';
    }

    public function databases(): array
    {
        return DatabaseManager::allowedDatabases();
    }

    public function tables(string $database): array
    {
        DatabaseManager::validateDatabase($database);

        $stmt = $this->pdo->prepare(
            'SELECT TABLE_NAME
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = :db
             AND TABLE_TYPE = "BASE TABLE"
             ORDER BY TABLE_NAME'
        );

        $stmt->execute(['db' => $database]);

        return array_column($stmt->fetchAll(), 'TABLE_NAME');
    }

    public function columns(string $database, string $table): array
    {
        DatabaseManager::validateDatabase($database);

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = :db
             AND TABLE_NAME = :table
             ORDER BY ORDINAL_POSITION'
        );

        $stmt->execute([
            'db' => $database,
            'table' => $table
        ]);

        return array_values(array_filter(
            array_column($stmt->fetchAll(), 'COLUMN_NAME'),
            fn(string $column): bool => !$this->blockedColumn($column)
        ));
    }

    public function select(
        string $database,
        string $table,
        array $columns = [],
        array $filters = [],
        int $limit = 100
    ): array {
        DatabaseManager::validateDatabase($database);

        $available = $this->columns($database, $table);

        if (!$available) {
            throw new RuntimeException(
                'Table inconnue ou aucune colonne autorisée.'
            );
        }

        if (!$columns) {
            $columns = $available;
        }

        foreach ($columns as $column) {
            if (!is_string($column)
                || !in_array($column, $available, true)
                || $this->blockedColumn($column)) {
                throw new InvalidArgumentException(
                    'Colonne non autorisée : ' . (string)$column
                );
            }
        }

        $limit = max(1, min($limit, 500));

        $sqlColumns = implode(
            ', ',
            array_map(fn($c) => $this->identifier($c), $columns)
        );

        $sql = 'SELECT ' . $sqlColumns .
            ' FROM ' . $this->identifier($database) .
            '.' . $this->identifier($table);

        $conditions = [];
        $params = [];

        foreach ($filters as $column => $value) {
            if (!is_string($column)
                || !in_array($column, $available, true)) {
                throw new InvalidArgumentException(
                    'Filtre non autorisé.'
                );
            }

            $quoted = $this->identifier($column);

            if ($value === null) {
                $conditions[] = $quoted . ' IS NULL';
            } else {
                $placeholder = ':p' . count($params);
                $conditions[] = $quoted . ' = ' . $placeholder;
                $params[$placeholder] = $value;
            }
        }

        if ($conditions) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' LIMIT ' . $limit;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }
}
