<?php
/**
 * StockPlus - Trading Performance & Intelligence Engine
 *
 * Strictly read-only analytics over actual user trading records (`trades`, `positions`, `accounts`)
 * plus append-only activity timeline tracking (`stock_activity_logs`) and Yahoo Finance
 * historical trend evaluation (with strict non-hindsight vs hindsight separation).
 */

declare(strict_types=1);

require_once __DIR__ . '/functions.php';

/**
 * Ensure `stock_activity_logs` table exists in PostgreSQL or SQLite
 */
function ensure_performance_activity_table(PDO $pdo): void {
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS stock_activity_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL DEFAULT 1,
                symbol VARCHAR(30) NOT NULL,
                event_type VARCHAR(40) NOT NULL,
                quantity INTEGER DEFAULT NULL,
                price NUMERIC(15, 2) DEFAULT NULL,
                stop_loss_price NUMERIC(15, 2) DEFAULT NULL,
                stop_loss_percent NUMERIC(5, 2) DEFAULT NULL,
                details TEXT DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_activity_user_symbol ON stock_activity_logs(user_id, symbol, created_at);
        ");
    } else {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS stock_activity_logs (
                id SERIAL PRIMARY KEY,
                user_id INTEGER NOT NULL DEFAULT 1,
                symbol VARCHAR(30) NOT NULL,
                event_type VARCHAR(40) NOT NULL,
                quantity INTEGER DEFAULT NULL,
                price NUMERIC(15, 2) DEFAULT NULL,
                stop_loss_price NUMERIC(15, 2) DEFAULT NULL,
                stop_loss_percent NUMERIC(5, 2) DEFAULT NULL,
                details TEXT DEFAULT NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_activity_user_symbol ON stock_activity_logs(user_id, symbol, created_at);
        ");
    }

    $ensured = true;
}

/**
 * Append an immutable activity record (stop-loss creation/modification/removal/trigger).
 * Safe to invoke from trading lifecycle hooks without ever breaking transactions.
 */
