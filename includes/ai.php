<?php
/**
 * Paid AI use (Claude): what it costs, who may use it, and the provider's on / off switches.
 *
 *   ai_log (V049)            one row per AI answer on this copy: feature, model, tokens, cost in US$. Numbers only —
 *                            never the bill, the photo or what was read. On the licence server also the AI it ran for
 *                            other copies (voice control) with their install id.
 *   ai_remote_usage (V049)   licence server only: the monthly totals other copies report about their own AI use
 *                            (bill reading on their own key) with the licence check — numbers only.
 *   ai_blocked (V049)        licence server only: copies the provider switched AI off for.
 *
 * Switches (the provider, Licence Customers → AI usage on the licence server):
 *   this site          setting ai_off_self = '1'
 *   all other copies   setting ai_off_all  = '1'   — copies learn it with the licence check (setting ai_off_provider)
 *   one copy           ai_blocked row                — likewise
 *   Billora companies  central table company_ai in the billora database: row '*' = all, row <code> = one company;
 *                      monthly_limit = AI readings a month (AI_MONTHLY_LIMIT when not set).
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/licence.php';   // licence_is_server(), setting()

/** US$ per million tokens [input, output], by model family (prompts up to 100K tokens). */
const AI_PRICES = ['haiku' => [0.10, 0.50], 'sonnet' => [2.00, 10.00], 'opus' => [4.00, 20.00], 'fable' => [8.00, 40.00], 'mythos' => [8.00, 40.00]];
/** What each feature is called on screen. */
const AI_FEATURES = ['bill_read' => 'Bill reading', 'voice' => 'Voice assistant', 'photo_read' => 'Photo → supplier / customer / product', 'calc_check' => 'Calculator photo check',
    'sale_read' => 'Photo → sales bill', 'expense_read' => 'Receipt → expense', 'support_chat' => 'Support chat answers', 'lang' => 'Languages (translating the screens)'];
defined('AI_USD_INR') || define('AI_USD_INR', 88.0);              // ₹ per US$ for showing costs
defined('AI_MONTHLY_LIMIT') || define('AI_MONTHLY_LIMIT', 50);    // Billora: AI readings per company a month

/** Cost in US$ of one answer. */
function ai_cost_usd(string $model, int $in, int $out): float
{
    $p = [4.00, 20.00];   // unknown model: count it at the Opus price rather than too low
    foreach (AI_PRICES as $family => $rate) if (str_contains($model, $family)) { $p = $rate; break; }
    return round(($in * $p[0] + $out * $p[1]) / 1e6, 6);
}

function ai_inr(float $usd): float { return $usd * AI_USD_INR; }

/** "₹0.42" — small amounts with paise, big ones in whole rupees. */
function ai_money(float $usd): string
{
    $r = ai_inr($usd);
    return '₹' . ($r >= 100 ? number_format($r, 0) : number_format($r, 2));
}

/** Is the ai_log table there (V049)? */
function ai_log_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant') ? tenant() : '';
    if (!isset($ok[$k])) { try { scalar("SELECT 1 FROM ai_log LIMIT 1"); $ok[$k] = true; } catch (PDOException $e) { $ok[$k] = false; } }
    return $ok[$k];
}

/**
 * Record one AI answer. $usage: the API response's usage object (inputTokens / outputTokens).
 * $for: on the licence server, the copy it was done for (['install_id' => …, 'company' => …]).
 * Never stops the work: a missing table or a database error is only logged.
 */
function ai_log_use(string $feature, string $model, $usage, ?int $refId = null, array $for = []): void
{
    if (!ai_log_ready()) return;
    try {
        $in = (int) ($usage->inputTokens ?? 0) + (int) ($usage->cacheCreationInputTokens ?? 0) + (int) ($usage->cacheReadInputTokens ?? 0);
        $out = (int) ($usage->outputTokens ?? 0);
        $u = function_exists('current_user') ? current_user() : null;
        insert('ai_log', ['feature' => $feature, 'model' => mb_substr($model, 0, 40), 'input_tokens' => $in, 'output_tokens' => $out,
            'cost_usd' => ai_cost_usd($model, $in, $out), 'user_id' => $u['id'] ?? null, 'ref_id' => $refId,
            'install_id' => $for['install_id'] ?? null, 'company' => isset($for['company']) ? mb_substr((string) $for['company'], 0, 150) : null]);
    } catch (Throwable $e) {
        error_log('ai_log: ' . $e->getMessage());
    }
}

