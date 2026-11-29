-- V033 Premium edition (voice control + AI). Licence server only: Premium keys (VPRM-…), and a daily count of the AI
-- calls each licence makes through the provider's server (the provider's AI key pays; a daily limit protects it).
ALTER TABLE licence_keys MODIFY edition ENUM('professional','enterprise','premium') NOT NULL;

CREATE TABLE IF NOT EXISTS ai_usage (
  key_id  INT NOT NULL DEFAULT 0,                      -- 0 = the licence server's own copy
  day     DATE NOT NULL,
  calls   INT NOT NULL DEFAULT 0,
  PRIMARY KEY (key_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
