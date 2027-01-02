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

La base de test contient des données fictives.

`compose.yaml` reste réservé à la production.

## Mise à jour d'une installation existante

1. Sauvegarder la base `IA_communication`.
2. `mariadb IA_communication < database/migrations/001_audit.sql`
3. `docker compose up -d --force-recreate`

Installation neuve : appliquer `database/schema.sql`, puis les migrations dans l'ordre.

Depuis la 1.3.3, l'application ne garde aucune copie des données métier : supprimez toute tâche
planifiée qui lance `knowledge-sync.php`, puis appliquez `004_supprime_copie.sql`.

## Données métier et fournisseurs IA

Les bases métier sont lues en direct, avec un compte en lecture seule. Par défaut, aucune ligne
n'est envoyée à un fournisseur IA (`ATESOU_PROVIDER_DATA_SHARING` différent de 1).

## Réglages (fichier d'environnement)

| Variable | Défaut | Rôle |
|---|---|---|
| `COMM_CLEARANCE_<FOURNISSEUR>` | 1 (Vaaya : 0) | Niveau maximal reçu |
| `COMM_PRICE_<FOURNISSEUR>_IN` / `_OUT` | vide | USD par million de jetons |
| `COMM_MAX_TOKENS` | 4000 | Longueur maximale d'une réponse |
| `COMM_SESSION_IDLE` | 1800 | Déconnexion après inactivité (s) |
| `COMM_TRUSTED_PROXIES` | vide | IP du reverse proxy, pour voir la vraie IP des visiteurs |
