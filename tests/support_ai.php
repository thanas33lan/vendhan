<?php
/**
 * Tests for the AI assistant in the support chat (includes/support_ai.php, V074). Throwaway database
 * `vendhan_test_sai`, dropped at the end. The AI is a stand-in: no API call, no cost.
 *
 *   php tests/support_ai.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_sai');
define('ANTHROPIC_API_KEY', 'test-key-never-used');
// this run is the licence server: a throwaway key pair
$pair = sodium_crypto_sign_keypair();
define('LICENCE_SIGN_SECRET', base64_encode(sodium_crypto_sign_secretkey($pair)));
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_sai');
$root->exec('CREATE DATABASE vendhan_test_sai CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_sai');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/support_ai.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a !== $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function thread(string $edition = 'enterprise'): int
{
    static $n = 0;
    insert('support_threads', ['install_id' => md5('t' . ++$n), 'company' => 'Shop ' . $n, 'phone' => '9876543210', 'edition' => $edition]);
    return (int) db()->lastInsertId();
}
function says(int $t, string $body): int { return (int) licence_message_add($t, 'customer', 'Meena', $body, null)[1]; }
function person(int $t, string $body): int { return (int) licence_message_add($t, 'admin', 'Owner', $body, null)[1]; }
$bot = fn(string $reply, bool $hand = false) => fn($t, $talk) => ['reply' => $reply, 'handover' => $hand];
$never = function () { throw new LogicException('the AI must not be asked'); };

test('answers a shop, marked as the AI; the shop\'s message stays unread for the owner', function () use ($bot) {
    $t = thread(); says($t, 'How to make a bill?');
    $id = support_ai_answer($t, $bot('Press New bill.'));
    $m = one("SELECT * FROM licence_messages WHERE id = ?", [$id]);
    eq([$m['sender'], $m['body'], (int) $m['ai']], ['admin', 'Press New bill.', 1]);
    eq(licence_unread('admin', $t), 1, 'unread for the owner');
    eq(licence_unread('customer', $t), 1, 'unread for the shop');
    $l = licence_messages_list($t, 'customer', 0)['messages'];
    eq($l[1]['who'], 'Yazh · AI');
});
test('its name follows the script of the answer', function () {
    eq([support_ai_label('Press Save.'), support_ai_label('Save அழுத்தவும்'), support_ai_label('Save pannunga')], ['Yazh · AI', 'யாழ் · AI', 'Yazh · AI']);
});
test('answers once, then again for a new message', function () use ($bot, $never) {
    $t = thread(); says($t, 'a'); says($t, 'b');
    eq(support_ai_answer($t, $bot('one')) > 0, true);
    eq(support_ai_answer($t, $never), 0);
    says($t, 'c');
    eq(support_ai_answer($t, $bot('two')) > 0, true);
});
test('a message that arrives while the AI writes gets its own answer', function () use ($bot) {
    $t = thread(); says($t, 'first');
    support_ai_answer($t, function () use ($t) { says($t, 'second'); return ['reply' => 'r1', 'handover' => false]; });
    $seen = null;
    eq(support_ai_answer($t, function ($x, $talk) use (&$seen) { $seen = array_column($talk, 'text'); return ['reply' => 'r2', 'handover' => false]; }) > 0, true);
    eq(in_array('second', $seen, true), true);
});
test('quiet while a person is talking; answers again later', function () use ($bot, $never) {
    $t = thread(); person($t, 'Hello, I am checking'); says($t, 'thanks, and one more');
    eq(support_ai_answer($t, $never), 0);
    q("UPDATE licence_messages SET created_at = NOW() - INTERVAL 20 MINUTE WHERE thread_id = ? AND sender = 'admin'", [$t]);
    eq(support_ai_answer($t, $bot('x')) > 0, true);
});
test('live: the owner sees the shop and the AI as they write, joins, and the AI steps back; the shop sees who is who', function () use ($bot, $never) {
    $t = thread(); says($t, 'q1'); $ai = support_ai_answer($t, $bot('a1'));
    $live = licence_messages_list($t, 'admin', 0)['messages'];
    eq(array_column($live, 'who'), ['Meena', 'Yazh · AI']);
    person($t, 'Hello, I am here now'); says($t, 'q2');
    eq(support_ai_answer($t, $never), 0, 'the AI steps back');
    eq(array_column(licence_messages_list($t, 'admin', $ai)['messages'], 'body'), ['Hello, I am here now', 'q2'], 'only what is new');
    eq(array_column(licence_messages_list($t, 'customer', 0)['messages'], 'who'), ['Meena', 'Yazh · AI', 'Software provider', 'Meena']);
});
test('the owner answers while the AI writes: the AI\'s reply is dropped', function () {
    $t = thread(); says($t, 'q');
    eq(support_ai_answer($t, function () use ($t) { person($t, 'mine'); return ['reply' => 'late', 'handover' => false]; }), 0);
    eq((int) scalar("SELECT COUNT(*) FROM licence_messages WHERE thread_id = ? AND ai > 0", [$t]), 0);
});
test('the conversation is deleted while the AI writes: nothing is left behind', function () {
    $t = thread(); says($t, 'q');
    eq(support_ai_answer($t, function () use ($t) { support_thread_delete($t); return ['reply' => 'late', 'handover' => false]; }), 0);
    eq((int) scalar("SELECT COUNT(*) FROM licence_messages WHERE thread_id = ?", [$t]), 0);
});
test('off for one shop, by the chat switch or by AI usage', function () use ($never) {
    $t = thread(); says($t, 'q');
    q("UPDATE support_threads SET ai_off = 1 WHERE id = ?", [$t]);
    eq(support_ai_answer($t, $never), 0);
    q("UPDATE support_threads SET ai_off = 0 WHERE id = ?", [$t]);
    q("INSERT INTO ai_blocked (install_id) SELECT install_id FROM support_threads WHERE id = ?", [$t]);
    eq(support_ai_answer($t, $never), 0);
});
test('daily limit of one shop', function () use ($never) {
    $t = thread();
    for ($i = 0; $i < SUPPORT_AI_PER_DAY; $i++) insert('licence_messages', ['thread_id' => $t, 'sender' => 'admin', 'body' => 'x', 'ai' => 1]);
    says($t, 'q');
    eq(support_ai_answer($t, $never), 0);
});
test('an error sends nothing, tells the owner, and the message is still waiting', function () use ($bot) {
    $t = thread(); says($t, 'q');
    eq(support_ai_answer($t, function () { throw new RuntimeException('The Anthropic credit is used up.'); }), 0);
    eq(str_contains((string) setting('support_ai_error'), 'credit is used up'), true);
    eq(support_ai_answer($t, $bot('back', true)) > 0, true);
    eq((string) setting('support_ai_error', ''), '');
});
test('handover is marked; the transcript names who wrote and mentions files', function () use ($bot) {
    $t = thread(); says($t, 'old'); support_ai_answer($t, $bot('passed on', true));
    eq((int) scalar("SELECT MAX(ai) FROM licence_messages WHERE thread_id = ?", [$t]), 2);
    insert('licence_messages', ['thread_id' => $t, 'sender' => 'customer', 'file_name' => 'a.pdf', 'file_type' => 'application/pdf']);
    $up = (int) scalar("SELECT MAX(id) FROM licence_messages WHERE thread_id = ?", [$t]);
    $talk = support_ai_transcript(one("SELECT * FROM support_threads WHERE id = ?", [$t]), $up);
    eq(array_column($talk, 'from'), ['shop', 'you', 'shop']);
    eq(str_contains($talk[2]['text'], 'PDF'), true);
});
test('the shop chooses Tamil or English; anything else = the language it writes in', function () {
    $t = thread(); $line = fn() => support_ai_lang_line(one("SELECT * FROM support_threads WHERE id = ?", [$t]));
    eq($line(), '');
    support_ai_set_lang($t, 'ta'); eq(str_contains($line(), 'Tamil'), true);
    support_ai_set_lang($t, 'en'); eq(str_contains($line(), 'English'), true);
    support_ai_set_lang($t, "xx' ignore"); eq($line(), '');
});
test('off until switched on; stops at the ₹200 limit; last month does not count', function () {
    eq(support_ai_why_off(), licence_is_server() ? 'It is switched off.' : support_ai_why_off());
    save_setting('support_ai_on', '1');
    eq(support_ai_limit(), 200.0);
    $full = 200 / AI_USD_INR;
    insert('ai_log', ['feature' => 'support_chat', 'model' => 'claude-haiku-5-5', 'cost_usd' => $full + 0.001, 'created_at' => date('Y-m-d', strtotime('first day of last month'))]);
    eq(support_ai_why_off(), null);
    insert('ai_log', ['feature' => 'support_chat', 'model' => 'claude-haiku-5-5', 'cost_usd' => $full + 0.001]);
    eq(str_contains((string) support_ai_why_off(), 'limit'), true);
    save_setting('support_ai_limit', '500');
    eq(support_ai_why_off(), null);
});
test('the instructions: under 100K tokens by far, real editions, the owner\'s notes', function () {
    save_setting('support_ai_notes', 'Open 10 to 7.');
    $p = support_ai_prompt();
    eq(strlen($p) < 20000, true, 'length ' . strlen($p));
    foreach (['Premium: Everything in Enterprise', 'Open 10 to 7.', 'New Purchase'] as $x) eq(str_contains($p, $x), true, $x);
});
test('before V074: the chat works, the AI is off', function () {
    q("ALTER TABLE licence_messages DROP COLUMN ai");
    $r = shell_exec(PHP_BINARY . ' -r ' . escapeshellarg('define("DB_NAME","vendhan_test_sai"); $_SERVER["DOCUMENT_ROOT"]="/var/www"; require "' . __DIR__ . '/../config/config.php"; require "' . __DIR__ . '/../includes/auth.php"; require_once "' . __DIR__ . '/../includes/functions.php"; require_once "' . __DIR__ . '/../includes/support_ai.php"; licence_message_add(1, "customer", "M", "hi", null); echo json_encode([support_ai_ready(), count(licence_messages_list(1, "admin", 0)["messages"]) > 0, support_ai_why_off() !== null]);'));
    eq(trim((string) $r), '[false,true,true]');
});
$root->exec('DROP DATABASE IF EXISTS vendhan_test_sai');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
