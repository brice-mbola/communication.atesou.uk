-- Correctifs d'audit. Ré-exécutable. Sauvegarder la base avant.
-- Niveaux de sensibilité : 0 = public, 1 = interne, 2 = sensible.
ALTER TABLE IF EXISTS knowledge_sources
  ADD COLUMN IF NOT EXISTS provider_columns LONGTEXT NULL,
  ADD COLUMN IF NOT EXISTS sensitivity TINYINT UNSIGNED NOT NULL DEFAULT 2,
  ADD COLUMN IF NOT EXISTS date_column VARCHAR(64) NULL;
ALTER TABLE messages
  ADD COLUMN IF NOT EXISTS sensitivity TINYINT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE conversations
  ADD COLUMN IF NOT EXISTS memory_sensitivity TINYINT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE api_usage
  ADD COLUMN IF NOT EXISTS input_tokens INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS output_tokens INT UNSIGNED NULL;
CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  login_hash CHAR(64) NOT NULL,
  ip VARCHAR(45) NOT NULL,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY (ip, attempted_at),
  KEY (login_hash, ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
