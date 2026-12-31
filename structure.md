# Project File & Directory Structure: StockPlus / StockPulse (Paper Trading Simulator)

This document catalogs every directory and file in the repository and explains its role in the current system (strictly excluding `.env`, `.env.bak`, and other secret environment files).

---

## High-Level Tree Overview

```
c:\xampp\htdocs\h\
├── .gitignore
├── analysis.php
├── buy.php
├── composer.json
├── composer.lock
├── dashboard.php
├── flow.readme
├── forgot_password.php
├── index.php
├── login.php
├── logout.php
├── monitor_heartbeat.json
├── performance.php
├── portfolio.php
├── README.md
├── requirements.txt
├── reset_password.php
├── sell.php
├── signup.php
├── stock_analysis.php
├── stock_performance.php
├── structure.md
├── test_analysis_verification.php
├── test_auth_system.php
├── test_system.php
├── trade_history.php
├── verify_email.php
│
├── .vscode/
│   └── settings.json
│
├── api/
│   ├── execute_stop_loss.php
│   ├── monitor_status.php
│   ├── stock_analysis.php
│   └── stock_price.php
│
├── assets/
│   ├── css/
│   │   ├── auth.css
│   │   └── style.css
│   └── js/
│       ├── app.js
│       ├── auth.js
│       └── chart.umd.min.js
│
├── config/
│   ├── database.php
│   └── database.php.bak
│
├── database/
│   ├── auth_schema.sql
│   ├── init_db.php
│   ├── init_db.php.bak
│   ├── schema.sql
│   ├── schema.sql.bak
│   └── simulator.sqlite
│
├── includes/
│   ├── auth.php
│   ├── footer.php
│   ├── functions.php
│   ├── header.php
│   ├── performance_engine.php
│   └── stock_research.php
│
├── python/
│   ├── monitor_stop_loss.py
│   └── stock_data.py
│
├── stock_ui/
│   ├── index.html
│   └── style.css
│
└── vendor/
    ├── autoload.php
    ├── composer/
    └── phpmailer/
```

---

## Root-Level Files

