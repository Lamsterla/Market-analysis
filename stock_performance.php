<?php
/**
 * Individual Stock Trading Performance & Intelligence Report Page
 * Read-only audit timeline, historical review, 5-criteria evaluation, and summary generator.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/performance_engine.php';

auth_require_login();
$userId = get_current_user_id();

$symbol = trim(strtoupper((string)($_GET['symbol'] ?? '')));
$generateSummary = isset($_GET['summary']) && $_GET['summary'] === '1';

$detail = null;
$errorMessage = null;

if ($symbol === '') {
    $errorMessage = 'No stock symbol specified. Please select a stock from the Performance dashboard.';
} else {
    try {
        $detail = perf_get_individual_stock_data($userId, $symbol, $generateSummary);
        if (!$detail) {
            $errorMessage = "No trading records or open position found for symbol '{$symbol}' on your account.";
        }
    } catch (Throwable $e) {
        $errorMessage = 'Unable to load individual stock performance: ' . $e->getMessage();
    }
}

$pageTitle = ($symbol !== '' ? "{$symbol} Performance" : 'Stock Performance') . ' - StockPulse';
require_once __DIR__ . '/includes/header.php';
?>

<style>
.perf-score-hero {
    background: linear-gradient(135deg, #FFFFFF 0%, #FAF0E1 100%);
    border: 1.5px solid var(--color-primary);
    border-radius: var(--radius-lg);
    padding: 26px 28px;
    margin-bottom: 24px;
    box-shadow: var(--shadow-md);
}
.perf-score-header-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 16px;
    padding-bottom: 18px;
    border-bottom: 1px solid var(--border-subtle);
    margin-bottom: 18px;
}
.perf-big-score {
    font-family: var(--font-mono);
    font-size: 2.1rem;
    font-weight: 800;
    color: var(--text-primary);
    line-height: 1.1;
}
.perf-rating-badge {
    display: inline-block;
    padding: 5px 12px;
    border-radius: var(--radius-pill);
    font-size: 0.82rem;
    font-weight: 700;
    background: var(--color-primary-subtle);
    color: #3E3FB5;
    border: 1px solid var(--color-primary-border);
}
.perf-3col-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 16px;
}
.perf-subbox {
    background: #FFFFFF;
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius-md);
    padding: 14px 16px;
}
.perf-subbox h4 {
    font-size: 0.84rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    margin-bottom: 8px;
    color: var(--text-secondary);
}
.perf-subbox ul {
    padding-left: 18px;
    font-size: 0.88rem;
    color: var(--text-primary);
    line-height: 1.55;
}
.perf-report-section {
    margin-bottom: 24px;
}
.perf-list {
    padding-left: 20px;
    line-height: 1.7;
    color: var(--text-primary);
    font-size: 0.94rem;
}
.perf-list li + li {
    margin-top: 6px;
}
.perf-callout {
    background: var(--color-canvas-soft);
    border-left: 4px solid var(--color-primary);
    border-radius: var(--radius-sm);
    padding: 14px 16px;
    margin-bottom: 14px;
    font-size: 0.92rem;
    line-height: 1.6;
}
.perf-callout-hindsight {
    background: rgba(213, 232, 230, 0.35);
    border-left-color: var(--color-secondary-dark);
}
</style>

<div class="page-header" style="flex-wrap: wrap; gap: 14px;">
    <div>
        <div style="margin-bottom: 6px;">
            <a href="performance.php" style="color: #5859DF; font-size: 0.86rem; font-weight: 700; text-decoration: none;">
                &larr; Back to Performance Dashboard
            </a>
        </div>
        <h1 class="page-title">
            <?php if ($detail): ?>
                <?= htmlspecialchars($detail['overview']['company_name']) ?>
                <span class="font-mono" style="font-size: 1.15rem; color: #5859DF;">(<?= htmlspecialchars($detail['overview']['symbol']) ?>)</span>
            <?php else: ?>
                Stock Performance
            <?php endif; ?>
        </h1>
        <p class="page-subtitle">Complete recorded activity history, stop-loss audit, and performance evaluation.</p>
    </div>

    <?php if ($detail): ?>
        <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
            <a href="stock_performance.php?symbol=<?= urlencode($detail['overview']['symbol']) ?>&amp;summary=1#performanceSummarySection" class="btn btn-primary" id="generateSummaryBtn">
                Generate Performance Summary
            </a>
            <a href="stock_analysis.php?symbol=<?= urlencode($detail['overview']['symbol']) ?>" class="btn btn-secondary">
                Technical Charts
            </a>
        </div>
    <?php endif; ?>
</div>

<?php if ($errorMessage): ?>
    <div class="alert alert-error">
        <span><?= htmlspecialchars($errorMessage) ?></span>
    </div>
    <div class="panel">
        <a href="performance.php" class="btn btn-primary">Return to Performance Dashboard</a>
    </div>
<?php elseif ($detail): ?>
    <?php
    $ov = $detail['overview'];
    $timeline = $detail['timeline'];
    $eval = $detail['evaluation'];
    $histData = $detail['history_data'];
    ?>

    <!-- 1. Stock Overview Cards -->
    <section class="metrics-grid">
        <div class="metric-card">
            <div class="metric-header">
                <span class="metric-label">Stock Overview</span>
                <span class="badge <?= $ov['status'] === 'OPEN' ? 'badge-buy' : 'badge-manual' ?>"><?= $ov['status'] ?></span>
            </div>
            <div class="metric-value font-mono" style="font-size: 1.25rem;"><?= htmlspecialchars($ov['symbol']) ?></div>
            <div class="metric-sub"><?= htmlspecialchars($ov['company_name']) ?></div>
        </div>

        <div class="metric-card">
            <div class="metric-header">
                <span class="metric-label">Avg Purchase Price</span>
                <span class="metric-icon">🏷️</span>
            </div>
            <div class="metric-value"><?= format_money((float)$ov['avg_buy_price'], 'INR') ?></div>
            <div class="metric-sub"><?= (int)$ov['buy_count'] ?> buy order(s)</div>
        </div>

        <div class="metric-card">
            <div class="metric-header">
                <span class="metric-label">Shares Purchased / Sold</span>
                <span class="metric-icon">🔄</span>
            </div>
            <div class="metric-value font-mono"><?= number_format((int)$ov['total_qty_bought']) ?> / <?= number_format((int)$ov['total_qty_sold']) ?></div>
            <div class="metric-sub">Remaining Qty: <strong><?= number_format((int)$ov['remaining_qty']) ?></strong></div>
        </div>

        <div class="metric-card">
            <div class="metric-header">
                <span class="metric-label">Realised P&amp;L</span>
                <span class="metric-icon">💰</span>
            </div>
            <div class="metric-value <?= $ov['realised_pnl'] >= 0 ? 'positive' : 'negative' ?>">
                <?= ($ov['realised_pnl'] >= 0 ? '+' : '') . format_money((float)$ov['realised_pnl'], 'INR') ?>
            </div>
            <div class="metric-sub">From <?= (int)$ov['sell_count'] ?> closed sale(s)</div>
        </div>

        <div class="metric-card">
            <div class="metric-header">
                <span class="metric-label">Unrealised P&amp;L</span>
                <span class="metric-icon">📊</span>
            </div>
            <?php if ($ov['unrealised_pnl'] !== null): ?>
                <div class="metric-value <?= $ov['unrealised_pnl'] >= 0 ? 'positive' : 'negative' ?>">
                    <?= ($ov['unrealised_pnl'] >= 0 ? '+' : '') . format_money((float)$ov['unrealised_pnl'], 'INR') ?>
                </div>
                <div class="metric-sub"><?= format_percent((float)$ov['unrealised_pnl_percent']) ?> (Live: <?= format_money((float)$ov['current_price'], 'INR') ?>)</div>
            <?php else: ?>
                <div class="metric-value text-muted" style="font-size: 1.15rem;">Closed</div>
                <div class="metric-sub">0 shares currently open</div>
            <?php endif; ?>
        </div>

        <div class="metric-card">
            <div class="metric-header">
                <span class="metric-label">Stop-Loss Executions</span>
                <span class="metric-icon">⚡</span>
            </div>
            <div class="metric-value"><?= number_format((int)$ov['stop_loss_executions']) ?></div>
            <div class="metric-sub">
                <?php if ($ov['active_stop_loss_price'] !== null): ?>
                    Active SL: <?= format_money((float)$ov['active_stop_loss_price'], 'INR') ?>
                <?php else: ?>
                    No active SL on position
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- 2. Generated Individual Performance Report (Triggered by Generate Performance Summary Button) -->
    <?php if ($generateSummary && !empty($eval['report'])): ?>
        <?php $report = $eval['report']; ?>
        <div id="performanceSummarySection">
            <!-- Prominent Performance Score Card -->
            <section class="perf-score-hero">
                <div class="perf-score-header-row">
                    <div>
                        <div style="font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.6px; color: #5859DF; margin-bottom: 4px;">
                            Trading Performance &amp; Intelligence Report (Read-Only Analysis)
                        </div>
                        <div class="perf-big-score">
                            <?= htmlspecialchars($ov['symbol']) ?> Trading Performance: <?= htmlspecialchars($eval['score_display']) ?>
                        </div>
                    </div>
                    <div style="text-align: right;">
                        <span class="perf-rating-badge">Overall Rating: <?= htmlspecialchars($eval['rating']) ?></span>
                        <div class="text-muted" style="font-size: 0.78rem; margin-top: 6px;">
                            Evaluated <?= number_format((float)$eval['evaluated_points'], 2) ?> / <?= number_format((float)$eval['evaluated_weight'], 1) ?> available weight points
                        </div>
                    </div>
                </div>

                <?php if (empty($histData['available'])): ?>
                    <div class="alert alert-warning" style="margin-bottom: 16px;">
                        <span>Historical price data notice: <?= htmlspecialchars($histData['error'] ?? 'Full historical market bars unavailable.') ?> Criteria requiring historical market comparison are marked Unavailable rather than invented.</span>
                    </div>
                <?php endif; ?>

                <div class="perf-3col-grid">
                    <div class="perf-subbox">
                        <h4 style="color: var(--color-profit);">Strengths</h4>
                        <ul>
                            <?php if (!empty($eval['strengths'])): ?>
                                <?php foreach ($eval['strengths'] as $strItem): ?>
                                    <li><?= htmlspecialchars($strItem) ?></li>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <li>Completed recorded trades within simulator capital limits.</li>
                            <?php endif; ?>
                        </ul>
                    </div>

                    <div class="perf-subbox">
                        <h4 style="color: var(--color-loss);">Weaknesses</h4>
                        <ul>
                            <?php if (!empty($eval['weaknesses'])): ?>
                                <?php foreach ($eval['weaknesses'] as $wkItem): ?>
                                    <li><?= htmlspecialchars($wkItem) ?></li>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <li>No major weaknesses flagged from available transaction records.</li>
                            <?php endif; ?>
                        </ul>
                    </div>

                    <div class="perf-subbox">
                        <h4 style="color: #5859DF;">Areas Requiring Improvement</h4>
                        <ul>
                            <?php if (!empty($eval['improvements_needed'])): ?>
                                <?php foreach ($eval['improvements_needed'] as $impArea): ?>
                                    <li><strong><?= htmlspecialchars($impArea) ?></strong> scored below target (&lt; 1.5/2.0).</li>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <li>Continue maintaining disciplined sizing and stop-loss rules.</li>
                            <?php endif; ?>
                        </ul>
                    </div>
                </div>
            </section>

            <!-- Section A: What You Did -->
            <section class="panel perf-report-section">
                <div class="panel-header">
                    <h2 class="panel-title">A. What You Did</h2>
                </div>
                <ul class="perf-list" style="margin-bottom: 16px;">
                    <?php foreach ($report['section_a']['summary_lines'] as $line): ?>
                        <li><?= htmlspecialchars($line) ?></li>
                    <?php endforeach; ?>
                </ul>

                <div class="perf-3col-grid">
                    <div class="perf-subbox" style="border-color: var(--color-profit-border);">
                        <h4 style="color: var(--color-profit);">Good Decisions</h4>
                        <ul>
                            <?php foreach ($report['section_a']['good_decisions'] as $gd): ?>
                                <li><?= htmlspecialchars($gd) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <div class="perf-subbox" style="border-color: var(--color-loss-border);">
                        <h4 style="color: var(--color-loss);">Trading Mistakes Identified</h4>
                        <ul>
                            <?php foreach ($report['section_a']['mistakes'] as $mk): ?>
                                <li><?= htmlspecialchars($mk) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            </section>

            <!-- Section B: What You Should Have Done -->
            <section class="panel perf-report-section">
                <div class="panel-header">
                    <h2 class="panel-title">B. What You Should Have Done</h2>
                </div>

                <div class="perf-callout">
                    <strong>1. Entry Timing &amp; Pre-Trade Conditions (Based Strictly on Data Known at Entry):</strong><br>
                    <?= htmlspecialchars($report['section_b']['pre_entry_evaluation']) ?>
                </div>

                <div class="perf-callout">
                    <strong>2. Stop-Loss Placement Review:</strong><br>
                    <?= htmlspecialchars($report['section_b']['stop_loss_evaluation']) ?>
                </div>

                <div class="perf-callout perf-callout-hindsight">
                    <strong>3. Post-Trade Hindsight Review (Market Movement After Entry — Not Available at Order Time):</strong><br>
                    <?= htmlspecialchars($report['section_b']['hindsight_analysis']) ?>
                </div>
            </section>

            <!-- Section C: Performance Evaluation Criteria Table -->
            <section class="panel perf-report-section">
                <div class="panel-header">
                    <h2 class="panel-title">
                        <span>C. Performance Evaluation Breakdown</span>
                        <span class="badge badge-buy">Final Score: <?= htmlspecialchars($eval['score_display']) ?></span>
                    </h2>
                </div>

                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Criteria</th>
                                <th>Weight</th>
                                <th>Score</th>
                                <th>Reasoning (Decision Quality Analysis)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($report['section_c'] as $crit): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($crit['name']) ?></strong></td>
                                    <td class="font-mono"><?= (int)$crit['weight'] ?></td>
                                    <td class="font-mono">
                                        <?php if ($crit['available'] && $crit['score'] !== null): ?>
                                            <strong><?= number_format((float)$crit['score'], 2) ?> / <?= (int)$crit['weight'] ?></strong>
                                        <?php else: ?>
                                            <span class="badge badge-manual">Unavailable</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="font-size: 0.88rem; color: var(--text-secondary);">
                                        <?= htmlspecialchars($crit['reason']) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <tr style="background: var(--color-canvas-soft); font-weight: 700;">
                                <td>Total Performance Score</td>
                                <td class="font-mono">10</td>
                                <td class="font-mono" style="color: #3E3FB5;"><?= htmlspecialchars($eval['score_display']) ?></td>
                                <td style="font-size: 0.86rem;">
                                    Normalized across evaluated criteria (evaluates decision quality, risk control, and discipline—not profit alone).
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Section D: Improvement Suggestions -->
            <section class="panel perf-report-section">
                <div class="panel-header">
                    <h2 class="panel-title">D. Improvement Suggestions</h2>
                </div>
                <ul class="perf-list">
                    <?php foreach ($report['section_d'] as $sug): ?>
                        <li>
                            <strong><?= htmlspecialchars($sug['type']) ?>:</strong>
                            <?= htmlspecialchars($sug['text']) ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        </div>
    <?php elseif (!$generateSummary): ?>
        <section class="panel" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px; background: linear-gradient(135deg, #FFFFFF 0%, #FAF0E1 100%);">
            <div>
                <h2 class="panel-title" style="margin-bottom: 4px;">Ready for Decision-Quality Review?</h2>
                <p class="text-muted" style="font-size: 0.9rem;">
                    Click <strong>Generate Performance Summary</strong> to evaluate entry timing, exit execution, stop-loss management, risk sizing, and historical hindsight for <strong><?= htmlspecialchars($ov['symbol']) ?></strong>.
                </p>
            </div>
            <a href="stock_performance.php?symbol=<?= urlencode($ov['symbol']) ?>&amp;summary=1#performanceSummarySection" class="btn btn-primary">
                Generate Performance Summary
            </a>
        </section>
    <?php endif; ?>

    <!-- 3. Complete Activity Timeline -->
    <section class="panel">
        <div class="panel-header">
            <h2 class="panel-title">
                <span>Complete Activity Timeline (<?= htmlspecialchars($ov['symbol']) ?>)</span>
                <span class="badge badge-manual"><?= count($timeline) ?> Recorded Event<?= count($timeline) === 1 ? '' : 's' ?></span>
            </h2>
        </div>

        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Date &amp; Timestamp</th>
                        <th>Activity</th>
                        <th>Quantity</th>
                        <th>Price / Trigger Level</th>
                        <th>Realised P&amp;L</th>
                        <th>Recorded Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($timeline)): ?>
                        <tr>
                            <td colspan="6" class="table-empty">
                                No recorded activity events found for <?= htmlspecialchars($ov['symbol']) ?>.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($timeline as $ev): ?>
                            <tr>
                                <td class="text-muted"><small><?= htmlspecialchars($ev['timestamp']) ?></small></td>
                                <td>
                                    <span class="badge <?= htmlspecialchars($ev['badge_class']) ?>">
                                        <?= htmlspecialchars($ev['title']) ?>
                                    </span>
                                </td>
                                <td class="font-mono">
                                    <?= $ev['quantity'] !== null ? number_format((int)$ev['quantity']) : '<span class="text-muted">-</span>' ?>
                                </td>
                                <td class="font-mono">
                                    <?= $ev['price'] !== null ? format_money((float)$ev['price'], 'INR') : '<span class="text-muted">-</span>' ?>
                                </td>
                                <td class="font-mono">
                                    <?php if ($ev['realised_pnl'] !== null): ?>
                                        <span class="<?= (float)$ev['realised_pnl'] >= 0 ? 'positive' : 'negative' ?>">
                                            <?= ((float)$ev['realised_pnl'] >= 0 ? '+' : '') . format_money((float)$ev['realised_pnl'], 'INR') ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td style="font-size: 0.86rem; color: var(--text-secondary);">
                                    <?= htmlspecialchars($ev['details']) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
