<?php
declare(strict_types=1);

/**
 * Fonctions des boutons : requêtes SQL fixes, en lecture seule, sans IA.
 * Aucune partie du SQL ne vient de l'utilisateur.
 */
require_once __DIR__.'/engine/DatabaseManager.php';

const FUNCTIONS = [
    'synthese' => 'Synthèse du mois',
    'voyages' => 'Voyages du mois',
    'transactions' => 'Ventes et achats du mois',
    'caisse' => 'Caisse du mois',
    'versements' => 'Versements et paies',
    'camions' => 'Camions',
    'employes' => 'Employés',
    'solde' => 'Solde d’un client ou fournisseur',
];

function fn_rows(string $sql, array $args = []): array {
    $q = DatabaseManager::connection()->prepare($sql);
    $q->execute($args);
    return $q->fetchAll();
}

function fn_money(mixed $v): string {
    return number_format((float)$v, 2, ',', ' ').' Ar';
}

/** [premier jour, premier jour du mois suivant] pour "AAAA-MM". */
function fn_month(string $month): array {
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)) throw new DomainException('Mois invalide.');
    $start = new DateTimeImmutable($month.'-01');
    return [$start->format('Y-m-d'), $start->modify('+1 month')->format('Y-m-d')];
}

function fn_transactions(array $p): string {
    $rows = fn_rows("SELECT type, statut, COUNT(*) n, COALESCE(SUM(montant),0) total, COALESCE(SUM(prix_a_confirmer=1),0) a_confirmer
        FROM gestion.transactions WHERE date >= ? AND date < ? GROUP BY type, statut", $p);
    $out = [];
    foreach (['vente'=>'Ventes', 'achat'=>'Achats'] as $type => $label) {
        $n = 0; $total = 0; $confirm = 0; $cancelled = 0;
        foreach ($rows as $r) {
            if ($r['type'] !== $type) continue;
            if ($r['statut'] === 'valide') { $n = $r['n']; $total = $r['total']; $confirm = $r['a_confirmer']; }
            else $cancelled = $r['n'];
        }
        $out[] = "$label validées : $n, ".fn_money($total).
            ($confirm ? " (dont $confirm à prix non confirmé)" : '').($cancelled ? " ; annulées : $cancelled" : '');
    }
    return implode("\n", $out);
}

function fn_voyages(array $p, bool $list): string {
    $c = fn_rows("SELECT COALESCE(SUM(statut='valide'),0) valides, COALESCE(SUM(statut='brouillon'),0) brouillons
        FROM transport.transport_voyages WHERE date >= ? AND date < ?", $p)[0];
    $t = fn_rows("SELECT COALESCE(SUM(e.fret),0) fret, COALESCE(SUM(e.fret_paye),0) paye, COALESCE(SUM(e.gasoil),0) gasoil,
            COALESCE(SUM(e.deplacement),0) deplacement, COALESCE(SUM(e.docker),0) docker
        FROM transport.transport_etapes e JOIN transport.transport_voyages v ON v.id=e.voyage_id
        WHERE v.statut='valide' AND v.date >= ? AND v.date < ?", $p)[0];
    $out = ["Voyages validés : {$c['valides']} ; brouillons : {$c['brouillons']}",
        'Fret des voyages validés : '.fn_money($t['fret']).' (colonne « fret payé » des étapes : '.fn_money($t['paye']).')',
        'Charges : gasoil '.fn_money($t['gasoil']).', déplacement '.fn_money($t['deplacement']).', docker '.fn_money($t['docker'])];
    // Seconde source, affichée à part : les deux ne sont pas additionnées.
    $recorded = fn_rows("SELECT COALESCE(SUM(p.montant),0) t FROM transport.transport_paiements p
        JOIN transport.transport_etapes e ON e.id=p.etape_id JOIN transport.transport_voyages v ON v.id=e.voyage_id
        WHERE v.statut='valide' AND v.date >= ? AND v.date < ?", $p)[0]['t'];
    $out[] = 'Paiements de fret enregistrés pour ces voyages : '.fn_money($recorded);
    if ($list) {
        $rows = fn_rows("SELECT v.date, v.statut, c.immatriculation, u.nom convoyeur FROM transport.transport_voyages v
            LEFT JOIN transport.transport_camions c ON c.id=v.camion_id
            LEFT JOIN gestion.users u ON u.id=v.convoyeur_id
            WHERE v.date >= ? AND v.date < ? ORDER BY v.date, v.id LIMIT 60", $p);
        foreach ($rows as $r) $out[] = "- {$r['date']} | ".($r['immatriculation'] ?? '?').' | '.($r['convoyeur'] ?? '?')." | {$r['statut']}";
        if (count($rows) === 60) $out[] = '(liste limitée à 60 voyages)';
    }
    return implode("\n", $out);
}

function fn_caisse(array $p): string {
    $r = fn_rows("SELECT COALESCE(SUM(IF(type='entree',montant,0)),0) entrees, COALESCE(SUM(IF(type='sortie',montant,0)),0) sorties
        FROM gestion.caisse WHERE date >= ? AND date < ?", $p)[0];
    return 'Entrées : '.fn_money($r['entrees'])."\nSorties : ".fn_money($r['sorties']).
        "\nEntrées moins sorties du mois : ".fn_money($r['entrees'] - $r['sorties']).' (ce n’est pas le solde de caisse)';
}

function fn_versements(array $p): string {
    $out = [];
    foreach (['versements' => 'Versements', 'paies' => 'Paies'] as $table => $label) {
        $db = $table === 'paies' ? 'employes' : 'gestion';
        $rows = fn_rows("SELECT type, COUNT(*) n, SUM(montant) total FROM $db.$table
            WHERE statut='valide' AND date >= ? AND date < ? GROUP BY type", $p);
        $out[] = "$label (validés) :".($rows ? '' : ' aucun');
        foreach ($rows as $r) $out[] = "- {$r['type']} : {$r['n']}, ".fn_money($r['total']);
    }
    return implode("\n", $out);
}

function fn_camions(): string {
    $rows = fn_rows('SELECT immatriculation, designation, actif FROM transport.transport_camions ORDER BY actif DESC, immatriculation');
    $out = ['Camions actifs : '.count(array_filter($rows, fn($r) => (int)$r['actif'] === 1)).' sur '.count($rows)];
    foreach ($rows as $r) $out[] = "- {$r['immatriculation']} | {$r['designation']}".((int)$r['actif'] === 1 ? '' : ' (inactif)');
    return implode("\n", $out);
}

function fn_employes(): string {
    $rows = fn_rows('SELECT nom, poste FROM employes.employes WHERE actif=1 ORDER BY nom');
    $out = ['Employés actifs : '.count($rows)];
    foreach ($rows as $r) $out[] = "- {$r['nom']} | {$r['poste']}";
    return implode("\n", $out);
}

/** Même formule que le calcul de solde V3, mais sur les données en direct. */
function fn_solde(string $name): string {
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 120) throw new DomainException('Indiquez un nom.');
    $found = fn_rows('SELECT id, nom, type FROM gestion.tiers WHERE nom = ?', [$name]);
    if (!$found) {
        $found = fn_rows('SELECT id, nom, type FROM gestion.tiers WHERE nom LIKE ? ORDER BY nom LIMIT 11', ['%'.addcslashes($name, '%_\\').'%']);
    }
    if (!$found) return "Aucun tiers ne correspond à « $name ».";
    if (count($found) > 1) return 'Plusieurs tiers correspondent, précisez le nom : '.implode(', ', array_column($found, 'nom')).'.';
    $tier = $found[0];
    $id = [(int)$tier['id']];
    $sales = fn_rows("SELECT COALESCE(SUM(montant),0) t FROM gestion.transactions WHERE tiers_id=? AND statut='valide'", $id)[0]['t'];
    $paid = fn_rows("SELECT COALESCE(SUM(p.montant),0) t FROM gestion.paiements p JOIN gestion.transactions t ON t.id=p.transaction_id
        WHERE t.tiers_id=? AND t.statut='valide'", $id)[0]['t'];
    $paidOut = fn_rows("SELECT COALESCE(SUM(IF(type='remboursement',-montant,montant)),0) t FROM gestion.versements
        WHERE tiers_id=? AND statut='valide'", $id)[0]['t'];
    $balance = round($sales - $paid - $paidOut, 2);
    $client = $tier['type'] === 'client';
    $state = abs($balance) < 0.005 ? 'Soldé' : (($balance > 0) === $client ? 'Il nous doit' : 'Nous lui devons');
    return "Solde de {$tier['nom']} ({$tier['type']}) : ".fn_money(abs($balance))."\n$state.\n\n".
        'Transactions validées : '.fn_money($sales)."\nPaiements : ".fn_money($paid)."\nVersements (remboursements déduits) : ".fn_money($paidOut);
}

function run_function(string $id, string $month, string $param): array {
    if (!isset(FUNCTIONS[$id])) throw new DomainException('Fonction inconnue.');
    $label = FUNCTIONS[$id];
    $p = null;
    if (!in_array($id, ['camions','employes','solde'], true)) {
        $p = fn_month($month);
        $label .= " ($month)";
    }
    if ($id === 'solde') $label .= ' : '.mb_substr(trim($param), 0, 120);
    $text = match ($id) {
        'synthese' => "VENTES ET ACHATS\n".fn_transactions($p)."\n\nTRANSPORT\n".fn_voyages($p, false).
            "\n\nCAISSE GESTION\n".fn_caisse($p)."\n\n".fn_versements($p),
        'voyages' => fn_voyages($p, true),
        'transactions' => fn_transactions($p),
        'caisse' => fn_caisse($p),
        'versements' => fn_versements($p),
        'camions' => fn_camions(),
        'employes' => fn_employes(),
        'solde' => fn_solde($param),
    };
    return ['label'=>$label, 'answer'=>"$label\n\n$text\n\nLu en direct dans la base, sans IA."];
}

/** Exécute puis enregistre l'échange. Il n'est jamais renvoyé à un fournisseur. */
function function_dispatch(string $id, string $month, string $param, int $conversationId): array {
    $userId = current_user_id();
    if ($conversationId) owned_conversation($userId, $conversationId);
    $r = run_function($id, $month, $param);
    if (!$conversationId) {
        db()->prepare('INSERT INTO conversations(user_id,title,created_at,updated_at) VALUES(?,?,NOW(),NOW())')
            ->execute([$userId, mb_substr($r['label'], 0, 180)]);
        $conversationId = (int)db()->lastInsertId();
    }
    $insert = db()->prepare('INSERT INTO messages(conversation_id,role,content,provider,sensitivity,created_at) VALUES(?,?,?,?,?,NOW())');
    $insert->execute([$conversationId, 'user', $r['label'], null, SENSITIVITY_LOCAL]);
    $insert->execute([$conversationId, 'assistant', $r['answer'], 'local', SENSITIVITY_LOCAL]);
    db()->prepare('UPDATE conversations SET updated_at=NOW() WHERE id=?')->execute([$conversationId]);
    return ['answer'=>$r['answer'], 'label'=>$r['label'], 'conversation_id'=>$conversationId];
}
