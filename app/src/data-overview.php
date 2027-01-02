<?php
declare(strict_types=1);

require_once __DIR__.'/engine/DatabaseManager.php';
require_once __DIR__.'/column-policy.php';

/** Noms des tables utiles. Aucune ligne métier n'est lue. */
function data_overview(): array {
    $data = ['databases'=>[], 'error'=>null];
    try {
        $rows = DatabaseManager::connection()->query(
            "SELECT table_schema s, table_name t, COUNT(*) n FROM information_schema.columns
             WHERE table_schema IN ('actionnaires','employes','gestion','transport')
             GROUP BY table_schema, table_name ORDER BY table_schema, table_name"
        )->fetchAll();
        foreach ($rows as $r) {
            if (!table_blocked($r['s'], $r['t'])) $data['databases'][$r['s']][$r['t']] = $r['n'];
        }
    } catch (Throwable $e) {
        error_log('[ATESOU donnees] '.$e->getMessage());
        $data['error'] = 'Bases métier inaccessibles. Voir le journal du conteneur.';
    }
    return $data;
}