| File | Type | Description & Purpose |
|---|---|---|
| **`.gitignore`** | Git Configuration | Excludes `.env*`, database credential/schema files (`config/database.php*`, `database/auth_schema.sql`, `database/init_db.php`, `database/schema.sql`, `*.sqlite*`), Python cache (`__pycache__/`), logs, and `monitor_heartbeat.json`. |
| **`analysis.php`** | PHP Web Entry | Lightweight alias routing `/analysis.php` directly to `stock_analysis.php`. |
| **`buy.php`** | PHP Web Page | Virtual buy order page featuring live stock price checks (with original currency & INR conversion breakdown), share quantity cost calculator, and optional Stop-Loss `%` / price inputs. |
| **`composer.json`** | Project Metadata | Declares PHP dependencies (`phpmailer/phpmailer` `^7.1`). |
| **`composer.lock`** | Lockfile | Exact resolved dependency versions installed by Composer in `vendor/`. |
| **`dashboard.php`** | PHP Web Entry | Lightweight alias routing `/dashboard.php` directly to `index.php`. |
| **`flow.readme`** | Documentation | Detailed end-to-end architecture, OTP auth flow, INR FX pipeline, core feature flows, ER diagram, and sequence diagrams. |
| **`forgot_password.php`** | PHP Web Page | Password recovery request screen; triggers a time-limited token email via Gmail SMTP without revealing account existence. |
| **`index.php`** | PHP Web Page | Authenticated main dashboard displaying 5 account KPI cards, live Yahoo Finance stock search, open positions table, and the 10 most recent virtual trades. |
| **`login.php`** | PHP Web Page | User sign-in page with CSRF protection, email/password verification, Remember Me option, and rate-limited authentication. |
| **`logout.php`** | PHP Web Entry | Destroys the active PHP session, clears remember-me cookies/tokens, and redirects safely to `login.php`. |
| **`monitor_heartbeat.json`** | JSON Runtime File | Heartbeat state written by `python/monitor_stop_loss.py` tracking daemon status and last check timestamp. |
| **`performance.php`** | PHP Web Page | **Trading Performance & Intelligence** overview listing all held and closed stocks traded by the user with P&L, order counts, stop-loss executions, and objective score `/10`. |
| **`portfolio.php`** | PHP Web Page | Central portfolio management hub combining Period Filters & CSV Export, **Overall Portfolio Summary** (12 metrics), Current Holdings with Stop-Loss modal, **Portfolio Performance & Equity Growth** (30-day Chart.js curve & unrealised return rankings), and per-stock **Stock Outlook: Technical Signal Assessment**. |
| **`README.md`** | Documentation | Setup instructions, plain-English simulator walkthrough, tech stack overview, and verification suite usage. |
| **`requirements.txt`** | Python Dependencies | Specifies `yfinance>=0.2.38` for Yahoo Finance retrieval. |
| **`reset_password.php`** | PHP Web Page | Validates SHA-256 reset tokens from password recovery links and lets the user save a strong new password. |
| **`sell.php`** | PHP Web Page | Interface for partial or full liquidation of an open holding at live INR-converted prices, crediting proceeds and recording realised P&L. |
| **`signup.php`** | PHP Web Page | New user registration page with strong-password validation, Terms acceptance, and 6-digit email OTP initiation. |
| **`stock_analysis.php`** | PHP Web Page | Universal **Market-Wide Stock Research** page supporting company-name and ticker search for any listed stock (owned or unowned), Company Overview, `1D`–`5Y` Interactive Price Chart, 8 Technical Indicators, Financial Statements & Trends, Yahoo Finance News, and Rule-Based **AI Stock Verdict**. |
| **`stock_performance.php`** | PHP Web Page | Individual stock trading audit page displaying stock metrics, complete recorded timeline (trades + stop-loss events), and the read-only **Generate Performance Summary** engine (`/10` weighted criteria evaluation + non-hindsight vs. hindsight review). |
| **`structure.md`** | Documentation | *(This file)* File and folder reference across the workspace. |
| **`test_analysis_verification.php`** | PHP Test Script | 13-test verification suite validating existing trading flows, Portfolio vs. Stock Analysis separation, P&L math, CSV export, and edge cases. |
| **`test_auth_system.php`** | PHP Test Script | 12-test verification suite validating OTP deferred registration, weak password rejection, login, rate limiting, password reset, multi-user isolation, and logout. |
| **`test_system.php`** | PHP Test Script | 11-test core trading suite covering virtual buys/sells, insufficient funds, weighted cost P&L, idempotent stop-loss execution, invalid symbols, failure fallbacks, and persistence. |
| **`trade_history.php`** | PHP Web Page | Immutable chronological trade ledger for the active user with `ALL`, `BUY`, `SELL`, and `STOP_LOSS` filters plus FX execution metadata. |
| **`verify_email.php`** | PHP Web Page | 6-digit OTP verification screen that activates the pending user account and provisions the ₹100,000 virtual trading balance. |

---

## Directories & Sub-Files

### 1. `.vscode/` (Editor Settings)
- **`settings.json`**: Workspace configuration for Visual Studio Code.

### 2. `api/` (JSON & CLI Endpoints)
- **`execute_stop_loss.php`**: Supports CLI (`--get-symbols`, `--prices=...`, `--mock`) and HTTP calls to evaluate active stop-losses atomically, execute virtual auto-sells, and record heartbeats.
- **`monitor_status.php`**: Returns JSON daemon status and heartbeat timestamp for navbar polling.
- **`stock_analysis.php`**: Serves JSON and file downloads across actions:
  - `action=export_csv`: Exports filtered portfolio summary CSV.
  - `action=history`: Returns 7d/30d/90d/1y historical prices, moving averages, RSI, volatility, and rule-based outlook in INR (used by Portfolio Stock Outlook).
  - `action=summary`: Returns date-filtered portfolio summary and equity snapshots.
  - `action=search`: Searches any company name or ticker worldwide via `research_search_stocks()`.
  - `action=research`: Returns full market research payload (Overview, `1d`–`5y` chart, 8 technicals, financials, news, AI Stock Verdict).
- **`stock_price.php`**: Live single-symbol quote endpoint converted to INR via `get_stock_quote()`.

### 3. `assets/` (Frontend Stylesheets & Scripts)
- **`assets/css/`**:
  - **`style.css`**: Shared application stylesheet defining the `#eef0fb` canvas, `#0e1030` sidebar with `#c8ff4d` active highlights, `#3d35e0` primary controls, `#2b23a8` / `#1d1780` summary hero classes, white `20px`-radius cards, `#0b7a4f` / `#b4232f` P&L indicators, `Bricolage Grotesque` & `Instrument Sans` typography, responsive drawers, and horizontally scrollable tables.
  - **`auth.css`**: Dedicated stylesheet for authentication pages (`login.php`, `signup.php`, `verify_email.php`, `forgot_password.php`, `reset_password.php`).
