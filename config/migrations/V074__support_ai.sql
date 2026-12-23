-- V074 Licence server only: the AI assistant answers the shops' support chats (includes/support_ai.php).
-- licence_messages.ai: 0 = written by a person, 1 = answered by the AI, 2 = the AI passed it to the support team.
-- support_threads.ai_off: the owner answers this shop alone; ai_upto: the newest shop message the AI has dealt with;
-- ai_lang: the language the shop chose for the answers (en / ta), NULL = the language it writes in.
ALTER TABLE licence_messages ADD COLUMN ai TINYINT NOT NULL DEFAULT 0;
ALTER TABLE support_threads
  ADD COLUMN ai_off  TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN ai_upto INT NOT NULL DEFAULT 0,
  ADD COLUMN ai_lang VARCHAR(5) DEFAULT NULL;
