# StockPulse / StockPlus — Stock Market Automated System (Paper Trading Simulator)

A multi-user web-based stock paper-trading simulator built with PHP 8+, vanilla JavaScript, CSS3, PostgreSQL (with automatic SQLite fallback), Python `yfinance`, and PHPMailer (Gmail SMTP).

> **STRICT DISCLAIMER:** This is strictly an educational simulation platform using virtual money (`₹100,000.00` starting capital per user). It never places real brokerage orders or handles real money.

---

## Core Capabilities

### 1. Multi-User Authentication & Email OTP Security
- **2-Step OTP Signup (`signup.php` -> `verify_email.php`):** Passwords require strong complexity (`password_hash()`); users receive a 6-digit OTP via Gmail SMTP (`PHPMailer`) and are inserted into `users` with an isolated `₹100,000.00` virtual balance only after verifying the code.
- **Session & Brute-Force Protection (`login.php`):** Session IDs regenerate on login, CSRF tokens guard all forms, Remember Me uses hashed persistent tokens, and failed attempts are rate-limited (`5` attempts per `15` minutes in `login_attempts`).
- **Password Recovery (`forgot_password.php` / `reset_password.php`):** Sends SHA-256 time-limited reset links via email without disclosing registered accounts.
- **Strict Data Isolation:** Virtual cash, holdings, trades, daily equity snapshots, and activity logs are scoped strictly by `user_id`.

### 2. Automatic Multi-Currency Conversion to INR (`₹`)
- Trade Indian NSE/BSE stocks (`RELIANCE.NS`, `TCS.NS`, `INFY.NS`) and international stocks (`AAPL`, `MSFT`, `NVDA`, `TSLA`, `HSBA.L`, `SAP.DE`, `7203.T`).
- Python `yfinance` extracts each security's native currency metadata; `get_exchange_rate_to_inr()` resolves live rates (cached in `exchange_rates` via `open.er-api.com` and Python fallback) so every price, balance deduct, P&L figure, and stop-loss evaluation is computed and displayed accurately in **INR (`₹`)** alongside original currency metadata.

### 3. Six-Section Application Workflow
1. **Dashboard (`index.php` / `dashboard.php`):** Account KPIs (Virtual Cash, Market Value, Unrealised P&L, Realised P&L, Net P&L), Live Quote Search (`api/stock_price.php`), Open Positions preview, Recent Trades, and Simulation Reset.
2. **Portfolio (`portfolio.php`):**
   - Date-range filtered **Overall Portfolio Summary** (12 KPIs including win rate, best/worst performing stock) & CSV Export (`api/stock_analysis.php?action=export_csv`).
   - **Current Holdings** table with live interactive **Stop-Loss** configuration (`%` or fixed INR price).
   - **Portfolio Performance & Equity Growth** (`Chart.js` 30-day equity trajectory + holdings ranked by unrealised return).
   - **Stock Outlook: Technical Signal Assessment** for any individual stock held or traded in your portfolio (`20-Day SMA`, `50-Day SMA`, `14-Period RSI`, `30-Day Change %`, `Historical Volatility`, rationale & disclaimer).
3. **Buy Stocks (`buy.php`):** Real-time INR cost calculation, available cash check, atomic weighted-average cost position upsert, and optional initial stop-loss setup.
   - *(Manual liquidation via **Sell** links routes to `sell.php`, computing realised P&L and crediting proceeds to virtual cash.)*
4. **Trade History (`trade_history.php`):** Complete user-scoped audit ledger filterable by `All`, `Buys`, `Sells`, and `Stop-Loss Triggers`.
5. **Stock Analysis (`stock_analysis.php` / `analysis.php`):** Universal market-wide stock research across **any** company name or ticker worldwide (owned or unowned):
   - **A. Company Overview** (price, market cap, day & 52W ranges, volume, sector/industry, description)
   - **B. Interactive Price Graph** (`1D`, `7D`, `1M`, `3M`, `6M`, `1Y`, `5Y`) with SMA/EMA/Bollinger overlays
   - **C. Technical Analysis** (`SMA 20`, `SMA 50`, `SMA 200`, `EMA 20`, `RSI 14`, `MACD`, `Bollinger Bands`, `Volatility`) with plain-English signal explanations
   - **D. Company Financials** (Revenue, Net Income, EPS, P/E, Debt-to-Equity, Profit Margins, Dividends, Annual & Quarterly trends)
   - **E. Latest News** (real Yahoo Finance headlines with source links & timestamps)
   - **F. AI Stock Verdict** (transparent rule-based `STRONG BUY` / `BUY` / `HOLD` / `AVOID` / `STRONG AVOID` rating, positive/negative factors, risk level, and short/long-term outlook — strictly educational, zero auto-ordering)
6. **Performance (`performance.php` & `stock_performance.php`):** Trading Performance & Intelligence evaluating the user's **actual** trades and stop-loss logs (`stock_activity_logs`), scoring each stock out of `10` across 5 weighted criteria (*Entry Timing*, *Exit Timing*, *Stop-Loss Management*, *Risk Management*, *Trading Discipline*) with non-hindsight vs. hindsight feedback via **Generate Performance Summary**.

### 4. Automated 24/7 Stop-Loss Daemon (`python/monitor_stop_loss.py`)
- Polls open positions with active stop-losses every 30 seconds (configurable), compares INR-converted live prices against stop-loss thresholds, invokes `api/execute_stop_loss.php` inside a transaction to prevent duplicate triggers, and broadcasts status via `monitor_status` and `monitor_heartbeat.json`.

---

## Architecture & Tech Stack

