<?php
declare(strict_types=1);

namespace TradingCard101;

use PDO;

/**
 * Multi-trigger deal alerts. Loads the active rows from alert_triggers, checks
 * each active PSA auction against every trigger, and emails the ones that match
 * at least one — noting which trigger(s) fired. De-duplicates via
 * listings.notified so each auction only alerts once.
 */
final class DealAlerts
{
    /**
     * Evaluate active auctions against all active triggers and email matches.
     * Returns the matched rows (with matched trigger labels + comp context).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function run(PDO $pdo): array
    {
        if ((string) \setting('notify_enabled', '0') !== '1') {
            return [];
        }
        $to = trim((string) \setting('notify_email', ''));
        if ($to === '') {
            return [];
        }

        $matches = self::evaluate($pdo, false)['matches'];
        if (!$matches) {
            return [];
        }

        // Only mark auctions as notified when the email ACTUALLY sent —
        // otherwise leave them unmarked so the next scan retries, and record
        // the error where the Alerts page can show it.
        if (!self::email($to, $matches)) {
            \set_setting('alerts_last_error', date('M j, g:ia') . ' — ' . (Mailer::$lastError ?: 'unknown send error'));
            return [];
        }
        \set_setting('alerts_last_error', '');
        \set_setting('alerts_last_sent', date('Y-m-d H:i:s'));
        // Keep a copy so members can browse past alert emails.
        self::logEmail($pdo, $matches);

        // Push the same picks to Kit as a broadcast. Deliberately last and
        // deliberately swallowed: the alert email has already gone out, so a
        // Kit outage must not stop these auctions being marked notified --
        // that would re-send the same email every 30 minutes.
        self::toKit($matches);

        $mark = $pdo->prepare('UPDATE listings SET notified = 1 WHERE id = ?');
        foreach ($matches as $m) {
            $mark->execute([(int)$m['id']]);
        }

        return $matches;
    }

    /**
     * Read-only evaluation used by run() and the dry-run preview. Returns
     * ['triggers'=>int active, 'candidates'=>int auctions checked, 'matches'=>[]].
     * When $includeNotified is true, auctions already alerted are still checked
     * (so a preview shows what would match regardless of de-dupe).
     */
    public static function evaluate(PDO $pdo, bool $includeNotified = false): array
    {
        $out = ['triggers' => 0, 'candidates' => 0, 'matches' => []];

        try {
            $triggers = $pdo->query('SELECT * FROM alert_triggers WHERE active = 1')->fetchAll();
        } catch (\Throwable $e) {
            return $out; // table not migrated yet
        }
        $out['triggers'] = count($triggers);
        if (!$triggers) {
            return $out;
        }

        $notCond = $includeNotified ? '' : ' AND l.notified = 0';
        $rows = $pdo->query(
            "SELECT l.id, l.ebay_item_id, l.title, l.ai_card, l.price, l.currency,
                    l.bid_count, l.end_time, l.item_url, l.notified,
                    s.keywords AS game, s.grade AS grade
             FROM listings l
             JOIN searches s ON s.id = l.search_id
             WHERE l.buying_option = 'AUCTION'
               AND l.end_time IS NOT NULL
               AND l.end_time > UTC_TIMESTAMP()
               AND s.grade LIKE 'PSA %'" . $notCond
        )->fetchAll();
        $out['candidates'] = count($rows);
        if (!$rows) {
            return $out;
        }

        $cards = array_map(fn ($r) => [
            'game' => $r['game'],
            'grade' => $r['grade'],
            'key'   => Comps::cardKey((string)$r['title']),
        ], $rows);
        $stats = Comps::statsForCards($pdo, $cards);

        $matches = [];
        foreach ($rows as $r) {
            $key   = Comps::cardKey((string)$r['title']);
            $comp  = $stats[$r['game'] . '|' . $r['grade'] . '|' . $key] ?? null;
            $price = (float) $r['price'];
            $under = ($comp && $comp['median'] > 0)
                ? round((($comp['median'] - $price) / $comp['median']) * 100, 1)
                : null;
            $hoursLeft = \hours_until((string)$r['end_time']) ?? 0.0;
            $titleLc   = strtolower((string)$r['title']);
            $isSigned  = (bool) preg_match('/\b(auto|autograph|signed|signature)/i', $titleLc);
            // Gaming cards have no "rookie": the premium marker is the 1st Edition
            // stamp (and, for WotC-era Pokemon, shadowless).
            $isFirstEd  = (bool) preg_match('/\b(1st\s*ed(ition)?|first\s*edition|shadowless)\b/i', $titleLc . ' ' . strtolower((string)($r['ai_card'] ?? '')));
            $isChase     = \is_chase_title($titleLc . ' ' . strtolower((string)($r['ai_card'] ?? '')), $r['game'] ?? null);

            $fired = [];
            foreach ($triggers as $t) {
                if (self::matches($t, $r, $price, $under, $hoursLeft, $titleLc, $isSigned, $isFirstEd, $isChase)) {
                    $fired[] = $t['label'];
                }
            }
            if ($fired) {
                $r['comp']       = $comp;
                $r['under_pct']  = $under;
                $r['hours_left'] = $hoursLeft;
                $r['triggers']   = $fired;
                $r['notified']   = (int)($r['notified'] ?? 0);
                $matches[] = $r;
            }
        }

        usort($matches, function ($a, $b) {
            $ua = $a['under_pct'] ?? -999;
            $ub = $b['under_pct'] ?? -999;
            return ($ub <=> $ua) ?: ($a['price'] <=> $b['price']);
        });

        $out['matches'] = $matches;
        return $out;
    }

