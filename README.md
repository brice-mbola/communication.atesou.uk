# communication.atesou.uk

Assistant IA interne ATESOU (PHP, MariaDB, Docker).

`app/public/` est le seul dossier servi par Apache. `app/src/` et `app/bin/` sont hors du web.

## Serveur de test (version 1.1.1)

Il faut Git et Docker avec Compose v2.

```bash
git clone -b v1.1.1 https://github.com/brice-mbola/communication.atesou.uk.git atesou-test
cd atesou-test
./deploy/test.sh            # construit et démarre
./deploy/test.sh admin      # crée votre compte
./deploy/test.sh key groq   # ajoute une clé IA
```

Depuis votre ordinateur : `ssh -L 8081:127.0.0.1:8081 utilisateur@serveur`, puis http://localhost:8081.

La base de test contient des données fictives. `./deploy/test.sh import` les remplace par une copie des connaissances de production.

`compose.yaml` reste réservé à la production.

## Mise à jour d'une installation existante

1. Sauvegarder la base `IA_communication`.
2. `mariadb IA_communication < database/migrations/001_audit.sql`
3. `docker compose up -d --force-recreate`
4. Adapter les tâches planifiées : `php /var/www/bin/knowledge-sync.php`
5. Lancer une synchronisation.

Installation neuve : appliquer `database/schema.sql` (déduit du code), puis la migration.

## Données envoyées aux fournisseurs IA

Après la migration, **aucune donnée métier n'est envoyée** tant qu'elle n'est pas autorisée, source par source :

```sql
UPDATE knowledge_sources
SET provider_enabled = 1,
    provider_columns = '["date_depart","statut"]',  -- colonnes autorisées à sortir
    sensitivity = 1,                                -- 0 public, 1 interne, 2 sensible
    date_column = 'date_depart'                     -- pour les totaux par période
WHERE source_schema = 'transport' AND source_table = 'transport_voyages';
```

(Noms de colonnes à adapter. `date_column` doit figurer dans `allowed_columns`.)

N'autorisez pas de texte libre (`nom`, `motif`, `description`) s'il peut contenir des noms de personnes.

## Réglages (fichier d'environnement)

| Variable | Défaut | Rôle |
|---|---|---|
| `COMM_CLEARANCE_<FOURNISSEUR>` | 1 (Vaaya : 0) | Niveau maximal reçu |
| `COMM_PRICE_<FOURNISSEUR>_IN` / `_OUT` | vide | USD par million de jetons |
| `COMM_MAX_TOKENS` | 4000 | Longueur maximale d'une réponse |
| `COMM_SESSION_IDLE` | 1800 | Déconnexion après inactivité (s) |
| `COMM_TRUSTED_PROXIES` | vide | IP du reverse proxy, pour voir la vraie IP des visiteurs |
