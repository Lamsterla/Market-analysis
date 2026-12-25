<?php
/**
 * Trading Performance & Intelligence Dashboard
 * Displays performance overview across all traded and held stocks for the active user.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/performance_engine.php';

auth_require_login();
$userId = get_current_user_id();

$stocks = [];
$flashMessage = null;
$flashType = 'info';

try {
    $stocks = perf_get_all_user_stocks_summary($userId);
} catch (Throwable $e) {
    $flashMessage = 'Unable to load trading performance records: ' . $e->getMessage();
    $flashType = 'error';
}

$totalTracked = count($stocks);
$openCount = count(array_filter($stocks, fn($s) => $s['status'] === 'OPEN'));
$closedCount = $totalTracked - $openCount;
$totalSlExecutions = array_sum(array_map(fn($s) => (int)$s['stop_loss_executions'], $stocks));

$pageTitle = 'Trading Performance & Intelligence - StockPulse';
require_once __DIR__ . '/includes/header.php';
?>

<style>
.perf-score-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 10px;
    border-radius: var(--radius-pill);
    font-family: var(--font-mono);
    font-size: 0.82rem;
    font-weight: 700;
}
.perf-score-high {
    background: var(--color-profit-bg);
    color: var(--color-profit);
    border: 1px solid var(--color-profit-border);
}
.perf-score-mid {
    background: var(--color-primary-subtle);
    color: #3E3FB5;
    border: 1px solid var(--color-primary-border);
}
.perf-score-low {
    background: var(--color-loss-bg);
    color: var(--color-loss);
    border: 1px solid var(--color-loss-border);
}
.perf-score-na {
    background: var(--bg-badge-neutral);
    color: var(--text-muted);
    border: 1px solid var(--border-subtle);
}
</style>

<div class="page-header">
    <div>
        <h1 class="page-title">Trading Performance &amp; Intelligence</h1>
        <p class="page-subtitle">Objective decision-quality review, activity audit, and score out of 10 across every stock you have traded or held.</p>
    </div>
    <div>
        <a href="trade_history.php" class="btn btn-secondary">View Trade Ledger</a>
    </div>
</div>

<?php if ($flashMessage): ?>
    <div class="alert alert-<?= htmlspecialchars($flashType) ?>">
        <span><?= htmlspecialchars($flashMessage) ?></span>
    </div>
<?php endif; ?>

<!-- Top Summary Overview -->
<section class="metrics-grid">
    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Tracked Stocks</span>
            <span class="metric-icon">📈</span>
        </div>
        <div class="metric-value"><?= number_format($totalTracked) ?></div>
        <div class="metric-sub">All traded &amp; held tickers</div>
    </div>

    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Open Positions</span>
            <span class="metric-icon">💼</span>
        </div>
        <div class="metric-value"><?= number_format($openCount) ?></div>
        <div class="metric-sub">Currently active holdings</div>
    </div>

    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Closed Positions</span>
            <span class="metric-icon">✅</span>
        </div>
        <div class="metric-value"><?= number_format($closedCount) ?></div>
        <div class="metric-sub">Completely exited stocks</div>
    </div>

    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Stop-Loss Executions</span>
            <span class="metric-icon">⚡</span>
        </div>
        <div class="metric-value"><?= number_format($totalSlExecutions) ?></div>
        <div class="metric-sub">Automated risk triggers</div>
    </div>
</section>

<!-- All Purchased / Traded Stocks Table -->
<section class="panel">
    <div class="panel-header">
        <h2 class="panel-title">
            <span>Stock-by-Stock Trading Performance</span>
            <span class="badge badge-manual"><?= $totalTracked ?> Stock<?= $totalTracked === 1 ? '' : 's' ?></span>
        </h2>
    </div>

    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Stock &amp; Company</th>
                    <th>Qty Bought</th>
                    <th>Qty Sold</th>
                    <th>Avg Buy Price</th>
                    <th>Realised P&amp;L</th>
                    <th>Unrealised P&amp;L</th>
                    <th>Buys / Sells / SL</th>
                    <th>Score</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($stocks)): ?>
                    <tr>
                        <td colspan="9" class="table-empty">
                            You have not purchased or traded any stocks yet. Place your first trade in <a href="buy.php" style="color: #5859DF; font-weight: 700;">Buy Stocks</a> to unlock Performance Intelligence.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($stocks as $st): ?>
                        <?php
                        $scoreVal = $st['performance_score'];
                        $scoreCls = 'perf-score-na';
                        if ($scoreVal !== null) {
                            if ($scoreVal >= 7.0) {
                                $scoreCls = 'perf-score-high';
                            } elseif ($scoreVal >= 5.0) {
                                $scoreCls = 'perf-score-mid';
                            } else {
                                $scoreCls = 'perf-score-low';
                            }
                        }
                        ?>
                        <tr>
                            <td>
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <strong class="font-mono"><?= htmlspecialchars($st['symbol']) ?></strong>
                                    <span class="badge <?= $st['status'] === 'OPEN' ? 'badge-buy' : 'badge-manual' ?>">
                                        <?= $st['status'] ?>
                                    </span>
                                </div>
                                <div class="text-muted" style="font-size: 0.8rem; margin-top: 2px;">
                                    <?= htmlspecialchars($st['company_name']) ?>
                                </div>
                            </td>
                            <td class="font-mono"><?= number_format((int)$st['total_qty_bought']) ?></td>
                            <td class="font-mono"><?= number_format((int)$st['total_qty_sold']) ?></td>
                            <td class="font-mono"><?= format_money((float)$st['avg_buy_price'], 'INR') ?></td>
                            <td class="font-mono <?= $st['realised_pnl'] >= 0 ? 'positive' : 'negative' ?>">
                                <?= ($st['realised_pnl'] >= 0 ? '+' : '') . format_money((float)$st['realised_pnl'], 'INR') ?>
                            </td>
                            <td class="font-mono">
                                <?php if ($st['unrealised_pnl'] !== null): ?>
                                    <span class="<?= $st['unrealised_pnl'] >= 0 ? 'positive' : 'negative' ?>">
                                        <?= ($st['unrealised_pnl'] >= 0 ? '+' : '') . format_money((float)$st['unrealised_pnl'], 'INR') ?>
                                    </span>
                                    <div class="text-muted" style="font-size: 0.74rem;">
                                        (<?= format_percent((float)$st['unrealised_pnl_percent']) ?>)
                                    </div>
                                <?php else: ?>
                                    <span class="text-muted"><small>N/A (Closed)</small></span>
                                <?php endif; ?>
                            </td>
                            <td class="font-mono">
                                <span title="Buy transactions"><?= (int)$st['buy_count'] ?> Buy</span> &bull;
                                <span title="Sell transactions"><?= (int)$st['sell_count'] ?> Sell</span> &bull;
                                <span title="Stop-Loss executions"><?= (int)$st['stop_loss_executions'] ?> SL</span>
                            </td>
                            <td>
                                <span class="perf-score-pill <?= $scoreCls ?>" title="<?= htmlspecialchars($st['score_rating']) ?>">
                                    <?= htmlspecialchars($st['score_display']) ?>
                                </span>
                            </td>
                            <td>
                                <a href="stock_performance.php?symbol=<?= urlencode($st['symbol']) ?>" class="btn btn-primary btn-sm">
                                    View Performance
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
