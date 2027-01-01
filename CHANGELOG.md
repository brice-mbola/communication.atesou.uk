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
