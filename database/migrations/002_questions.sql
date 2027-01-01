-- Questions prêtes à cliquer. À appliquer UNE FOIS (une nouvelle exécution
-- rajouterait les questions par défaut que vous auriez supprimées).
CREATE TABLE IF NOT EXISTS quick_questions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  label VARCHAR(60) NOT NULL UNIQUE,
  prompt VARCHAR(1000) NOT NULL,
  position SMALLINT UNSIGNED NOT NULL DEFAULT 100
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO quick_questions(label, prompt, position) VALUES
 ('Nombre de voyages', 'Combien de voyages ?', 10),
 ('Synthèse de l''activité', 'Fais-moi une synthèse de l''activité ATESOU.', 20),
 ('Synthèse mensuelle', 'Prépare une synthèse mensuelle de nos activités.', 30),
 ('Analyse des ventes', 'Aide-moi à analyser les ventes et les recettes.', 40),
 ('Suivi transport', 'Explique-moi les indicateurs de transport.', 50),
 ('Suivi GPS', 'Aide-moi à examiner le suivi GPS et les voyages.', 60),
 ('Gestion du personnel', 'Aide-moi à organiser le personnel.', 70);