- **`assets/js/`**:
  - **`app.js`**: Vanilla JS powering Dashboard live quote search, Buy/Sell real-time cost & P&L calculators, Stop-Loss % <-> Price synchronization, simulation reset confirmation, and monitor heartbeat polling.
  - **`auth.js`**: Client-side authentication UX helpers (password visibility toggles, password strength indicator, OTP digit input navigation/paste handling).
  - **`chart.umd.min.js`**: Local offline Chart.js bundle powering Portfolio equity curves and Stock Analysis multi-timeframe charts.

### 4. `config/` (Database & Environment Loading)
- **`database.php`**: Loads environment configuration, manages singleton PDO connections to PostgreSQL (default `DB_NAME=stock`), and provides automatic transparent SQLite fallback (`database/simulator.sqlite`) with complete schema provisioning when PostgreSQL is offline.
- **`database.php.bak`**: Backup snapshot of earlier database configuration logic.

### 5. `database/` (SQL Schemas, Initializer & Local SQLite Fallback)
- **`schema.sql`**: Idempotent PostgreSQL DDL defining `accounts`, `positions`, `trades`, `price_cache`, `exchange_rates`, `monitor_status`, and `portfolio_snapshots`.
- **`auth_schema.sql`**: Idempotent PostgreSQL DDL creating `users`, `login_attempts`, `remember_tokens`, and multi-user `user_id` columns/indices across existing trading tables.
- **`init_db.php`**: CLI setup utility (`C:\xampp\php\php.exe database/init_db.php`) that creates the configured PostgreSQL database if absent and applies `schema.sql` and `auth_schema.sql`.
- **`init_db.php.bak` / `schema.sql.bak`**: Backups of earlier database setup scripts.
- **`simulator.sqlite`**: Local SQLite fallback database automatically created and maintained when PostgreSQL is offline or during automated test runs.

### 6. `includes/` (Shared Templates, Auth & Domain Engines)
- **`header.php`**: Enforces `auth_require_login()`, loads fonts & `style.css`, renders the 6-item `#0e1030` left sidebar (`Dashboard`, `Portfolio`, `Buy Stocks`, `Trade History`, `Stock Analysis`, `Performance`), sidebar Virtual Cash card, user profile & Logout button, and sticky topbar (`Monitor Active/Inactive` pill + `Reset Balance`).
- **`footer.php`**: Renders page footer, Stop-Loss Monitor instructions modal (`#monitorModal`), mobile sidebar helper, and loads `assets/js/app.js`.
- **`auth.php`**: Security & authentication module handling sessions, CSRF tokens, brute-force rate limiting, OTP email signup (`pending_registrations`), PHPMailer Gmail SMTP delivery, login/logout, remember-me cookies, and password reset.
- **`functions.php`**: Core trading and portfolio engine — database initialization, FX rate caching & INR conversion (`get_exchange_rate_to_inr()`), live quotes, `execute_buy_stock()`, `execute_sell_stock()`, `evaluate_stop_losses()`, `get_portfolio_analysis_summary()`, `get_stock_history_and_indicators()`, `record_daily_portfolio_snapshot()`, and CSV export.
- **`stock_research.php`**: Market-wide research engine (`research_search_stocks()`, `research_get_stock_analysis()`, `research_interpret_technicals()`, `research_generate_ai_verdict()`) converting global financials/technicals into INR and producing transparent rule-based verdicts.
- **`performance_engine.php`**: Read-only Trading Performance & Intelligence engine (`perf_log_stock_activity()`, `perf_get_all_user_stocks_summary()`, `perf_get_individual_stock_data()`) evaluating user trade discipline on a 10-point scale across 5 criteria.

### 7. `python/` (Yahoo Finance Bridge & Background Daemon)
- **`stock_data.py`**: Executed by PHP to fetch Yahoo Finance data across multiple CLI modes: single quote (`SYMBOL`), `--batch`, `--history --period`, `--fx CUR`, `--search QUERY`, and `--research --period`, plus `--mock` fallback data.
- **`monitor_stop_loss.py`**: Continuous background monitor checking active stop-loss positions against INR-converted market prices on a configurable interval and triggering `api/execute_stop_loss.php`.

### 8. `stock_ui/` (Standalone Prototype)
- **`index.html` / `style.css`**: Earlier standalone static HTML/CSS UI prototype preserved for reference; not routed by the live PHP app.

### 9. `vendor/` (Composer Packages)
- **`autoload.php`**, **`composer/`**, **`phpmailer/phpmailer/`**: PHPMailer library installed via Composer for Gmail SMTP TLS delivery.
