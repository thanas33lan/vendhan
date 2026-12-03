<?php
/**
 * Visitors' questions on the Billora landing page (#faq).
 *   Asked:    landing.php → "Ask a question" (several at once, picture captcha) → site_ask.php saves them.
 *   Answered: by the provider on the licence server (vendhan.codewemedia.com → Website Questions,
 *             admin/licence/questions.php, which reads the billora database).
 *   Shown:    answered ones join the landing FAQ, marked "Asked by a customer".
 * Central table site_questions in the billora database: it is not in schema.sql / migrations, so tenant_sql() never
 * gives it a company prefix. Made on first use from either side.
 */

const SITE_Q_MAX_LEN = 300;      // characters per question
const SITE_Q_PER_POST = 5;       // questions in one "Ask question"
const SITE_Q_PER_IP_DAY = 15;    // questions from one address in 24 hours
const SITE_Q_SHOWN = 40;         // answered questions on the page

function site_questions_ready(PDO $pdo): void
{
    static $done = [];
    if (isset($done[spl_object_id($pdo)])) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS site_questions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        question VARCHAR(400) NOT NULL,
        answer TEXT NULL,
        status ENUM('new','answered','hidden') NOT NULL DEFAULT 'new',
        ip VARCHAR(45) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        answered_at DATETIME NULL,
        KEY (status, answered_at), KEY (ip, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done[spl_object_id($pdo)] = true;
}

/** One question as typed: single spaces, no control characters, at most SITE_Q_MAX_LEN characters. */
function site_question_clean(string $q): string
{
    $q = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]/u', ' ', $q) ?? '') ?? '');
    return mb_substr($q, 0, SITE_Q_MAX_LEN);
}

/** Answered questions for the landing page, newest answer first; [] if the table cannot be read. */
function site_questions_public(PDO $pdo): array
{
    try {
        site_questions_ready($pdo);
        return $pdo->query("SELECT id, question, answer, answered_at FROM site_questions WHERE status = 'answered' AND answer IS NOT NULL AND answer <> ''
                            ORDER BY answered_at DESC, id DESC LIMIT " . SITE_Q_SHOWN)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
}

/** Questions still waiting for an answer (menu badge on the licence server); 0 when the billora database is not reachable. */
function site_questions_waiting(?PDO $pdo): int
{
    if (!$pdo) return 0;
    try { site_questions_ready($pdo); return (int) $pdo->query("SELECT COUNT(*) FROM site_questions WHERE status = 'new'")->fetchColumn(); }
    catch (Throwable $e) { return 0; }
}
