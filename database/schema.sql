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
