<?php
/**
 * Portfolio Management Page
 * Displays open holdings, profit/loss, and stop-loss configuration
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/functions.php';

// Protect portfolio from unauthenticated access
auth_require_login();
$userId = get_current_user_id();

$flashMessage = null;
$flashType = 'info';

// Handle Stop-Loss Configuration Updates
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_stop_loss') {
    $posId = (int)($_POST['position_id'] ?? 0);
    $slPriceRaw = trim($_POST['stop_loss_price'] ?? '');
    $slPctRaw = trim($_POST['stop_loss_percent'] ?? '');

    $slPrice = ($slPriceRaw !== '') ? (float)$slPriceRaw : null;
    $slPct = ($slPctRaw !== '') ? (float)$slPctRaw : null;

    $res = update_position_stop_loss($posId, $slPrice, $slPct);
    if ($res['success']) {
        $flashMessage = $res['message'];
        $flashType = 'success';
    } else {
        $flashMessage = $res['error'];
        $flashType = 'error';
    }
}

// Record daily portfolio snapshot for this user
record_daily_portfolio_snapshot($userId);

// Date-range filter parameters (for Overall Portfolio Summary)
$filterRange = trim($_GET['range'] ?? 'ALL');
$filterStart = trim($_GET['start'] ?? '');
$filterEnd = trim($_GET['end'] ?? '');

$dateFilter = [];
if ($filterRange === 'TODAY') {
    $dateFilter['start'] = date('Y-m-d 00:00:00');
    $dateFilter['end'] = date('Y-m-d 23:59:59');
    $dateFilter['label'] = 'Today';
} elseif ($filterRange === '7D') {
    $dateFilter['start'] = date('Y-m-d 00:00:00', strtotime('-7 days'));
    $dateFilter['label'] = 'Last 7 Days';
} elseif ($filterRange === '30D') {
    $dateFilter['start'] = date('Y-m-d 00:00:00', strtotime('-30 days'));
    $dateFilter['label'] = 'Last 30 Days';
} elseif ($filterRange === 'CUSTOM' && !empty($filterStart)) {
    $dateFilter['start'] = $filterStart . ' 00:00:00';
    if (!empty($filterEnd)) {
        $dateFilter['end'] = $filterEnd . ' 23:59:59';
        $dateFilter['label'] = "Custom ({$filterStart} to {$filterEnd})";
    } else {
        $dateFilter['label'] = "From {$filterStart}";
    }
} else {
    $filterRange = 'ALL';
    $dateFilter['label'] = 'All Time';
}

// Fetch positions, comprehensive summary, equity snapshots, and held/traded stock list for technical outlook
$positions = [];
$analysisSummary = [];
$snapshots = [];
$outlookStocks = [];
$defaultOutlookSymbol = '';

try {
    $positions = get_open_positions($userId);
    $analysisSummary = get_portfolio_analysis_summary($dateFilter, $userId);
    $snapshots = get_portfolio_snapshots(30, $userId);
    $outlookStocks = get_all_traded_and_held_stocks_analysis([], $userId);
    if (!empty($outlookStocks)) {
        $defaultOutlookSymbol = $outlookStocks[0]['symbol'];
        foreach ($outlookStocks as $os) {
            if (!empty($os['is_open'])) {
                $defaultOutlookSymbol = $os['symbol'];
                break;
            }
        }
    }
} catch (Throwable $e) {
    $positions = [];
    $outlookStocks = [];
    $defaultOutlookSymbol = '';
    $analysisSummary = [
        'initial_balance'         => 100000.00,
        'available_cash'          => 0.00,
        'total_invested'          => 0.00,
        'portfolio_market_value'  => 0.00,
        'current_equity'          => 0.00,
        'total_realised_pnl'      => 0.00,
        'total_unrealised_pnl'    => 0.00,
        'total_pnl'               => 0.00,
        'overall_return_percent'  => 0.00,
        'completed_trades_count'  => 0,
        'profitable_trades_count' => 0,
        'losing_trades_count'     => 0,
        'win_rate_percent'        => null,
        'best_stock'              => null,
        'worst_stock'             => null,
        'ranked_holdings'         => [],
        'currency'                => 'INR',
        'open_positions_count'    => 0
    ];
    $flashMessage = 'Could not load portfolio data: ' . $e->getMessage();
    $flashType = 'error';
}

$curr = $analysisSummary['currency'] ?? 'INR';
$pageTitle = 'My Portfolio - Stock Market Simulator';
require_once __DIR__ . '/includes/header.php';
?>

<!-- Include Local Offline Chart.js -->
<script src="assets/js/chart.umd.min.js"></script>

<div class="page-header" style="flex-wrap: wrap; gap: 16px;">
    <div>
        <h1 class="page-title">Virtual Stock Portfolio</h1>
        <p class="page-subtitle">Central overview of your overall investments, open holdings, equity growth, and stop-loss protection.</p>
    </div>
    <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
        <a href="api/stock_analysis.php?action=export_csv&amp;range=<?= urlencode($filterRange) ?>&amp;start=<?= urlencode($filterStart) ?>&amp;end=<?= urlencode($filterEnd) ?>" class="btn btn-secondary" title="Export portfolio performance summary to CSV">
            📥 Export CSV Report
        </a>
        <a href="buy.php" class="btn btn-primary">+ Buy More Stocks</a>
    </div>
</div>

<?php if ($flashMessage): ?>
    <div class="alert alert-<?= $flashType ?>">
        <span><?= htmlspecialchars($flashMessage) ?></span>
    </div>
<?php endif; ?>

<!-- Date-Range Filter Controls -->
<div class="panel" style="margin-bottom: 24px; padding: 16px 20px;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 16px;">
        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
            <span style="font-size: 0.85rem; color: var(--text-secondary); font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px;">Filter Summary Period:</span>
            <a href="portfolio.php?range=ALL" class="btn btn-sm <?= $filterRange === 'ALL' ? 'btn-primary' : 'btn-secondary' ?>">All Time</a>
            <a href="portfolio.php?range=TODAY" class="btn btn-sm <?= $filterRange === 'TODAY' ? 'btn-primary' : 'btn-secondary' ?>">Today</a>
            <a href="portfolio.php?range=7D" class="btn btn-sm <?= $filterRange === '7D' ? 'btn-primary' : 'btn-secondary' ?>">Last 7 Days</a>
            <a href="portfolio.php?range=30D" class="btn btn-sm <?= $filterRange === '30D' ? 'btn-primary' : 'btn-secondary' ?>">Last 30 Days</a>
        </div>

        <form method="GET" action="portfolio.php" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
            <input type="hidden" name="range" value="CUSTOM">
            <span style="font-size: 0.82rem; color: var(--text-muted);">Custom:</span>
            <input type="date" name="start" value="<?= htmlspecialchars($filterStart) ?>" class="form-control" style="padding: 6px 10px; font-size: 0.85rem; width: auto;" required>
            <span style="color: var(--text-muted);">&rarr;</span>
            <input type="date" name="end" value="<?= htmlspecialchars($filterEnd) ?>" class="form-control" style="padding: 6px 10px; font-size: 0.85rem; width: auto;">
            <button type="submit" class="btn btn-sm btn-secondary">Apply</button>
            <?php if ($filterRange !== 'ALL'): ?>
                <a href="portfolio.php" class="btn btn-sm btn-outline-danger" title="Clear Date Filter">&times; Reset</a>
            <?php endif; ?>
        </form>
    </div>
</div>

<!-- ==========================================================================
     A. OVERALL PORTFOLIO SUMMARY
     ========================================================================== -->
<div class="section-title-wrap" style="margin-bottom: 14px;">
    <h2 style="font-size: 1.15rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 8px;">
        <span>💼 Overall Portfolio Summary</span>
        <span style="font-size: 0.78rem; font-weight: 500; color: var(--text-muted);">(Period: <?= htmlspecialchars($dateFilter['label']) ?>)</span>
    </h2>
</div>

<div class="metrics-grid" style="grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); margin-bottom: 24px;">
    <!-- 1. Initial Virtual Balance -->
    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Initial Virtual Balance</span>
            <span class="metric-icon">🏦</span>
        </div>
        <div class="metric-value font-mono">
            <?= format_money((float)($analysisSummary['initial_balance'] ?? 100000), $curr) ?>
        </div>
        <div class="metric-sub">Account Starting Base</div>
    </div>

    <!-- 2. Available Virtual Cash -->
    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Available Virtual Cash</span>
            <span class="metric-icon">💵</span>
        </div>
        <div class="metric-value font-mono">
            <?= format_money((float)($analysisSummary['available_cash'] ?? 0), $curr) ?>
        </div>
        <div class="metric-sub">Unallocated Capital</div>
    </div>

    <!-- 3. Invested in Open Holdings -->
    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Invested in Open Holdings</span>
            <span class="metric-icon">📊</span>
        </div>
        <div class="metric-value font-mono">
            <?= format_money((float)($analysisSummary['total_invested'] ?? 0), $curr) ?>
        </div>
        <div class="metric-sub"><?= (int)($analysisSummary['open_positions_count'] ?? 0) ?> Active Position(s)</div>
    </div>

    <!-- 4. Open Positions Market Value -->
    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Open Positions Market Value</span>
            <span class="metric-icon">🏷️</span>
        </div>
        <div class="metric-value font-mono">
            <?= format_money((float)($analysisSummary['portfolio_market_value'] ?? 0), $curr) ?>
        </div>
        <div class="metric-sub">Live Valuation</div>
    </div>

    <!-- 5. Current Total Portfolio Equity -->
    <div class="metric-card" style="border: 1.5px solid var(--color-primary); background: linear-gradient(135deg, #FFFFFF 0%, #FAF0E1 100%);">
        <div class="metric-header">
            <span class="metric-label" style="color: #3E3FB5; font-weight: 700;">Current Total Portfolio Equity</span>
            <span class="metric-icon">💎</span>
        </div>
        <div class="metric-value font-mono" style="color: #3E3FB5;">
            <?= format_money((float)($analysisSummary['current_equity'] ?? 0), $curr) ?>
        </div>
        <div class="metric-sub">Available Cash + Market Value</div>
    </div>

    <!-- 6. Realised Profit / Loss -->
    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Realised Profit / Loss</span>
            <span class="metric-icon">🪙</span>
        </div>
        <div class="metric-value font-mono <?= (float)($analysisSummary['total_realised_pnl'] ?? 0) >= 0 ? 'positive' : 'negative' ?>">
            <?= ((float)($analysisSummary['total_realised_pnl'] ?? 0) >= 0 ? '+' : '') . format_money((float)($analysisSummary['total_realised_pnl'] ?? 0), $curr) ?>
        </div>
        <div class="metric-sub">From Completed Sales</div>
    </div>

    <!-- 7. Unrealised Profit / Loss -->
    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Unrealised Profit / Loss</span>
            <span class="metric-icon">📈</span>
        </div>
        <div class="metric-value font-mono <?= (float)($analysisSummary['total_unrealised_pnl'] ?? 0) >= 0 ? 'positive' : 'negative' ?>">
            <?= ((float)($analysisSummary['total_unrealised_pnl'] ?? 0) >= 0 ? '+' : '') . format_money((float)($analysisSummary['total_unrealised_pnl'] ?? 0), $curr) ?>
        </div>
        <div class="metric-sub">Floating Open P&amp;L</div>
    </div>

    <!-- 8. Total Profit / Loss -->
    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Total Profit / Loss</span>
            <span class="metric-icon">🎯</span>
        </div>
        <div class="metric-value font-mono <?= (float)($analysisSummary['total_pnl'] ?? 0) >= 0 ? 'positive' : 'negative' ?>">
            <?= ((float)($analysisSummary['total_pnl'] ?? 0) >= 0 ? '+' : '') . format_money((float)($analysisSummary['total_pnl'] ?? 0), $curr) ?>
        </div>
        <div class="metric-sub">Realised + Unrealised</div>
    </div>

    <!-- 9. Overall Return Percentage -->
    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Overall Return Percentage</span>
            <span class="metric-icon">⚡</span>
        </div>
        <div class="metric-value font-mono <?= (float)($analysisSummary['overall_return_percent'] ?? 0) >= 0 ? 'positive' : 'negative' ?>">
            <?= format_percent((float)($analysisSummary['overall_return_percent'] ?? 0)) ?>
        </div>
        <div class="metric-sub">Return on Initial Capital</div>
    </div>

    <!-- 10. Completed Trades Win/Loss -->
    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Completed Trades Win/Loss</span>
            <span class="metric-icon">⚖️</span>
        </div>
        <div class="metric-value font-mono" style="font-size: 1.25rem;">
            <span class="positive"><?= (int)($analysisSummary['profitable_trades_count'] ?? 0) ?> Win</span> /
            <span class="negative"><?= (int)($analysisSummary['losing_trades_count'] ?? 0) ?> Loss</span>
        </div>
        <div class="metric-sub">
            Win Rate:
            <strong>
                <?= $analysisSummary['win_rate_percent'] !== null ? number_format((float)$analysisSummary['win_rate_percent'], 1) . '%' : 'Not available' ?>
            </strong>
            (<?= (int)($analysisSummary['completed_trades_count'] ?? 0) ?> completed)
        </div>
    </div>

    <!-- 11. Best-Performing Stock -->
    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Best-Performing Stock</span>
            <span class="metric-icon">🏆</span>
        </div>
        <?php if (!empty($analysisSummary['best_stock']) && $analysisSummary['best_stock']['total_pnl'] != 0): ?>
            <div class="metric-value font-mono positive" style="font-size: 1.25rem;">
                <?= htmlspecialchars($analysisSummary['best_stock']['symbol']) ?>
            </div>
            <div class="metric-sub positive">
                <?= ((float)$analysisSummary['best_stock']['total_pnl'] >= 0 ? '+' : '') . format_money((float)$analysisSummary['best_stock']['total_pnl'], $curr) ?>
                <?php if ($analysisSummary['best_stock']['return_pct'] !== null): ?>
                    (<?= format_percent((float)$analysisSummary['best_stock']['return_pct']) ?>)
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="metric-value font-mono" style="font-size: 1.1rem; color: var(--text-muted);">
                Not available
            </div>
            <div class="metric-sub">Requires active or completed trades</div>
        <?php endif; ?>
    </div>

    <!-- 12. Worst-Performing Stock -->
    <div class="metric-card">
        <div class="metric-header">
            <span class="metric-label">Worst-Performing Stock</span>
            <span class="metric-icon">🔻</span>
        </div>
        <?php if (!empty($analysisSummary['worst_stock']) && $analysisSummary['worst_stock']['total_pnl'] != 0): ?>
            <div class="metric-value font-mono negative" style="font-size: 1.25rem;">
                <?= htmlspecialchars($analysisSummary['worst_stock']['symbol']) ?>
            </div>
            <div class="metric-sub negative">
                <?= ((float)$analysisSummary['worst_stock']['total_pnl'] >= 0 ? '+' : '') . format_money((float)$analysisSummary['worst_stock']['total_pnl'], $curr) ?>
                <?php if ($analysisSummary['worst_stock']['return_pct'] !== null): ?>
                    (<?= format_percent((float)$analysisSummary['worst_stock']['return_pct']) ?>)
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="metric-value font-mono" style="font-size: 1.1rem; color: var(--text-muted);">
                Not available
            </div>
            <div class="metric-sub">Requires active or completed trades</div>
        <?php endif; ?>
    </div>
</div>

<!-- Portfolio Holdings Table -->
<div class="panel">
    <div class="panel-header">
        <h2 class="panel-title">
            <span>Current Holdings</span>
        </h2>
    </div>

    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Symbol</th>
                    <th>Company Name</th>
                    <th>Quantity</th>
                    <th>Avg Purchase</th>
                    <th>Current Price</th>
                    <th>Investment Cost</th>
                    <th>Market Value</th>
                    <th>Unrealised P&amp;L</th>
                    <th>Stop-Loss Setting</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($positions)): ?>
                    <tr>
                        <td colspan="10" class="table-empty">
                            You do not hold any open positions. Browse stocks and make your first virtual purchase!
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($positions as $pos): ?>
                        <tr>
                            <td>
                                <strong class="font-mono"><?= htmlspecialchars($pos['symbol']) ?></strong>
                            </td>
                            <td><?= htmlspecialchars($pos['company_name']) ?></td>
                            <td class="font-mono"><?= number_format($pos['quantity']) ?></td>
                            <td class="font-mono">
                                <?= format_money($pos['average_buy_price'], $pos['currency']) ?>
                                <?php if (!empty($pos['original_currency']) && strtoupper((string)$pos['original_currency']) !== 'INR' && !empty($pos['original_average_buy_price'])): ?>
                                    <div class="text-muted" style="font-size: 0.72rem; margin-top: 2px;">
                                        Orig avg: <?= htmlspecialchars(get_currency_display_symbol((string)$pos['original_currency']) . number_format((float)$pos['original_average_buy_price'], 2) . ' ' . $pos['original_currency']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="font-mono">
                                <?= format_money($pos['current_price'], $pos['currency']) ?>
                                <?php if (!empty($pos['original_currency']) && strtoupper((string)$pos['original_currency']) !== 'INR' && !empty($pos['original_current_price'])): ?>
                                    <div class="text-muted" style="font-size: 0.72rem; margin-top: 2px;">
                                        Orig: <?= htmlspecialchars(get_currency_display_symbol((string)$pos['original_currency']) . number_format((float)$pos['original_current_price'], 2) . ' @ ₹' . number_format((float)($pos['exchange_rate'] ?? 1.0), 2)) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="font-mono"><?= format_money($pos['invested_cost'], $pos['currency']) ?></td>
                            <td class="font-mono"><?= format_money($pos['market_value'], $pos['currency']) ?></td>
                            <td class="font-mono <?= $pos['unrealised_pnl'] >= 0 ? 'positive' : 'negative' ?>">
                                <?= ($pos['unrealised_pnl'] >= 0 ? '+' : '') . format_money($pos['unrealised_pnl'], $pos['currency']) ?><br>
                                <small>(<?= format_percent($pos['unrealised_pnl_percent']) ?>)</small>
                            </td>
                            <td>
                                <?php if ($pos['stop_loss_price']): ?>
                                    <div style="display: flex; flex-direction: column; gap: 2px;">
                                        <span class="badge badge-stoploss">
                                            <?= format_money($pos['stop_loss_price'], $pos['currency']) ?>
                                        </span>
                                        <small class="text-muted"><?= $pos['stop_loss_percent'] ?>% below cost</small>
                                    </div>
                                <?php else: ?>
                                    <span class="text-muted"><small>None</small></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div style="display: flex; gap: 6px;">
                                    <button 
                                        type="button" 
                                        class="btn btn-secondary btn-sm"
                                        onclick="openStopLossModal(<?= $pos['id'] ?>, '<?= htmlspecialchars($pos['symbol']) ?>', <?= $pos['average_buy_price'] ?>, '<?= $pos['stop_loss_price'] ?? '' ?>', '<?= $pos['stop_loss_percent'] ?? '' ?>')"
                                    >
                                        ⚙️ Stop-Loss
                                    </button>
                                    <a href="sell.php?symbol=<?= urlencode($pos['symbol']) ?>" class="btn btn-danger btn-sm">
                                        Sell
                                    </a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Stop-Loss Config Modal -->
<div id="stopLossModal" class="modal-backdrop" style="display: none;">
    <div class="modal-dialog">
        <form method="POST" action="portfolio.php">
            <input type="hidden" name="action" value="update_stop_loss">
            <input type="hidden" name="position_id" id="modalPositionId" value="">

            <div class="modal-header">
                <h3>Configure Stop-Loss: <span id="modalSymbolTitle" class="font-mono"></span></h3>
                <button type="button" class="btn-close" onclick="closeStopLossModal()">&times;</button>
            </div>

            <div class="modal-body">
                <p class="text-muted" style="margin-bottom: 14px;">
                    Average Purchase Price: <strong id="modalAvgPriceText" class="font-mono"></strong>
                </p>

                <div class="form-group">
                    <label class="form-label" for="modalStopLossPercent">Stop-Loss Percentage (% below purchase price)</label>
                    <input 
                        type="number" 
                        step="0.01" 
                        min="0.1" 
                        max="99.9" 
                        id="modalStopLossPercent" 
                        name="stop_loss_percent" 
                        class="form-control" 
                        placeholder="e.g. 5.0"
                    >
                    <div class="form-hint">Example: 5% triggers auto-sell when price falls 5% below cost.</div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="modalStopLossPrice">Or Fixed Stop-Loss Price</label>
                    <input 
                        type="number" 
                        step="0.01" 
                        min="0.01" 
                        id="modalStopLossPrice" 
                        name="stop_loss_price" 
                        class="form-control" 
                        placeholder="e.g. 950.00"
                    >
                    <div class="form-hint">Entering one automatically calculates the other. Leave blank to disable stop-loss.</div>
                </div>

                <div class="notice-note">
                    <strong>Note:</strong> Stop-loss orders are executed virtually when the background monitor retrieves a price at or below your stop-loss threshold.
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeStopLossModal()">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Stop-Loss</button>
            </div>
        </form>
    </div>
</div>

<script>
let currentAvgPrice = 0;

function openStopLossModal(posId, symbol, avgPrice, currentSlPrice, currentSlPct) {
    document.getElementById('modalPositionId').value = posId;
    document.getElementById('modalSymbolTitle').textContent = symbol;
    document.getElementById('modalAvgPriceText').textContent = '₹' + avgPrice.toFixed(2);
    currentAvgPrice = avgPrice;

    const slPriceInput = document.getElementById('modalStopLossPrice');
    const slPctInput = document.getElementById('modalStopLossPercent');

    slPriceInput.value = currentSlPrice || '';
    slPctInput.value = currentSlPct || '';

    // Synchronize inputs
    slPctInput.oninput = function() {
        const pct = parseFloat(slPctInput.value);
        if (!isNaN(pct) && pct > 0 && pct < 100 && currentAvgPrice > 0) {
            slPriceInput.value = (currentAvgPrice * (1 - (pct / 100))).toFixed(2);
        } else if (slPctInput.value === '') {
            slPriceInput.value = '';
        }
    };

    slPriceInput.oninput = function() {
        const slPrice = parseFloat(slPriceInput.value);
        if (!isNaN(slPrice) && slPrice > 0 && currentAvgPrice > 0 && slPrice < currentAvgPrice) {
            slPctInput.value = (((currentAvgPrice - slPrice) / currentAvgPrice) * 100).toFixed(2);
        } else if (slPriceInput.value === '') {
            slPctInput.value = '';
        }
    };

    document.getElementById('stopLossModal').style.display = 'flex';
}

function closeStopLossModal() {
    document.getElementById('stopLossModal').style.display = 'none';
}
</script>

<!-- ==========================================================================
     B. PORTFOLIO PERFORMANCE & EQUITY GROWTH
     ========================================================================== -->
<div class="panel" style="margin-top: 24px;">
    <div class="panel-header">
        <div>
            <h2 class="panel-title">📈 Portfolio Performance &amp; Equity Growth</h2>
            <p style="font-size: 0.82rem; color: var(--text-muted); margin-top: 2px;">
                Historical portfolio equity trajectory, simulated growth curve, and holdings ranked by unrealised return.
            </p>
        </div>
    </div>

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 24px; align-items: start;">
        <!-- Left: Portfolio Equity Over Time Chart -->
        <div>
            <h4 style="font-size: 0.92rem; color: var(--text-secondary); font-weight: 700; margin-bottom: 12px;">
                Portfolio Equity Over Time (Historical Portfolio Value &amp; Simulated Equity Growth)
            </h4>

            <?php if (!empty($snapshots)): ?>
                <div style="position: relative; height: 270px;">
                    <canvas id="portfolioEquityChart"></canvas>
                </div>
            <?php else: ?>
                <div style="background: var(--color-canvas-soft); border: 1px dashed var(--border-color); border-radius: var(--radius-md); padding: 40px; text-align: center;">
                    <span style="font-size: 1.8rem; display: block; margin-bottom: 8px;">⏳</span>
                    <h4 style="color: var(--text-primary); margin-bottom: 4px;">Historical Tracking Initiated</h4>
                    <p style="color: var(--text-muted); font-size: 0.85rem; max-width: 400px; margin: 0 auto;">
                        Portfolio equity tracking records daily snapshots automatically. As you continue paper trading over upcoming days, your historical equity curve will display here.
                    </p>
                </div>
            <?php endif; ?>
        </div>

        <!-- Right: Holdings Ranked by Current Unrealised Return -->
        <div>
            <h4 style="font-size: 0.92rem; color: var(--text-secondary); font-weight: 700; margin-bottom: 12px;">
                Holdings Ranked by Unrealised Return
            </h4>

            <?php if (empty($analysisSummary['ranked_holdings'])): ?>
                <div style="background: var(--color-canvas-soft); border: 1px solid var(--border-subtle); border-radius: var(--radius-md); padding: 30px 20px; text-align: center; color: var(--text-muted); font-size: 0.85rem;">
                    No open holdings to rank.
                </div>
            <?php else: ?>
                <div style="display: flex; flex-direction: column; gap: 10px;">
                    <?php foreach ($analysisSummary['ranked_holdings'] as $idx => $rh): ?>
                        <div style="background: var(--color-canvas-soft); border: 1px solid var(--border-subtle); border-radius: var(--radius-sm); padding: 11px 14px; display: flex; align-items: center; justify-content: space-between;">
                            <div style="display: flex; align-items: center; gap: 10px;">
                                <span style="font-weight: 700; color: var(--text-muted); font-size: 0.82rem; width: 20px;">#<?= $idx + 1 ?></span>
                                <div>
                                    <strong class="font-mono text-primary" style="font-size: 0.92rem;"><?= htmlspecialchars($rh['symbol']) ?></strong>
                                    <div style="font-size: 0.76rem; color: var(--text-muted);"><?= (int)$rh['quantity'] ?> shares &bull; <?= format_money((float)$rh['market_value'], $curr) ?></div>
                                </div>
                            </div>
                            <div style="text-align: right;">
                                <div class="font-mono <?= (float)$rh['unrealised_pnl'] >= 0 ? 'positive' : 'negative' ?>" style="font-weight: 700; font-size: 0.92rem;">
                                    <?= format_percent((float)$rh['unrealised_pnl_percent']) ?>
                                </div>
                                <div style="font-size: 0.76rem;" class="<?= (float)$rh['unrealised_pnl'] >= 0 ? 'positive' : 'negative' ?>">
                                    <?= ((float)$rh['unrealised_pnl'] >= 0 ? '+' : '') . format_money((float)$rh['unrealised_pnl'], $curr) ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
const portfolioSnapshots = <?= json_encode($snapshots) ?>;

document.addEventListener('DOMContentLoaded', function () {
    const canvas = document.getElementById('portfolioEquityChart');
    if (!canvas || !portfolioSnapshots || portfolioSnapshots.length === 0) return;

    const labels = portfolioSnapshots.map(s => s.snapshot_date);
    const equities = portfolioSnapshots.map(s => parseFloat(s.total_equity));
    const ctx = canvas.getContext('2d');

    new Chart(ctx, {
        type: 'line',
        data: {
            labels: labels,
            datasets: [
                {
                    label: 'Total Portfolio Equity (₹)',
                    data: equities,
                    borderColor: '#0D8259',
                    backgroundColor: 'rgba(213, 232, 230, 0.55)',
                    borderWidth: 2.5,
                    fill: true,
                    tension: 0.25,
                    pointRadius: equities.length > 20 ? 0 : 4,
                    pointHoverRadius: 6,
                    pointBackgroundColor: '#0D8259'
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: '#141824',
                    titleColor: '#FFFFFF',
                    bodyColor: '#F1F4F9',
                    padding: 10,
                    callbacks: {
                        label: function (ctx) {
                            return ` Total Equity: ₹${Number(ctx.raw).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                        }
                    }
                }
            },
            scales: {
                x: {
                    grid: { color: 'rgba(0, 0, 0, 0.04)' },
                    ticks: {
                        color: '#718096',
                        font: { family: 'JetBrains Mono', size: 10 },
                        maxTicksLimit: 7
                    }
                },
                y: {
                    grid: { color: 'rgba(0, 0, 0, 0.05)' },
                    ticks: {
                        color: '#718096',
                        font: { family: 'JetBrains Mono', size: 10 },
                        callback: function (val) {
                            return '₹' + Number(val).toLocaleString();
                        }
                    }
                }
            }
        }
    });
});
</script>

<!-- ==========================================================================
     C. INDIVIDUAL STOCK OUTLOOK: TECHNICAL SIGNAL ASSESSMENT
     ========================================================================== -->
<div class="panel" id="stockOutlookSection" style="margin-top: 24px;">
    <div class="panel-header" style="flex-wrap: wrap; gap: 16px;">
        <div>
            <h2 class="panel-title">🧭 Stock Outlook: Technical Signal Assessment</h2>
            <p style="font-size: 0.82rem; color: var(--text-muted); margin-top: 2px;">
                Transparent, rule-based technical evaluation using moving average relationships, Relative Strength Index (RSI), and historical volatility.
            </p>
        </div>
        <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
            <?php if (!empty($outlookStocks)): ?>
                <select id="outlookStockSelector" class="form-control" style="width: auto; min-width: 220px; padding: 7px 12px; font-size: 0.86rem;" aria-label="Select portfolio stock for technical assessment">
                    <?php foreach ($outlookStocks as $os): ?>
                        <option value="<?= htmlspecialchars($os['symbol']) ?>" <?= $os['symbol'] === $defaultOutlookSymbol ? 'selected' : '' ?>>
                            <?= htmlspecialchars($os['symbol']) ?> — <?= htmlspecialchars($os['company_name'] ?? $os['symbol']) ?> (<?= !empty($os['is_open']) ? 'Held' : 'Traded' ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <div id="outlookSignalBadgeContainer">
                <span class="badge" id="outlookMainBadge" style="font-size: 0.84rem; padding: 6px 14px; font-weight: 700; background: var(--bg-badge-neutral); color: var(--text-secondary);">
                    <?= !empty($outlookStocks) ? 'Analyzing...' : 'No Portfolio Stocks' ?>
                </span>
            </div>
        </div>
    </div>

    <?php if (empty($outlookStocks)): ?>
        <div style="background: var(--color-canvas-soft); border: 1px dashed var(--border-color); border-radius: var(--radius-md); padding: 32px 20px; text-align: center;">
            <span style="font-size: 1.6rem; display: block; margin-bottom: 6px;">🧭</span>
            <h4 style="color: var(--text-primary); margin-bottom: 4px;">No Held or Traded Stocks Yet</h4>
            <p style="color: var(--text-muted); font-size: 0.85rem; max-width: 440px; margin: 0 auto;">
                Buy or hold a stock in your portfolio to view its individual Stock Outlook &amp; Technical Signal Assessment here.
            </p>
        </div>
    <?php else: ?>
        <!-- Supporting Indicators Grid -->
        <div class="metrics-grid" style="grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); margin-bottom: 20px;">
            <div class="metric-card" style="padding: 14px 16px;">
                <div class="metric-label">20-Day Simple MA</div>
                <div class="metric-value font-mono" id="outlookSma20Val" style="font-size: 1.15rem; color: #D97706;">--</div>
                <div class="metric-sub" id="outlookSma20Sub">Short-term trend</div>
            </div>

            <div class="metric-card" style="padding: 14px 16px;">
                <div class="metric-label">50-Day Simple MA</div>
                <div class="metric-value font-mono" id="outlookSma50Val" style="font-size: 1.15rem; color: #5859DF;">--</div>
                <div class="metric-sub" id="outlookSma50Sub">Medium-term trend</div>
            </div>

            <div class="metric-card" style="padding: 14px 16px;">
                <div class="metric-label">14-Period RSI</div>
                <div class="metric-value font-mono" id="outlookRsiVal" style="font-size: 1.15rem;">--</div>
                <div class="metric-sub" id="outlookRsiZone">Momentum zone</div>
            </div>

            <div class="metric-card" style="padding: 14px 16px;">
                <div class="metric-label">30-Day Price Change</div>
                <div class="metric-value font-mono" id="outlookChange30dVal" style="font-size: 1.15rem;">--</div>
                <div class="metric-sub">Past month momentum</div>
            </div>

            <div class="metric-card" style="padding: 14px 16px;">
                <div class="metric-label">Historical Volatility</div>
                <div class="metric-value font-mono" id="outlookVolatilityVal" style="font-size: 1.15rem;">--</div>
                <div class="metric-sub">Annualized return dispersion</div>
            </div>
        </div>

        <!-- Detailed Assessment Box -->
        <div style="background: var(--color-canvas-soft); border: 1px solid var(--border-color); border-radius: var(--radius-md); padding: 16px 20px; margin-bottom: 16px;">
            <h4 style="font-size: 0.95rem; font-weight: 700; color: var(--text-primary); margin-bottom: 6px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                <span>📋 Assessment Rationale:</span>
                <span id="outlookRationaleTitle" style="font-weight: 700; color: #3E3FB5;">--</span>
            </h4>
            <p id="outlookExplanationText" style="font-size: 0.9rem; color: var(--text-secondary); line-height: 1.6; margin: 0;">
                Loading individual stock technical assessment...
            </p>
        </div>

        <!-- Risks & Disclaimer Box -->
        <div style="background: var(--color-warning-bg); border: 1px solid var(--color-warning-border); border-left: 4px solid var(--color-warning); padding: 14px 18px; border-radius: var(--radius-sm);">
            <strong style="color: #92400E; font-size: 0.86rem; display: block; margin-bottom: 4px;">⚠️ Technical Limitations &amp; Educational Disclaimer:</strong>
            <p id="outlookRisksText" style="font-size: 0.82rem; color: #B45309; line-height: 1.5; margin-bottom: 4px;">
                Technical analysis indicators rely solely on past market prices and do not account for corporate earnings, news developments, or macroeconomic events.
            </p>
            <p style="font-size: 0.78rem; color: #92400E; margin: 0;">
                <em>Notice: Strictly for educational paper-trading analysis. Not personalized financial advice. This analysis does not interact with or trigger simulated automatic stop-loss orders.</em>
            </p>
        </div>
    <?php endif; ?>
</div>

<?php if (!empty($outlookStocks)): ?>
<script>
function loadPortfolioStockOutlook(symbol) {
    if (!symbol) return;

    const badge = document.getElementById('outlookMainBadge');
    badge.textContent = 'Analyzing...';
    badge.style.background = 'var(--bg-badge-neutral)';
    badge.style.color = 'var(--text-secondary)';
    badge.style.border = '1px solid var(--border-subtle)';
    document.getElementById('outlookRationaleTitle').textContent = symbol;
    document.getElementById('outlookExplanationText').textContent = 'Fetching live 30-day moving averages, RSI, and volatility indicators...';

    fetch('api/stock_analysis.php?action=history&symbol=' + encodeURIComponent(symbol) + '&period=30d')
        .then(res => res.json())
        .then(data => {
            if (!data || !data.success) {
                badge.textContent = '⚪ Unavailable';
                badge.style.background = 'var(--bg-badge-neutral)';
                badge.style.color = 'var(--text-muted)';
                badge.style.border = '1px solid var(--border-subtle)';
                document.getElementById('outlookExplanationText').textContent = (data && data.error) ? data.error : 'Unable to retrieve technical assessment data for this stock.';
                return;
            }
            renderStockOutlook(data);
        })
        .catch(() => {
            badge.textContent = '⚪ Unavailable';
            document.getElementById('outlookExplanationText').textContent = 'Network error while fetching technical signal assessment.';
        });
}

function renderStockOutlook(data) {
    const outlook = data.outlook || {};
    const metrics = data.metrics || {};
    const currSym = '₹';

    const badge = document.getElementById('outlookMainBadge');
    const signal = outlook.signal || 'INSUFFICIENT_DATA';

    if (signal === 'POSITIVE') {
        badge.textContent = '🟢 Positive Technical Trend (Bullish)';
        badge.style.background = 'var(--color-profit-bg)';
        badge.style.color = 'var(--color-profit)';
        badge.style.border = '1px solid var(--color-profit-border)';
    } else if (signal === 'NEGATIVE') {
        badge.textContent = '🔴 Negative Technical Trend (Bearish)';
        badge.style.background = 'var(--color-loss-bg)';
        badge.style.color = 'var(--color-loss)';
        badge.style.border = '1px solid var(--color-loss-border)';
    } else if (signal === 'MIXED') {
        badge.textContent = '🟡 Mixed Technical Signals (Neutral)';
        badge.style.background = 'var(--color-warning-bg)';
        badge.style.color = '#B45309';
        badge.style.border = '1px solid var(--color-warning-border)';
    } else {
        badge.textContent = '⚪ Insufficient Historical Data';
        badge.style.background = 'var(--bg-badge-neutral)';
        badge.style.color = 'var(--text-muted)';
        badge.style.border = '1px solid var(--border-subtle)';
    }

    document.getElementById('outlookSma20Val').textContent = metrics.sma20 !== null && metrics.sma20 !== undefined ? `${currSym}${Number(metrics.sma20).toFixed(2)}` : 'Not available';
    document.getElementById('outlookSma50Val').textContent = metrics.sma50 !== null && metrics.sma50 !== undefined ? `${currSym}${Number(metrics.sma50).toFixed(2)}` : 'Not available';

    document.getElementById('outlookRsiVal').textContent = metrics.rsi14 !== null && metrics.rsi14 !== undefined ? Number(metrics.rsi14).toFixed(1) : 'Not available';
    document.getElementById('outlookRsiZone').textContent = outlook.rsi_zone || 'Momentum gauge';

    const change30d = (metrics.change_30d_pct !== undefined && metrics.change_30d_pct !== null) ? Number(metrics.change_30d_pct) : null;
    const c30Elem = document.getElementById('outlookChange30dVal');
    if (change30d !== null) {
        c30Elem.textContent = (change30d >= 0 ? '+' : '') + change30d.toFixed(2) + '%';
        c30Elem.className = 'metric-value font-mono ' + (change30d >= 0 ? 'positive' : 'negative');
    } else {
        c30Elem.textContent = 'Not available';
        c30Elem.className = 'metric-value font-mono text-muted';
    }

    const vol = (metrics.volatility_annualized !== undefined && metrics.volatility_annualized !== null) ? Number(metrics.volatility_annualized) : null;
    document.getElementById('outlookVolatilityVal').textContent = vol !== null ? `${vol.toFixed(1)}%` : 'Not available';

    document.getElementById('outlookRationaleTitle').textContent = `${data.name || data.symbol} (${data.symbol})`;
    document.getElementById('outlookExplanationText').textContent = outlook.explanation || 'No outlook assessment available.';
    document.getElementById('outlookRisksText').textContent = outlook.risks || 'Technical indicators reflect past trading performance only.';
}

document.addEventListener('DOMContentLoaded', function () {
    const selector = document.getElementById('outlookStockSelector');
    if (selector && selector.value) {
        loadPortfolioStockOutlook(selector.value);
        selector.addEventListener('change', function () {
            loadPortfolioStockOutlook(this.value);
        });
    }
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
