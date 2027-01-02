-- v1.3.3 : efface la copie des données métier. IRRÉVERSIBLE.
-- Vise seulement la base IA_communication ; les bases métier ne sont pas touchées.
DROP TABLE IF EXISTS knowledge_records, knowledge_sources, knowledge_sync_runs;