| Layer | Technology | Role |
|---|---|---|
| **UI & Styling** | PHP Templates, CSS3 (`Bricolage Grotesque`, `Instrument Sans`), Vanilla JS, Chart.js | Responsive `#0e1030` sidebar + `#eef0fb` canvas UI, live calculators, interactive charts |
| **Backend** | PHP 8.0+ | Auth/OTP (`auth.php`), Trading & FX (`functions.php`), Market Research (`stock_research.php`), Performance Intelligence (`performance_engine.php`) |
| **Database** | PostgreSQL 12+ (`pdo_pgsql`) + SQLite Fallback (`pdo_sqlite`) | Multi-user ACID transactions and automatic local fallback (`database/simulator.sqlite`) |
| **Market Bridge & Daemon** | Python 3.12 + `yfinance` | Live quotes, ticker search, financials, news, historical indicators, and 24/7 stop-loss monitoring |
| **Email Service** | Composer `phpmailer/phpmailer` `^7.1` | Gmail SMTP (TLS port 587) for OTP verification and password resets |

---

## Directory Layout (Summary)

See [structure.md](structure.md) for the complete file-by-file breakdown and [flow.readme](flow.readme) for data flows, schemas, and sequence diagrams.

```
c:\xampp\htdocs\h\
├── index.php / dashboard.php         # Main Trading Dashboard
├── portfolio.php                     # Summary, Holdings, Equity Growth & Technical Outlook
├── buy.php / sell.php                # Virtual Order Execution
├── trade_history.php                 # Filterable Transaction Audit Ledger
├── stock_analysis.php / analysis.php # Universal Market-Wide Research & AI Stock Verdict
├── performance.php / stock_performance.php # Personal Trade Audit & /10 Intelligence
├── login.php / signup.php / verify_email.php / forgot_password.php / reset_password.php / logout.php
├── api/                              # JSON & CLI endpoints (`stock_price`, `stock_analysis`, `monitor_status`, `execute_stop_loss`)
├── assets/                           # `style.css`, `auth.css`, `app.js`, `auth.js`, `chart.umd.min.js`
├── config/database.php               # `.env` loader + PostgreSQL PDO + SQLite fallback
├── database/                         # `schema.sql`, `auth_schema.sql`, `init_db.php`, `simulator.sqlite`
├── includes/                         # `header.php`, `footer.php`, `auth.php`, `functions.php`, `stock_research.php`, `performance_engine.php`
├── python/                           # `stock_data.py`, `monitor_stop_loss.py`
├── test_system.php                   # 11-scenario core trading test suite
├── test_auth_system.php              # 12-scenario auth & multi-user isolation suite
└── test_analysis_verification.php    # 13-scenario analysis, P&L & CSV verification suite
```

---

## Setup & Running on Windows (XAMPP)

### 1. Prerequisites
- **XAMPP** (Apache + PHP 8.0+ with `pdo_pgsql`, `pgsql`, `pdo_sqlite`, and `openssl` enabled in `C:\xampp\php\php.ini`).
- **PostgreSQL 12+** running on `127.0.0.1:5432` (if offline, the app transparently uses `database/simulator.sqlite`).
- **Python 3.12+** with `yfinance>=0.2.38`:
  ```powershell
  python -m pip install -r requirements.txt
  ```
- **Composer Dependencies** (`vendor/` already includes PHPMailer; run `composer install` if missing).
- **Environment Configuration (`.env`):** Configure database credentials (`DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`), Gmail SMTP (`SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD`), and `APP_URL`. *(Never commit `.env` files.)*

### 2. Initialize PostgreSQL Database & Multi-User Auth Schema
```powershell
C:\xampp\php\php.exe database/init_db.php
```
Creates the configured database (default `stock`) if missing and applies `database/schema.sql` and `database/auth_schema.sql` idempotently.

### 3. Start the Web Application
- Start **Apache** in XAMPP Control Panel and open `http://localhost/h/`, **or** launch PHP's built-in server:
  ```powershell
  cd C:\xampp\htdocs\h
  C:\xampp\php\php.exe -S localhost:8000
  ```

### 4. Start the Background Stop-Loss Monitor (Optional Daemon)
Open a separate terminal:
```powershell
python python/monitor_stop_loss.py
```
Optional flags:
- `--interval 15` — Poll every 15 seconds (default: `30`)
- `--mock` — Evaluate against built-in mock market prices
- `--once` — Run a single stop-loss evaluation pass and exit

Press `Ctrl + C` to stop monitoring cleanly.

---

## Automated Verification Suites

Run the three built-in suites sequentially (each targets `database/simulator.sqlite` for safe repeatable verification without modifying your live PostgreSQL trading data):

```powershell
C:\xampp\php\php.exe test_system.php
C:\xampp\php\php.exe test_auth_system.php
C:\xampp\php\php.exe test_analysis_verification.php
```

- **`test_system.php` (11 scenarios):** Virtual buy/sell, insufficient cash guard, weighted-average cost & realised/unrealised P&L, automatic stop-loss trigger & idempotency lock, invalid symbols, Yahoo Finance failure fallback, stale price guard, DB failure handling, and persistence.
- **`test_auth_system.php` (12 scenarios):** OTP pending registration, password strength enforcement, duplicate email rejection, unverified login guard, OTP account provisioning (`₹100,000`), login, invalid password rejection, rate limiting, password reset, strict multi-user balance/position isolation, and logout.
- **`test_analysis_verification.php` (13 scenarios):** Page rendering, Portfolio vs. Stock Analysis non-duplication, math & non-double-counted equity checks, invalid/empty edge cases, CSV export integrity, and sensitive-config leak checks.
