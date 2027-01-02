<?php
declare(strict_types=1);

/**
 * Calcul déterministe du solde Gestion depuis knowledge_records.
 * Aucun accès en écriture aux bases métier.
 * Aucun envoi de données métier à un fournisseur IA.
 */
function knowledge_business_v3_balance_answer(string $question): ?string
{
    if (!preg_match('/\bsolde\b\s*(?:(?:de|du|des)\s+|d[\'’]\s*)?(.+)$/iu', $question, $match)) {
        return null;
    }

    $name = trim($match[1]);
    $name = preg_replace('/[?!.;,]+$/u', '', $name) ?? $name;
    $name = trim($name);

    if ($name === '' || mb_strlen($name) > 120) {
        return null;
    }

    $normalize = static function ($value): string {
        $value = mb_strtolower(trim((string)$value), 'UTF-8');
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($ascii !== false) {
            $value = $ascii;
        }
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? $value;
        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    };

    $wanted = $normalize($name);

    // Les quatre sources doivent être synchronisées et consultables.
    $required = [
        'tiers' => ['id', 'nom', 'type'],
        'transactions' => ['id', 'tiers_id', 'montant', 'statut'],
        'paiements' => ['id', 'transaction_id', 'montant'],
        'versements' => ['id', 'tiers_id', 'montant', 'type', 'statut']
    ];

    $sources = [];
    $stmt = db()->prepare("
        SELECT id, source_table, allowed_columns
        FROM knowledge_sources
        WHERE source_schema = 'gestion'
          AND source_table IN ('tiers','transactions','paiements','versements')
          AND search_enabled = 1
          AND sync_status = 'success'
    ");
    $stmt->execute();

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $source) {
        $table = (string)$source['source_table'];
        $columns = json_decode((string)$source['allowed_columns'], true);

        if (!isset($required[$table]) || !is_array($columns)) {
            continue;
        }

        if (array_diff($required[$table], $columns)) {
            continue;
        }

        $sources[$table] = (int)$source['id'];
    }

    foreach (array_keys($required) as $table) {
        if (!isset($sources[$table])) {
            return "Calcul du solde impossible : la source `gestion.".$table."` n'est pas disponible ou sa synchronisation est incomplète.";
        }
    }

    // Lecture exclusive des enregistrements déjà synchronisés.
    $records = [];
    $read = db()->prepare("
        SELECT data_json
        FROM knowledge_records
        WHERE source_id = ?
    ");

    foreach ($sources as $table => $sourceId) {
        $read->execute([$sourceId]);
        $records[$table] = [];

        while (($json = $read->fetchColumn()) !== false) {
            $row = json_decode((string)$json, true);
            if (is_array($row)) {
                $records[$table][] = $row;
            }
        }
    }

    // Recherche du tiers : correspondance exacte prioritaire.
    $exact = [];
    foreach ($records['tiers'] as $tier) {
        if (isset($tier['nom']) && $normalize($tier['nom']) === $wanted) {
            $exact[] = $tier;
        }
    }

    $matches = $exact;

    // À défaut, accepter une correspondance partielle uniquement si elle est unique.
    if (!$matches) {
        foreach ($records['tiers'] as $tier) {
            $candidate = $normalize($tier['nom'] ?? '');
            if ($candidate !== '' &&
                (str_contains($candidate, $wanted) || str_contains($wanted, $candidate))) {
                $matches[] = $tier;
            }
        }
    }

    if (count($matches) === 0) {
        return "Aucun tiers correspondant à **".$name."** n'a été trouvé dans les données Gestion synchronisées.";
    }

    if (count($matches) > 1) {
        $names = array_map(
            static fn($tier) => (string)($tier['nom'] ?? ''),
            $matches
        );
        return "Plusieurs tiers correspondent à **".$name."** : ".implode(', ', $names).". Précise le nom exact.";
    }

    $tier = $matches[0];
    $tierId = (string)$tier['id'];
    $tierName = (string)$tier['nom'];
    $tierType = mb_strtolower((string)($tier['type'] ?? ''));

    // Transactions validées du tiers.
    $validTransactions = [];
    $transactionTotal = 0.0;

    foreach ($records['transactions'] as $transaction) {
        if ((string)($transaction['tiers_id'] ?? '') !== $tierId ||
            mb_strtolower((string)($transaction['statut'] ?? '')) !== 'valide') {
            continue;
        }

        if (!is_numeric($transaction['montant'] ?? null)) {
            continue;
        }

        $transactionId = (string)($transaction['id'] ?? '');
        if ($transactionId === '') {
            continue;
        }

        $validTransactions[$transactionId] = true;
        $transactionTotal += (float)$transaction['montant'];
    }

    // Paiements directs liés aux transactions validées de ce tiers.
    $paymentTotal = 0.0;

    foreach ($records['paiements'] as $payment) {
        $transactionId = (string)($payment['transaction_id'] ?? '');

        if ($transactionId === '' ||
            !isset($validTransactions[$transactionId]) ||
            !is_numeric($payment['montant'] ?? null)) {
            continue;
        }

        $paymentTotal += (float)$payment['montant'];
    }

    // Versements validés : remboursement = montant négatif dans la formule.
    $signedVersements = 0.0;

    foreach ($records['versements'] as $versement) {
        if ((string)($versement['tiers_id'] ?? '') !== $tierId ||
            mb_strtolower((string)($versement['statut'] ?? '')) !== 'valide' ||
            !is_numeric($versement['montant'] ?? null)) {
            continue;
        }

        $amount = (float)$versement['montant'];
        $type = mb_strtolower((string)($versement['type'] ?? ''));

        $signedVersements += ($type === 'remboursement')
            ? -$amount
            : $amount;
    }

    $balance = round(
        $transactionTotal - $paymentTotal - $signedVersements,
        2
    );

    // Interprétation selon la règle Gestion client/fournisseur.
    if (abs($balance) < 0.005) {
        $state = 'Solde soldé';
    } elseif ($tierType === 'client') {
        $state = $balance > 0 ? 'Il nous doit' : 'Nous lui devons';
    } elseif (in_array($tierType, ['fournisseur', 'supplier'], true)) {
        $state = $balance > 0 ? 'Nous lui devons' : 'Il nous doit';
    } else {
        $state = $balance > 0 ? 'Solde débiteur' : 'Solde créditeur';
    }

    $formatted = number_format(abs($balance), 2, ',', ' ');

    return "### Solde de ".$tierName."\n\n".
        "**".$formatted." Ar**\n\n".
        $state.".\n\n".
        "Détail du calcul local :\n".
        "- Transactions validées : ".number_format($transactionTotal, 2, ',', ' ')." Ar\n".
        "- Paiements directs validés : ".number_format($paymentTotal, 2, ',', ' ')." Ar\n".
        "- Versements signés validés : ".number_format($signedVersements, 2, ',', ' ')." Ar\n\n".
        "Source : données Gestion synchronisées dans `IA_communication`. Aucun fournisseur IA utilisé.";
}