    /** Does one auction satisfy every condition set on one trigger? */
    private static function matches(array $t, array $r, float $price, ?float $under, float $hoursLeft, string $titleLc, bool $isSigned, bool $isFirstEd = false, bool $isChase = false): bool
    {
        // Game.
        if (($t['game'] ?? 'all') !== 'all' && $t['game'] !== $r['game']) {
            return false;
        }
        // Grade (trigger stores the number, e.g. "10"; auction grade is "PSA 10").
        if (($t['grade'] ?? 'any') !== 'any' && strcasecmp((string)$r['grade'], 'PSA ' . $t['grade']) !== 0) {
            return false;
        }
        // Card company / brand (matched against title incl. set-name variants).
        if (($t['brand'] ?? 'all') !== 'all' && !\brand_matches($titleLc, (string)$t['brand'])) {
            return false;
        }
        // Signed / autograph.
        if (!empty($t['signed']) && !$isSigned) {
            return false;
        }
        // 1st Edition card ("1st Edition" / "shadowless" in the title or AI name).
        if (!empty($t['first_ed']) && !$isFirstEd) {
            return false;
        }
        // Chase cardr (curated per-game name list, or CHASE in the title).
        if (!empty($t['chase']) && !$isChase) {
            return false;
        }
        // Keyword in title.
        $kw = trim((string)($t['keywords'] ?? ''));
        if ($kw !== '' && !str_contains($titleLc, strtolower($kw))) {
            return false;
        }
        // Max price.
        if ($t['max_price'] !== null && $t['max_price'] !== '' && $price > (float)$t['max_price']) {
            return false;
        }
        // Ending within N hours.
        if ($t['within_hours'] !== null && $t['within_hours'] !== '' && $hoursLeft > (float)$t['within_hours']) {
            return false;
        }
        // Comp conditions.
        $needComp = !empty($t['require_comp'])
            || ($t['min_under_comp'] !== null && $t['min_under_comp'] !== '');
        if ($needComp) {
            if ($under === null) {
                return false; // no comp to compare against
            }
            $minUnder = ($t['min_under_comp'] === null || $t['min_under_comp'] === '')
                ? 0.0 : (float)$t['min_under_comp'];
            // require_comp with 0% threshold means "priced below comp at all".
            if (!empty($t['require_comp']) && $minUnder <= 0) {
                if ($under <= 0) {
                    return false;
                }
            } elseif ($under < $minUnder) {
                return false;
            }
        }
        return true;
    }