/** This copy's own AI use (not what the server ran for others), per month and feature: [month][feature] => [uses, in, out, usd]. */
function ai_month_totals(int $months = 2): array
{
    if (!ai_log_ready()) return [];
    $out = [];
    $from = date('Y-m-01', strtotime('first day of -' . max(0, $months - 1) . ' month'));
    foreach (all("SELECT DATE_FORMAT(created_at, '%Y-%m') m, feature, COUNT(*) n, SUM(input_tokens) i, SUM(output_tokens) o, SUM(cost_usd) c
                  FROM ai_log WHERE install_id IS NULL AND created_at >= ? GROUP BY m, feature", [$from]) as $r)
        $out[$r['m']][$r['feature']] = ['uses' => (int) $r['n'], 'in' => (int) $r['i'], 'out' => (int) $r['o'], 'usd' => (float) $r['c']];
    return $out;
}

/** AI readings this company used this month (for the Billora monthly limit). */
function ai_uses_this_month(): int
{
    if (!ai_log_ready()) return 0;
    return (int) scalar("SELECT COUNT(*) FROM ai_log WHERE install_id IS NULL AND created_at >= ?", [date('Y-m-01')]);
}

/* ------------------------------------------------------------------ switches and limits */

/** Billora: this company's row of company_ai (and the '*' row for all): ['off' => bool, 'limit' => int]. */
function ai_company_rule(): array
{
    $code = tenant();
    $r = ['off' => false, 'limit' => (int) AI_MONTHLY_LIMIT];
    try {
        ai_company_table(db());
        $rows = all("SELECT code, ai_off, monthly_limit FROM company_ai WHERE code IN ('*', ?)", [$code]);
        foreach ($rows as $x) {
            if ((int) $x['ai_off']) $r['off'] = true;
            if ($x['code'] === $code && $x['monthly_limit'] !== null) $r['limit'] = (int) $x['monthly_limit'];
        }
    } catch (Throwable $e) { /* no table yet: defaults */ }
    return $r;
}

/** The billora central table of AI switches (made on first use; the licence server makes it in the billora DB too). */
function ai_company_table(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS company_ai (
        code VARCHAR(20) NOT NULL PRIMARY KEY,
        ai_off TINYINT(1) NOT NULL DEFAULT 0,
        monthly_limit INT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/**
 * Why this copy may not use the AI now, as a message for the shop — or null when it may.
 * The edition is checked where each feature lives (purchases.scan, voice), not here.
 */
function ai_blocked_reason(): ?string
{
    if (licence_is_server()) {
        return setting('ai_off_self', '') === '1' ? 'AI is switched off on this site (Licence Customers → AI usage).' : null;
    }
    if (setting('ai_off_provider', '') === '1') return 'AI features are switched off for this shop by your software provider. Contact them to switch it on again.';
    if (multi_company() && tenant() !== '') {
        $r = ai_company_rule();
        if ($r['off']) return 'AI features are switched off for this company by the software provider. Contact them to switch it on again.';
        $used = ai_uses_this_month();
        if ($r['limit'] >= 0 && $used >= $r['limit'])
            return 'This month\'s ' . $r['limit'] . ' AI readings are used up (' . $used . ' used). They start again on the 1st — or ask your software provider for more.';
    }
    return null;
}

/** For the shop's usage page: [used this month, monthly limit or null when there is none]. */
function ai_limit_state(): array
{
    if (!multi_company() || tenant() === '') return [ai_uses_this_month(), null];
    return [ai_uses_this_month(), ai_company_rule()['limit']];
}

/* ------------------------------------------------------------------ copies ↔ licence server */

/** A customer copy that uses its own AI key reports its use (numbers only) with the licence check. */
function ai_reports_usage(): bool
{
    return !licence_is_server() && !multi_company() && defined('ANTHROPIC_API_KEY') && ANTHROPIC_API_KEY !== '' && ai_log_ready();
}

/** What a copy sends with the licence check: this and last month's totals, JSON. */
function ai_usage_report(): string
{
    return (string) json_encode(ai_month_totals(2));
}

/** Copy: apply the server's answer (provider switched AI off / on for this copy). */
function ai_apply_server_answer(array $r): void
{
    if (!array_key_exists('ai_off', $r)) return;
    $v = !empty($r['ai_off']) ? '1' : '';
    if ((string) setting('ai_off_provider', '') !== $v) save_setting('ai_off_provider', $v);
}

/** Licence server: is AI off for this copy (all copies, or this one)? */
function ai_server_off_for(string $installId): bool
{
    if (setting('ai_off_all', '') === '1') return true;
    try { return (bool) scalar("SELECT 1 FROM ai_blocked WHERE install_id = ?", [$installId]); } catch (PDOException $e) { return false; }
}

/** Licence server: store a copy's reported totals (only from a copy that proved who it is). */
function ai_server_store_report(array $req, ?array $thread): void
{
    $iid = (string) ($req['install_id'] ?? '');
    if (!$thread || !preg_match('/^[a-f0-9]{32}$/', $iid) || !isset($req['ai_usage'])) return;
    $data = json_decode((string) $req['ai_usage'], true);
    if (!is_array($data)) return;
    try {
        foreach (array_slice($data, 0, 3, true) as $month => $features) {
            if (!preg_match('/^\d{4}-\d{2}$/', (string) $month) || !is_array($features)) continue;
            foreach (array_slice($features, 0, 10, true) as $f => $t) {
                if (!isset(AI_FEATURES[$f]) || !is_array($t)) continue;
                q("REPLACE INTO ai_remote_usage (install_id, month, feature, uses, input_tokens, output_tokens, cost_usd, company, app_url, updated_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
                  [$iid, $month, $f, max(0, (int) ($t['uses'] ?? 0)), max(0, (int) ($t['in'] ?? 0)), max(0, (int) ($t['out'] ?? 0)),
                   max(0, min(100000, (float) ($t['usd'] ?? 0))), mb_substr((string) ($thread['company'] ?? ''), 0, 150) ?: null,
                   mb_substr((string) ($thread['app_url'] ?? ''), 0, 190) ?: null]);
            }
        }
    } catch (PDOException $e) { /* V049 not there yet */ }
}
