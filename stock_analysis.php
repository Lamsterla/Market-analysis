<?php
/**
 * Stock Analysis & Market Research Page
 * Dedicated to researching and analysing ANY company or ticker symbol in the market
 * (Company Overview, Multi-Timeframe Charts, Technicals, Financials, Real News, and AI Stock Verdict).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/functions.php';

auth_require_login();

$requestedQuery = trim((string)($_GET['symbol'] ?? $_GET['q'] ?? ''));
$initialSymbol = $requestedQuery !== '' ? $requestedQuery : 'NVDA';

$pageTitle = 'Stock Analysis & Market Research - StockPulse';
require_once __DIR__ . '/includes/header.php';
?>

<!-- Local Offline Chart.js -->
<script src="assets/js/chart.umd.min.js"></script>

<style>
.sa-search-bar {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    align-items: center;
}
.sa-quick-chips {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-top: 12px;
    align-items: center;
}
.sa-chip {
    background: var(--color-canvas-soft);
    border: 1px solid var(--border-color);
    color: var(--text-primary);
    padding: 5px 12px;
    border-radius: var(--radius-pill);
    font-size: 0.8rem;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.18s ease;
}
.sa-chip:hover {
    background: var(--color-primary-subtle);
    border-color: var(--color-primary);
}
.sa-search-results {
    margin-top: 14px;
    display: none;
    border-top: 1px solid var(--border-subtle);
    padding-top: 12px;
}
.sa-result-list {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 10px;
}
.sa-result-item {
    background: var(--color-canvas-soft);
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius-sm);
    padding: 10px 12px;
    cursor: pointer;
    text-align: left;
    transition: border-color 0.18s ease;
}
.sa-result-item:hover {
    border-color: var(--color-primary);
    background: var(--color-primary-subtle);
}
.sa-indicator-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
    gap: 16px;
}
.sa-indicator-card {
    background: var(--color-canvas-soft);
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius-md);
    padding: 15px 17px;
}
.sa-signal-bull { background: var(--color-profit-bg); color: var(--color-profit); border: 1px solid var(--color-profit-border); }
.sa-signal-bear { background: var(--color-loss-bg); color: var(--color-loss); border: 1px solid var(--color-loss-border); }
.sa-signal-neut { background: var(--bg-badge-neutral); color: var(--text-secondary); border: 1px solid var(--border-subtle); }
.sa-news-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 14px;
}
.sa-news-card {
    background: #FFFFFF;
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius-md);
    padding: 16px;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 10px;
}
.sa-verdict-box {
    background: linear-gradient(135deg, #FFFFFF 0%, #FAF0E1 100%);
    border: 2px solid var(--color-primary);
    border-radius: var(--radius-lg);
    padding: 26px 28px;
    box-shadow: var(--shadow-md);
}
.sa-verdict-badge {
    display: inline-block;
    padding: 8px 18px;
    border-radius: var(--radius-pill);
    font-family: var(--font-mono);
    font-size: 1.05rem;
    font-weight: 800;
    letter-spacing: 0.5px;
}
.sa-verdict-buy { background: var(--color-profit-bg); color: var(--color-profit); border: 1.5px solid var(--color-profit-border); }
.sa-verdict-hold { background: var(--color-primary-subtle); color: #3E3FB5; border: 1.5px solid var(--color-primary-border); }
.sa-verdict-avoid { background: var(--color-loss-bg); color: var(--color-loss); border: 1.5px solid var(--color-loss-border); }
.sa-two-col {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
    gap: 18px;
}
</style>

<div class="page-header" style="flex-wrap: wrap; gap: 14px;">
    <div>
        <h1 class="page-title">📈 Stock Analysis &amp; Market Research</h1>
        <p class="page-subtitle">Search and analyse any listed company worldwide — overview, interactive charts, technical indicators, financials, news, and AI Stock Verdict.</p>
    </div>
    <div id="saBuyShortcutWrap" style="display: none;">
        <a id="saBuyShortcutLink" href="buy.php" class="btn btn-secondary">Trade in Buy Stocks &rarr;</a>
    </div>
</div>

<!-- Universal Stock / Company Search Panel -->
<section class="panel" style="margin-bottom: 24px;">
    <form id="stockResearchSearchForm" class="sa-search-bar" onsubmit="handleResearchSearchSubmit(event)">
        <div style="flex: 1 1 320px;">
            <input
                type="text"
                id="researchQueryInput"
                class="form-control"
                value="<?= htmlspecialchars($initialSymbol) ?>"
                placeholder="Search any company name or ticker symbol (e.g. NVIDIA, NVDA, Microsoft, Apple, Tesla, Reliance Industries, TCS, Infosys)..."
                autocomplete="off"
                required
            >
        </div>
        <button type="submit" class="btn btn-primary" id="btnAnalyzeStock">Analyze Stock</button>
        <button type="button" class="btn btn-secondary" onclick="findMatchingTickers()">Find Matching Symbols</button>
    </form>

    <div class="sa-quick-chips">
        <span style="font-size: 0.78rem; color: var(--text-muted); font-weight: 700; text-transform: uppercase;">Quick Research:</span>
        <button type="button" class="sa-chip" onclick="loadStockResearch('NVDA')">NVIDIA (NVDA)</button>
        <button type="button" class="sa-chip" onclick="loadStockResearch('MSFT')">Microsoft (MSFT)</button>
        <button type="button" class="sa-chip" onclick="loadStockResearch('AAPL')">Apple (AAPL)</button>
        <button type="button" class="sa-chip" onclick="loadStockResearch('TSLA')">Tesla (TSLA)</button>
        <button type="button" class="sa-chip" onclick="loadStockResearch('RELIANCE.NS')">Reliance (RELIANCE.NS)</button>
        <button type="button" class="sa-chip" onclick="loadStockResearch('TCS.NS')">TCS (TCS.NS)</button>
        <button type="button" class="sa-chip" onclick="loadStockResearch('INFY.NS')">Infosys (INFY.NS)</button>
    </div>

    <div id="saSearchResultsBox" class="sa-search-results">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
            <strong style="font-size: 0.86rem; color: var(--text-secondary);">Matching Listed Companies (Click one to inspect):</strong>
            <button type="button" class="btn btn-sm btn-secondary" onclick="document.getElementById('saSearchResultsBox').style.display='none'">Close</button>
        </div>
        <div id="saSearchResultsList" class="sa-result-list"></div>
    </div>
</section>

<!-- Loading & Error States -->
<div id="saLoadingBanner" class="panel" style="display: none; text-align: center; padding: 36px 20px;">
    <div style="font-size: 1.5rem; margin-bottom: 8px;">🔍</div>
    <strong style="font-size: 1.05rem;">Fetching Market Data, Financials, News &amp; Technicals...</strong>
    <p class="text-muted" style="font-size: 0.88rem; margin-top: 4px;">Retrieving live Yahoo Finance records and converting all values into INR (₹).</p>
</div>

<div id="saErrorBanner" class="alert alert-error" style="display: none;">
    <span id="saErrorMessage">Unable to load stock research.</span>
</div>

<!-- Main Stock Research Output Container -->
<div id="saContentContainer" style="display: none;">

    <!-- ======================================================================
         A. COMPANY OVERVIEW
         ====================================================================== -->
    <section class="panel" id="sectionCompanyOverview">
        <div class="panel-header" style="flex-wrap: wrap; gap: 14px;">
            <div>
                <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                    <h2 class="panel-title" id="ovCompanyName">--</h2>
                    <span class="badge badge-buy font-mono" id="ovSymbolBadge">--</span>
                    <span class="badge badge-manual" id="ovExchangeBadge">--</span>
                </div>
                <div id="ovSectorIndustry" class="text-muted" style="font-size: 0.86rem; margin-top: 4px;">--</div>
            </div>
            <div style="text-align: right;">
                <div id="ovCurrentPrice" class="font-mono" style="font-size: 1.7rem; font-weight: 800; color: var(--text-primary);">--</div>
                <div id="ovDailyChange" class="font-mono" style="font-size: 0.92rem; font-weight: 700;">--</div>
                <div id="ovFxNote" class="text-muted" style="font-size: 0.76rem; margin-top: 2px;"></div>
            </div>
        </div>

        <div class="metrics-grid" style="grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); margin-bottom: 18px;">
            <div class="metric-card">
                <div class="metric-label">Market Capitalisation</div>
                <div class="metric-value font-mono" style="font-size: 1.15rem;" id="ovMarketCap">--</div>
            </div>
            <div class="metric-card">
                <div class="metric-label">Day's High / Low</div>
                <div class="metric-value font-mono" style="font-size: 1.05rem;" id="ovDayHighLow">--</div>
            </div>
            <div class="metric-card">
                <div class="metric-label">52-Week High / Low</div>
                <div class="metric-value font-mono" style="font-size: 1.05rem;" id="ov52WHighLow">--</div>
            </div>
            <div class="metric-card">
                <div class="metric-label">Trading Volume</div>
                <div class="metric-value font-mono" style="font-size: 1.15rem;" id="ovVolume">--</div>
            </div>
            <div class="metric-card">
                <div class="metric-label">Previous Close</div>
                <div class="metric-value font-mono" style="font-size: 1.15rem;" id="ovPrevClose">--</div>
            </div>
        </div>

        <div style="background: var(--color-canvas-soft); border: 1px solid var(--border-subtle); border-radius: var(--radius-md); padding: 14px 16px;">
            <div style="font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-secondary); margin-bottom: 6px;">Company Description</div>
            <p id="ovDescription" style="font-size: 0.9rem; line-height: 1.6; color: var(--text-primary); margin: 0;">--</p>
        </div>
    </section>

    <!-- ======================================================================
         B. INTERACTIVE STOCK PRICE GRAPH
         ====================================================================== -->
    <section class="panel" id="sectionPriceChart">
        <div class="panel-header" style="flex-wrap: wrap; gap: 12px;">
            <div>
                <h2 class="panel-title">B. Interactive Stock Price Graph</h2>
                <p id="chartSubtitle" class="text-muted" style="font-size: 0.82rem; margin-top: 2px;">Historical closing prices, moving averages, and Bollinger Bands in INR (₹).</p>
            </div>
            <div style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center;">
                <button type="button" class="btn btn-sm btn-secondary sa-period-btn" data-period="1d" onclick="changeResearchPeriod('1d')">1 Day</button>
                <button type="button" class="btn btn-sm btn-secondary sa-period-btn" data-period="7d" onclick="changeResearchPeriod('7d')">7 Days</button>
                <button type="button" class="btn btn-sm btn-primary sa-period-btn" data-period="1m" onclick="changeResearchPeriod('1m')">1 Month</button>
                <button type="button" class="btn btn-sm btn-secondary sa-period-btn" data-period="3m" onclick="changeResearchPeriod('3m')">3 Months</button>
                <button type="button" class="btn btn-sm btn-secondary sa-period-btn" data-period="6m" onclick="changeResearchPeriod('6m')">6 Months</button>
                <button type="button" class="btn btn-sm btn-secondary sa-period-btn" data-period="1y" onclick="changeResearchPeriod('1y')">1 Year</button>
                <button type="button" class="btn btn-sm btn-secondary sa-period-btn" data-period="5y" onclick="changeResearchPeriod('5y')">5 Years</button>
            </div>
        </div>

        <div style="display: flex; gap: 16px; flex-wrap: wrap; margin-bottom: 12px; font-size: 0.84rem; color: var(--text-secondary);">
            <label style="display: flex; align-items: center; gap: 6px; cursor: pointer;">
                <input type="checkbox" id="chkSma20" checked onchange="redrawChartFromCache()"> SMA 20
            </label>
            <label style="display: flex; align-items: center; gap: 6px; cursor: pointer;">
                <input type="checkbox" id="chkSma50" checked onchange="redrawChartFromCache()"> SMA 50
            </label>
            <label style="display: flex; align-items: center; gap: 6px; cursor: pointer;">
                <input type="checkbox" id="chkSma200" onchange="redrawChartFromCache()"> SMA 200
            </label>
            <label style="display: flex; align-items: center; gap: 6px; cursor: pointer;">
                <input type="checkbox" id="chkEma20" onchange="redrawChartFromCache()"> EMA 20
            </label>
            <label style="display: flex; align-items: center; gap: 6px; cursor: pointer;">
                <input type="checkbox" id="chkBollinger" onchange="redrawChartFromCache()"> Bollinger Bands
            </label>
            <span id="chartPeriodChange" class="font-mono" style="margin-left: auto; font-weight: 700;"></span>
        </div>

        <div style="position: relative; height: 370px;">
            <canvas id="saHistoryChart"></canvas>
        </div>
    </section>

    <!-- ======================================================================
         C. TECHNICAL ANALYSIS
         ====================================================================== -->
    <section class="panel" id="sectionTechnicalAnalysis">
        <div class="panel-header">
            <div>
                <h2 class="panel-title">C. Technical Analysis</h2>
                <p class="text-muted" style="font-size: 0.82rem; margin-top: 2px;">Indicator readings paired with practical trend, momentum, and volatility interpretations.</p>
            </div>
        </div>
        <div id="saIndicatorsGrid" class="sa-indicator-grid"></div>
    </section>

    <!-- ======================================================================
         D. COMPANY FINANCIAL INFORMATION
         ====================================================================== -->
    <section class="panel" id="sectionFinancials">
        <div class="panel-header">
            <div>
                <h2 class="panel-title">D. Company Financial Information</h2>
                <p id="finCurrencyNote" class="text-muted" style="font-size: 0.82rem; margin-top: 2px;">Key valuation ratios, profitability, dividends, and financial statement trends in INR (₹).</p>
            </div>
        </div>

        <div class="metrics-grid" style="grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); margin-bottom: 20px;" id="finMetricsGrid"></div>

        <div class="sa-two-col">
            <div>
                <h4 style="font-size: 0.9rem; font-weight: 700; margin-bottom: 10px; color: var(--text-secondary);">Annual Financial Trends</h4>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr><th>Period</th><th>Revenue</th><th>Net Income</th></tr>
                        </thead>
                        <tbody id="finAnnualBody"></tbody>
                    </table>
                </div>
            </div>

            <div>
                <h4 style="font-size: 0.9rem; font-weight: 700; margin-bottom: 10px; color: var(--text-secondary);">Quarterly Financial Trends</h4>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr><th>Quarter</th><th>Revenue</th><th>Net Income</th></tr>
                        </thead>
                        <tbody id="finQuarterlyBody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </section>

    <!-- ======================================================================
         E. LATEST COMPANY AND STOCK MARKET NEWS
         ====================================================================== -->
    <section class="panel" id="sectionNews">
        <div class="panel-header">
            <div>
                <h2 class="panel-title">E. Latest Company &amp; Stock Market News</h2>
                <p class="text-muted" style="font-size: 0.82rem; margin-top: 2px;">Recent company-specific articles and developments retrieved from Yahoo Finance.</p>
            </div>
        </div>
        <div id="saNewsContainer" class="sa-news-grid"></div>
    </section>

    <!-- ======================================================================
         F. AI STOCK VERDICT (FINAL RECOMMENDATION)
         ====================================================================== -->
    <section class="sa-verdict-box" id="sectionAiVerdict">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; padding-bottom: 18px; border-bottom: 1px solid var(--border-subtle); margin-bottom: 18px;">
            <div>
                <div style="font-size: 0.76rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.8px; color: #5859DF; margin-bottom: 4px;">
                    F. Rule-Based Educational Assessment
                </div>
                <h2 style="font-size: 1.45rem; font-weight: 800; color: var(--text-primary); margin: 0;">AI STOCK VERDICT</h2>
            </div>
            <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
                <span id="verdictBadge" class="sa-verdict-badge">--</span>
                <span id="verdictRiskBadge" class="badge badge-manual" style="font-size: 0.85rem; padding: 6px 12px;">Risk: --</span>
            </div>
        </div>

        <div style="margin-bottom: 18px;">
            <div style="font-size: 0.92rem; font-weight: 700; margin-bottom: 6px;">
                Final Verdict: <span id="verdictFinalLabel" class="font-mono">--</span>
            </div>
            <p id="verdictReasoning" style="font-size: 0.94rem; line-height: 1.65; color: var(--text-primary);">--</p>
        </div>

        <div class="sa-two-col" style="margin-bottom: 18px;">
            <div style="background: #FFFFFF; border: 1px solid var(--color-profit-border); border-radius: var(--radius-md); padding: 14px 16px;">
                <h4 style="font-size: 0.85rem; font-weight: 700; text-transform: uppercase; color: var(--color-profit); margin-bottom: 8px;">Positive Factors</h4>
                <ul id="verdictPositivesList" style="padding-left: 18px; font-size: 0.89rem; line-height: 1.6;"></ul>
            </div>

            <div style="background: #FFFFFF; border: 1px solid var(--color-loss-border); border-radius: var(--radius-md); padding: 14px 16px;">
                <h4 style="font-size: 0.85rem; font-weight: 700; text-transform: uppercase; color: var(--color-loss); margin-bottom: 8px;">Negative Factors</h4>
                <ul id="verdictNegativesList" style="padding-left: 18px; font-size: 0.89rem; line-height: 1.6;"></ul>
            </div>
        </div>

        <div class="sa-two-col" style="margin-bottom: 16px;">
            <div style="background: #FFFFFF; border: 1px solid var(--border-subtle); border-radius: var(--radius-md); padding: 14px 16px;">
                <h4 style="font-size: 0.82rem; font-weight: 700; text-transform: uppercase; color: var(--text-secondary); margin-bottom: 6px;">Short-Term Investment Outlook</h4>
                <p id="verdictShortOutlook" style="font-size: 0.89rem; line-height: 1.55; margin: 0;">--</p>
            </div>
            <div style="background: #FFFFFF; border: 1px solid var(--border-subtle); border-radius: var(--radius-md); padding: 14px 16px;">
                <h4 style="font-size: 0.82rem; font-weight: 700; text-transform: uppercase; color: var(--text-secondary); margin-bottom: 6px;">Long-Term Investment Outlook</h4>
                <p id="verdictLongOutlook" style="font-size: 0.89rem; line-height: 1.55; margin: 0;">--</p>
            </div>
        </div>

        <div id="verdictMissingWrap" style="display: none; background: var(--color-warning-bg); border: 1px solid var(--color-warning-border); border-radius: var(--radius-sm); padding: 10px 14px; font-size: 0.83rem; color: var(--color-warning); margin-bottom: 14px;">
            <strong>Data Limitations Noted:</strong> <span id="verdictMissingText"></span>
        </div>

        <div style="font-size: 0.8rem; color: var(--text-muted); line-height: 1.5;">
            <em>Disclaimer: This AI Stock Verdict is a transparent, rule-based educational assessment computed strictly from currently available market indicators, financials, volatility, and news. It does not execute any automatic orders or constitute personalized financial advice. Decide independently before trading via Buy Stocks.</em>
        </div>
    </section>

</div>

<script>
let saCurrentSymbol = <?= json_encode($initialSymbol) ?>;
let saCurrentPeriod = '1m';
let saCachedData = null;
let saChartInstance = null;

document.addEventListener('DOMContentLoaded', () => {
    loadStockResearch(saCurrentSymbol, saCurrentPeriod);
});

function escHtml(s) {
    if (s === null || s === undefined) return '';
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function fmtInr(val) {
    if (val === null || val === undefined || isNaN(val)) return 'Unavailable';
    const n = Number(val);
    const sign = n < 0 ? '-' : '';
    return sign + '₹' + Math.abs(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function fmtLargeInr(val) {
    if (val === null || val === undefined || isNaN(val)) return 'Unavailable';
    const n = Number(val);
    const abs = Math.abs(n);
    const sign = n < 0 ? '-' : '';
    if (abs >= 1e12) return sign + '₹' + (abs / 1e12).toFixed(2) + ' Lakh Cr';
    if (abs >= 1e7) return sign + '₹' + (abs / 1e7).toFixed(2) + ' Cr';
    if (abs >= 1e5) return sign + '₹' + (abs / 1e5).toFixed(2) + ' L';
    return fmtInr(n);
}

function handleResearchSearchSubmit(e) {
    e.preventDefault();
    const q = document.getElementById('researchQueryInput').value.trim();
    if (!q) return;
    document.getElementById('saSearchResultsBox').style.display = 'none';
    loadStockResearch(q, saCurrentPeriod);
}

async function findMatchingTickers() {
    const q = document.getElementById('researchQueryInput').value.trim();
    const box = document.getElementById('saSearchResultsBox');
    const list = document.getElementById('saSearchResultsList');
    if (!q) {
        alert('Please type a company name or ticker symbol first.');
        return;
    }

    box.style.display = 'block';
    list.innerHTML = '<span class="text-muted">Searching Yahoo Finance tickers...</span>';

    try {
        const res = await fetch(`api/stock_analysis.php?action=search&q=${encodeURIComponent(q)}`);
        const data = await res.json();
        if (!data.success || !data.results || data.results.length === 0) {
            list.innerHTML = `<span class="text-muted">${escHtml(data.error || 'No matching tickers found.')}</span>`;
            return;
        }
        list.innerHTML = data.results.map(item => `
            <button type="button" class="sa-result-item" onclick="selectSearchedSymbol('${escHtml(item.symbol)}')">
                <div style="display: flex; justify-content: space-between; align-items: center;">
                    <strong class="font-mono" style="color: #3E3FB5;">${escHtml(item.symbol)}</strong>
                    <span class="badge badge-manual" style="font-size: 0.7rem;">${escHtml(item.exchange || item.type)}</span>
                </div>
                <div style="font-size: 0.85rem; margin-top: 4px; color: var(--text-primary);">${escHtml(item.name)}</div>
                ${item.sector ? `<div class="text-muted" style="font-size: 0.74rem;">${escHtml(item.sector)}</div>` : ''}
            </button>
        `).join('');
    } catch (err) {
        list.innerHTML = `<span style="color: var(--color-loss);">Search failed: ${escHtml(err.message)}</span>`;
    }
}

function selectSearchedSymbol(sym) {
    document.getElementById('researchQueryInput').value = sym;
    document.getElementById('saSearchResultsBox').style.display = 'none';
    loadStockResearch(sym, saCurrentPeriod);
}

function changeResearchPeriod(period) {
    saCurrentPeriod = period;
    document.querySelectorAll('.sa-period-btn').forEach(btn => {
        if (btn.getAttribute('data-period') === period) {
            btn.classList.remove('btn-secondary');
            btn.classList.add('btn-primary');
        } else {
            btn.classList.remove('btn-primary');
            btn.classList.add('btn-secondary');
        }
    });
    if (saCurrentSymbol) {
        loadStockResearch(saCurrentSymbol, period);
    }
}

async function loadStockResearch(queryOrSymbol, period = saCurrentPeriod) {
    if (!queryOrSymbol) return;
    saCurrentSymbol = queryOrSymbol;
    document.getElementById('researchQueryInput').value = queryOrSymbol;

    const loading = document.getElementById('saLoadingBanner');
    const errBox = document.getElementById('saErrorBanner');
    const content = document.getElementById('saContentContainer');

    loading.style.display = 'block';
    errBox.style.display = 'none';
    content.style.display = 'none';

    try {
        const res = await fetch(`api/stock_analysis.php?action=research&symbol=${encodeURIComponent(queryOrSymbol)}&period=${encodeURIComponent(period)}`);
        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.error || 'Failed to retrieve stock research data.');
        }

        saCurrentSymbol = data.symbol;
        document.getElementById('researchQueryInput').value = data.symbol;
        saCachedData = data;

        renderOverview(data);
        renderResearchChart(data);
        renderTechnicals(data);
        renderFinancials(data);
        renderNews(data);
        renderAiVerdict(data);

        const buyLink = document.getElementById('saBuyShortcutLink');
        const buyWrap = document.getElementById('saBuyShortcutWrap');
        buyLink.href = `buy.php?symbol=${encodeURIComponent(data.symbol)}`;
        buyWrap.style.display = 'block';

        loading.style.display = 'none';
        content.style.display = 'block';
    } catch (err) {
        loading.style.display = 'none';
        errBox.style.display = 'flex';
        document.getElementById('saErrorMessage').textContent = err.message || 'Market research service unavailable.';
    }
}

function renderOverview(data) {
    const ov = data.overview;
    document.getElementById('ovCompanyName').textContent = ov.name || data.symbol;
    document.getElementById('ovSymbolBadge').textContent = ov.symbol;
    document.getElementById('ovExchangeBadge').textContent = ov.exchange || 'Global Market';
    document.getElementById('ovSectorIndustry').textContent = [ov.sector, ov.industry].filter(Boolean).join(' • ') || 'Sector / Industry unavailable';

    document.getElementById('ovCurrentPrice').textContent = fmtInr(ov.current_price);
    const chg = Number(ov.change || 0);
    const chgPct = Number(ov.change_percent || 0);
    const sign = chg >= 0 ? '+' : '';
    const chgEl = document.getElementById('ovDailyChange');
    chgEl.textContent = `${sign}${fmtInr(chg)} (${sign}${chgPct.toFixed(2)}%)`;
    chgEl.className = 'font-mono ' + (chg >= 0 ? 'positive' : 'negative');

    const fxNote = document.getElementById('ovFxNote');
    if (ov.original_currency && ov.original_currency !== 'INR') {
        fxNote.textContent = `Original: ${ov.original_currency_symbol || ''}${Number(ov.original_price).toFixed(2)} ${ov.original_currency} • Rate: 1 ${ov.original_currency} = ₹${Number(ov.exchange_rate).toFixed(2)}`;
    } else {
        fxNote.textContent = 'Native INR listing';
    }

    document.getElementById('ovMarketCap').textContent = fmtLargeInr(ov.market_cap);
    document.getElementById('ovDayHighLow').textContent = (ov.day_high !== null && ov.day_low !== null) ? `${fmtInr(ov.day_high)} / ${fmtInr(ov.day_low)}` : 'Unavailable';
    document.getElementById('ov52WHighLow').textContent = (ov.fifty_two_week_high !== null && ov.fifty_two_week_low !== null) ? `${fmtInr(ov.fifty_two_week_high)} / ${fmtInr(ov.fifty_two_week_low)}` : 'Unavailable';
    document.getElementById('ovVolume').textContent = ov.volume ? Number(ov.volume).toLocaleString() : 'Unavailable';
    document.getElementById('ovPrevClose').textContent = fmtInr(ov.previous_close);
    document.getElementById('ovDescription').textContent = ov.description || 'Company business description unavailable from data provider.';
}

function redrawChartFromCache() {
    if (saCachedData) renderResearchChart(saCachedData);
}

function renderResearchChart(data) {
    const pts = data.chart || [];
    const tech = data.technicals || {};
    const chgPct = tech.period_change_pct;
    const chgEl = document.getElementById('chartPeriodChange');
    if (chgPct !== null && chgPct !== undefined) {
        const sign = chgPct >= 0 ? '+' : '';
        chgEl.textContent = `Period Return: ${sign}${Number(chgPct).toFixed(2)}%`;
        chgEl.className = 'font-mono ' + (chgPct >= 0 ? 'positive' : 'negative');
    } else {
        chgEl.textContent = '';
    }

    const datasets = [{
        label: 'Close (₹)',
        data: pts.map(p => p.close),
        borderColor: '#5859DF',
        backgroundColor: 'rgba(159, 160, 255, 0.16)',
        borderWidth: 2.4,
        fill: true,
        tension: 0.18,
        pointRadius: pts.length > 60 ? 0 : 2.5
    }];

    if (document.getElementById('chkSma20').checked && pts.some(p => p.sma20 !== null)) {
        datasets.push({ label: 'SMA 20', data: pts.map(p => p.sma20), borderColor: '#F59E0B', borderWidth: 1.6, borderDash: [5, 4], fill: false, pointRadius: 0 });
    }
    if (document.getElementById('chkSma50').checked && pts.some(p => p.sma50 !== null)) {
        datasets.push({ label: 'SMA 50', data: pts.map(p => p.sma50), borderColor: '#0D8259', borderWidth: 1.6, borderDash: [4, 4], fill: false, pointRadius: 0 });
    }
    if (document.getElementById('chkSma200').checked && pts.some(p => p.sma200 !== null)) {
        datasets.push({ label: 'SMA 200', data: pts.map(p => p.sma200), borderColor: '#D93838', borderWidth: 1.8, fill: false, pointRadius: 0 });
    }
    if (document.getElementById('chkEma20').checked && pts.some(p => p.ema20 !== null)) {
        datasets.push({ label: 'EMA 20', data: pts.map(p => p.ema20), borderColor: '#0EA5E9', borderWidth: 1.5, fill: false, pointRadius: 0 });
    }
    if (document.getElementById('chkBollinger').checked && pts.some(p => p.bb_upper !== null)) {
        datasets.push({ label: 'BB Upper', data: pts.map(p => p.bb_upper), borderColor: '#94A3B8', borderWidth: 1.2, borderDash: [3, 3], fill: false, pointRadius: 0 });
        datasets.push({ label: 'BB Lower', data: pts.map(p => p.bb_lower), borderColor: '#94A3B8', borderWidth: 1.2, borderDash: [3, 3], fill: false, pointRadius: 0 });
    }

    const ctx = document.getElementById('saHistoryChart').getContext('2d');
    if (saChartInstance) saChartInstance.destroy();

    saChartInstance = new Chart(ctx, {
        type: 'line',
        data: { labels: pts.map(p => p.date), datasets },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { position: 'top', labels: { usePointStyle: true, boxWidth: 8 } },
                tooltip: {
                    backgroundColor: '#141824',
                    padding: 10,
                    callbacks: {
                        label: (c) => c.raw !== null ? ` ${c.dataset.label}: ${fmtInr(c.raw)}` : ` ${c.dataset.label}: N/A`
                    }
                }
            },
            scales: {
                x: { grid: { color: 'rgba(0,0,0,0.04)' }, ticks: { maxTicksLimit: 9, font: { family: 'JetBrains Mono', size: 10 } } },
                y: { grid: { color: 'rgba(0,0,0,0.05)' }, ticks: { font: { family: 'JetBrains Mono', size: 11 }, callback: (v) => '₹' + Number(v).toLocaleString() } }
            }
        }
    });
}

function renderTechnicals(data) {
    const ta = data.technical_analysis || {};
    const order = ['sma20', 'sma50', 'sma200', 'ema20', 'rsi', 'macd', 'bollinger', 'volatility'];
    const grid = document.getElementById('saIndicatorsGrid');

    grid.innerHTML = order.map(k => {
        const item = ta[k];
        if (!item) return '';
        const sigCls = item.signal === 'Bullish' ? 'sa-signal-bull' : (item.signal === 'Bearish' ? 'sa-signal-bear' : 'sa-signal-neut');
        return `
            <div class="sa-indicator-card">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                    <strong style="font-size: 0.88rem; color: var(--text-primary);">${escHtml(item.label)}</strong>
                    <span class="badge ${sigCls}">${escHtml(item.signal)}</span>
                </div>
                <div class="font-mono" style="font-size: 1.05rem; font-weight: 800; color: #3E3FB5; margin-bottom: 6px;">
                    ${escHtml(item.value)}
                </div>
                <p style="font-size: 0.83rem; color: var(--text-secondary); line-height: 1.5; margin: 0;">
                    ${escHtml(item.detail)}
                </p>
            </div>
        `;
    }).join('');
}

function renderFinancials(data) {
    const fin = data.financials || {};
    const grid = document.getElementById('finMetricsGrid');
    const cards = [
        ['Revenue (TTM)', fmtLargeInr(fin.revenue)],
        ['Net Income', fmtLargeInr(fin.net_income)],
        ['EPS (Trailing)', fin.eps !== null ? fmtInr(fin.eps) : 'Unavailable'],
        ['P/E Ratio', fin.pe_ratio !== null ? Number(fin.pe_ratio).toFixed(2) + 'x' : 'Unavailable'],
        ['Debt-to-Equity', fin.debt_to_equity !== null ? Number(fin.debt_to_equity).toFixed(1) + '%' : 'Unavailable'],
        ['Profit Margin', fin.profit_margins_pct !== null ? Number(fin.profit_margins_pct).toFixed(2) + '%' : 'Unavailable'],
        ['Dividend Rate / Yield', (fin.dividend_rate !== null || fin.dividend_yield_pct !== null)
            ? `${fin.dividend_rate !== null ? fmtInr(fin.dividend_rate) : 'N/A'} (${fin.dividend_yield_pct !== null ? Number(fin.dividend_yield_pct).toFixed(2) + '%' : 'N/A'})`
            : 'No dividend / Unavailable']
    ];

    grid.innerHTML = cards.map(([lbl, val]) => `
        <div class="metric-card">
            <div class="metric-label">${escHtml(lbl)}</div>
            <div class="metric-value font-mono" style="font-size: 1.08rem;">${escHtml(val)}</div>
        </div>
    `).join('');

    const fillTrendBody = (rows, elId) => {
        const el = document.getElementById(elId);
        if (!rows || rows.length === 0) {
            el.innerHTML = '<tr><td colspan="3" class="table-empty">Financial statement trend data unavailable.</td></tr>';
            return;
        }
        el.innerHTML = rows.map(r => `
            <tr>
                <td class="font-mono"><strong>${escHtml(r.period)}</strong></td>
                <td class="font-mono">${escHtml(fmtLargeInr(r.revenue))}</td>
                <td class="font-mono">${escHtml(fmtLargeInr(r.net_income))}</td>
            </tr>
        `).join('');
    };

    fillTrendBody(fin.annual_trends, 'finAnnualBody');
    fillTrendBody(fin.quarterly_trends, 'finQuarterlyBody');
}

function renderNews(data) {
    const news = data.news || [];
    const container = document.getElementById('saNewsContainer');
    if (news.length === 0) {
        container.innerHTML = '<div class="table-empty" style="grid-column: 1 / -1;">No recent news articles found from Yahoo Finance for this company.</div>';
        return;
    }

    container.innerHTML = news.map(n => `
        <article class="sa-news-card">
            <div>
                <div style="display: flex; justify-content: space-between; gap: 8px; margin-bottom: 6px; font-size: 0.76rem; color: var(--text-muted);">
                    <strong>${escHtml(n.source || 'Market News')}</strong>
                    <span>${escHtml(n.published_at || '')}</span>
                </div>
                <h4 style="font-size: 0.95rem; font-weight: 700; line-height: 1.4; color: var(--text-primary); margin-bottom: 6px;">
                    ${escHtml(n.title)}
                </h4>
                ${n.summary ? `<p style="font-size: 0.83rem; color: var(--text-secondary); line-height: 1.5; margin: 0;">${escHtml(n.summary)}</p>` : ''}
            </div>
            <div>
                <a href="${escHtml(n.link)}" target="_blank" rel="noopener noreferrer" style="font-size: 0.82rem; font-weight: 700; color: #5859DF; text-decoration: none;">
                    Read Full Article &rarr;
                </a>
            </div>
        </article>
    `).join('');
}

function renderAiVerdict(data) {
    const v = data.verdict || {};
    const badge = document.getElementById('verdictBadge');
    badge.textContent = v.verdict || 'HOLD';
    badge.className = 'sa-verdict-badge ' + (v.verdict_group === 'BUY' ? 'sa-verdict-buy' : (v.verdict_group === 'AVOID' ? 'sa-verdict-avoid' : 'sa-verdict-hold'));

    document.getElementById('verdictRiskBadge').textContent = `Risk Level: ${v.risk_level || 'Medium'}`;
    document.getElementById('verdictFinalLabel').textContent = `${v.verdict_group || 'HOLD'} (${v.verdict || 'HOLD'})`;
    document.getElementById('verdictReasoning').textContent = v.reasoning || '';

    document.getElementById('verdictPositivesList').innerHTML = (v.positive_factors || []).map(p => `<li>${escHtml(p)}</li>`).join('');
    document.getElementById('verdictNegativesList').innerHTML = (v.negative_factors || []).map(n => `<li>${escHtml(n)}</li>`).join('');
    document.getElementById('verdictShortOutlook').textContent = v.short_term_outlook || 'Unavailable';
    document.getElementById('verdictLongOutlook').textContent = v.long_term_outlook || 'Unavailable';

    const missWrap = document.getElementById('verdictMissingWrap');
    if (v.missing_data && v.missing_data.length > 0) {
        missWrap.style.display = 'block';
        document.getElementById('verdictMissingText').textContent = v.missing_data.join(', ') + '.';
    } else {
        missWrap.style.display = 'none';
    }
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
