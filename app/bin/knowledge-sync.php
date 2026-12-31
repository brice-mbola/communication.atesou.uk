<?php
declare(strict_types=1);

/*
 * ATESOU IA - Synchronisation locale des connaissances.
 * Sources MySQL : lecture seule.
 * Destination : MariaDB IA_communication.
 * Aucun appel à un fournisseur IA.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/../src/column-policy.php';

set_time_limit(0);
ini_set('memory_limit', '256M');

$lock = fopen('/tmp/atesou-knowledge-sync.lock', 'c');

if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Une synchronisation est déjà en cours.\n");
    exit(1);
}

$source = null;
$knowledge = null;
$runId = null;

$allowedSchemas = [
    'actionnaires',
    'employes',
    'gestion',
    'transport'
];

try {
    $source = new PDO(
        "mysql:host=".getenv('APPDB_HOST').
        ";port=".(getenv('APPDB_PORT') ?: 3306).
        ";charset=utf8mb4",
        getenv('APPDB_USER'),
        getenv('APPDB_PASSWORD'),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );

    $knowledge = new PDO(
        "mysql:host=".getenv('COMM_DB_HOST').
        ";port=".(getenv('COMM_DB_PORT') ?: 3306).
        ";dbname=".getenv('COMM_DB_NAME').
        ";charset=utf8mb4",
        getenv('COMM_DB_USER'),
        getenv('COMM_DB_PASSWORD'),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );

    $knowledge->exec("
        CREATE TEMPORARY TABLE IF NOT EXISTS tmp_knowledge_keys (
            source_key_hash CHAR(64) PRIMARY KEY
        ) ENGINE=InnoDB
    ");

    $knowledge->exec("
        INSERT INTO knowledge_sync_runs (status)
        VALUES ('running')
    ");

    $runId = (int)$knowledge->lastInsertId();

    $catalog = $knowledge->query("
        SELECT id, source_schema, source_table,
               primary_key_columns, allowed_columns
        FROM knowledge_sources
        ORDER BY source_schema, source_table
    ")->fetchAll(PDO::FETCH_ASSOC);

    $tablesProcessed = 0;
    $inserted = 0;
    $updated = 0;
    $deleted = 0;
    $errors = [];

    echo "===== ATESOU IA : SYNCHRONISATION =====\n";
    echo "Catalogue : ".count($catalog)." tables\n";

    foreach ($catalog as $item) {
        $schema = $item['source_schema'];
        $table = $item['source_table'];
        $sourceId = (int)$item['id'];

        try {
            if (!in_array($schema, $allowedSchemas, true)
                || !preg_match('/^[A-Za-z0-9_]+$/D', $table)) {
                throw new RuntimeException("Source non autorisée.");
            }

            // Table interdite : aucune copie, et purge d'une copie ancienne.
            if (table_blocked($schema, $table)) {
                $purge = $knowledge->prepare('DELETE FROM knowledge_records WHERE source_id=?');
                $purge->execute([$sourceId]);
                $deleted += $purge->rowCount();
                $knowledge->prepare("UPDATE knowledge_sources SET row_count=0, sync_status='blocked' WHERE id=?")
                    ->execute([$sourceId]);
                echo "$schema.$table | interdite, ignorée\n";
                continue;
            }

            $columns = json_decode(
                $item['allowed_columns'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            $primary = json_decode(
                $item['primary_key_columns'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (!is_array($columns) || !is_array($primary)
                || !$columns || count($primary) !== 1) {
                throw new RuntimeException(
                    "Structure de colonnes ou clé primaire non prise en charge."
                );
            }

            foreach ($columns as $column) {
                if (!column_storable($column)) {
                    throw new RuntimeException(
                        "Colonne interdite dans le catalogue."
                    );
                }
            }

            $pk = $primary[0];

            if (!in_array($pk, $columns, true)) {
                throw new RuntimeException(
                    "Clé primaire absente des colonnes autorisées."
                );
            }

            $quotedColumns = array_map(
                fn($column) => "`$column`",
                $columns
            );

            $qualified = "`$schema`.`$table`";
            $columnSql = implode(',', $quotedColumns);

            $knowledge->beginTransaction();

            $knowledge->exec("DELETE FROM tmp_knowledge_keys");

            $lastPk = null;
            $hasLastPk = false;
            $tableInserted = 0;
            $tableUpdated = 0;
            $tableRows = 0;

            while (true) {
                $sql = "SELECT $columnSql FROM $qualified";

                if ($hasLastPk) {
                    $sql .= " WHERE `$pk` > ?";
                }

                $sql .= " ORDER BY `$pk` LIMIT 500";

                $stmt = $source->prepare($sql);

                if ($hasLastPk) {
                    $stmt->execute([$lastPk]);
                } else {
                    $stmt->execute();
                }

                $batch = $stmt->fetchAll(PDO::FETCH_ASSOC);

                if (!$batch) {
                    break;
                }

                $rows = [];
                foreach ($batch as $row) {
                    $lastPk = $row[$pk];
                    $hasLastPk = true;

                    $sourceKey = json_encode([$pk => $lastPk], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                    $dataJson = json_encode(
                        $row,
                        JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
                        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    );
                    $rows[hash('sha256', $sourceKey)] = [$sourceKey, $dataJson, hash('sha256', $dataJson)];
                }

                // Quelques requêtes par lot de 500 lignes au lieu de deux par ligne.
                $hashes = array_map('strval', array_keys($rows));
                $in = implode(',', array_fill(0, count($hashes), '?'));
                $known = $knowledge->prepare(
                    "SELECT source_key_hash, row_hash FROM knowledge_records
                     WHERE source_id=? AND source_key_hash IN ($in)"
                );
                $known->execute(array_merge([$sourceId], $hashes));
                $existing = $known->fetchAll(PDO::FETCH_KEY_PAIR);

                $values = [];
                $changed = 0;
                foreach ($rows as $keyHash => [$sourceKey, $dataJson, $rowHash]) {
                    if (($existing[$keyHash] ?? null) === $rowHash) continue;
                    isset($existing[$keyHash]) ? $tableUpdated++ : $tableInserted++;
                    array_push($values, $sourceId, $sourceKey, (string)$keyHash, $dataJson, $rowHash);
                    $changed++;
                }
                if ($changed) {
                    $knowledge->prepare(
                        "INSERT INTO knowledge_records
                         (source_id, source_key, source_key_hash, data_json, row_hash, synced_at)
                         VALUES ".implode(',', array_fill(0, $changed, '(?,?,?,?,?,CURRENT_TIMESTAMP)'))."
                         ON DUPLICATE KEY UPDATE data_json=VALUES(data_json),
                         row_hash=VALUES(row_hash), synced_at=CURRENT_TIMESTAMP"
                    )->execute($values);
                }

                $knowledge->prepare(
                    "INSERT IGNORE INTO tmp_knowledge_keys (source_key_hash) VALUES ".
                    implode(',', array_fill(0, count($hashes), '(?)'))
                )->execute($hashes);
                $tableRows += count($batch);
            }

            // Supprime uniquement les copies dont la clé
            // n'existe plus dans la table source.
            $remove = $knowledge->prepare("
                DELETE r
                FROM knowledge_records r
                LEFT JOIN tmp_knowledge_keys k
                  ON BINARY k.source_key_hash = BINARY r.source_key_hash
                WHERE r.source_id = ?
                  AND k.source_key_hash IS NULL
            ");

            $remove->execute([$sourceId]);
            $tableDeleted = $remove->rowCount();

            $updateSource = $knowledge->prepare("
                UPDATE knowledge_sources
                SET row_count = ?,
                    last_sync_at = CURRENT_TIMESTAMP,
                    sync_status = 'success'
                WHERE id = ?
            ");

            $updateSource->execute([$tableRows, $sourceId]);

            $knowledge->commit();

            $tablesProcessed++;
            $inserted += $tableInserted;
            $updated += $tableUpdated;
            $deleted += $tableDeleted;

            echo "$schema.$table"
                ." | lignes=$tableRows"
                ." | nouvelles=$tableInserted"
                ." | modifiées=$tableUpdated"
                ." | supprimées=$tableDeleted"
                ." | OK\n";

        } catch (Throwable $e) {
            if ($knowledge->inTransaction()) {
                $knowledge->rollBack();
            }

            $errors[] = "$schema.$table : ".$e->getMessage();

            $failure = $knowledge->prepare("
                UPDATE knowledge_sources
                SET sync_status = 'error'
                WHERE id = ?
            ");
            $failure->execute([$sourceId]);

            echo "$schema.$table | ERREUR\n";
        }
    }

    $status = $errors ? 'completed_with_errors' : 'success';

    $finish = $knowledge->prepare("
        UPDATE knowledge_sync_runs
        SET finished_at = CURRENT_TIMESTAMP,
            status = ?,
            tables_processed = ?,
            records_inserted = ?,
            records_updated = ?,
            records_deleted = ?,
            errors = ?
        WHERE id = ?
    ");

    $finish->execute([
        $status,
        $tablesProcessed,
        $inserted,
        $updated,
        $deleted,
        $errors ? json_encode($errors, JSON_INVALID_UTF8_SUBSTITUTE) : null,
        $runId
    ]);

    echo "\n===== BILAN =====\n";
    echo "Tables traitées : $tablesProcessed/".count($catalog)."\n";
    echo "Nouvelles lignes : $inserted\n";
    echo "Lignes modifiées : $updated\n";
    echo "Lignes supprimées : $deleted\n";
    echo "Erreurs : ".count($errors)."\n";
    echo "Fournisseurs IA : désactivés\n";
    echo "Statut : $status\n";

    if ($errors) {
        exit(1);
    }

} catch (Throwable $e) {
    if ($knowledge instanceof PDO && $knowledge->inTransaction()) {
        $knowledge->rollBack();
    }

    if ($runId !== null && $knowledge instanceof PDO) {
        $finish = $knowledge->prepare("
            UPDATE knowledge_sync_runs
            SET finished_at = CURRENT_TIMESTAMP,
                status = 'failed',
                errors = ?
            WHERE id = ?
        ");
        $finish->execute([$e->getMessage(), $runId]);
    }

    fwrite(STDERR, "ERREUR GENERALE : ".$e->getMessage()."\n");
    exit(1);

} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
