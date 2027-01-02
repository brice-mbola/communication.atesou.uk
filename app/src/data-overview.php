<?php
declare(strict_types=1);

require_once __DIR__.'/engine/DatabaseManager.php';

/** Noms des tables et état de la copie. Aucune ligne métier n'est lue. */
function data_overview(): array {
    $data = ['databases'=>[], 'error'=>null, 'lastRun'=>null, 'sources'=>[]];
    try {
        $rows = DatabaseManager::connection()->query(
            "SELECT table_schema s, table_name t, COUNT(*) n FROM information_schema.columns
             WHERE table_schema IN ('actionnaires','employes','gestion','transport')
             GROUP BY table_schema, table_name ORDER BY table_schema, table_name"
        )->fetchAll();
        foreach ($rows as $r) $data['databases'][$r['s']][$r['t']] = $r['n'];
    } catch (Throwable $e) {
        error_log('[ATESOU donnees] '.$e->getMessage());
        $data['error'] = 'Bases métier inaccessibles. Voir le journal du conteneur.';
    }
    try {
        $data['lastRun'] = db()->query('SELECT started_at, status FROM knowledge_sync_runs ORDER BY id DESC LIMIT 1')->fetch() ?: null;
        $data['sources'] = db()->query('SELECT source_schema, source_table, row_count, sync_status FROM knowledge_sources ORDER BY source_schema, source_table')->fetchAll();
    } catch (PDOException $e) {
        error_log('[ATESOU donnees] '.$e->getMessage());
    }
    return $data;
}
