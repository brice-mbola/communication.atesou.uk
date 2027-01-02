-- v1.3.3 : efface la copie des données métier. IRRÉVERSIBLE.
-- Vise seulement la base IA_communication ; les bases métier ne sont pas touchées.
-- Les tables liées par clé étrangère à knowledge_sources sont supprimées avant elle.
DROP TABLE IF EXISTS knowledge_records;
DROP TABLE IF EXISTS knowledge_summaries;
DROP TABLE IF EXISTS knowledge_relationships;
DROP TABLE IF EXISTS knowledge_relationship_candidates;
DROP TABLE IF EXISTS knowledge_discovery_runs;
DROP TABLE IF EXISTS knowledge_sync_runs;
DROP TABLE IF EXISTS knowledge_sources;
