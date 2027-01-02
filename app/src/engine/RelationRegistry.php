<?php
declare(strict_types=1);

/**
 * Registre des relations entre les bases métier ATESOU.
 *
 * Ce fichier décrit les relations ; il ne modifie aucune base métier.
 * Les relations candidates ne doivent pas être utilisées automatiquement
 * pour construire des JOIN sans vérification supplémentaire.
 */
final class RelationRegistry
{
    private const RELATIONS = [
        // Relations confirmées par le code de l'application Transport.
        [
            'source' => ['database' => 'transport', 'table' => 'transport_etapes', 'column' => 'transaction_id'],
            'target' => ['database' => 'gestion', 'table' => 'transactions', 'column' => 'id'],
            'status' => 'confirmed',
            'evidence' => 'Transport/Voyage.php : création et lecture via Gestion::run/Gestion::all.',
        ],
        [
            'source' => ['database' => 'transport', 'table' => 'transport_etapes', 'column' => 'societe_id'],
            'target' => ['database' => 'gestion', 'table' => 'tiers', 'column' => 'id'],
            'status' => 'confirmed',
            'evidence' => 'Transport/Voyage.php : tiersInfo() recherche les sociétés dans gestion.tiers.',
        ],
        [
            'source' => ['database' => 'transport', 'table' => 'transport_etapes', 'column' => 'avance_caisse_id'],
            'target' => ['database' => 'transport', 'table' => 'transport_caisse', 'column' => 'id'],
            'status' => 'confirmed',
            'evidence' => 'Transport/Voyage.php : ajusterAvance() enregistre l’identifiant de transport_caisse.',
        ],
        [
            'source' => ['database' => 'transport', 'table' => 'transport_voyages', 'column' => 'convoyeur_id'],
            'target' => ['database' => 'gestion', 'table' => 'users', 'column' => 'id'],
            'status' => 'confirmed',
            'evidence' => 'Transport/Voyage.php : convoyeurs() et userNames() lisent gestion.users.',
        ],
        [
            'source' => ['database' => 'transport', 'table' => 'transport_caisse', 'column' => 'user_id'],
            'target' => ['database' => 'gestion', 'table' => 'users', 'column' => 'id'],
            'status' => 'confirmed',
            'evidence' => 'Transport/Voyage.php : userNames() résout les auteurs depuis gestion.users.',
        ],
        [
            'source' => ['database' => 'gestion', 'table' => 'produits', 'column' => 'unite_id'],
            'target' => ['database' => 'gestion', 'table' => 'unites', 'column' => 'id'],
            'status' => 'confirmed',
            'evidence' => 'Code Gestion : jointure produits.unite_id avec unites.id.',
        ],

        // Relations cohérentes avec les données, à confirmer par le code métier.
        [
            'source' => ['database' => 'gestion', 'table' => 'caisse', 'column' => 'user_id'],
            'target' => ['database' => 'gestion', 'table' => 'users', 'column' => 'id'],
            'status' => 'candidate',
            'evidence' => 'Contrôle des données : 14 identifiants renseignés, 14 correspondances.',
        ],
        [
            'source' => ['database' => 'gestion', 'table' => 'versements', 'column' => 'user_id'],
            'target' => ['database' => 'gestion', 'table' => 'users', 'column' => 'id'],
            'status' => 'candidate',
            'evidence' => 'Contrôle des données : 7 identifiants renseignés, 7 correspondances.',
        ],
        [
            'source' => ['database' => 'employes', 'table' => 'paies', 'column' => 'caisse_id'],
            'target' => ['database' => 'gestion', 'table' => 'caisse', 'column' => 'id'],
            'status' => 'candidate',
            'evidence' => 'Contrôle des données : 1 identifiant renseigné, 1 correspondance.',
        ],
    ];

    public static function all(?string $status = null): array
    {
        if ($status === null) {
            return self::RELATIONS;
        }

        return array_values(array_filter(
            self::RELATIONS,
            static fn(array $relation): bool => $relation['status'] === $status
        ));
    }

    public static function confirmed(): array
    {
        return self::all('confirmed');
    }

    public static function candidates(): array
    {
        return self::all('candidate');
    }

    public static function fromColumn(
        string $database,
        string $table,
        string $column,
        bool $confirmedOnly = true
    ): ?array {
        foreach (self::RELATIONS as $relation) {
            if (
                $confirmedOnly && $relation['status'] !== 'confirmed'
            ) {
                continue;
            }

            if (
                $relation['source']['database'] === $database
                && $relation['source']['table'] === $table
                && $relation['source']['column'] === $column
            ) {
                return $relation;
            }
        }

        return null;
    }

    public static function summary(): array
    {
        return [
            'total' => count(self::RELATIONS),
            'confirmed' => count(self::confirmed()),
            'candidates' => count(self::candidates()),
        ];
    }
}