    /**
     * Everything that has to be true before an alert email can go out, checked
     * in pipeline order. Each row: ['state' => ok|warn|fail|info, 'label', 'detail'].
     * Read-only; shown at the top of the Alerts page.
     *
     * @return array<int,array{state:string,label:string,detail:string}>
     */
    public static function healthCheck(PDO $pdo): array
    {
        $rows = [];
        $add  = function (string $state, string $label, string $detail = '') use (&$rows): void {
            $rows[] = ['state' => $state, 'label' => $label, 'detail' => $detail];
        };
        $count = function (string $sql) use ($pdo): ?int {
            try {
                return (int) $pdo->query($sql)->fetchColumn();
            } catch (\Throwable $e) {
                return null;
            }
        };

        // 1. Switched on, with somewhere to send.
        $on = (string) \setting('notify_enabled', '0') === '1';
        $add($on ? 'ok' : 'fail', 'Email alerts turned on',
            $on ? '' : 'Tick “Email alerts turned on” in Email settings below and Save.');
        $to = trim((string) \setting('notify_email', ''));
        $add($to !== '' ? 'ok' : 'fail', 'Alert email address',
            $to !== '' ? $to : 'Enter the address to send alerts to in Email settings below and Save.');

        // 2. Something to match against.
        $trig = $count('SELECT COUNT(*) FROM alert_triggers WHERE active = 1');
        $add(($trig ?? 0) > 0 ? 'ok' : 'fail', 'Active triggers',
            $trig === null ? 'The alert_triggers table is missing.'
                : ($trig > 0 ? "{$trig} active" : 'Add a trigger above (or resume a paused one).'));

        // 3. Something to scan. Alerts only consider PSA auction channels.
        $chan = $count("SELECT COUNT(*) FROM searches WHERE active = 1 AND grade LIKE 'PSA %'");
        $add(($chan ?? 0) > 0 ? 'ok' : 'fail', 'PSA auction channels to scan',
            ($chan ?? 0) > 0 ? "{$chan} active"
                : 'None yet. Open Auction → Auctions, pick PSA and a grade, and press Scan once — that creates the channels the cron job scans.');

        // 4. Scans actually running.
        $lastRun = (string) \setting('cron_last_run', '');
        $status  = (string) \setting('cron_last_status', '');
        if ($lastRun === '') {
            $add('fail', 'Automatic scans (cron)', 'No scan has ever completed. Check the cron job command and the Cron secret key in Settings.');
        } else {
            $mins = max(0, (int) floor((time() - (int) strtotime($lastRun)) / 60));
            $ago  = $mins < 60 ? "{$mins} min ago" : (int) floor($mins / 60) . 'h ago';
            $stale = $mins > 45;
            $add($stale ? 'fail' : 'ok', 'Automatic scans (cron)',
                'Last scan ' . $ago . ($status !== '' ? ' — ' . $status : '')
                . ($stale ? '. Scans should run every 30 min: check the cron job and the Cron secret key in Settings.' : ''));
            if (str_contains($status, '(mock)')) {
                $add('warn', 'eBay data', 'Scans are using SAMPLE data, not live eBay. Add your eBay keys in Settings.');
            }
        }

        // 5. Live auctions to alert on.
        $live = $count("SELECT COUNT(*) FROM listings l JOIN searches s ON s.id = l.search_id
                        WHERE l.buying_option = 'AUCTION' AND l.end_time > UTC_TIMESTAMP() AND s.grade LIKE 'PSA %'");
        $add(($live ?? 0) > 0 ? 'ok' : 'fail', 'Live PSA auctions captured',
            ($live ?? 0) > 0 ? "{$live} live" : 'None — scans have not captured any live auctions yet.');
        if (($trig ?? 0) > 0 && ($live ?? 0) > 0) {
            $pending = count(self::evaluate($pdo, false)['matches']);
            $add('info', 'Waiting to be emailed', $pending > 0
                ? "{$pending} new auction(s) match a trigger and will go out on the next scan (or press “Run alerts now”)."
                : 'Nothing new matches right now — each auction is only emailed once. Use “Preview matches” to see why.');
        }

        // 6. Delivery.
        $host = trim((string) \setting('smtp_host', ''));
        $user = trim((string) \setting('smtp_user', ''));
        $from = trim((string) \setting('notify_from', '')) ?: 'alerts@tradingcard101.com';
        if ($host === '') {
            $add('warn', 'Sending method', 'PHP mail() — no SMTP set. Hostinger often accepts these and then silently drops them. Set SMTP below (smtp.hostinger.com, port 465 SSL, a real tradingcard101.com mailbox).');
        } else {
            $add('ok', 'Sending method', "SMTP via {$host}");
            if ($user !== '' && strcasecmp($from, $user) !== 0) {
                $add('fail', '“From” address matches SMTP login',
                    "“From” is {$from} but SMTP logs in as {$user}. Hostinger rejects mail whose From differs from the mailbox — set “From” to {$user}, or log in with a tradingcard101.com mailbox.");
            }
        }
        $err  = trim((string) \setting('alerts_last_error', ''));
        $sent = (string) \setting('alerts_last_sent', '');
        if ($err !== '') {
            $add('fail', 'Last send attempt', 'FAILED: ' . $err);
        } elseif ($sent !== '') {
            $add('ok', 'Last send attempt', 'Sent ' . date('M j, g:ia', (int) strtotime($sent)));
        } else {
            $add('info', 'Last send attempt', 'No alert email has been attempted yet.');
        }

        return $rows;
    }

    /** How long sent alert emails are kept for the members' history page. */
    public const HISTORY_DAYS = 90;

    /** Create the sent-alerts log when missing (idempotent). */
    public static function ensureLogTable(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS alert_emails (
                id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                sent_at     DATETIME     NOT NULL,
                match_count INT UNSIGNED NOT NULL DEFAULT 0,
                matches     MEDIUMTEXT   NOT NULL,
                PRIMARY KEY (id),
                KEY idx_sent (sent_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    /**
     * Record one sent alert email: when (UTC) and a snapshot of every auction
     * in it, as it stood at send time. Never throws — a logging failure must
     * not undo an email that has already gone out.
     */
    public static function logEmail(PDO $pdo, array $matches): void
    {
        try {
            self::ensureLogTable($pdo);
            $snap = array_map(fn ($m) => [
                'item'     => (string) ($m['ebay_item_id'] ?? ''),
                'title'    => (string) ($m['title'] ?? ''),
                'card'     => (string) (($m['ai_card'] ?? '') ?: ($m['title'] ?? '')),
                'price'    => (float) ($m['price'] ?? 0),
                'currency' => (string) (($m['currency'] ?? '') ?: 'USD'),
                'bids'     => (int) ($m['bid_count'] ?? 0),
                'end_time' => (string) ($m['end_time'] ?? ''),
                'url'      => (string) ($m['item_url'] ?? ''),
                'game'     => (string) ($m['game'] ?? ''),
                'grade'    => (string) ($m['grade'] ?? ''),
                'median'   => !empty($m['comp']) ? (float) $m['comp']['median'] : null,
                'sales'    => !empty($m['comp']) ? (int) $m['comp']['count'] : null,
                'under'    => $m['under_pct'] ?? null,
                'triggers' => array_values($m['triggers'] ?? []),
            ], $matches);
            $pdo->prepare('INSERT INTO alert_emails (sent_at, match_count, matches) VALUES (UTC_TIMESTAMP(), ?, ?)')
                ->execute([count($snap), json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            $pdo->exec('DELETE FROM alert_emails WHERE sent_at < UTC_TIMESTAMP() - INTERVAL ' . self::HISTORY_DAYS . ' DAY');
        } catch (\Throwable $e) {
            // History is a convenience; the email itself already went out.
        }
    }

    /**
     * Sent alert emails, newest first, each with its decoded auctions.
     *
     * @return array<int,array{id:int,sent_at:string,match_count:int,matches:array}>
     */
    public static function history(PDO $pdo, int $limit = 200): array
    {
        try {
            self::ensureLogTable($pdo);
            $rows = $pdo->query(
                'SELECT id, sent_at, match_count, matches FROM alert_emails
                 ORDER BY sent_at DESC, id DESC LIMIT ' . max(1, $limit)
            )->fetchAll();
        } catch (\Throwable $e) {
            return [];
        }
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['match_count'] = (int) $r['match_count'];
            $r['matches'] = json_decode((string) $r['matches'], true) ?: [];
        }
        unset($r);
        return $rows;
    }

    /**
     * One logged alert by id, as display rows ready for Kit::broadcast().
     * Used by the admin "Send to Kit" button.
     *
     * @return array{id:int,sent_at:string,match_count:int,items:array}|null
     */
    public static function emailById(PDO $pdo, int $id): ?array
    {
        try {
            self::ensureLogTable($pdo);
            $st = $pdo->prepare('SELECT id, sent_at, match_count, matches FROM alert_emails WHERE id = ?');
            $st->execute([$id]);
            $r = $st->fetch();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$r) {
            return null;
        }
        $snap = json_decode((string) $r['matches'], true);
        return [
            'id'          => (int) $r['id'],
            'sent_at'     => (string) $r['sent_at'],
            'match_count' => (int) $r['match_count'],
            'items'       => is_array($snap) ? array_map([self::class, 'displayFromSnapshot'], $snap) : [],
        ];
    }

    /**
     * Turn one logged auction (see logEmail) back into display fields. Time
     * left is measured from now, so a re-sent alert never claims an ended
     * auction is still running.
     */
    public static function displayFromSnapshot(array $s): array
    {
        $end = (string) ($s['end_time'] ?? '');
        $hrs = $end !== '' ? \hours_until($end) : null;
        if ($hrs === null) {
            $ends = '—';
        } elseif ($hrs <= 0) {
            $ends = 'ended';
        } else {
            $h = (int) max(0, round($hrs));
            $ends = $h >= 48 ? '~' . (int) round($h / 24) . ' days' : "~{$h}h";
        }
        $comp = null;
        if (isset($s['median']) && $s['median'] !== null && ($s['under'] ?? null) !== null) {
            $comp = [
                'median' => '$' . number_format((float) $s['median'], 2),
                'count'  => (int) ($s['sales'] ?? 0),
                'under'  => (int) round((float) $s['under']),
            ];
        }
        return [
            'card'  => (string) (($s['card'] ?? '') ?: ($s['title'] ?? '')),
            'price' => '$' . number_format((float) ($s['price'] ?? 0), 2),
            'bids'  => (int) ($s['bids'] ?? 0),
            'ends'  => $ends,
            'url'   => \ebay_plain_link((string) ($s['url'] ?? '')),
            'comp'  => $comp,
            'trig'  => implode(', ', (array) ($s['triggers'] ?? [])),
        ];
    }

    /**
     * Hand the alert to Kit, recording the outcome where Settings can show it.
     * Never throws: the caller is past the point of no return.
     *
     * @param array<int,array<string,mixed>> $matches
     */
    private static function toKit(array $matches): void
    {
        try {
            $cfg = \kit_config();
            if (!Kit::enabled($cfg)) {
                return;
            }
            [$ok, $msg] = Kit::broadcast($cfg, array_map([self::class, 'displayFields'], $matches));
            \set_setting('kit_last_error', $ok ? '' : date('M j, g:ia') . ' — ' . $msg);
            if ($ok) {
                \set_setting('kit_last_sent', date('Y-m-d H:i:s'));
            }
        } catch (\Throwable $e) {
            try {
                \set_setting('kit_last_error', date('M j, g:ia') . ' — ' . $e->getMessage());
            } catch (\Throwable $ignored) {
                // Nothing left to do; the alert email already went out.
            }
        }
    }

    /** Send the deal digest (HTML with a plain-text fallback). */
    private static function email(string $to, array $matches): bool
    {
        $n = count($matches);
        $subject = "TradingCard101: {$n} deal alert" . ($n === 1 ? '' : 's');
        return Mailer::send($to, $subject, self::emailText($matches), self::emailHtml($matches));
    }

    /** Normalise one match into the display fields both email formats use. */
    public static function displayFields(array $m): array
    {
        $hrs = (int) max(0, round((float)$m['hours_left']));
        $comp = null;
        if (!empty($m['comp']) && $m['under_pct'] !== null) {
            $comp = [
                'median' => '$' . number_format((float)$m['comp']['median'], 2),
                'count'  => (int) $m['comp']['count'],
                'under'  => (int) round((float)$m['under_pct']),
            ];
        }
        return [
            'card'  => (string) ($m['ai_card'] ?: $m['title']),
            'price' => '$' . number_format((float)$m['price'], 2),
            'bids'  => (int) $m['bid_count'],
            'ends'  => $hrs >= 48 ? '~' . (int) round($hrs / 24) . ' days' : "~{$hrs}h",
            // Stored PLAIN. The alert email must not carry affiliate tracking
            // (ePN forbids it), and the web pages wrap it with epn_link()
            // themselves, which is where the affiliate links belong.
            'url'   => (string) $m['item_url'],
            'comp'  => $comp,
            'trig'  => implode(', ', $m['triggers']),
        ];
    }

    /** Plain-text fallback shown by clients that don't render HTML. */
    public static function emailText(array $matches): string
    {
        $n = count($matches);
        $lines = ["{$n} auction" . ($n === 1 ? '' : 's') . " matched your triggers:\n"];
        foreach ($matches as $m) {
            $d = self::displayFields($m);
            $lines[] = "• {$d['card']}";
            $lines[] = "  Current bid {$d['price']} · {$d['bids']} bid" . ($d['bids'] === 1 ? '' : 's') . " · ends in {$d['ends']}";
            if ($d['comp']) {
                $lines[] = $d['comp']['under'] > 0
                    ? "  {$d['comp']['under']}% under comp median {$d['comp']['median']} ({$d['comp']['count']} sales)"
                    : "  Comp median {$d['comp']['median']} ({$d['comp']['count']} sales)";
            }
            $lines[] = "  Matched: {$d['trig']}";
            $lines[] = '  View on eBay: ' . \ebay_plain_link((string) $d['url']);
            $lines[] = "";
        }
        $lines[] = "— TradingCard101 deal agent";
        return implode("\n", $lines);
    }

    /** Rich HTML digest — inline styles and table layout for email clients. */
    public static function emailHtml(array $matches): string
    {
        return self::emailHtmlFromDisplay(array_map([self::class, 'displayFields'], $matches));
    }

    /**
     * Where a gated "Log in to view" button sends people: the member login,
     * which bounces them to the member Deal Alerts page once they are in.
     */
    public static function gateUrl(): string
    {
        $base = rtrim((string) \setting('site_url', 'https://tradingcard101.com'), '/');
        return $base . '/login.php?next=' . rawurlencode('/member/alerts.php');
    }

    /**
     * The renderer, over already-flattened display rows.
     *
     * Gated = the list broadcast. Same cards, same figures, but the eBay link
     * is replaced by a login that lands on the member alerts page. The eBay
     * URLs are never put in the HTML at all, so forwarding the email does not
     * leak them.
     *
     * @param array<int,array<string,mixed>> $display
     */
    public static function emailHtmlFromDisplay(array $display, bool $gated = false): string
    {
        $gateUrl = $gated ? self::gateUrl() : '';
        $n    = count($display);
        $font = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
        $intro = $n === 1
            ? '1 auction matched your alert triggers.'
            : "{$n} auctions matched your alert triggers, best value first.";
        $preheader = \e($intro . ($display ? ' Top match: ' . (string)($display[0]['card'] ?? '') : ''));

        $rows = '';
        foreach ($display as $d) {
            $compLine = '';
            if ($d['comp']) {
                $compLine = $d['comp']['under'] > 0
                    ? '<p style="margin:8px 0 0;font-size:13px;line-height:1.4;font-weight:600;color:#1d7d46;' . $font . '">'
                        . \e("{$d['comp']['under']}% under comp") . ' <span style="font-weight:400;color:#6e6e73">&middot; median '
                        . \e($d['comp']['median']) . ' &middot; ' . $d['comp']['count'] . ' sales</span></p>'
                    : '<p style="margin:8px 0 0;font-size:13px;line-height:1.4;color:#6e6e73;' . $font . '">Comp median '
                        . \e($d['comp']['median']) . ' &middot; ' . $d['comp']['count'] . ' sales</p>';
            }
            $rows .=
                '<tr><td style="padding:22px 28px;border-top:1px solid #e8e8ed">'
                . '<p style="margin:0;font-size:16px;line-height:1.4;font-weight:600;color:#1d1d1f;' . $font . '">' . \e($d['card']) . '</p>'
                . '<p style="margin:6px 0 0;font-size:13px;line-height:1.4;color:#6e6e73;' . $font . '">Current bid '
                . '<span style="font-weight:600;color:#1d1d1f">' . \e($d['price']) . '</span>'
                . ' &middot; ' . $d['bids'] . ' bid' . ($d['bids'] === 1 ? '' : 's')
                . ' &middot; ends in ' . \e($d['ends']) . '</p>'
                . $compLine
                . '<p style="margin:8px 0 0;font-size:12px;line-height:1.4;color:#86868b;' . $font . '">Matched: ' . \e($d['trig']) . '</p>'
                . '<p style="margin:16px 0 0"><a href="'
                . \e($gated ? $gateUrl : \ebay_plain_link((string) $d['url'])) . '" '
                . 'style="display:inline-block;background:#0071e3;color:#ffffff;font-size:13px;font-weight:600;line-height:1;'
                . 'padding:10px 20px;border-radius:980px;text-decoration:none;' . $font . '">'
                . ($gated ? 'Log in to view' : 'View on eBay') . '</a></p>'
                . '</td></tr>';
        }

        return
            '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all">' . $preheader . '</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f7">'
            . '<tr><td align="center" style="padding:32px 16px">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" '
            . 'style="width:600px;max-width:100%;background:#ffffff;border-radius:18px">'
            . '<tr><td style="padding:30px 28px 6px">'
            . '<p style="margin:0;font-size:21px;font-weight:700;letter-spacing:-0.3px;color:#1d1d1f;' . $font . '">TradingCard101</p>'
            . '<p style="margin:3px 0 0;font-size:11px;font-weight:600;letter-spacing:1.5px;text-transform:uppercase;color:#86868b;' . $font . '">Deal Alerts</p>'
            . '</td></tr>'
            . '<tr><td style="padding:14px 28px 22px">'
            . '<p style="margin:0;font-size:14px;line-height:1.5;color:#1d1d1f;' . $font . '">' . \e($intro) . '</p>'
            . ($gated
                ? '<p style="margin:10px 0 0;font-size:13px;line-height:1.5;color:#6e6e73;' . $font . '">'
                  . 'Log in to see the live auctions behind these picks.</p>'
                : '')
            . '</td></tr>'
            . $rows
            . '</table>'
            . '<p style="margin:22px 0 0;font-size:12px;line-height:1.6;color:#86868b;' . $font . '">'
            . 'You&rsquo;re receiving this because deal alerts are enabled in your TradingCard101 dashboard.<br>'
            . '&copy; ' . date('Y') . ' TradingCard101 &middot; Deal Agent</p>'
            . '</td></tr></table>';
    }
}