function perf_log_stock_activity(int $userId, string $symbol, string $eventType, array $meta = []): void {
    try {
        $pdo = get_db_connection();
        ensure_performance_activity_table($pdo);

        $stmt = $pdo->prepare("
            INSERT INTO stock_activity_logs
                (user_id, symbol, event_type, quantity, price, stop_loss_price, stop_loss_percent, details, created_at)
            VALUES
                (:uid, :sym, :etype, :qty, :price, :sl_price, :sl_pct, :details, CURRENT_TIMESTAMP)
        ");
        $stmt->execute([
            'uid'      => $userId,
            'sym'      => strtoupper(trim($symbol)),
            'etype'    => strtoupper(trim($eventType)),
            'qty'      => isset($meta['quantity']) ? (int)$meta['quantity'] : null,
            'price'    => isset($meta['price']) ? round((float)$meta['price'], 2) : null,
            'sl_price' => isset($meta['stop_loss_price']) && $meta['stop_loss_price'] !== null ? round((float)$meta['stop_loss_price'], 2) : null,
            'sl_pct'   => isset($meta['stop_loss_percent']) && $meta['stop_loss_percent'] !== null ? round((float)$meta['stop_loss_percent'], 2) : null,
            'details'  => $meta['details'] ?? null,
        ]);
    } catch (Throwable $e) {
        // Silently ignore logging failures so existing trading workflows never fail
    }
}

/**
 * Fetch all activity logs for a user & symbol (if table exists)
 */
function perf_get_activity_logs(PDO $pdo, int $userId, string $symbol): array {
    try {
        ensure_performance_activity_table($pdo);
        $stmt = $pdo->prepare("
            SELECT * FROM stock_activity_logs
            WHERE user_id = :uid AND symbol = :sym
            ORDER BY created_at ASC, id ASC
        ");
        $stmt->execute(['uid' => $userId, 'sym' => $symbol]);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Format duration between two timestamps in a human-readable way
 */
function perf_format_duration(int $startTs, int $endTs): string {
    $diff = max(0, $endTs - $startTs);
    if ($diff < 60) {
        return $diff . ' second' . ($diff === 1 ? '' : 's');
    }
    if ($diff < 3600) {
        $mins = (int)floor($diff / 60);
        return $mins . ' minute' . ($mins === 1 ? '' : 's');
    }
    if ($diff < 86400) {
        $hrs = round($diff / 3600, 1);
        return $hrs . ' hour' . ($hrs == 1.0 ? '' : 's');
    }
    $days = round($diff / 86400, 1);
    return $days . ' day' . ($days == 1.0 ? '' : 's');
}

/**
 * Build chronological activity timeline from recorded database events only.
 * Never invents events that were not recorded.
 */
function perf_build_activity_timeline(array $trades, ?array $position, array $activityLogs): array {
    $events = [];
    $slTriggerTimestamps = [];

    // 1. Add all recorded trade transactions
    foreach ($trades as $t) {
        $reason = strtoupper((string)($t['reason'] ?? ''));
        $type = strtoupper((string)($t['trade_type'] ?? ''));
        $ts = strtotime((string)$t['created_at']) ?: 0;
        $price = (float)$t['price'];
        $qty = (int)$t['quantity'];
        $total = (float)$t['total_amount'];
        $pnl = (float)($t['realised_pnl'] ?? 0.0);

        $fxNote = '';
        if (!empty($t['original_currency']) && strtoupper((string)$t['original_currency']) !== 'INR' && !empty($t['original_price'])) {
            $origSym = get_currency_display_symbol((string)$t['original_currency']);
            $fxNote = sprintf(
                ' | Orig: %s%s %s @ ₹%s',
                $origSym,
                number_format((float)$t['original_price'], 2),
                $t['original_currency'],
                number_format((float)($t['exchange_rate'] ?? 1.0), 2)
            );
        }

        if ($type === 'BUY') {
            $events[] = [
                'timestamp'   => (string)$t['created_at'],
                'ts_unix'     => $ts,
                'sort_order'  => 10,
                'event_type'  => 'BUY',
                'title'       => 'Stock Purchase',
                'badge_class' => 'badge-buy',
                'quantity'    => $qty,
                'price'       => $price,
                'total'       => $total,
                'realised_pnl'=> null,
                'details'     => sprintf(
                    'Trade #%d (%s): Bought %d share(s) at %s (Total: %s)%s',
                    (int)$t['id'],
                    $reason ?: 'MANUAL_BUY',
                    $qty,
                    format_money($price, 'INR'),
                    format_money($total, 'INR'),
                    $fxNote
                )
            ];
        } elseif ($type === 'SELL' && $reason === 'STOP_LOSS_TRIGGERED') {
            $slTriggerTimestamps[] = $ts;
            $events[] = [
                'timestamp'   => (string)$t['created_at'],
                'ts_unix'     => $ts,
                'sort_order'  => 30,
                'event_type'  => 'STOP_LOSS_TRIGGERED',
                'title'       => 'Stop-Loss Triggered & Automatic Sale',
                'badge_class' => 'badge-stoploss',
                'quantity'    => $qty,
                'price'       => $price,
                'total'       => $total,
                'realised_pnl'=> $pnl,
                'details'     => sprintf(
                    'Trade #%d: Stop-loss monitor automatically sold %d share(s) at %s (Proceeds: %s | Realised P&L: %s%s)%s',
                    (int)$t['id'],
                    $qty,
                    format_money($price, 'INR'),
                    format_money($total, 'INR'),
                    $pnl >= 0 ? '+' : '',
                    format_money($pnl, 'INR'),
                    $fxNote
                )
            ];
        } elseif ($type === 'SELL') {
            $events[] = [
                'timestamp'   => (string)$t['created_at'],
                'ts_unix'     => $ts,
                'sort_order'  => 25,
                'event_type'  => 'MANUAL_SELL',
                'title'       => 'Manual Sale',
                'badge_class' => 'badge-sell',
                'quantity'    => $qty,
                'price'       => $price,
                'total'       => $total,
                'realised_pnl'=> $pnl,
                'details'     => sprintf(
                    'Trade #%d (%s): Sold %d share(s) at %s (Proceeds: %s | Realised P&L: %s%s)%s',
                    (int)$t['id'],
                    $reason ?: 'MANUAL_SELL',
                    $qty,
                    format_money($price, 'INR'),
                    format_money($total, 'INR'),
                    $pnl >= 0 ? '+' : '',
                    format_money($pnl, 'INR'),
                    $fxNote
                )
            ];
        }
    }

    // 2. Add recorded stop-loss lifecycle logs (`stock_activity_logs`)
    $hasStopLossLog = false;
    foreach ($activityLogs as $log) {
        $etype = strtoupper((string)($log['event_type'] ?? ''));
        $ts = strtotime((string)$log['created_at']) ?: 0;

        // Deduplicate STOP_LOSS_TRIGGERED log if already represented by exact same timestamp SELL trade
        if ($etype === 'STOP_LOSS_TRIGGERED') {
            $duplicate = false;
            foreach ($slTriggerTimestamps as $tts) {
                if (abs($tts - $ts) <= 10) {
                    $duplicate = true;
                    break;
                }
            }
            if ($duplicate) {
                continue;
            }
        }

        if (in_array($etype, ['STOP_LOSS_CREATED', 'STOP_LOSS_MODIFIED', 'STOP_LOSS_REMOVED'], true)) {
            $hasStopLossLog = true;
        }

        $titleMap = [
            'STOP_LOSS_CREATED'   => 'Stop-Loss Created',
            'STOP_LOSS_MODIFIED'  => 'Stop-Loss Modified',
            'STOP_LOSS_REMOVED'   => 'Stop-Loss Removed',
            'STOP_LOSS_TRIGGERED' => 'Stop-Loss Triggered',
        ];
        $badgeMap = [
            'STOP_LOSS_CREATED'   => 'badge-manual',
            'STOP_LOSS_MODIFIED'  => 'badge-manual',
            'STOP_LOSS_REMOVED'   => 'badge-sell',
            'STOP_LOSS_TRIGGERED' => 'badge-stoploss',
        ];

        $events[] = [
            'timestamp'   => (string)$log['created_at'],
            'ts_unix'     => $ts,
            'sort_order'  => 20,
            'event_type'  => $etype,
            'title'       => $titleMap[$etype] ?? $etype,
            'badge_class' => $badgeMap[$etype] ?? 'badge-manual',
            'quantity'    => $log['quantity'] !== null ? (int)$log['quantity'] : null,
            'price'       => $log['stop_loss_price'] !== null ? (float)$log['stop_loss_price'] : ($log['price'] !== null ? (float)$log['price'] : null),
            'total'       => null,
            'realised_pnl'=> null,
            'details'     => (string)($log['details'] ?: 'Recorded stop-loss configuration event.')
        ];
    }

    // 3. If an open position has a recorded stop_loss_price on `positions` and no separate log exists yet,
    // display the actual recorded configuration from the `positions` row without inventing historical changes.
    if ($position && $position['stop_loss_price'] !== null && (float)$position['stop_loss_price'] > 0 && !$hasStopLossLog) {
        $slTsStr = (string)($position['updated_at'] ?: $position['created_at']);
        $slTs = strtotime($slTsStr) ?: 0;
        $slPrice = (float)$position['stop_loss_price'];
        $slPct = $position['stop_loss_percent'] !== null ? (float)$position['stop_loss_percent'] : null;

        $events[] = [
            'timestamp'   => $slTsStr,
            'ts_unix'     => $slTs,
            'sort_order'  => 20,
            'event_type'  => 'STOP_LOSS_RECORDED',
            'title'       => 'Stop-Loss Active (Position Record)',
            'badge_class' => 'badge-stoploss',
            'quantity'    => (int)$position['quantity'],
            'price'       => $slPrice,
            'total'       => null,
            'realised_pnl'=> null,
            'details'     => sprintf(
                'Recorded active stop-loss on open position: %s%s for %d share(s).',
                format_money($slPrice, 'INR'),
                $slPct !== null ? " ({$slPct}% below average buy price)" : '',
                (int)$position['quantity']
            )
        ];
    }

    // Sort newest first for timeline readability (while keeping tie-breaker stable)
    usort($events, function (array $a, array $b): int {
        if ($a['ts_unix'] !== $b['ts_unix']) {
            return $b['ts_unix'] <=> $a['ts_unix'];
        }
        return $b['sort_order'] <=> $a['sort_order'];
    });

    return $events;
}

/**
 * Evaluate decision-quality score (0-10) across 5 weighted criteria (2 pts each = 10 total).
 * Never awards high scores merely because a trade happened to make money.
 * Marks any criterion `Unavailable` if insufficient real DB/historical evidence exists.
 */
function perf_evaluate_stock_performance(
    array $overview,
    array $trades,
    array $timeline,
    array $account,
    array $historyData = ['available' => false],
    bool $includeNarrative = false
): array {
    $buys = array_values(array_filter($trades, fn($t) => strtoupper((string)$t['trade_type']) === 'BUY'));
    $sells = array_values(array_filter($trades, fn($t) => strtoupper((string)$t['trade_type']) === 'SELL'));
    $slSells = array_values(array_filter($sells, fn($t) => strtoupper((string)($t['reason'] ?? '')) === 'STOP_LOSS_TRIGGERED'));
    $manualSells = array_values(array_filter($sells, fn($t) => strtoupper((string)($t['reason'] ?? '')) !== 'STOP_LOSS_TRIGGERED'));

    $avgBuyPrice = (float)$overview['avg_buy_price'];
    $totalBoughtQty = (int)$overview['total_qty_bought'];
    $totalSoldQty = (int)$overview['total_qty_sold'];
    $remainingQty = (int)$overview['remaining_qty'];
    $totalBoughtAmt = (float)$overview['total_bought_amount'];
    $realisedPnl = (float)$overview['realised_pnl'];
    $unrealisedPnl = $overview['unrealised_pnl']; // float|null
    $slConfigPrice = $overview['active_stop_loss_price'];
    $slConfigPct = $overview['active_stop_loss_percent'];
    $initialBalance = max(1.0, (float)($account['initial_balance'] ?? 100000.00));

    $historyPoints = (!empty($historyData['available']) && !empty($historyData['history']) && is_array($historyData['history']))
        ? $historyData['history']
        : [];

    $firstBuyTs = !empty($buys) ? min(array_map(fn($b) => strtotime((string)$b['created_at']) ?: time(), $buys)) : null;
    $lastSellTs = !empty($sells) ? max(array_map(fn($s) => strtotime((string)$s['created_at']) ?: 0, $sells)) : null;
    $firstBuyDate = $firstBuyTs ? date('Y-m-d', $firstBuyTs) : null;
    $lastSellDate = $lastSellTs ? date('Y-m-d', $lastSellTs) : null;

    // Split historical bars strictly into Pre-Entry (information known at buy time) and Post-Entry (hindsight only)
    $preEntryBars = [];
    $holdingWindowBars = [];
    if (!empty($historyPoints) && $firstBuyDate !== null) {
        $endWindowDate = ($remainingQty === 0 && $lastSellDate !== null) ? $lastSellDate : date('Y-m-d');
        foreach ($historyPoints as $pt) {
            $d = (string)($pt['date'] ?? '');
            if ($d === '' || !isset($pt['close'])) {
                continue;
            }
            if ($d <= $firstBuyDate) {
                $preEntryBars[] = $pt;
            }
            if ($d >= $firstBuyDate && $d <= $endWindowDate) {
                $holdingWindowBars[] = $pt;
            }
        }
    }

    // Helper for comparing historical INR bars against legacy pre-FX foreign trades (if any exist in DB)
    $histOrigCurr = strtoupper((string)($historyData['original_currency'] ?? 'INR'));
    $histFxRate = (float)($historyData['exchange_rate'] ?? 1.0);
    $legacyScale = 1.0;
    if ($histOrigCurr !== 'INR' && $histFxRate > 1.5 && !empty($buys) && !empty($historyPoints)) {
        $firstBuyExRate = (float)($buys[0]['exchange_rate'] ?? 1.0);
        $firstBuyOrigCurr = strtoupper((string)($buys[0]['original_currency'] ?? 'INR'));
        $sampleBarClose = (float)($historyPoints[0]['close'] ?? 0);
        if ($firstBuyOrigCurr === 'INR' && $firstBuyExRate <= 1.01 && $sampleBarClose > 0 && ((float)$buys[0]['price'] * $histFxRate) > ($sampleBarClose * 0.4)) {
            $legacyScale = $histFxRate;
        }
    }

    // -------------------------------------------------------------------------
    // 1. CRITERION: Entry Timing (Weight: 2) - STRICTLY NON-HINDSIGHT
    // -------------------------------------------------------------------------
    $entryScore = null;
    $entryAvailable = false;
    $entryReason = 'Insufficient historical price bars prior to your entry date to objectively evaluate entry timing.';
    $entryAdvice = '';

    if (count($preEntryBars) >= 5 && !empty($buys)) {
        $entryAvailable = true;
        $firstBuyPrice = round((float)$buys[0]['price'] * $legacyScale, 2);
        $recent20 = array_slice($preEntryBars, -20);
        $closes20 = array_map(fn($x) => (float)$x['close'], $recent20);
        $min20 = min($closes20);
        $max20 = max($closes20);
        $range20 = $max20 - $min20;
        $lastPreBar = end($recent20);
        $sma20AtEntry = isset($lastPreBar['sma20']) ? (float)$lastPreBar['sma20'] : (array_sum($closes20) / count($closes20));
        $sma50AtEntry = isset($lastPreBar['sma50']) ? (float)$lastPreBar['sma50'] : null;

        $rangePct = $range20 > 0 ? (($firstBuyPrice - $min20) / $range20) * 100.0 : 50.0;
        $distFromSma20Pct = $sma20AtEntry > 0 ? (($firstBuyPrice - $sma20AtEntry) / $sma20AtEntry) * 100.0 : 0.0;

        if ($rangePct > 88.0 && $distFromSma20Pct > 3.5) {
            $entryScore = 0.75;
            $entryReason = sprintf(
                'Using only data available up to %s, the entry at %s occurred near the top (%.0f%%) of the trailing 20-day range (%s–%s) and %.1f%% above its 20-day average (%s), indicating momentum chasing.',
                $firstBuyDate,
                format_money($firstBuyPrice, 'INR'),
                min(100, $rangePct),
                format_money($min20, 'INR'),
                format_money($max20, 'INR'),
                $distFromSma20Pct,
                format_money($sma20AtEntry, 'INR')
            );
            $entryAdvice = 'Wait for pullbacks toward the 20-day moving average or support zone instead of buying extended highs.';
        } elseif ($sma50AtEntry !== null && $firstBuyPrice < $sma20AtEntry && $sma20AtEntry < $sma50AtEntry && $rangePct < 20.0) {
            $entryScore = 1.00;
            $entryReason = sprintf(
                'At entry (%s at %s), both price and the 20-day MA (%s) were below the 50-day MA (%s), entering against a prevailing short-to-medium downtrend without reversal confirmation.',
                $firstBuyDate,
                format_money($firstBuyPrice, 'INR'),
                format_money($sma20AtEntry, 'INR'),
                format_money($sma50AtEntry, 'INR')
            );
            $entryAdvice = 'Avoid catching falling downtrends early; wait for price to stabilize or reclaim the 20-day average.';
        } elseif ($rangePct >= 20.0 && $rangePct <= 70.0 && ($sma50AtEntry === null || $sma20AtEntry >= $sma50AtEntry * 0.98)) {
            $entryScore = 1.75;
            $entryReason = sprintf(
                'Up to %s, entry at %s was well-positioned within the trailing 20-day range (%.0f%% percentile between %s and %s) without overpaying at an extreme peak.',
                $firstBuyDate,
                format_money($firstBuyPrice, 'INR'),
                $rangePct,
                format_money($min20, 'INR'),
                format_money($max20, 'INR')
            );
        } else {
            $entryScore = 1.25;
            $entryReason = sprintf(
                'At entry (%s at %s), trailing 20-day price range stood between %s and %s (20-day MA: %s), representing a neutral entry location.',
                $firstBuyDate,
                format_money($firstBuyPrice, 'INR'),
                format_money($min20, 'INR'),
                format_money($max20, 'INR'),
                format_money($sma20AtEntry, 'INR')
            );
        }
    }

    // -------------------------------------------------------------------------
    // 2. CRITERION: Exit Timing (Weight: 2)
    // -------------------------------------------------------------------------
    $exitScore = null;
    $exitAvailable = false;
    $exitReason = 'Unavailable: No shares have been sold yet, so exit timing cannot be evaluated.';
    $exitAdvice = '';

    if ($totalSoldQty > 0 && !empty($sells)) {
        $avgExitPrice = round(((float)$overview['total_sold_amount'] / $totalSoldQty) * $legacyScale, 2);
        if (!empty($holdingWindowBars)) {
            $exitAvailable = true;
            $winCloses = array_map(fn($x) => (float)$x['close'], $holdingWindowBars);
            $winHigh = max($winCloses);
            $winLow = min($winCloses);
            $winSpan = $winHigh - $winLow;

            if (count($slSells) === count($sells)) {
                // Exited strictly via stop-loss execution
                $latestClose = (float)end($historyPoints)['close'];
                if ($latestClose < $avgExitPrice) {
                    $exitScore = 1.60;
                    $exitReason = sprintf(
                        'Your stop-loss exited at %s, avoiding further subsequent decline (price later traded near %s). Executing the protective exit prevented deeper capital erosion.',
                        format_money($avgExitPrice, 'INR'),
                        format_money($latestClose, 'INR')
                    );
                } else {
                    $exitScore = 1.20;
                    $exitReason = sprintf(
                        'Position exited automatically via stop-loss at %s (within holding window range %s–%s), closing out downside exposure as configured.',
                        format_money($avgExitPrice, 'INR'),
                        format_money($winLow, 'INR'),
                        format_money($winHigh, 'INR')
                    );
                }
            } else {
                // Manual exits included
                $capturePct = $winSpan > 0 ? (($avgExitPrice - $winLow) / $winSpan) * 100.0 : 50.0;
                if ($capturePct >= 75.0) {
                    $exitScore = 1.75;
                    $exitReason = sprintf(
                        'Average exit price (%s) captured %.0f%% of the holding-period price range (%s to %s), showing disciplined profit realization near strength.',
                        format_money($avgExitPrice, 'INR'),
                        $capturePct,
                        format_money($winLow, 'INR'),
                        format_money($winHigh, 'INR')
                    );
                } elseif ($capturePct >= 40.0) {
                    $exitScore = 1.25;
                    $exitReason = sprintf(
                        'Average exit at %s fell near the middle (%.0f%%) of the holding window range (%s–%s), leaving some upside on the table or exiting moderately early.',
                        format_money($avgExitPrice, 'INR'),
                        $capturePct,
                        format_money($winLow, 'INR'),
                        format_money($winHigh, 'INR')
                    );
                    $exitAdvice = 'Consider scaling out partially or using a trailing stop-loss to capture more of the move.';
                } else {
                    $exitScore = 0.75;
                    $exitReason = sprintf(
                        'Average exit price (%s) occurred in the lower third (%.0f%%) of the holding range (%s–%s), suggesting a reactive exit near local weakness.',
                        format_money($avgExitPrice, 'INR'),
                        $capturePct,
                        format_money($winLow, 'INR'),
                        format_money($winHigh, 'INR')
                    );
                    $exitAdvice = 'Define clear target and stop-loss levels before entering so exits are rule-driven rather than reactive.';
                }
            }
        } else {
            $exitReason = 'Unavailable: Historical market prices covering your holding period were not available to benchmark exit timing.';
        }
    }

    // -------------------------------------------------------------------------
    // 3. CRITERION: Stop-Loss Management (Weight: 2)
    // -------------------------------------------------------------------------
    $slAvailable = true;
    $slEventsCount = count(array_filter($timeline, fn($e) => str_starts_with($e['event_type'], 'STOP_LOSS_')));
    $slMistakes = [];
    $slStrengths = [];

    if ($remainingQty > 0) {
        if ($slConfigPrice === null || $slConfigPrice <= 0) {
            $slScore = 0.25;
            $slReason = 'Your open position currently has NO stop-loss protection set, leaving the invested capital exposed to unlimited downside drawdown.';
            $slMistakes[] = 'Holding an open position without any active stop-loss level.';
        } elseif ($slConfigPct !== null && $slConfigPct >= 40.0) {
            $slScore = 0.25;
            $slReason = sprintf(
                'The configured stop-loss (%s, %.1f%% below purchase price) is unrealistically wide and offers practically no real capital protection.',
                format_money($slConfigPrice, 'INR'),
                $slConfigPct
            );
            $slMistakes[] = sprintf('Setting an ineffective %.1f%% stop-loss (%s) that fails to cap risk.', $slConfigPct, format_money($slConfigPrice, 'INR'));
        } elseif ($slConfigPct !== null && $slConfigPct < 1.0) {
            $slScore = 1.00;
            $slReason = sprintf(
                'Stop-loss is set at %s (only %.2f%% below purchase price), which is tight enough to trigger prematurely on normal intraday volatility.',
                format_money($slConfigPrice, 'INR'),
                $slConfigPct
            );
            $slMistakes[] = sprintf('Overly tight %.2f%% stop-loss risks unnecessary whipsaw exits.', $slConfigPct);
        } elseif ($slConfigPct !== null && $slConfigPct <= 12.0) {
            $slScore = 1.75;
            $slReason = sprintf(
                'Active stop-loss is well-structured at %s (%.2f%% below average purchase price), balancing volatility breathing room with downside protection.',
                format_money($slConfigPrice, 'INR'),
                $slConfigPct
            );
            $slStrengths[] = sprintf('Configured a realistic %.2f%% stop-loss (%s) on your open holding.', $slConfigPct, format_money($slConfigPrice, 'INR'));
        } else {
            $slScore = 1.00;
            $slReason = sprintf(
                'Active stop-loss is set at %s (%.2f%% below purchase price), which allows a fairly wide drawdown before triggering.',
                format_money($slConfigPrice, 'INR'),
                (float)$slConfigPct
            );
        }
    } else {
        // Position completely sold
        if (count($slSells) > 0) {
            $slAvgLossPct = $avgBuyPrice > 0 ? (($avgBuyPrice - ((float)$slSells[0]['price'])) / $avgBuyPrice) * 100.0 : 0.0;
            if ($slAvgLossPct > 15.0) {
                $slScore = 1.00;
                $slReason = sprintf(
                    'Stop-loss executed automatically (%d trigger(s)), though only after a %.1f%% price drop. Tightening stop placement can reduce per-trade loss.',
                    count($slSells),
                    $slAvgLossPct
                );
            } else {
                $slScore = 1.75;
                $slReason = sprintf(
                    'Stop-loss protection was active and executed automatically (%d execution(s)), capping downside near %.1f%% instead of allowing unchecked losses.',
                    count($slSells),
                    max(0.0, $slAvgLossPct)
                );
                $slStrengths[] = 'Relied on automated stop-loss execution rather than ignoring downside thresholds.';
            }
        } elseif ($slEventsCount > 0) {
            $slScore = 1.50;
            $slReason = 'Stop-loss records were maintained on this symbol prior to closing the trade manually.';
            $slStrengths[] = 'Maintained stop-loss configuration during the trade.';
        } else {
            $returnPctOnClosed = $totalBoughtAmt > 0 ? ($realisedPnl / $totalBoughtAmt) * 100.0 : 0.0;
            if ($returnPctOnClosed < -10.0) {
                $slScore = 0.25;
                $slReason = sprintf(
                    'No stop-loss execution or protective stop record was used, resulting in a %.1f%% realised drawdown (%s).',
                    abs($returnPctOnClosed),
                    format_money($realisedPnl, 'INR')
                );
                $slMistakes[] = 'Exited with a >10% loss without any stop-loss rule in place.';
            } else {
                $slScore = 0.75;
                $slReason = 'Trade was closed manually with no recorded stop-loss order protecting the position while open.';
                $slMistakes[] = 'No stop-loss was configured or logged to protect against sudden gaps or reversals.';
            }
        }
    }

    // -------------------------------------------------------------------------
    // 4. CRITERION: Risk Management (Weight: 2)
    // -------------------------------------------------------------------------
    $riskAvailable = true;
    $maxCapitalDeployed = $totalBoughtAmt;
    $allocationPct = ($maxCapitalDeployed / $initialBalance) * 100.0;
    $riskMistakes = [];
    $riskStrengths = [];

    // Calculate defined capital at risk (if stop-loss present) vs unhedged exposure
    $definedRiskPctOfAccount = null;
    if ($remainingQty > 0 && $slConfigPrice !== null && $slConfigPrice > 0 && $slConfigPct !== null && $slConfigPct < 40.0) {
        $rupeeAtRisk = max(0.0, ($avgBuyPrice - $slConfigPrice) * $remainingQty);
        $definedRiskPctOfAccount = ($rupeeAtRisk / $initialBalance) * 100.0;
    }

    if ($allocationPct > 45.0) {
        $riskScore = 0.50;
        $riskReason = sprintf(
            'High concentration risk: You deployed %s (%.1f%% of your %s starting capital) into a single stock, creating heavy single-ticker exposure regardless of trade outcome.',
            format_money($maxCapitalDeployed, 'INR'),
            $allocationPct,
            format_money($initialBalance, 'INR')
        );
        $riskMistakes[] = sprintf('Over-concentrated %.1f%% of account capital in %s.', $allocationPct, $overview['symbol']);
    } elseif ($allocationPct > 25.0) {
        $riskScore = ($definedRiskPctOfAccount !== null && $definedRiskPctOfAccount <= 3.0) ? 1.50 : 1.00;
        $riskReason = sprintf(
            'Moderate-high position sizing: Allocated %s (%.1f%% of initial capital).%s',
            format_money($maxCapitalDeployed, 'INR'),
            $allocationPct,
            $definedRiskPctOfAccount !== null
                ? sprintf(' Defined stop-loss risk is %.2f%% of total capital.', $definedRiskPctOfAccount)
                : ' Without a tighter stop-loss, this concentration increases portfolio variance.'
        );
        if ($definedRiskPctOfAccount === null) {
            $riskMistakes[] = 'Allocated >25% of capital without defined stop-loss risk bounds.';
        }
    } else {
        if ($remainingQty > 0 && ($slConfigPrice === null || ($slConfigPct !== null && $slConfigPct >= 40.0))) {
            $riskScore = 1.25;
            $riskReason = sprintf(
                'Conservative position size (%s, %.1f%% of initial capital), which limits overall portfolio damage, though lack of a realistic stop-loss leaves the allocated amount unhedged.',
                format_money($maxCapitalDeployed, 'INR'),
                $allocationPct
            );
            $riskStrengths[] = sprintf('Kept capital exposure modest at %.1f%% of account balance.', $allocationPct);
        } else {
            $riskScore = 1.85;
            $riskReason = sprintf(
                'Disciplined position sizing: Allocated %s (%.1f%% of initial capital)%s.',
                format_money($maxCapitalDeployed, 'INR'),
                $allocationPct,
                $definedRiskPctOfAccount !== null
                    ? sprintf(' with defined downside risk capped at %.2f%% of account equity.', $definedRiskPctOfAccount)
                    : ' and controlled total exposure.'
            );
            $riskStrengths[] = sprintf('Controlled allocation sizing (%.1f%% of account capital).', $allocationPct);
        }
    }

    // -------------------------------------------------------------------------
    // 5. CRITERION: Overall Trading Discipline (Weight: 2)
    // -------------------------------------------------------------------------
    $discAvailable = true;
    $discScore = 1.75;
    $discNotes = [];
    $discMistakes = [];
    $discStrengths = [];

    // Check rapid-fire duplicate/impulsive BUY orders (< 120 seconds apart)
    $rapidDuplicateCount = 0;
    for ($i = 1; $i < count($buys); $i++) {
        $tPrev = strtotime((string)$buys[$i - 1]['created_at']) ?: 0;
        $tCurr = strtotime((string)$buys[$i]['created_at']) ?: 0;
        if ($tCurr > 0 && $tPrev > 0 && abs($tCurr - $tPrev) <= 120) {
            $rapidDuplicateCount++;
        }
    }
    if ($rapidDuplicateCount > 0) {
        $discScore -= 0.50;
        $discNotes[] = sprintf('Detected %d rapid back-to-back BUY execution(s) within 2 minutes, suggesting impulsive order clicking or fragmented execution.', $rapidDuplicateCount);
        $discMistakes[] = 'Placed duplicate/back-to-back buy orders within seconds instead of planning a single sized entry.';
    } else {
        $discStrengths[] = 'Avoided rapid impulsive duplicate buy clicks.';
    }

    // Check averaging down into losing price or missing SL discipline
    if ($remainingQty > 0 && ($slConfigPrice === null || ($slConfigPct !== null && $slConfigPct >= 40.0))) {
        $discScore -= 0.50;
        $discNotes[] = 'Holding an unhedged or 100%-stop-loss open trade reduces execution discipline.';
    } elseif ($slEventsCount > 0 || count($slSells) > 0) {
        $discScore += 0.25;
        $discNotes[] = 'Demonstrated systematic rule adherence by utilizing stop-loss controls.';
        $discStrengths[] = 'Followed structured risk protection via stop-loss configuration.';
    }

    // Check overtrading (excessive buy/sell churn on one symbol without edge)
    if (count($trades) >= 8 && $realisedPnl <= 0) {
        $discScore -= 0.25;
        $discNotes[] = sprintf('High transaction churn (%d trades) with non-positive realised outcome signals potential overtrading.', count($trades));
        $discMistakes[] = 'Excessive trade frequency without consistent positive edge.';
    }

    $discScore = max(0.0, min(2.0, round($discScore, 2)));
    $discReason = !empty($discNotes)
        ? implode(' ', $discNotes)
        : sprintf('Executed %d structured transaction(s) cleanly without impulsive duplicate entries or excessive churn.', count($trades));

    // -------------------------------------------------------------------------
    // Aggregate Weighted Score out of 10
    // -------------------------------------------------------------------------
    $criteria = [
        [
            'name'      => 'Entry Timing',
            'weight'    => 2,
            'available' => $entryAvailable,
            'score'     => $entryScore,
            'reason'    => $entryReason,
        ],
        [
            'name'      => 'Exit Timing',
            'weight'    => 2,
            'available' => $exitAvailable,
            'score'     => $exitScore,
            'reason'    => $exitReason,
        ],
        [
            'name'      => 'Stop-Loss Management',
            'weight'    => 2,
            'available' => $slAvailable,
            'score'     => $slScore,
            'reason'    => $slReason,
        ],
        [
            'name'      => 'Risk Management',
            'weight'    => 2,
            'available' => $riskAvailable,
            'score'     => $riskScore,
            'reason'    => $riskReason,
        ],
        [
            'name'      => 'Overall Trading Discipline',
            'weight'    => 2,
            'available' => $discAvailable,
            'score'     => $discScore,
            'reason'    => $discReason,
        ],
    ];

    $evaluatedPoints = 0.0;
    $evaluatedWeight = 0.0;
    $evaluatedCount = 0;

    foreach ($criteria as $c) {
        if ($c['available'] && $c['score'] !== null) {
            $evaluatedPoints += (float)$c['score'];
            $evaluatedWeight += (float)$c['weight'];
            $evaluatedCount++;
        }
    }

    $finalScore = null;
    $ratingLabel = 'Insufficient Data';
    if ($evaluatedWeight > 0 && $evaluatedCount >= 2) {
        $finalScore = round(($evaluatedPoints / $evaluatedWeight) * 10.0, 1);
        if ($finalScore >= 8.0) {
            $ratingLabel = 'Strong Execution';
        } elseif ($finalScore >= 6.5) {
            $ratingLabel = 'Good';
        } elseif ($finalScore >= 5.0) {
            $ratingLabel = 'Fair';
        } elseif ($finalScore >= 3.5) {
            $ratingLabel = 'Needs Improvement';
        } else {
            $ratingLabel = 'High Risk / Weak Discipline';
        }
    }

    $result = [
        'score'             => $finalScore,
        'score_display'     => $finalScore !== null ? number_format($finalScore, 1) . '/10' : 'Unavailable',
        'rating'            => $ratingLabel,
        'evaluated_points'  => round($evaluatedPoints, 2),
        'evaluated_weight'  => $evaluatedWeight,
        'criteria'          => $criteria,
    ];

    if (!$includeNarrative) {
        return $result;
    }

    // -------------------------------------------------------------------------
    // Build Full Narrative Report Sections (A, B, C, D)
    // -------------------------------------------------------------------------
    $holdingEndTs = ($remainingQty === 0 && $lastSellTs !== null) ? $lastSellTs : time();
    $holdingDurationStr = $firstBuyTs ? perf_format_duration($firstBuyTs, $holdingEndTs) : 'N/A';

    $avgExitPriceStr = $totalSoldQty > 0
        ? format_money((float)$overview['total_sold_amount'] / $totalSoldQty, 'INR')
        : 'Not exited yet (Open position)';

    $slDecisionText = 'No stop-loss was configured on this stock.';
    if ($remainingQty > 0 && $slConfigPrice !== null) {
        $slDecisionText = sprintf('Active stop-loss configured at %s (%s%% below average purchase price).', format_money($slConfigPrice, 'INR'), $slConfigPct ?? 'N/A');
    } elseif (count($slSells) > 0) {
        $slDecisionText = sprintf('Stop-loss triggered automatically %d time(s), closing %d share(s).', count($slSells), array_sum(array_map(fn($s) => (int)$s['quantity'], $slSells)));
    } elseif ($slEventsCount > 0) {
        $slDecisionText = sprintf('%d stop-loss configuration event(s) logged before closing.', $slEventsCount);
    }

    $strengths = array_values(array_unique(array_merge($slStrengths, $riskStrengths, $discStrengths)));
    $weaknesses = array_values(array_unique(array_merge($slMistakes, $riskMistakes, $discMistakes)));

    if ($entryAvailable && $entryScore >= 1.5) {
        $strengths[] = 'Entered within a reasonable price zone based on trailing pre-trade trend data.';
    } elseif ($entryAvailable && $entryScore <= 1.0) {
        $weaknesses[] = 'Entered near local extension/downtrend based on price structure visible prior to entry.';
    }
    if ($exitAvailable && $exitScore >= 1.5) {
        $strengths[] = 'Executed exits effectively relative to the holding window price movement.';
    } elseif ($exitAvailable && $exitScore <= 1.0) {
        $weaknesses[] = 'Suboptimal exit timing relative to the holding period price range.';
    }

    // Section A: What You Did
    $sectionA = [
        'summary_lines' => [
            sprintf(
                'You executed %d BUY order(s) totaling %d share(s) of %s (%s) at a weighted average entry price of %s (Total capital deployed: %s).',
                count($buys),
                $totalBoughtQty,
                $overview['company_name'],
                $overview['symbol'],
                format_money($avgBuyPrice, 'INR'),
                format_money($totalBoughtAmt, 'INR')
            ),
            $totalSoldQty > 0
                ? sprintf(
                    'You exited %d share(s) across %d SELL order(s) (%d manual, %d automatic stop-loss) at an average exit price of %s.',
                    $totalSoldQty,
                    count($sells),
                    count($manualSells),
                    count($slSells),
                    $avgExitPriceStr
                )
                : sprintf('You have not sold any shares yet; all %d share(s) remain open.', $remainingQty),
            sprintf('Holding Duration: %s%s.', $holdingDurationStr, $remainingQty > 0 ? ' (still open)' : ' (completed)'),
            'Stop-Loss Activity: ' . $slDecisionText,
            sprintf(
                'Financial Outcome: Realised P&L is %s%s%s.',
                $realisedPnl >= 0 ? '+' : '',
                format_money($realisedPnl, 'INR'),
                $unrealisedPnl !== null
                    ? sprintf(' | Current Unrealised P&L on %d remaining share(s) is %s%s', $remainingQty, $unrealisedPnl >= 0 ? '+' : '', format_money($unrealisedPnl, 'INR'))
                    : ''
            ),
        ],
        'good_decisions' => $strengths ?: ['Maintained valid order records within virtual balance limits.'],
        'mistakes'       => $weaknesses ?: ['No major structural execution mistakes flagged from recorded data.'],
    ];

    // Section B: What You Should Have Done (Strict separation of Pre-Entry Info vs Hindsight)
    $preEntryAnalysis = 'Historical daily data prior to your entry date could not be retrieved from Yahoo Finance (or trade occurred outside the 1-year history window).';
    if (count($preEntryBars) >= 5 && !empty($buys)) {
        $recent20 = array_slice($preEntryBars, -20);
        $closes20 = array_map(fn($x) => (float)$x['close'], $recent20);
        $lastPre = end($recent20);
        $sma20Pre = isset($lastPre['sma20']) ? (float)$lastPre['sma20'] : (array_sum($closes20) / count($closes20));
        $firstBuyPrice = round((float)$buys[0]['price'] * $legacyScale, 2);
        $idealSupport = min($closes20);

        $preEntryAnalysis = sprintf(
            'At the time of your first buy (%s at %s), the trailing 20-day range known BEFORE the trade was %s – %s with a 20-day average near %s. %s',
            $firstBuyDate,
            format_money($firstBuyPrice, 'INR'),
            format_money($idealSupport, 'INR'),
            format_money(max($closes20), 'INR'),
            format_money($sma20Pre, 'INR'),
            ($firstBuyPrice > $sma20Pre * 1.03)
                ? 'Because price was stretched >3% above its 20-day average at trade time, waiting for a mean-reversion pullback toward ' . format_money($sma20Pre, 'INR') . ' would have improved reward-to-risk.'
                : 'Entry price was reasonably aligned with pre-trade moving average levels.'
        );
    }

    $slPlacementEval = '';
    if ($remainingQty > 0 && ($slConfigPrice === null || ($slConfigPct !== null && $slConfigPct >= 40.0))) {
        $recommendedSl = round($avgBuyPrice * 0.94, 2);
        $slPlacementEval = sprintf(
            'Stop-Loss Placement: Placing an initial protective stop around 5%%–7%% below entry (approx. %s) immediately at purchase would have bounded downside exposure to a known rupee loss.',
            format_money($recommendedSl, 'INR')
        );
    } elseif ($remainingQty > 0 && $slConfigPct !== null && $slConfigPct < 1.0) {
        $recommendedSl = round($avgBuyPrice * 0.95, 2);
        $slPlacementEval = sprintf(
            'Stop-Loss Placement: A %.2f%% stop is narrower than typical daily fluctuations; placing a 4%%–6%% stop (approx. %s) reduces accidental stop-outs.',
            $slConfigPct,
            format_money($recommendedSl, 'INR')
        );
    } elseif (count($slSells) > 0) {
        $slPlacementEval = 'Stop-Loss Placement: Your automated stop-loss worked as intended by closing the position when your threshold was hit rather than holding passively through deeper drawdowns.';
    } else {
        $slPlacementEval = 'Stop-Loss Placement: Using an automated stop-loss rule at entry (e.g., 5%–8% below cost or just below trailing 20-day support) ensures disciplined exit protection.';
    }

    $hindsightAnalysis = 'Hindsight historical bars during your holding window were unavailable for post-entry benchmark review.';
    if (!empty($holdingWindowBars)) {
        $winCloses = array_map(fn($x) => (float)$x['close'], $holdingWindowBars);
        $peakBar = null;
        $troughBar = null;
        foreach ($holdingWindowBars as $hb) {
            if ($peakBar === null || (float)$hb['close'] > (float)$peakBar['close']) {
                $peakBar = $hb;
            }
            if ($troughBar === null || (float)$hb['close'] < (float)$troughBar['close']) {
                $troughBar = $hb;
            }
        }
        $hindsightAnalysis = sprintf(
            'Post-Entry Hindsight (Note: NOT knowable at entry time): Between %s and %s, %s reached a daily closing peak of %s (on %s) and a low of %s (on %s). ',
            $firstBuyDate,
            ($remainingQty === 0 && $lastSellDate) ? $lastSellDate : date('Y-m-d'),
            $overview['symbol'],
            format_money((float)$peakBar['close'], 'INR'),
            $peakBar['date'],
            format_money((float)$troughBar['close'], 'INR'),
            $troughBar['date']
        );

        $cmpAvgBuy = round($avgBuyPrice * $legacyScale, 2);
        if ((float)$peakBar['close'] > $cmpAvgBuy * 1.05) {
            $potentialGain = round(((float)$peakBar['close'] - $cmpAvgBuy) * $totalBoughtQty, 2);
            $hindsightAnalysis .= sprintf(
                'Looking back with hindsight, scaling out near %s (%s) or activating a trailing stop-loss after a +5%% move could have locked in up to +%s in gross price upside.',
                format_money((float)$peakBar['close'], 'INR'),
                $peakBar['date'],
                format_money($potentialGain, 'INR')
            );
        } elseif ((float)$troughBar['close'] < $cmpAvgBuy * 0.95) {
            $hindsightAnalysis .= 'After your entry, the stock experienced >5% adverse movement, reinforcing why pre-defined stop-losses and staggered entries protect capital.';
        } else {
            $hindsightAnalysis .= 'Price remained relatively range-bound during your holding window.';
        }
    }

    $sectionB = [
        'pre_entry_evaluation' => $preEntryAnalysis,
        'stop_loss_evaluation' => $slPlacementEval,
        'hindsight_analysis'   => $hindsightAnalysis,
    ];

    // Section D: Actionable Improvement Suggestions
    $suggestions = [];
    if (!empty($strengths)) {
        $suggestions[] = ['type' => 'What You Did Correctly', 'text' => implode(' ', $strengths)];
    }
    if (!empty($weaknesses)) {
        $suggestions[] = ['type' => 'Mistakes to Correct', 'text' => implode(' ', $weaknesses)];
    }
    if ($entryAdvice !== '') {
        $suggestions[] = ['type' => 'Entry & Execution Improvement', 'text' => $entryAdvice];
    } else {
        $suggestions[] = ['type' => 'Entry & Execution Improvement', 'text' => 'Before clicking Buy, inspect the Stock Analysis page to confirm price relative to its 20-day and 50-day moving averages and RSI(14).'];
    }
    if ($exitAdvice !== '') {
        $suggestions[] = ['type' => 'Exit & Profit Taking', 'text' => $exitAdvice];
    } else {
        $suggestions[] = ['type' => 'Exit & Profit Taking', 'text' => 'Pre-define both a target exit zone and a protective stop-loss before entering a position so emotions do not dictate exits.'];
    }
    $suggestions[] = [
        'type' => 'Better Risk Management',
        'text' => sprintf(
            'Limit each single-stock position to 10%%–20%% of your virtual capital (%s–%s) and risk no more than 1%%–2%% of total equity (%s–%s) via a realistic stop-loss.',
            format_money($initialBalance * 0.10, 'INR'),
            format_money($initialBalance * 0.20, 'INR'),
            format_money($initialBalance * 0.01, 'INR'),
            format_money($initialBalance * 0.02, 'INR')
        )
    ];

    $result['strengths'] = $strengths;
    $result['weaknesses'] = $weaknesses;
    $result['improvements_needed'] = array_values(array_filter(array_map(fn($c) => ($c['available'] && $c['score'] !== null && $c['score'] < 1.5) ? $c['name'] : null, $criteria)));
    $result['report'] = [
        'section_a' => $sectionA,
        'section_b' => $sectionB,
        'section_c' => $criteria,
        'section_d' => $suggestions,
    ];

    return $result;
}

/**
 * Retrieve summary metrics + individual performance score for EVERY stock traded or held by `$userId`
 */
function perf_get_all_user_stocks_summary(int $userId): array {
    if ($userId <= 0) {
        return [];
    }

    $pdo = get_db_connection();
    $account = get_account_balance($userId);

    // 1. Fetch all trades for this user ordered chronologically
    $tStmt = $pdo->prepare("SELECT * FROM trades WHERE user_id = :uid ORDER BY created_at ASC, id ASC");
    $tStmt->execute(['uid' => $userId]);
    $allTrades = $tStmt->fetchAll() ?: [];

    // 2. Fetch all open positions for this user
    $pStmt = $pdo->prepare("SELECT * FROM positions WHERE user_id = :uid ORDER BY symbol ASC");
    $pStmt->execute(['uid' => $userId]);
    $allPositions = $pStmt->fetchAll() ?: [];

    $positionsBySymbol = [];
    $openSymbols = [];
    foreach ($allPositions as $p) {
        $positionsBySymbol[$p['symbol']] = $p;
        $openSymbols[] = $p['symbol'];
    }

    $tradesBySymbol = [];
    foreach ($allTrades as $t) {
        $tradesBySymbol[$t['symbol']][] = $t;
    }

    $allSymbols = array_values(array_unique(array_merge(array_keys($tradesBySymbol), array_keys($positionsBySymbol))));
    sort($allSymbols);

    if (empty($allSymbols)) {
        return [];
    }

    // Batch fetch live INR quotes ONLY for open positions
    $openQuotes = !empty($openSymbols) ? get_batch_stock_quotes($openSymbols) : [];

    // Fetch all activity logs for this user in 1 query if table exists
    $logsBySymbol = [];
    try {
        ensure_performance_activity_table($pdo);
        $lStmt = $pdo->prepare("SELECT * FROM stock_activity_logs WHERE user_id = :uid ORDER BY created_at ASC, id ASC");
        $lStmt->execute(['uid' => $userId]);
        foreach ($lStmt->fetchAll() as $log) {
            $logsBySymbol[$log['symbol']][] = $log;
        }
    } catch (Throwable $e) {
        $logsBySymbol = [];
    }

    $summaries = [];
    foreach ($allSymbols as $sym) {
        $symTrades = $tradesBySymbol[$sym] ?? [];
        $pos = $positionsBySymbol[$sym] ?? null;
        $symLogs = $logsBySymbol[$sym] ?? [];

        $companyName = $sym;
        if ($pos && !empty($pos['company_name'])) {
            $companyName = (string)$pos['company_name'];
        } elseif (!empty($symTrades)) {
            $lastT = end($symTrades);
            $companyName = !empty($lastT['company_name']) ? (string)$lastT['company_name'] : $sym;
        }

        $totalBoughtQty = 0;
        $totalSoldQty = 0;
        $totalBoughtAmt = 0.0;
        $totalSoldAmt = 0.0;
        $realisedPnl = 0.0;
        $buyCount = 0;
        $sellCount = 0;
        $slExecutions = 0;
        $lastActivity = $pos ? (string)($pos['updated_at'] ?: $pos['created_at']) : null;

        foreach ($symTrades as $t) {
            $tt = strtoupper((string)$t['trade_type']);
            $qty = (int)$t['quantity'];
            $amt = (float)$t['total_amount'];
            $reason = strtoupper((string)($t['reason'] ?? ''));

            if ($tt === 'BUY') {
                $buyCount++;
                $totalBoughtQty += $qty;
                $totalBoughtAmt += $amt;
            } elseif ($tt === 'SELL') {
                $sellCount++;
                $totalSoldQty += $qty;
                $totalSoldAmt += $amt;
                $realisedPnl += (float)($t['realised_pnl'] ?? 0.0);
                if ($reason === 'STOP_LOSS_TRIGGERED') {
                    $slExecutions++;
                }
            }
            $lastActivity = (string)$t['created_at'];
        }

        $remainingQty = $pos ? (int)$pos['quantity'] : max(0, $totalBoughtQty - $totalSoldQty);
        $avgBuyPrice = $pos
            ? (float)$pos['average_buy_price']
            : ($totalBoughtQty > 0 ? round($totalBoughtAmt / $totalBoughtQty, 2) : 0.0);

        $currentPrice = null;
        $unrealisedPnl = null;
        $unrealisedPct = null;

        if ($pos && $remainingQty > 0) {
            $q = $openQuotes[$sym] ?? null;
            if ($q && !empty($q['success']) && (float)($q['price'] ?? 0) > 0) {
                $currentPrice = (float)$q['price'];
                if (!empty($q['name'])) {
                    $companyName = (string)$q['name'];
                }
            } else {
                $cached = get_cached_stock_price($sym);
                $currentPrice = $cached ? (float)$cached['price'] : $avgBuyPrice;
            }
            $costBasis = round($remainingQty * $avgBuyPrice, 2);
            $mktVal = round($remainingQty * $currentPrice, 2);
            $unrealisedPnl = round($mktVal - $costBasis, 2);
            $unrealisedPct = $costBasis > 0 ? round(($unrealisedPnl / $costBasis) * 100, 2) : 0.0;
        }

        $overview = [
            'symbol'                  => $sym,
            'company_name'            => $companyName,
            'status'                  => ($pos && $remainingQty > 0) ? 'OPEN' : 'CLOSED',
            'total_qty_bought'        => $totalBoughtQty,
            'total_qty_sold'          => $totalSoldQty,
            'remaining_qty'           => $remainingQty,
            'avg_buy_price'           => $avgBuyPrice,
            'current_price'           => $currentPrice,
            'total_bought_amount'     => round($totalBoughtAmt, 2),
            'total_sold_amount'       => round($totalSoldAmt, 2),
            'realised_pnl'            => round($realisedPnl, 2),
            'unrealised_pnl'          => $unrealisedPnl,
            'unrealised_pnl_percent'  => $unrealisedPct,
            'buy_count'               => $buyCount,
            'sell_count'              => $sellCount,
            'stop_loss_executions'    => $slExecutions,
            'active_stop_loss_price'  => ($pos && $pos['stop_loss_price'] !== null) ? (float)$pos['stop_loss_price'] : null,
            'active_stop_loss_percent'=> ($pos && $pos['stop_loss_percent'] !== null) ? (float)$pos['stop_loss_percent'] : null,
            'last_activity_at'        => $lastActivity,
        ];

        $timeline = perf_build_activity_timeline($symTrades, $pos, $symLogs);
        // Fast dashboard score using available DB decision criteria (historical bars fetched on detail/summary view)
        $eval = perf_evaluate_stock_performance($overview, $symTrades, $timeline, $account, ['available' => false], false);

        $overview['performance_score'] = $eval['score'];
        $overview['score_display'] = $eval['score_display'];
        $overview['score_rating'] = $eval['rating'];

        $summaries[] = $overview;
    }

    return $summaries;
}

/**
 * Retrieve complete overview, timeline, trades, and historical data for a specific user & stock symbol
 */
function perf_get_individual_stock_data(int $userId, string $symbol, bool $withReport = false): ?array {
    $symbol = strtoupper(trim($symbol));
    if ($userId <= 0 || $symbol === '') {
        return null;
    }

    $pdo = get_db_connection();
    $account = get_account_balance($userId);

    $tStmt = $pdo->prepare("SELECT * FROM trades WHERE user_id = :uid AND symbol = :sym ORDER BY created_at ASC, id ASC");
    $tStmt->execute(['uid' => $userId, 'sym' => $symbol]);
    $trades = $tStmt->fetchAll() ?: [];

    $pStmt = $pdo->prepare("SELECT * FROM positions WHERE user_id = :uid AND symbol = :sym LIMIT 1");
    $pStmt->execute(['uid' => $userId, 'sym' => $symbol]);
    $pos = $pStmt->fetch() ?: null;

    if (empty($trades) && !$pos) {
        return null;
    }

    $activityLogs = perf_get_activity_logs($pdo, $userId, $symbol);

    $companyName = $symbol;
    if ($pos && !empty($pos['company_name'])) {
        $companyName = (string)$pos['company_name'];
    } elseif (!empty($trades)) {
        $lastT = end($trades);
        $companyName = !empty($lastT['company_name']) ? (string)$lastT['company_name'] : $symbol;
    }

    $totalBoughtQty = 0;
    $totalSoldQty = 0;
    $totalBoughtAmt = 0.0;
    $totalSoldAmt = 0.0;
    $realisedPnl = 0.0;
    $buyCount = 0;
    $sellCount = 0;
    $slExecutions = 0;

    foreach ($trades as $t) {
        $tt = strtoupper((string)$t['trade_type']);
        $qty = (int)$t['quantity'];
        $amt = (float)$t['total_amount'];
        $reason = strtoupper((string)($t['reason'] ?? ''));

        if ($tt === 'BUY') {
            $buyCount++;
            $totalBoughtQty += $qty;
            $totalBoughtAmt += $amt;
        } elseif ($tt === 'SELL') {
            $sellCount++;
            $totalSoldQty += $qty;
            $totalSoldAmt += $amt;
            $realisedPnl += (float)($t['realised_pnl'] ?? 0.0);
            if ($reason === 'STOP_LOSS_TRIGGERED') {
                $slExecutions++;
            }
        }
    }

    $remainingQty = $pos ? (int)$pos['quantity'] : max(0, $totalBoughtQty - $totalSoldQty);
    $avgBuyPrice = $pos
        ? (float)$pos['average_buy_price']
        : ($totalBoughtQty > 0 ? round($totalBoughtAmt / $totalBoughtQty, 2) : 0.0);

    $currentPrice = null;
    $unrealisedPnl = null;
    $unrealisedPct = null;

    if ($pos && $remainingQty > 0) {
        $quote = get_stock_quote($symbol, false);
        if (!empty($quote['success']) && (float)($quote['price'] ?? 0) > 0) {
            $currentPrice = (float)$quote['price'];
            if (!empty($quote['name'])) {
                $companyName = (string)$quote['name'];
            }
        } else {
            $cached = get_cached_stock_price($symbol);
            $currentPrice = $cached ? (float)$cached['price'] : $avgBuyPrice;
        }
        $costBasis = round($remainingQty * $avgBuyPrice, 2);
        $mktVal = round($remainingQty * $currentPrice, 2);
        $unrealisedPnl = round($mktVal - $costBasis, 2);
        $unrealisedPct = $costBasis > 0 ? round(($unrealisedPnl / $costBasis) * 100, 2) : 0.0;
    }

    $overview = [
        'symbol'                  => $symbol,
        'company_name'            => $companyName,
        'status'                  => ($pos && $remainingQty > 0) ? 'OPEN' : 'CLOSED',
        'total_qty_bought'        => $totalBoughtQty,
        'total_qty_sold'          => $totalSoldQty,
        'remaining_qty'           => $remainingQty,
        'avg_buy_price'           => $avgBuyPrice,
        'current_price'           => $currentPrice,
        'total_bought_amount'     => round($totalBoughtAmt, 2),
        'total_sold_amount'       => round($totalSoldAmt, 2),
        'realised_pnl'            => round($realisedPnl, 2),
        'unrealised_pnl'          => $unrealisedPnl,
        'unrealised_pnl_percent'  => $unrealisedPct,
        'buy_count'               => $buyCount,
        'sell_count'              => $sellCount,
        'stop_loss_executions'    => $slExecutions,
        'active_stop_loss_price'  => ($pos && $pos['stop_loss_price'] !== null) ? (float)$pos['stop_loss_price'] : null,
        'active_stop_loss_percent'=> ($pos && $pos['stop_loss_percent'] !== null) ? (float)$pos['stop_loss_percent'] : null,
    ];

    $timeline = perf_build_activity_timeline($trades, $pos, $activityLogs);

    $historyData = ['available' => false, 'history' => [], 'error' => null];
    if ($withReport) {
        $histRes = get_stock_history_and_indicators($symbol, '1y', false);
        if (!empty($histRes['success']) && !empty($histRes['history'])) {
            $historyData = [
                'available'     => true,
                'history'       => $histRes['history'],
                'metrics'       => $histRes['metrics'] ?? [],
                'outlook'       => $histRes['outlook'] ?? [],
                'exchange_rate' => $histRes['exchange_rate'] ?? 1.0,
                'original_currency' => $histRes['original_currency'] ?? 'INR',
            ];
        } else {
            $historyData['error'] = $histRes['error'] ?? 'Historical market data unavailable.';
        }
    }

    $evaluation = perf_evaluate_stock_performance($overview, $trades, $timeline, $account, $historyData, $withReport);

    return [
        'overview'     => $overview,
        'trades'       => $trades,
        'position'     => $pos,
        'timeline'     => $timeline,
        'history_data' => $historyData,
        'evaluation'   => $evaluation,
    ];
}
