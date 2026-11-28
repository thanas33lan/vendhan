-- V030 Licence server only: a shop can clear its support chat history on its own side. Messages up to
-- client_cleared_id are no longer shown to the shop; the provider still sees everything (Support Inbox).
ALTER TABLE support_threads
  ADD COLUMN client_cleared_id INT NOT NULL DEFAULT 0,
  ADD COLUMN client_cleared_at DATETIME DEFAULT NULL;
