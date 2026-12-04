-- V049 What the paid AI (Claude) costs, and the provider's on / off switches (includes/ai.php).
-- ai_log: one row per AI answer — feature, model, tokens, cost in US$. Numbers only, never the bill or what was read.
CREATE TABLE IF NOT EXISTS ai_log (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  feature       VARCHAR(20) NOT NULL,                -- bill_read, voice
  model         VARCHAR(40) NOT NULL,
  input_tokens  INT NOT NULL DEFAULT 0,
  output_tokens INT NOT NULL DEFAULT 0,
  cost_usd      DECIMAL(12,6) NOT NULL DEFAULT 0,
  user_id       INT NULL,
  ref_id        INT NULL,                            -- the bill draft that was read
  install_id    CHAR(32) NULL,                       -- licence server: the copy the AI ran for (voice); NULL = this site
  company       VARCHAR(150) NULL,
  KEY ai_log_time (created_at),
  KEY ai_log_copy (install_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Licence server: monthly totals other copies report about their own AI use (with the licence check).
CREATE TABLE IF NOT EXISTS ai_remote_usage (
  install_id    CHAR(32) NOT NULL,
  month         CHAR(7) NOT NULL,                    -- 2026-12
  feature       VARCHAR(20) NOT NULL,
  uses          INT NOT NULL DEFAULT 0,
  input_tokens  BIGINT NOT NULL DEFAULT 0,
  output_tokens BIGINT NOT NULL DEFAULT 0,
  cost_usd      DECIMAL(12,6) NOT NULL DEFAULT 0,
  company       VARCHAR(150) NULL,
  app_url       VARCHAR(190) NULL,
  updated_at    DATETIME NOT NULL,
  PRIMARY KEY (install_id, month, feature)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Licence server: copies the provider switched the AI off for.
CREATE TABLE IF NOT EXISTS ai_blocked (
  install_id    CHAR(32) NOT NULL PRIMARY KEY,
  blocked_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
