<?php
declare(strict_types=1);

/**
 * Phrases tapées qui correspondent exactement à un bouton.
 * Au moindre mot en trop, la question suit le circuit habituel.
 */
require_once __DIR__.'/knowledge-search.php';

const MONTHS_FR = ['janvier'=>1,'fevrier'=>2,'mars'=>3,'avril'=>4,'mai'=>5,'juin'=>6,
    'juillet'=>7,'aout'=>8,'septembre'=>9,'octobre'=>10,'novembre'=>11,'decembre'=>12];

/** @return array{0:string,1:string,2:string}|null [fonction, mois, paramètre] */
function function_match(string $prompt, ?DateTimeImmutable $now = null): ?array {
    $now ??= new DateTimeImmutable('now');
    $q = trim(knowledge_search_normalize($prompt), " \t\n?!.");

    if (preg_match('/^(?:quel est |donne(?:-| )moi |affiche )?(?:le )?solde (?:de |du client |du fournisseur |du |d\')(.+)$/u', $q, $m)
        && !preg_match('/\bcaisse\b/u', $m[1])) {
        preg_match('/solde\s+(?:de\s+|du\s+client\s+|du\s+fournisseur\s+|du\s+|d[\'’]\s*)(.+?)[\s?!.]*$/iu', trim($prompt), $raw);
        return ['solde', $now->format('Y-m'), trim($raw[1] ?? $m[1])];
    }

    $month = null;
    $names = implode('|', array_keys(MONTHS_FR));
    $first = $now->modify('first day of this month');
    if (preg_match('/\b('.$names.')(?: (\d{4}))?\b/u', $q, $m)) {
        // Sans année : le dernier mois de ce nom qui n'est pas dans le futur.
        $year = isset($m[2]) ? (int)$m[2] : (int)$now->format('Y') - (MONTHS_FR[$m[1]] > (int)$now->format('n') ? 1 : 0);
        $month = sprintf('%04d-%02d', $year, MONTHS_FR[$m[1]]);
    } elseif (preg_match('/\b(mois dernier|mois passe|mois precedent)\b/u', $q, $m)) {
        $month = $first->modify('-1 month')->format('Y-m');
    } elseif (preg_match('/\b(ce mois(?:-ci| ci)?|du mois|mois en cours|mensuelle)\b/u', $q, $m)) {
        $month = $first->format('Y-m');
    }
    if ($month !== null) $q = str_replace($m[0], ' ', $q);

    $topics = [
        'synthese' => 'synthese',
        'voyages' => 'voyages?',
        'transactions' => 'ventes(?: et(?: les)? achats)?|achats|transactions',
        'caisse' => 'caisse',
        'versements' => 'versements(?: et(?: les)? paies)?|paies',
        'camions' => 'camions',
        'employes' => 'employes',
    ];
    foreach ($topics as $id => $pattern) {
        $rest = preg_replace('/\b(?:'.$pattern.')\b/u', ' ', $q, -1, $n);
        if (!$n) continue;
        // « liste des… » : seulement les fonctions qui affichent vraiment des lignes.
        if (preg_match('/\b(liste|lister)\b/u', $q) && !in_array($id, ['voyages','camions','employes'], true)) return null;
        $rest = preg_replace('/\b(fais|faire|donne|affiche|afficher|montre|prepare|moi|une?|la|le|les|l|des|de|du|d|pour|mois|liste|lister)\b|[^\p{L}\p{N}]+/u', ' ', $rest);
        if (trim($rest) === '') return [$id, $month ?? $first->format('Y-m'), ''];
    }
    return null;
}
