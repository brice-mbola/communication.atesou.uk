-- Retire les questions par défaut restées inchangées (remplacées par les fonctions).
DELETE FROM quick_questions WHERE prompt IN (
 'Combien de voyages ?',
 'Fais-moi une synthèse de l''activité ATESOU.',
 'Prépare une synthèse mensuelle de nos activités.',
 'Aide-moi à analyser les ventes et les recettes.',
 'Explique-moi les indicateurs de transport.',
 'Aide-moi à examiner le suivi GPS et les voyages.',
 'Aide-moi à organiser le personnel.');
