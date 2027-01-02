# 1.3.3

- Toutes les réponses chiffrées lisent les bases métier en direct, en lecture seule.
- La copie locale et sa synchronisation sont retirées. Migration 004 : efface les données copiées.
- L'IA ne reçoit plus d'extraits de la copie.
- Les tables internes (utilisateurs, journaux, paramètres, GPS) sont exclues du moteur et de la page « Données métier ».

# 1.3.2

- « Mes conversations » : liste, réouverture et renommage. Une discussion vide est réutilisée.
- Page « Données métier » : tables lisibles et état de la synchronisation.
- Les phrases comme « synthèse de décembre 2026 » ou « solde de X » lancent les mêmes lectures que les boutons.
- Fret : les paiements enregistrés sont affichés à côté de la colonne « fret payé ».
- Les fichiers CSS et JavaScript portent la version (plus de cache après une mise à jour).
- « Paramètres » renommé « Sécurité ». Aucune migration de base.

# 1.3.1

- Boutons de fonctions à résultat direct (SQL fixe, sans IA), avec choix du mois.
- Les réponses en direct gardent leurs retours à la ligne.
- `database/migrations/003_functions.sql` retire les anciennes questions par défaut (facultatif).

# 1.3.0

- Moteur SQL V3 du serveur intégré (lecture directe, jointures confirmées).
- Calcul du solde d'un tiers branché au chat (il n'était appelé nulle part).
- Corrections : jours entiers sur les colonnes date et heure, sommes à jointures répétées refusées,
  secrets (token, clé API, hash) exclus, date du jour donnée au PlanBuilder.
- Partage avec l'IA : le commentaire s'ajoute au résultat local sans le remplacer.
- Étape de reformulation par Vaaya retirée.
- Non repris (appelés nulle part) : knowledge-discovery-v3.php et knowledge-relations-v3.php.

# 1.2.0

- Questions prêtes à cliquer, modifiables dans l'application (« Questions rapides »).
- Nécessite la migration `database/migrations/002_questions.sql`, à appliquer une fois.

# 1.1.1

- Correctifs d'audit : sécurité, données envoyées aux fournisseurs, fonctionnement.
- Knowledge Engine V2 intégré (nombre, somme, moyenne, liste, calculés localement).
  - La date du jour est donnée au PlanBuilder.
  - Les filtres appliqués et la date de la copie sont affichés.
  - Le comptage direct est refusé dès que la question contient un filtre.
  - Il ne se déclenche que sur une demande chiffrée portant sur un sujet métier.
  - La table knowledge_relationships n'est plus nécessaire.
  - Ses réponses ne sont jamais renvoyées à un fournisseur.
- Environnement de test Docker autonome : `deploy/test.sh`.

Réglage : `COMM_ENGINE=0` désactive le moteur.
