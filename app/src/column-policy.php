<?php
declare(strict_types=1);

/* Source unique des règles de colonnes et de tables. */

const COLUMN_SECRET = '/password|passwd|pwd|mdp|secret|token|hash|api[_-]?key|private[_-]?key|credential|auth|login|device_unique_id/i';

/* Filet de sécurité : jamais envoyées à un fournisseur, même si autorisées. */
const COLUMN_PERSONAL = '/phone|telephone|email|address|adresse|photo|salary|salaire|reference|user_id|created_by|updated_by|annule_par|valide_par|cree_par|convoyeur_id/i';

/* Moteur SQL (lecture directe) : secrets jamais lus. */
const COLUMN_SQL_SECRET = '/password|passwd|pwd|mdp|mot[_-]?de[_-]?passe|secret|token|hash|api[_-]?key|private[_-]?key|credential/i';

const BLOCKED_TABLES = [
    'actionnaires.audit_log',
    'actionnaires.login_attempts',
    'actionnaires.users',
    'gestion.users',
    'gestion.parametres',
    'transport.transport_gps_devices',
];

function table_blocked(string $schema, string $table): bool {
    return in_array(strtolower($schema.'.'.$table), BLOCKED_TABLES, true);
}

function column_name_valid(mixed $c): bool {
    return is_string($c) && preg_match('/^[A-Za-z0-9_]+$/D', $c) === 1;
}

function column_storable(mixed $c): bool {
    return column_name_valid($c) && !preg_match(COLUMN_SECRET, $c);
}

function column_sendable(mixed $c): bool {
    return column_storable($c) && !preg_match(COLUMN_PERSONAL, $c);
}

function json_list(?string $json): array {
    $v = json_decode((string)$json, true);
    return is_array($v) ? array_values($v) : [];
}
