-- Structure de base DEDUITE du code PHP (aucun schéma n'était versionné).
-- Pour une installation neuve. Comparer avec la production avant de s'y fier :
--   mariadb-dump --no-data IA_communication
-- Puis appliquer database/migrations/001_audit.sql.
CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  display_name VARCHAR(120) NOT NULL,
  login VARCHAR(120) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role VARCHAR(20) NOT NULL DEFAULT 'admin',
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS conversations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  title VARCHAR(180) NOT NULL,
  memory_summary MEDIUMTEXT NULL,
  memory_last_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  memory_updated_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY (user_id, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  conversation_id INT UNSIGNED NOT NULL,
  role VARCHAR(20) NOT NULL,
  content MEDIUMTEXT NOT NULL,
  provider VARCHAR(30) NULL,
  created_at DATETIME NOT NULL,
  KEY (conversation_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS api_usage (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  conversation_id INT UNSIGNED NOT NULL,
  provider VARCHAR(30) NOT NULL,
  model VARCHAR(160) NOT NULL,
  latency_ms INT UNSIGNED NOT NULL,
  cost_usd DECIMAL(14,8) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  KEY (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS knowledge_sources (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source_schema VARCHAR(64) NOT NULL,
  source_table VARCHAR(64) NOT NULL,
  primary_key_columns LONGTEXT NOT NULL,
  allowed_columns LONGTEXT NOT NULL,
  search_enabled TINYINT(1) NOT NULL DEFAULT 0,
  provider_enabled TINYINT(1) NOT NULL DEFAULT 0,
  sync_status VARCHAR(30) NOT NULL DEFAULT 'pending',
  row_count INT UNSIGNED NOT NULL DEFAULT 0,
  last_sync_at DATETIME NULL,
  UNIQUE KEY (source_schema, source_table)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS knowledge_records (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source_id INT UNSIGNED NOT NULL,
  source_key VARCHAR(512) NOT NULL,
  source_key_hash CHAR(64) NOT NULL,
  data_json LONGTEXT NOT NULL,
  row_hash CHAR(64) NOT NULL,
  synced_at DATETIME NOT NULL,
  UNIQUE KEY (source_id, source_key_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS knowledge_sync_runs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  status VARCHAR(30) NOT NULL,
  started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME NULL,
  tables_processed INT UNSIGNED NOT NULL DEFAULT 0,
  records_inserted INT UNSIGNED NOT NULL DEFAULT 0,
  records_updated INT UNSIGNED NOT NULL DEFAULT 0,
  records_deleted INT UNSIGNED NOT NULL DEFAULT 0,
  errors LONGTEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
