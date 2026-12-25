<?php
/**
 * Core Trading Logic, Market Data Retrieval, and Portfolio Math
 * Stock Market Automated System (Paper Trading Simulator)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth.php';

/**
 * Format monetary amounts with symbol
 */
function format_money(float $amount, string $currency = 'INR'): string {
    $sym = '₹';
    $isNegative = $amount < 0;
    $absAmount = abs($amount);

    return ($isNegative ? '-' : '') . $sym . number_format($absAmount, 2);
}

/**
 * Format percentage change
 */
function format_percent(float $percent): string {
    $prefix = $percent > 0 ? '+' : '';
    return $prefix . number_format($percent, 2) . '%';
}

/**
 * Get SQL locking clause ('FOR UPDATE' for PostgreSQL, empty for SQLite)
 */
function get_for_update_clause(): string {
    $driver = strtolower(get_db_config()['driver'] ?? 'pgsql');
    return ($driver === 'pgsql') ? ' FOR UPDATE' : '';
}

/**
 * Get Python Command or Executable Path
 */
function get_python_command(): string {
    $envPath = getenv('PYTHON_PATH');
    if ($envPath && file_exists($envPath)) {
        return '"' . $envPath . '"';
    }
    // Check known default paths on this Windows system
    $localPy312 = 'C:\\Users\\Arun Sah\\AppData\\Local\\Programs\\Python\\Python312\\python.exe';
    if (file_exists($localPy312)) {
        return '"' . $localPy312 . '"';
    }
    return 'python';
}

/**
 * Ensure multi-currency columns and exchange_rates table exist in PostgreSQL and SQLite
 */
function ensure_currency_schema(PDO $pdo): void {
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS exchange_rates (
                base_currency VARCHAR(10) NOT NULL,
                target_currency VARCHAR(10) NOT NULL DEFAULT 'INR',
                rate NUMERIC(18, 6) NOT NULL,
                source VARCHAR(100) NOT NULL DEFAULT 'open.er-api.com',
                fetched_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                expires_at DATETIME NOT NULL,
                PRIMARY KEY (base_currency, target_currency)
            )
        ");

        $colSpecs = [
            'positions'   => [
                'original_currency'          => "VARCHAR(10) NOT NULL DEFAULT 'INR'",
                'original_average_buy_price' => "NUMERIC(15, 2) DEFAULT NULL",
                'exchange_rate'              => "NUMERIC(18, 6) NOT NULL DEFAULT 1.0"
            ],
            'trades'      => [
                'original_currency' => "VARCHAR(10) NOT NULL DEFAULT 'INR'",
                'original_price'    => "NUMERIC(15, 2) DEFAULT NULL",
                'exchange_rate'     => "NUMERIC(18, 6) NOT NULL DEFAULT 1.0",
                'converted_price'   => "NUMERIC(15, 2) DEFAULT NULL"
            ],
            'price_cache' => [
                'original_currency' => "VARCHAR(10) NOT NULL DEFAULT 'INR'",
                'original_price'    => "NUMERIC(15, 2) DEFAULT NULL",
                'exchange_rate'     => "NUMERIC(18, 6) NOT NULL DEFAULT 1.0"
            ]
        ];

        foreach ($colSpecs as $tbl => $cols) {
            $existing = $pdo->query("PRAGMA table_info({$tbl})")->fetchAll(PDO::FETCH_COLUMN, 1);
            foreach ($cols as $colName => $colDef) {
                if (!in_array($colName, $existing, true)) {
                    $pdo->exec("ALTER TABLE {$tbl} ADD COLUMN {$colName} {$colDef}");
                }
            }
        }
    } else {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS exchange_rates (
                base_currency VARCHAR(10) NOT NULL,
                target_currency VARCHAR(10) NOT NULL DEFAULT 'INR',
                rate NUMERIC(18, 6) NOT NULL CHECK (rate > 0),
                source VARCHAR(100) NOT NULL DEFAULT 'open.er-api.com',
                fetched_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
                PRIMARY KEY (base_currency, target_currency)
            );
            ALTER TABLE positions ADD COLUMN IF NOT EXISTS original_currency VARCHAR(10) NOT NULL DEFAULT 'INR';
            ALTER TABLE positions ADD COLUMN IF NOT EXISTS original_average_buy_price NUMERIC(15, 2) DEFAULT NULL;
            ALTER TABLE positions ADD COLUMN IF NOT EXISTS exchange_rate NUMERIC(18, 6) NOT NULL DEFAULT 1.0;
            ALTER TABLE trades ADD COLUMN IF NOT EXISTS original_currency VARCHAR(10) NOT NULL DEFAULT 'INR';
            ALTER TABLE trades ADD COLUMN IF NOT EXISTS original_price NUMERIC(15, 2) DEFAULT NULL;
            ALTER TABLE trades ADD COLUMN IF NOT EXISTS exchange_rate NUMERIC(18, 6) NOT NULL DEFAULT 1.0;
            ALTER TABLE trades ADD COLUMN IF NOT EXISTS converted_price NUMERIC(15, 2) DEFAULT NULL;
            ALTER TABLE price_cache ADD COLUMN IF NOT EXISTS original_currency VARCHAR(10) NOT NULL DEFAULT 'INR';
            ALTER TABLE price_cache ADD COLUMN IF NOT EXISTS original_price NUMERIC(15, 2) DEFAULT NULL;
            ALTER TABLE price_cache ADD COLUMN IF NOT EXISTS exchange_rate NUMERIC(18, 6) NOT NULL DEFAULT 1.0;
        ");
    }

    $ensured = true;
}

/**
 * Return original display symbol for a currency ISO code (for audit metadata display)
 */
function get_currency_display_symbol(string $currencyCode): string {
    $map = [
        'INR' => '₹',
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£',
        'JPY' => '¥',
        'CNY' => '¥',
        'CNH' => '¥',
        'CAD' => 'CA$',
        'AUD' => 'AU$',
        'HKD' => 'HK$',
        'SGD' => 'S$',
        'CHF' => 'CHF ',
        'KRW' => '₩',
        'ZAR' => 'R',
        'ILS' => '₪',
    ];
    $code = strtoupper(trim($currencyCode));
    return $map[$code] ?? ($code !== '' ? $code . ' ' : '');
}

/**
 * Perform HTTP GET request returning decoded JSON or null
 */
function fx_http_get_json(string $url, int $timeoutSec = 6): ?array {
    $raw = null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeoutSec,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT      => 'StockPlus/1.0'
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (is_string($res) && $code >= 200 && $code < 300) {
            $raw = $res;
        }
    }

    if ($raw === null) {
        $ctx = stream_context_create([
            'http' => [
                'timeout'    => $timeoutSec,
                'user_agent' => 'StockPlus/1.0'
            ]
        ]);
        $res = @file_get_contents($url, false, $ctx);
        if (is_string($res)) {
            $raw = $res;
        }
    }

    if ($raw === null) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Fetch live FX rates to INR from external APIs (never hardcoded)
 * Returns ['success' => bool, 'rates' => [CURR => float_rate_to_inr], 'source' => string, 'error' => ?string]
 */
function fetch_live_exchange_rates_to_inr(?string $specificCurrency = null): array {
    // 1. Primary API: open.er-api.com (single call caches 160+ currencies relative to INR)
    $data = fx_http_get_json('https://open.er-api.com/v6/latest/INR', 6);
    if (is_array($data) && ($data['result'] ?? '') === 'success' && !empty($data['rates']) && is_array($data['rates'])) {
        $ratesToInr = [];
        foreach ($data['rates'] as $code => $inrToCurr) {
            $val = (float)$inrToCurr;
            if ($val > 0) {
                $ratesToInr[strtoupper((string)$code)] = round(1.0 / $val, 6);
            }
        }
        $ratesToInr['INR'] = 1.0;
        if ($specificCurrency === null || isset($ratesToInr[strtoupper($specificCurrency)])) {
            return [
                'success' => true,
                'rates'   => $ratesToInr,
                'source'  => 'open.er-api.com'
            ];
        }
    }

    // 2. Secondary API: Frankfurter (European Central Bank rates)
    if ($specificCurrency !== null) {
        $curr = strtoupper(trim($specificCurrency));
        $frank = fx_http_get_json("https://api.frankfurter.app/latest?from=" . urlencode($curr) . "&to=INR", 6);
        if (is_array($frank) && !empty($frank['rates']['INR']) && (float)$frank['rates']['INR'] > 0) {
            return [
                'success' => true,
                'rates'   => [$curr => round((float)$frank['rates']['INR'], 6)],
                'source'  => 'api.frankfurter.app'
            ];
        }
    }

    // 3. Tertiary fallback: Yahoo Finance FX pair via Python yfinance
    if ($specificCurrency !== null) {
        $curr = strtoupper(trim($specificCurrency));
        $pythonCmd = get_python_command();
        $scriptPath = dirname(__DIR__) . '/python/stock_data.py';
        if (file_exists($scriptPath)) {
            $cmd = "{$pythonCmd} " . escapeshellarg($scriptPath) . " --fx " . escapeshellarg($curr);
            $out = @shell_exec($cmd);
            $fxData = json_decode((string)$out, true);
            if (is_array($fxData) && !empty($fxData['success']) && (float)($fxData['rate'] ?? 0) > 0) {
                return [
                    'success' => true,
                    'rates'   => [$curr => round((float)$fxData['rate'], 6)],
                    'source'  => (string)($fxData['source'] ?? 'yfinance')
                ];
            }
        }
    }

    return [
        'success' => false,
        'rates'   => [],
        'error'   => 'Unable to reach live exchange-rate APIs.'
    ];
}

/**
 * Get exchange rate from a source currency to INR, with DB caching & periodic refresh
 */
function get_exchange_rate_to_inr(string $fromCurrency, bool $forceRefresh = false): array {
    static $memCache = [];

    $base = strtoupper(trim($fromCurrency));
    if ($base === '') {
        return ['success' => false, 'error' => 'Stock currency metadata is missing.'];
    }
    if ($base === 'INR') {
        return [
            'success'         => true,
            'base_currency'   => 'INR',
            'target_currency' => 'INR',
            'rate'            => 1.0,
            'source'          => 'identity',
            'is_cached'       => false,
            'is_stale'        => false,
            'fetched_at'      => date('c')
        ];
    }

    if (!$forceRefresh && isset($memCache[$base])) {
        return $memCache[$base];
    }

    $ttlSeconds = (int)(getenv('FX_CACHE_TTL_SECONDS') ?: 3600); // 1 hour cache
    $pdo = null;
    $staleFallback = null;

    try {
        $pdo = get_db_connection();
        ensure_currency_schema($pdo);

        $stmt = $pdo->prepare("
            SELECT rate, source, fetched_at, expires_at
            FROM exchange_rates
            WHERE base_currency = :base AND target_currency = 'INR'
            LIMIT 1
        ");
        $stmt->execute(['base' => $base]);
        $row = $stmt->fetch();

        if ($row && (float)$row['rate'] > 0) {
            $expTs = !empty($row['expires_at']) ? strtotime((string)$row['expires_at']) : 0;
            if (!$forceRefresh && $expTs > time()) {
                $res = [
                    'success'         => true,
                    'base_currency'   => $base,
                    'target_currency' => 'INR',
                    'rate'            => (float)$row['rate'],
                    'source'          => (string)$row['source'],
                    'is_cached'       => true,
                    'is_stale'        => false,
                    'fetched_at'      => (string)$row['fetched_at']
                ];
                $memCache[$base] = $res;
                return $res;
            }
            $staleFallback = $row;
        }
    } catch (Throwable $e) {
        // Continue to live API if DB read failed
    }

    // Fetch live exchange rates
    $live = fetch_live_exchange_rates_to_inr($base);
    if (!empty($live['success']) && isset($live['rates'][$base]) && (float)$live['rates'][$base] > 0) {
        $rate = (float)$live['rates'][$base];
        $source = (string)$live['source'];
        $fetchedAt = date('c');

        // Persist fetched rates into exchange_rates cache table
        if ($pdo !== null) {
            try {
                $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                $expExpr = ($driver === 'pgsql')
                    ? "CURRENT_TIMESTAMP + INTERVAL '{$ttlSeconds} seconds'"
                    : "datetime('now', '+{$ttlSeconds} seconds')";

                $upsertSql = "
                    INSERT INTO exchange_rates (base_currency, target_currency, rate, source, fetched_at, expires_at)
                    VALUES (:base, 'INR', :rate, :source, CURRENT_TIMESTAMP, {$expExpr})
                    ON CONFLICT (base_currency, target_currency) DO UPDATE
                    SET rate = EXCLUDED.rate,
                        source = EXCLUDED.source,
                        fetched_at = CURRENT_TIMESTAMP,
                        expires_at = EXCLUDED.expires_at
                ";
                $upStmt = $pdo->prepare($upsertSql);

                // Cache all returned rates at once to avoid repeated API requests
                $nowIso = date('c');
                foreach ($live['rates'] as $code => $rVal) {
                    if ($rVal > 0 && strlen($code) <= 10) {
                        $upStmt->execute([
                            'base'   => $code,
                            'rate'   => $rVal,
                            'source' => $source
                        ]);
                        $memCache[$code] = [
                            'success'         => true,
                            'base_currency'   => $code,
                            'target_currency' => 'INR',
                            'rate'            => (float)$rVal,
                            'source'          => $source,
                            'is_cached'       => false,
                            'is_stale'        => false,
                            'fetched_at'      => $nowIso
                        ];
                    }
                }
            } catch (Throwable $e) {
                // Non-fatal if cache write fails
            }
        }

        $res = [
            'success'         => true,
            'base_currency'   => $base,
            'target_currency' => 'INR',
            'rate'            => $rate,
            'source'          => $source,
            'is_cached'       => false,
            'is_stale'        => false,
            'fetched_at'      => $fetchedAt
        ];
        $memCache[$base] = $res;
        return $res;
    }

    // Live FX unavailable: fallback to last valid cached rate if present in DB
    if ($staleFallback && (float)$staleFallback['rate'] > 0) {
        $res = [
            'success'         => true,
            'base_currency'   => $base,
            'target_currency' => 'INR',
            'rate'            => (float)$staleFallback['rate'],
            'source'          => (string)$staleFallback['source'] . ' (cached)',
            'is_cached'       => true,
            'is_stale'        => true,
            'fetched_at'      => (string)$staleFallback['fetched_at']
        ];
        $memCache[$base] = $res;
        return $res;
    }

    return [
        'success' => false,
        'error'   => "Live exchange rate for {$base} to INR is currently unavailable. Please check your internet connection and try again."
    ];
}

/**
 * Convert a raw stock quote payload (in original currency) into INR
 */
function convert_quote_to_inr(array $quote): array {
    if (empty($quote['success'])) {
        return $quote;
    }

    // If quote was already explicitly converted to INR, preserve as-is
    if (!empty($quote['converted_to_inr'])) {
        return $quote;
    }

    $origCurrency = strtoupper(trim((string)($quote['currency'] ?? '')));
    if ($origCurrency === '') {
        return [
            'success' => false,
            'symbol'  => $quote['symbol'] ?? '',
            'error'   => 'Unable to convert stock price: missing currency metadata.'
        ];
    }

    $origPrice = isset($quote['price']) ? (float)$quote['price'] : 0.0;
    if ($origPrice <= 0) {
        return $quote;
    }

    $fx = get_exchange_rate_to_inr($origCurrency);
    if (empty($fx['success']) || empty($fx['rate']) || (float)$fx['rate'] <= 0) {
        return [
            'success'           => false,
            'symbol'            => $quote['symbol'] ?? '',
            'original_currency' => $origCurrency,
            'original_price'    => $origPrice,
            'error'             => $fx['error'] ?? "Exchange rate unavailable for {$origCurrency} to INR."
        ];
    }

    $rate = (float)$fx['rate'];
    $origChange = (float)($quote['change'] ?? 0.0);

    $quote['original_price'] = round($origPrice, 2);
    $quote['original_currency'] = $origCurrency;
    $quote['original_currency_symbol'] = $quote['currency_symbol'] ?? get_currency_display_symbol($origCurrency);
    $quote['original_change'] = round($origChange, 2);
    $quote['exchange_rate'] = $rate;
    $quote['fx_source'] = $fx['source'] ?? 'exchange_rates';
    $quote['fx_is_stale'] = !empty($fx['is_stale']);
    $quote['fx_timestamp'] = $fx['fetched_at'] ?? date('c');

    $quote['price'] = round($origPrice * $rate, 2);
    $quote['change'] = round($origChange * $rate, 2);
    $quote['currency'] = 'INR';
    $quote['currency_symbol'] = '₹';
    $quote['converted_to_inr'] = true;

    return $quote;
}

/**
 * Fetch Stock Quote using Python yfinance script
 *
 * @param string $symbol Stock symbol (e.g. AAPL, RELIANCE.NS)
 * @param bool $forceMock Force using mock data for deterministic testing
 * @return array Standardized quote array
 */
function get_stock_quote(string $symbol, bool $forceMock = false): array {
    $symbol = trim(strtoupper($symbol));
    if ($symbol === '') {
        return [
            'success' => false,
            'symbol'  => '',
            'error'   => 'Stock symbol cannot be empty.'
        ];
    }

    $isMockEnv = (strtolower((string)getenv('MOCK_DATA')) === 'true') || $forceMock;
    $pythonCmd = get_python_command();
    $scriptPath = dirname(__DIR__) . '/python/stock_data.py';

    if (!file_exists($scriptPath)) {
        return [
            'success' => false,
            'symbol'  => $symbol,
            'error'   => 'Stock data retrieval script missing.'
        ];
    }

    $escapedSymbol = escapeshellarg($symbol);
    $mockFlag = $isMockEnv ? ' --mock' : '';
    $cmd = "{$pythonCmd} " . escapeshellarg($scriptPath) . " {$escapedSymbol}{$mockFlag}";

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w']
    ];

    $process = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($process)) {
        return [
            'success' => false,
            'symbol'  => $symbol,
            'error'   => 'Failed to launch Python price-fetching process.'
        ];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    $data = json_decode((string)$stdout, true);
    if (is_array($data) && isset($data['success'])) {
        if (!empty($data['success']) && isset($data['price']) && (float)$data['price'] > 0) {
            $converted = convert_quote_to_inr($data);
            if (empty($converted['success'])) {
                return $converted;
            }
            // Cache converted INR price + original currency audit metadata
            try {
                cache_stock_price(
                    $symbol,
                    $converted['name'] ?? $symbol,
                    (float)$converted['price'],
                    'INR',
                    (float)($converted['original_price'] ?? $converted['price']),
                    (string)($converted['original_currency'] ?? 'INR'),
                    (float)($converted['exchange_rate'] ?? 1.0)
                );
            } catch (Throwable $e) {
                // Silently ignore cache error so UI does not break
            }
            return $converted;
        }
        return $data;
    }

    // If live call returned error or failed, try cached price if available
    try {
        $cached = get_cached_stock_price($symbol);
        if ($cached) {
            $origCurr = strtoupper((string)($cached['original_currency'] ?? $cached['currency'] ?? 'INR'));
            $origPrice = isset($cached['original_price']) && $cached['original_price'] !== null
                ? (float)$cached['original_price']
                : (float)$cached['price'];
            $rate = (float)($cached['exchange_rate'] ?? 1.0);
            $inrPrice = (float)$cached['price'];

            if ($origCurr !== 'INR' && $origPrice > 0) {
                $fx = get_exchange_rate_to_inr($origCurr);
                if (!empty($fx['success']) && (float)($fx['rate'] ?? 0) > 0) {
                    $rate = (float)$fx['rate'];
                    $inrPrice = round($origPrice * $rate, 2);
                } elseif ($rate <= 0) {
                    return [
                        'success' => false,
                        'symbol'  => $symbol,
                        'error'   => $fx['error'] ?? "Missing exchange rate for {$origCurr} to INR."
                    ];
                }
            }

            return [
                'success'                  => true,
                'symbol'                   => $symbol,
                'name'                     => $cached['company_name'] ?: $symbol,
                'price'                    => $inrPrice,
                'currency'                 => 'INR',
                'currency_symbol'          => '₹',
                'original_price'           => $origPrice,
                'original_currency'        => $origCurr,
                'original_currency_symbol' => get_currency_display_symbol($origCurr),
                'exchange_rate'            => $rate,
                'converted_to_inr'         => true,
                'change'                   => 0.0,
                'change_percent'           => 0.0,
                'is_cached'                => true,
                'timestamp'                => $cached['last_updated'],
                'message'                  => 'Retrieved from local cache (Live network unavailable)'
            ];
        }
    } catch (Throwable $e) {
        // Cache lookup failed
    }

    $errMsg = !empty($data['error']) ? $data['error'] : (!empty($stderr) ? trim($stderr) : "Unable to retrieve price for {$symbol}.");
    return [
        'success' => false,
        'symbol'  => $symbol,
        'error'   => $errMsg
    ];
}

/**
 * Fetch batch stock quotes in a single invocation
 */
function get_batch_stock_quotes(array $symbols, bool $forceMock = false): array {
    if (empty($symbols)) {
        return [];
    }

    $cleanSymbols = array_unique(array_filter(array_map('trim', array_map('strtoupper', $symbols))));
    if (empty($cleanSymbols)) {
        return [];
    }

    $isMockEnv = (strtolower((string)getenv('MOCK_DATA')) === 'true') || $forceMock;
    $pythonCmd = get_python_command();
    $scriptPath = dirname(__DIR__) . '/python/stock_data.py';
    $symbolsArg = escapeshellarg(implode(',', $cleanSymbols));
    $mockFlag = $isMockEnv ? ' --mock' : '';

    $cmd = "{$pythonCmd} " . escapeshellarg($scriptPath) . " --batch {$symbolsArg}{$mockFlag}";

    $stdout = shell_exec($cmd);
    $data = json_decode((string)$stdout, true);

    if (is_array($data) && !empty($data['batch'])) {
        foreach ($data['batch'] as $symKey => $q) {
            if (is_array($q)) {
                $data['batch'][$symKey] = convert_quote_to_inr($q);
            }
        }
        return $data['batch'];
    }

    // Fallback: individually query each
    $results = [];
    foreach ($cleanSymbols as $sym) {
        $results[$sym] = get_stock_quote($sym, $forceMock);
    }
    return $results;
}

/**
 * Cache stock price in price_cache table
 */
function cache_stock_price(
    string $symbol,
    string $name,
    float $price,
    string $currency,
    ?float $originalPrice = null,
    ?string $originalCurrency = null,
    float $exchangeRate = 1.0
): void {
    $pdo = get_db_connection();
    ensure_currency_schema($pdo);
    $sql = "INSERT INTO price_cache (symbol, company_name, price, currency, original_price, original_currency, exchange_rate, last_updated)
            VALUES (:symbol, :name, :price, :currency, :orig_price, :orig_curr, :fx_rate, CURRENT_TIMESTAMP)
            ON CONFLICT (symbol) DO UPDATE
            SET price = EXCLUDED.price,
                company_name = EXCLUDED.company_name,
                currency = EXCLUDED.currency,
                original_price = EXCLUDED.original_price,
                original_currency = EXCLUDED.original_currency,
                exchange_rate = EXCLUDED.exchange_rate,
                last_updated = CURRENT_TIMESTAMP";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'symbol'     => $symbol,
        'name'       => $name,
        'price'      => $price,
        'currency'   => $currency,
        'orig_price' => $originalPrice ?? $price,
        'orig_curr'  => $originalCurrency ?: $currency,
        'fx_rate'    => $exchangeRate > 0 ? $exchangeRate : 1.0
    ]);
}

/**
 * Retrieve cached stock price
 */
function get_cached_stock_price(string $symbol): ?array {
    $pdo = get_db_connection();
    $stmt = $pdo->prepare("SELECT * FROM price_cache WHERE symbol = :symbol");
    $stmt->execute(['symbol' => $symbol]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Get Virtual Account Balance Details
 */
function get_account_balance(?int $userId = null): array {
    if ($userId === null) {
        $userId = function_exists('get_current_user_id') ? get_current_user_id() : 1;
    }

    $pdo = get_db_connection();
    $stmt = $pdo->prepare("SELECT * FROM accounts WHERE user_id = :uid LIMIT 1");
    $stmt->execute(['uid' => $userId]);
    $acc = $stmt->fetch();

    if (!$acc && $userId === 1) {
        $stmtFallback = $pdo->query("SELECT * FROM accounts WHERE id = 1 LIMIT 1");
        $acc = $stmtFallback->fetch();
    }

    if (!$acc) {
        $initBalance = (float)(getenv('INITIAL_BALANCE') ?: 100000.00);
        $curr = getenv('CURRENCY_CODE') ?: 'INR';
        $ins = $pdo->prepare("INSERT INTO accounts (user_id, balance, initial_balance, currency, created_at, updated_at) VALUES (:uid, :b, :ib, :c, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $ins->execute(['uid' => $userId, 'b' => $initBalance, 'ib' => $initBalance, 'c' => $curr]);
        return [
            'id'              => (int)$pdo->lastInsertId(),
            'user_id'         => $userId,
            'balance'         => $initBalance,
            'initial_balance' => $initBalance,
            'currency'        => $curr
        ];
    }

    return [
        'id'              => (int)$acc['id'],
        'user_id'         => (int)($acc['user_id'] ?? $userId),
        'balance'         => (float)$acc['balance'],
        'initial_balance' => (float)$acc['initial_balance'],
        'currency'        => (string)$acc['currency']
    ];
}

/**
 * Get Open Stock Positions with live prices and unrealised P&L
 */
function get_open_positions(?int $userId = null): array {
    if ($userId === null) {
        $userId = function_exists('get_current_user_id') ? get_current_user_id() : 1;
    }

    $pdo = get_db_connection();
    $stmt = $pdo->prepare("SELECT * FROM positions WHERE user_id = :uid ORDER BY symbol ASC");
    $stmt->execute(['uid' => $userId]);
    $positions = $stmt->fetchAll();

    if (empty($positions)) {
        return [];
    }

    // Collect symbols for batch price retrieval
    $symbols = array_column($positions, 'symbol');
    $quotes = get_batch_stock_quotes($symbols);

    $results = [];
    foreach ($positions as $pos) {
        $sym = $pos['symbol'];
        $qty = (int)$pos['quantity'];
        $avgBuy = (float)$pos['average_buy_price'];
        $investedCost = round($qty * $avgBuy, 2);

        $currentPrice = $avgBuy; // fallback
        $quoteSuccess = false;
        $companyName = $pos['company_name'] ?: $sym;

        $origCurrentPrice = null;
        $liveFxRate = (float)($pos['exchange_rate'] ?? 1.0);
        if (isset($quotes[$sym]) && !empty($quotes[$sym]['success']) && (float)$quotes[$sym]['price'] > 0) {
            $currentPrice = (float)$quotes[$sym]['price'];
            $quoteSuccess = true;
            if (!empty($quotes[$sym]['name'])) {
                $companyName = $quotes[$sym]['name'];
            }
            if (isset($quotes[$sym]['original_price'])) {
                $origCurrentPrice = (float)$quotes[$sym]['original_price'];
            }
            if (isset($quotes[$sym]['exchange_rate'])) {
                $liveFxRate = (float)$quotes[$sym]['exchange_rate'];
            }
        }

        $marketValue = round($qty * $currentPrice, 2);
        $unrealisedPnl = round($marketValue - $investedCost, 2);
        $unrealisedPnlPercent = $investedCost > 0 ? round(($unrealisedPnl / $investedCost) * 100, 2) : 0.0;

        $results[] = [
            'id'                         => (int)$pos['id'],
            'symbol'                     => $sym,
            'company_name'               => $companyName,
            'quantity'                   => $qty,
            'average_buy_price'          => $avgBuy,
            'current_price'              => $currentPrice,
            'invested_cost'              => $investedCost,
            'market_value'               => $marketValue,
            'unrealised_pnl'             => $unrealisedPnl,
            'unrealised_pnl_percent'     => $unrealisedPnlPercent,
            'stop_loss_price'            => $pos['stop_loss_price'] !== null ? (float)$pos['stop_loss_price'] : null,
            'stop_loss_percent'          => $pos['stop_loss_percent'] !== null ? (float)$pos['stop_loss_percent'] : null,
            'currency'                   => 'INR',
            'original_currency'          => $pos['original_currency'] ?? ($pos['currency'] ?: 'INR'),
            'original_average_buy_price' => isset($pos['original_average_buy_price']) && $pos['original_average_buy_price'] !== null ? (float)$pos['original_average_buy_price'] : null,
            'original_current_price'     => $origCurrentPrice,
            'exchange_rate'              => $liveFxRate,
            'quote_success'              => $quoteSuccess,
            'updated_at'                 => $pos['updated_at']
        ];
    }

    return $results;
}

/**
 * Get Comprehensive Portfolio Summary Metrics
 */
function get_portfolio_summary(?int $userId = null): array {
    if ($userId === null) {
        $userId = function_exists('get_current_user_id') ? get_current_user_id() : 1;
    }

    $account = get_account_balance($userId);
    $positions = get_open_positions($userId);

    $availableCash = $account['balance'];
    $initialBalance = $account['initial_balance'];
    $currency = $account['currency'];

    $portfolioValue = 0.0;
    $totalInvested = 0.0;
    $totalUnrealisedPnl = 0.0;

    foreach ($positions as $pos) {
        $portfolioValue += $pos['market_value'];
        $totalInvested += $pos['invested_cost'];
        $totalUnrealisedPnl += $pos['unrealised_pnl'];
    }

    // Get total realised P&L from trades for this user
    $pdo = get_db_connection();
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(realised_pnl), 0) AS total_realised FROM trades WHERE user_id = :uid AND trade_type = 'SELL'");
    $stmt->execute(['uid' => $userId]);
    $realisedRow = $stmt->fetch();
    $totalRealisedPnl = (float)($realisedRow['total_realised'] ?? 0.0);

    $totalAccountValue = round($availableCash + $portfolioValue, 2);
    $overallPnl = round($totalRealisedPnl + $totalUnrealisedPnl, 2);
    $overallPnlPercent = $initialBalance > 0 ? round(($overallPnl / $initialBalance) * 100, 2) : 0.0;

    return [
        'initial_balance'      => $initialBalance,
        'available_cash'       => $availableCash,
        'portfolio_value'      => round($portfolioValue, 2),
        'total_invested'       => round($totalInvested, 2),
        'total_unrealised_pnl' => round($totalUnrealisedPnl, 2),
        'total_realised_pnl'   => round($totalRealisedPnl, 2),
        'overall_pnl'          => $overallPnl,
        'overall_pnl_percent'  => $overallPnlPercent,
        'total_account_value'  => $totalAccountValue,
        'currency'             => $currency,
        'open_positions_count' => count($positions)
    ];
}

/**
 * Execute Virtual Stock Purchase
 * Atomic transaction: balance deduction + position update/insert + trade record
 */
function execute_buy_stock(
    string $symbol,
    int $quantity,
    ?float $customStopLossPrice = null,
    ?float $customStopLossPercent = null,
    bool $forceMock = false,
    ?int $userId = null
): array {
    if ($userId === null) {
        $userId = function_exists('get_current_user_id') ? get_current_user_id() : 1;
    }

    $symbol = trim(strtoupper($symbol));
    if ($symbol === '') {
        return ['success' => false, 'error' => 'Please enter a valid stock symbol.'];
    }

    if ($quantity <= 0) {
        return ['success' => false, 'error' => 'Number of shares must be greater than zero.'];
    }

    // 1. Fetch current price
    $quote = get_stock_quote($symbol, $forceMock);
    if (!$quote['success'] || empty($quote['price']) || (float)$quote['price'] <= 0) {
        return [
            'success' => false,
            'error'   => !empty($quote['error']) ? $quote['error'] : 'Market price for ' . $symbol . ' is currently unavailable.'
        ];
    }

    $executionPrice = round((float)$quote['price'], 2);
    $companyName = !empty($quote['name']) ? $quote['name'] : $symbol;
    $currency = 'INR';
    $origCurrency = strtoupper((string)($quote['original_currency'] ?? 'INR'));
    $origPrice = round((float)($quote['original_price'] ?? $executionPrice), 2);
    $fxRate = (float)($quote['exchange_rate'] ?? 1.0);
    if ($fxRate <= 0) {
        $fxRate = 1.0;
    }
    $totalCost = round($quantity * $executionPrice, 2);

    // Calculate Stop-Loss Price if configured
    $stopLossPrice = null;
    $stopLossPercent = null;

    if ($customStopLossPrice !== null && $customStopLossPrice > 0) {
        $stopLossPrice = round($customStopLossPrice, 2);
        if ($stopLossPrice >= $executionPrice) {
            return [
                'success' => false,
                'error'   => 'Stop-loss price must be lower than the current purchase price (' . format_money($executionPrice, $currency) . ').'
            ];
        }
        $stopLossPercent = round((($executionPrice - $stopLossPrice) / $executionPrice) * 100, 2);
    } elseif ($customStopLossPercent !== null && $customStopLossPercent > 0) {
        if ($customStopLossPercent >= 100) {
            return ['success' => false, 'error' => 'Stop-loss percentage must be less than 100%.'];
        }
        $stopLossPercent = round($customStopLossPercent, 2);
        $stopLossPrice = round($executionPrice * (1 - ($stopLossPercent / 100)), 2);
    }

    // 2. Perform Atomic Database Transaction
    $pdo = get_db_connection();
    ensure_currency_schema($pdo);
    $pdo->beginTransaction();

    try {
        $lockClause = get_for_update_clause();

        // Lock user account record for update
        $stmt = $pdo->prepare("SELECT id, balance FROM accounts WHERE user_id = :uid{$lockClause}");
        $stmt->execute(['uid' => $userId]);
        $account = $stmt->fetch();

        if (!$account && $userId === 1) {
            $stmt = $pdo->prepare("SELECT id, balance FROM accounts WHERE id = 1{$lockClause}");
            $stmt->execute();
            $account = $stmt->fetch();
        }

        if (!$account) {
            throw new RuntimeException("Virtual account not found for user.");
        }

        $currentBalance = (float)$account['balance'];
        if ($currentBalance < $totalCost) {
            $pdo->rollBack();
            return [
                'success' => false,
                'error'   => sprintf(
                    'Purchase rejected: Insufficient virtual cash. Required: %s, Available: %s',
                    format_money($totalCost, $currency),
                    format_money($currentBalance, $currency)
                )
            ];
        }

        // Deduct cost
        $newBalance = round($currentBalance - $totalCost, 2);
        $updAcc = $pdo->prepare("UPDATE accounts SET balance = :balance, updated_at = CURRENT_TIMESTAMP WHERE id = :aid");
        $updAcc->execute(['balance' => $newBalance, 'aid' => $account['id']]);

        // Check existing position for this user
        $posStmt = $pdo->prepare("SELECT * FROM positions WHERE user_id = :uid AND symbol = :symbol{$lockClause}");
        $posStmt->execute(['uid' => $userId, 'symbol' => $symbol]);
        $existingPos = $posStmt->fetch();

        if ($existingPos) {
            $oldQty = (int)$existingPos['quantity'];
            $oldAvg = (float)$existingPos['average_buy_price'];
            $newQty = $oldQty + $quantity;
            $newAvgPrice = round((($oldQty * $oldAvg) + ($quantity * $executionPrice)) / $newQty, 2);

            $oldOrigAvg = isset($existingPos['original_average_buy_price']) && $existingPos['original_average_buy_price'] !== null
                ? (float)$existingPos['original_average_buy_price']
                : $oldAvg;
            $newOrigAvg = round((($oldQty * $oldOrigAvg) + ($quantity * $origPrice)) / $newQty, 2);

            // Keep stop loss if already set, or update if specified in new order
            $finalSlPrice = $stopLossPrice !== null ? $stopLossPrice : $existingPos['stop_loss_price'];
            $finalSlPct = $stopLossPercent !== null ? $stopLossPercent : $existingPos['stop_loss_percent'];

            $updPos = $pdo->prepare("UPDATE positions
                SET quantity = :qty,
                    average_buy_price = :avg_price,
                    stop_loss_price = :sl_price,
                    stop_loss_percent = :sl_pct,
                    company_name = :cname,
                    currency = 'INR',
                    original_currency = :orig_curr,
                    original_average_buy_price = :orig_avg,
                    exchange_rate = :fx_rate,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = :id");
            $updPos->execute([
                'qty'       => $newQty,
                'avg_price' => $newAvgPrice,
                'sl_price'  => $finalSlPrice,
                'sl_pct'    => $finalSlPct,
                'cname'     => $companyName,
                'orig_curr' => $origCurrency,
                'orig_avg'  => $newOrigAvg,
                'fx_rate'   => $fxRate,
                'id'        => $existingPos['id']
            ]);
        } else {
            $insPos = $pdo->prepare("INSERT INTO positions
                (user_id, symbol, company_name, quantity, average_buy_price, stop_loss_price, stop_loss_percent, currency, original_currency, original_average_buy_price, exchange_rate, created_at, updated_at)
                VALUES (:uid, :symbol, :cname, :qty, :avg_price, :sl_price, :sl_pct, :currency, :orig_curr, :orig_avg, :fx_rate, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $insPos->execute([
                'uid'       => $userId,
                'symbol'    => $symbol,
                'cname'     => $companyName,
                'qty'       => $quantity,
                'avg_price' => $executionPrice,
                'sl_price'  => $stopLossPrice,
                'sl_pct'    => $stopLossPercent,
                'currency'  => 'INR',
                'orig_curr' => $origCurrency,
                'orig_avg'  => $origPrice,
                'fx_rate'   => $fxRate
            ]);
        }

        $tradeNote = ($origCurrency !== 'INR')
            ? sprintf(
                'Simulated BUY | Orig: %s%s %s @ ₹%s/%s = ₹%s',
                get_currency_display_symbol($origCurrency),
                number_format($origPrice, 2),
                $origCurrency,
                number_format($fxRate, 4),
                $origCurrency,
                number_format($executionPrice, 2)
            )
            : 'Simulated paper trade buy order';

        // Record in trades table with full multi-currency audit trail
        $insTrade = $pdo->prepare("INSERT INTO trades
            (user_id, symbol, company_name, trade_type, quantity, price, total_amount, realised_pnl, reason, notes, currency, original_currency, original_price, exchange_rate, converted_price, created_at)
            VALUES (:uid, :symbol, :cname, 'BUY', :qty, :price, :total, 0.00, 'MANUAL_BUY', :notes, :currency, :orig_curr, :orig_price, :fx_rate, :conv_price, CURRENT_TIMESTAMP)");
        $insTrade->execute([
            'uid'        => $userId,
            'symbol'     => $symbol,
            'cname'      => $companyName,
            'qty'        => $quantity,
            'price'      => $executionPrice,
            'total'      => $totalCost,
            'notes'      => $tradeNote,
            'currency'   => 'INR',
            'orig_curr'  => $origCurrency,
            'orig_price' => $origPrice,
            'fx_rate'    => $fxRate,
            'conv_price' => $executionPrice
        ]);

        $pdo->commit();

        if ($stopLossPrice !== null) {
            if (!function_exists('perf_log_stock_activity') && file_exists(__DIR__ . '/performance_engine.php')) {
                require_once __DIR__ . '/performance_engine.php';
            }
            if (function_exists('perf_log_stock_activity')) {
                perf_log_stock_activity((int)$userId, $symbol, $existingPos && !empty($existingPos['stop_loss_price']) ? 'STOP_LOSS_MODIFIED' : 'STOP_LOSS_CREATED', [
                    'quantity'          => $existingPos ? ($existingPos['quantity'] + $quantity) : $quantity,
                    'stop_loss_price'   => $stopLossPrice,
                    'stop_loss_percent' => $stopLossPercent,
                    'details'           => "Stop-loss set at " . format_money($stopLossPrice, 'INR') . " ({$stopLossPercent}% below entry) during purchase."
                ]);
            }
        }

        $origSummaryMsg = ($origCurrency !== 'INR')
            ? sprintf(' (Original: %s%s %s @ ₹%s)', get_currency_display_symbol($origCurrency), number_format($origPrice, 2), $origCurrency, number_format($fxRate, 2))
            : '';

        return [
            'success'           => true,
            'symbol'            => $symbol,
            'company_name'      => $companyName,
            'quantity'          => $quantity,
            'price'             => $executionPrice,
            'original_price'    => $origPrice,
            'original_currency' => $origCurrency,
            'exchange_rate'     => $fxRate,
            'total_cost'        => $totalCost,
            'remaining_cash'    => $newBalance,
            'stop_loss_price'   => $stopLossPrice,
            'currency'          => 'INR',
            'message'           => "Successfully purchased {$quantity} shares of {$symbol} at " . format_money($executionPrice, 'INR') . $origSummaryMsg
        ];

    } catch (Throwable $e) {
        $pdo->rollBack();
        return [
            'success' => false,
            'error'   => 'Transaction failed: ' . $e->getMessage()
        ];
    }
}

/**
 * Execute Virtual Stock Sale
 * Atomic transaction: balance addition + position deduction/removal + trade record with realised P&L
 */
function execute_sell_stock(
    string $symbol,
    int $quantity,
    string $reason = 'MANUAL_SELL',
    ?float $overridePrice = null,
    bool $forceMock = false,
    ?int $userId = null,
    ?array $fxMeta = null
): array {
    if ($userId === null) {
        $userId = function_exists('get_current_user_id') ? get_current_user_id() : 1;
    }

    $symbol = trim(strtoupper($symbol));
    if ($symbol === '') {
        return ['success' => false, 'error' => 'Please enter a valid stock symbol.'];
    }

    if ($quantity <= 0) {
        return ['success' => false, 'error' => 'Number of shares to sell must be greater than zero.'];
    }

    // 1. Fetch current price (unless override provided e.g. from automated monitor tick)
    $executionPrice = null;
    $currency = 'INR';
    $companyName = $symbol;
    $origCurrency = 'INR';
    $origPrice = null;
    $fxRate = 1.0;

    if ($overridePrice !== null && $overridePrice > 0) {
        $executionPrice = round($overridePrice, 2);
        if (is_array($fxMeta)) {
            $origCurrency = strtoupper((string)($fxMeta['original_currency'] ?? 'INR'));
            $origPrice = isset($fxMeta['original_price']) ? round((float)$fxMeta['original_price'], 2) : $executionPrice;
            $fxRate = (float)($fxMeta['exchange_rate'] ?? 1.0);
        } else {
            $origPrice = $executionPrice;
        }
    } else {
        $quote = get_stock_quote($symbol, $forceMock);
        if (!$quote['success'] || empty($quote['price']) || (float)$quote['price'] <= 0) {
            return [
                'success' => false,
                'error'   => !empty($quote['error']) ? $quote['error'] : 'Simulated sale rejected: Latest market price is unavailable or stale.'
            ];
        }
        $executionPrice = round((float)$quote['price'], 2);
        $currency = 'INR';
        $companyName = $quote['name'] ?? $symbol;
        $origCurrency = strtoupper((string)($quote['original_currency'] ?? 'INR'));
        $origPrice = round((float)($quote['original_price'] ?? $executionPrice), 2);
        $fxRate = (float)($quote['exchange_rate'] ?? 1.0);
    }
    if ($fxRate <= 0) {
        $fxRate = 1.0;
    }

    // 2. Perform Atomic Database Transaction
    $pdo = get_db_connection();
    ensure_currency_schema($pdo);
    $pdo->beginTransaction();

    try {
        $lockClause = get_for_update_clause();

        // Lock position record for update for this user
        $stmt = $pdo->prepare("SELECT * FROM positions WHERE user_id = :uid AND symbol = :symbol{$lockClause}");
        $stmt->execute(['uid' => $userId, 'symbol' => $symbol]);
        $position = $stmt->fetch();

        if (!$position) {
            $pdo->rollBack();
            return [
                'success' => false,
                'error'   => "Sale rejected: You do not own any shares of {$symbol}."
            ];
        }

        $heldQty = (int)$position['quantity'];
        if ($quantity > $heldQty) {
            $pdo->rollBack();
            return [
                'success' => false,
                'error'   => "Sale rejected: Cannot sell {$quantity} shares. You only own {$heldQty} shares."
            ];
        }

        $avgBuyPrice = (float)$position['average_buy_price'];
        $currency = 'INR';
        $companyName = $position['company_name'] ?: $companyName;
        if ($origCurrency === 'INR' && !empty($position['original_currency']) && $position['original_currency'] !== 'INR' && $overridePrice !== null) {
            $origCurrency = (string)$position['original_currency'];
        }

        // Calculate Proceeds and Realised P&L
        $saleProceeds = round($quantity * $executionPrice, 2);
        $costBasis = round($quantity * $avgBuyPrice, 2);
        $realisedPnl = round($saleProceeds - $costBasis, 2);

        // Update virtual cash balance
        $accStmt = $pdo->prepare("SELECT id, balance FROM accounts WHERE user_id = :uid{$lockClause}");
        $accStmt->execute(['uid' => $userId]);
        $account = $accStmt->fetch();

        if (!$account && $userId === 1) {
            $accStmt = $pdo->prepare("SELECT id, balance FROM accounts WHERE id = 1{$lockClause}");
            $accStmt->execute();
            $account = $accStmt->fetch();
        }

        $newBalance = round((float)$account['balance'] + $saleProceeds, 2);

        $updAcc = $pdo->prepare("UPDATE accounts SET balance = :balance, updated_at = CURRENT_TIMESTAMP WHERE id = :aid");
        $updAcc->execute(['balance' => $newBalance, 'aid' => $account['id']]);

        // Update or delete position
        if ($quantity === $heldQty) {
            $delPos = $pdo->prepare("DELETE FROM positions WHERE id = :id");
            $delPos->execute(['id' => $position['id']]);
        } else {
            $remainingQty = $heldQty - $quantity;
            $updPos = $pdo->prepare("UPDATE positions SET quantity = :qty, updated_at = CURRENT_TIMESTAMP WHERE id = :id");
            $updPos->execute(['qty' => $remainingQty, 'id' => $position['id']]);
        }

        $sellNote = ($reason === 'STOP_LOSS_TRIGGERED')
            ? "Simulated stop-loss automatically executed at ₹" . number_format($executionPrice, 2)
            : "Simulated paper trade manual sell order";
        if ($origCurrency !== 'INR' && $origPrice !== null) {
            $sellNote .= sprintf(
                ' | Orig: %s%s %s @ ₹%s/%s = ₹%s',
                get_currency_display_symbol($origCurrency),
                number_format($origPrice, 2),
                $origCurrency,
                number_format($fxRate, 4),
                $origCurrency,
                number_format($executionPrice, 2)
            );
        }

        // Record in trades table with full multi-currency audit trail
        $insTrade = $pdo->prepare("INSERT INTO trades
            (user_id, symbol, company_name, trade_type, quantity, price, total_amount, realised_pnl, reason, notes, currency, original_currency, original_price, exchange_rate, converted_price, created_at)
            VALUES (:uid, :symbol, :cname, 'SELL', :qty, :price, :total, :pnl, :reason, :notes, :currency, :orig_curr, :orig_price, :fx_rate, :conv_price, CURRENT_TIMESTAMP)");
        $insTrade->execute([
            'uid'        => $userId,
            'symbol'     => $symbol,
            'cname'      => $companyName,
            'qty'        => $quantity,
            'price'      => $executionPrice,
            'total'      => $saleProceeds,
            'pnl'        => $realisedPnl,
            'reason'     => $reason,
            'notes'      => $sellNote,
            'currency'   => 'INR',
            'orig_curr'  => $origCurrency,
            'orig_price' => $origPrice ?? $executionPrice,
            'fx_rate'    => $fxRate,
            'conv_price' => $executionPrice
        ]);

        $pdo->commit();

        $origSummaryMsg = ($origCurrency !== 'INR' && $origPrice !== null)
            ? sprintf(' (Original: %s%s %s @ ₹%s)', get_currency_display_symbol($origCurrency), number_format($origPrice, 2), $origCurrency, number_format($fxRate, 2))
            : '';

        return [
            'success'           => true,
            'symbol'            => $symbol,
            'quantity'          => $quantity,
            'price'             => $executionPrice,
            'original_price'    => $origPrice ?? $executionPrice,
            'original_currency' => $origCurrency,
            'exchange_rate'     => $fxRate,
            'proceeds'          => $saleProceeds,
            'realised_pnl'      => $realisedPnl,
            'new_balance'       => $newBalance,
            'reason'            => $reason,
            'currency'          => 'INR',
            'message'           => sprintf(
                'Successfully sold %d shares of %s at %s%s. Realised P&L: %s',
                $quantity,
                $symbol,
                format_money($executionPrice, 'INR'),
                $origSummaryMsg,
                format_money($realisedPnl, 'INR')
            )
        ];

    } catch (Throwable $e) {
        $pdo->rollBack();
        return [
            'success' => false,
            'error'   => 'Sale transaction failed: ' . $e->getMessage()
        ];
    }
}

/**
 * Update Stop-Loss Configuration for an Open Position
 */
function update_position_stop_loss(
    int $positionId,
    ?float $stopLossPrice = null,
    ?float $stopLossPercent = null,
    ?int $userId = null
): array {
    if ($userId === null) {
        $userId = function_exists('get_current_user_id') ? get_current_user_id() : 1;
    }
    $pdo = get_db_connection();

    $stmt = $pdo->prepare("SELECT * FROM positions WHERE id = :id AND user_id = :uid");
    $stmt->execute(['id' => $positionId, 'uid' => $userId]);
    $pos = $stmt->fetch();

    if (!$pos) {
        return ['success' => false, 'error' => 'Position not found or unauthorized.'];
    }

    $avgPrice = (float)$pos['average_buy_price'];

    if ($stopLossPercent !== null && $stopLossPercent > 0) {
        if ($stopLossPercent >= 100) {
            return ['success' => false, 'error' => 'Stop-loss percentage must be less than 100%.'];
        }
        $stopLossPrice = round($avgPrice * (1 - ($stopLossPercent / 100)), 2);
    } elseif ($stopLossPrice !== null && $stopLossPrice > 0) {
        $stopLossPercent = round((($avgPrice - $stopLossPrice) / $avgPrice) * 100, 2);
    } else {
        // Clear stop loss
        $stopLossPrice = null;
        $stopLossPercent = null;
    }

    $upd = $pdo->prepare("UPDATE positions
        SET stop_loss_price = :sl_price,
            stop_loss_percent = :sl_pct,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :id");
    $upd->execute([
        'sl_price' => $stopLossPrice,
        'sl_pct'   => $stopLossPercent,
        'id'       => $positionId
    ]);

    if (!function_exists('perf_log_stock_activity') && file_exists(__DIR__ . '/performance_engine.php')) {
        require_once __DIR__ . '/performance_engine.php';
    }
    if (function_exists('perf_log_stock_activity')) {
        $hadSl = ($pos['stop_loss_price'] !== null && (float)$pos['stop_loss_price'] > 0);
        if ($stopLossPrice === null) {
            $slEvent = 'STOP_LOSS_REMOVED';
            $slDetails = 'Stop-loss protection removed from open position.';
        } else {
            $slEvent = $hadSl ? 'STOP_LOSS_MODIFIED' : 'STOP_LOSS_CREATED';
            $slDetails = ($hadSl ? 'Stop-loss modified to ' : 'Stop-loss created at ') . format_money($stopLossPrice, 'INR') . " ({$stopLossPercent}% below average purchase price).";
        }
        perf_log_stock_activity((int)$userId, (string)$pos['symbol'], $slEvent, [
            'quantity'          => (int)$pos['quantity'],
            'stop_loss_price'   => $stopLossPrice,
            'stop_loss_percent' => $stopLossPercent,
            'details'           => $slDetails
        ]);
    }

    return [
        'success'           => true,
        'stop_loss_price'   => $stopLossPrice,
        'stop_loss_percent' => $stopLossPercent,
        'message'           => $stopLossPrice !== null
            ? "Stop-loss updated to " . format_money($stopLossPrice, $pos['currency']) . " ({$stopLossPercent}% below average purchase price)"
            : "Stop-loss removed for {$pos['symbol']}."
    ];
}

/**
 * Evaluate Stop-Loss conditions across all active positions
 * Prevents duplicate execution by checking active row existence under transaction lock
 */
function evaluate_stop_losses(array $customQuotes = [], bool $forceMock = false): array {
    $pdo = get_db_connection();

    // Find all positions with an active stop-loss set
    $stmt = $pdo->query("SELECT * FROM positions WHERE stop_loss_price IS NOT NULL AND stop_loss_price > 0");
    $positions = $stmt->fetchAll();

    if (empty($positions)) {
        return [
            'checked_count'   => 0,
            'triggered_count' => 0,
            'triggered'       => [],
            'message'         => 'No positions with configured stop-losses.'
        ];
    }

    // Collect symbols
    $symbols = array_column($positions, 'symbol');
    if (!empty($customQuotes)) {
        $quotes = [];
        foreach ($customQuotes as $symKey => $q) {
            if (is_array($q) && !empty($q['success']) && !empty($q['currency']) && strtoupper((string)$q['currency']) !== 'INR' && empty($q['converted_to_inr'])) {
                $quotes[$symKey] = convert_quote_to_inr($q);
            } else {
                $quotes[$symKey] = $q;
            }
        }
    } else {
        $quotes = get_batch_stock_quotes($symbols, $forceMock);
    }

    $triggered = [];

    foreach ($positions as $pos) {
        $sym = $pos['symbol'];
        $slPrice = (float)$pos['stop_loss_price'];
        $heldQty = (int)$pos['quantity'];

        if (!isset($quotes[$sym]) || empty($quotes[$sym]['success']) || (float)$quotes[$sym]['price'] <= 0) {
            // "Do not execute a simulated sale using an invalid, missing, or stale price."
            continue;
        }

        $currentPrice = (float)$quotes[$sym]['price'];

        // Trigger condition: Market price reached or fallen below stop-loss price
        if ($currentPrice <= $slPrice) {
            // Execute automated sale for THIS specific position's owner
            $posUserId = (int)($pos['user_id'] ?? 1);
            $fxMeta = [
                'original_currency' => $quotes[$sym]['original_currency'] ?? ($pos['original_currency'] ?? 'INR'),
                'original_price'    => $quotes[$sym]['original_price'] ?? $currentPrice,
                'exchange_rate'     => $quotes[$sym]['exchange_rate'] ?? 1.0
            ];
            $sellResult = execute_sell_stock(
                $sym,
                $heldQty,
                'STOP_LOSS_TRIGGERED',
                $currentPrice,
                $forceMock,
                $posUserId,
                $fxMeta
            );

            if ($sellResult['success']) {
                if (!function_exists('perf_log_stock_activity') && file_exists(__DIR__ . '/performance_engine.php')) {
                    require_once __DIR__ . '/performance_engine.php';
                }
                if (function_exists('perf_log_stock_activity')) {
                    perf_log_stock_activity($posUserId, $sym, 'STOP_LOSS_TRIGGERED', [
                        'quantity'        => $heldQty,
                        'price'           => $currentPrice,
                        'stop_loss_price' => $slPrice,
                        'details'         => "Stop-loss triggered automatically when market price ₹" . number_format($currentPrice, 2) . " reached threshold ₹" . number_format($slPrice, 2) . "."
                    ]);
                }
                $triggered[] = [
                    'symbol'          => $sym,
                    'quantity'        => $heldQty,
                    'stop_loss_price' => $slPrice,
                    'executed_price'  => $currentPrice,
                    'realised_pnl'    => $sellResult['realised_pnl'],
                    'currency'        => 'INR',
                    'message'         => "Stop-loss triggered! {$heldQty} shares sold at ₹" . number_format($currentPrice, 2) . " (Stop-loss threshold: ₹" . number_format($slPrice, 2) . ")"
                ];
            }
        }
    }

    return [
        'checked_count'   => count($positions),
        'triggered_count' => count($triggered),
        'triggered'       => $triggered,
        'message'         => count($triggered) > 0
            ? count($triggered) . ' stop-loss position(s) triggered and executed.'
            : 'All positions evaluated; no stop-loss thresholds crossed.'
    ];
}

/**
 * Get Recent Trades History
 */
function get_recent_trades(int $limit = 50, ?int $userId = null): array {
    if ($userId === null) {
        $userId = function_exists('get_current_user_id') ? get_current_user_id() : 1;
    }
    $pdo = get_db_connection();
    $stmt = $pdo->prepare("SELECT * FROM trades WHERE user_id = :uid ORDER BY created_at DESC LIMIT :limit");
    $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * Update monitor heartbeat state in database and local file
 */
function update_monitor_heartbeat(bool $isRunning, string $message = '', ?array $checkedSymbols = null): void {
    $now = date('Y-m-d H:i:s');
    $data = [
        'is_running'     => $isRunning,
        'last_heartbeat' => $now,
        'symbols'        => $checkedSymbols ?: [],
        'message'        => $message
    ];

    // Write local json heartbeat for zero-dependency file-based checking
    $heartbeatFile = dirname(__DIR__) . '/monitor_heartbeat.json';
    @file_put_contents($heartbeatFile, json_encode($data, JSON_PRETTY_PRINT));

    // Also persist in database
    try {
        $pdo = get_db_connection();
        $symbolsStr = $checkedSymbols ? implode(',', $checkedSymbols) : null;
        $stmt = $pdo->prepare("UPDATE monitor_status
            SET is_running = :running,
                last_heartbeat = CURRENT_TIMESTAMP,
                last_check_symbols = :symbols,
                message = :msg,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = 1");
        $stmt->bindValue(':running', $isRunning ? true : false, PDO::PARAM_BOOL);
        $stmt->bindValue(':symbols', $symbolsStr, $symbolsStr === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':msg', $message, $message === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();
    } catch (Throwable $e) {
        // Silently tolerate if DB is temporarily unreachable
    }
}

/**
 * Check if the background stop-loss monitor is actively running
 * Heartbeat considered active if updated within the last 60 seconds
 */
function get_monitor_status(): array {
    $heartbeatFile = dirname(__DIR__) . '/monitor_heartbeat.json';
    $data = null;

    if (file_exists($heartbeatFile)) {
        $raw = @file_get_contents($heartbeatFile);
        $data = json_decode((string)$raw, true);
    }

    if (!$data) {
        try {
            $pdo = get_db_connection();
            $stmt = $pdo->query("SELECT * FROM monitor_status WHERE id = 1");
            $row = $stmt->fetch();
            if ($row) {
                $data = [
                    'is_running'     => (bool)$row['is_running'],
                    'last_heartbeat' => $row['last_heartbeat'],
                    'symbols'        => $row['last_check_symbols'] ? explode(',', $row['last_check_symbols']) : [],
                    'message'        => $row['message']
                ];
            }
        } catch (Throwable $e) {
            // DB unreachable
        }
    }

    if (!$data || empty($data['last_heartbeat'])) {
        return [
            'is_active'      => false,
            'last_heartbeat' => null,
            'seconds_ago'    => null,
            'message'        => 'Stop-loss monitor has never run or is stopped.'
        ];
    }

    $lastTime = strtotime($data['last_heartbeat']);
    $diff = time() - $lastTime;
    $isActive = ($diff <= 65) && !empty($data['is_running']);

    return [
        'is_active'      => $isActive,
        'last_heartbeat' => $data['last_heartbeat'],
        'seconds_ago'    => max(0, $diff),
        'message'        => $isActive
            ? "Stop-loss monitor is ACTIVE (Last heartbeat: {$diff}s ago)"
            : "Stop-loss monitor is INACTIVE (Last heartbeat: {$diff}s ago)"
    ];
}

/**
 * Reset Simulation to Clean Initial State
 */
function reset_simulation(?int $userId = null): bool {
    if ($userId === null) {
        $userId = function_exists('get_current_user_id') ? get_current_user_id() : 1;
    }

    $pdo = get_db_connection();
    $pdo->beginTransaction();

    try {
        $initialBalance = (float)(getenv('INITIAL_BALANCE') ?: 100000.00);
        $currency = getenv('CURRENCY_CODE') ?: 'INR';

        $delTrades = $pdo->prepare("DELETE FROM trades WHERE user_id = :uid");
        $delTrades->execute(['uid' => $userId]);

        $delPos = $pdo->prepare("DELETE FROM positions WHERE user_id = :uid");
        $delPos->execute(['uid' => $userId]);

        if ($userId === 1) {
            $pdo->exec("DELETE FROM price_cache");
        }

        $upd = $pdo->prepare("UPDATE accounts SET balance = :b, initial_balance = :ib, currency = :c, updated_at = CURRENT_TIMESTAMP WHERE user_id = :uid OR (id = 1 AND :uid = 1)");
        $upd->execute(['b' => $initialBalance, 'ib' => $initialBalance, 'c' => $currency, 'uid' => $userId]);

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        $pdo->rollBack();
        return false;
    }
}

/**
 * ==========================================================================
 * STOCK ANALYSIS & ADVANCED PERFORMANCE HELPER FUNCTIONS
 * ==========================================================================
 */

/**
 * Ensure portfolio_snapshots table exists (idempotent, supports PostgreSQL & SQLite)
 */
function ensure_portfolio_snapshots_table(?PDO $pdo = null): void {
    if ($pdo === null) {
        $pdo = get_db_connection();
    }

    $driver = strtolower(get_db_config()['driver'] ?? 'pgsql');
    $isFallback = !empty($GLOBALS['DB_FALLBACK_ACTIVE']);
    $activeDriver = $isFallback ? 'sqlite' : $driver;

    try {
        if ($activeDriver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS portfolio_snapshots (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    snapshot_date DATE NOT NULL UNIQUE,
                    available_cash NUMERIC(15, 2) NOT NULL,
                    portfolio_value NUMERIC(15, 2) NOT NULL,
                    total_equity NUMERIC(15, 2) NOT NULL,
                    total_invested NUMERIC(15, 2) NOT NULL,
                    unrealised_pnl NUMERIC(15, 2) NOT NULL,
                    realised_pnl NUMERIC(15, 2) NOT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_snapshots_date ON portfolio_snapshots (snapshot_date ASC);
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS portfolio_snapshots (
                    id SERIAL PRIMARY KEY,
                    snapshot_date DATE NOT NULL UNIQUE,
                    available_cash NUMERIC(15, 2) NOT NULL,
                    portfolio_value NUMERIC(15, 2) NOT NULL,
                    total_equity NUMERIC(15, 2) NOT NULL,
                    total_invested NUMERIC(15, 2) NOT NULL,
                    unrealised_pnl NUMERIC(15, 2) NOT NULL,
                    realised_pnl NUMERIC(15, 2) NOT NULL,
                    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_snapshots_date ON portfolio_snapshots (snapshot_date ASC);
            ");
        }
    } catch (Throwable $e) {
        error_log('[Portfolio Snapshot Table Error] ' . $e->getMessage());
    }
}

/**
 * Record or update today's portfolio snapshot
 */
function record_daily_portfolio_snapshot(?int $userId = null): void {
    try {
        $pdo = get_db_connection();
        ensure_portfolio_snapshots_table($pdo);

        if ($userId === null) {
            $userId = get_current_user_id();
        }

        $summary = get_portfolio_summary($userId);
        $today = date('Y-m-d');

        $driver = strtolower(get_db_config()['driver'] ?? 'pgsql');
        $isFallback = !empty($GLOBALS['DB_FALLBACK_ACTIVE']);
        $activeDriver = $isFallback ? 'sqlite' : $driver;

        // Check if user_id column exists
        $hasUserId = false;
        try {
            $cols = $pdo->query("PRAGMA table_info(portfolio_snapshots)")->fetchAll(PDO::FETCH_COLUMN, 1);
            $hasUserId = in_array('user_id', $cols, true);
        } catch (Throwable $e) {
            $hasUserId = true; // PostgreSQL
        }

        if ($hasUserId) {
            $sql = "INSERT INTO portfolio_snapshots
                    (user_id, snapshot_date, available_cash, portfolio_value, total_equity, total_invested, unrealised_pnl, realised_pnl, created_at)
                    VALUES (:uid, :sdate, :cash, :pval, :equity, :invested, :unrealised, :realised, CURRENT_TIMESTAMP)
                    ON CONFLICT(user_id, snapshot_date) DO UPDATE SET
                        available_cash = EXCLUDED.available_cash,
                        portfolio_value = EXCLUDED.portfolio_value,
                        total_equity = EXCLUDED.total_equity,
                        total_invested = EXCLUDED.total_invested,
                        unrealised_pnl = EXCLUDED.unrealised_pnl,
                        realised_pnl = EXCLUDED.realised_pnl";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                'uid'        => $userId,
                'sdate'      => $today,
                'cash'       => $summary['available_cash'],
                'pval'       => $summary['portfolio_value'],
                'equity'     => $summary['total_account_value'],
                'invested'   => $summary['total_invested'],
                'unrealised' => $summary['total_unrealised_pnl'],
                'realised'   => $summary['total_realised_pnl']
            ]);
        } else {
            $sql = "INSERT INTO portfolio_snapshots
                    (snapshot_date, available_cash, portfolio_value, total_equity, total_invested, unrealised_pnl, realised_pnl, created_at)
                    VALUES (:sdate, :cash, :pval, :equity, :invested, :unrealised, :realised, CURRENT_TIMESTAMP)
                    ON CONFLICT(snapshot_date) DO UPDATE SET
                        available_cash = EXCLUDED.available_cash,
                        portfolio_value = EXCLUDED.portfolio_value,
                        total_equity = EXCLUDED.total_equity,
                        total_invested = EXCLUDED.total_invested,
                        unrealised_pnl = EXCLUDED.unrealised_pnl,
                        realised_pnl = EXCLUDED.realised_pnl";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                'sdate'      => $today,
                'cash'       => $summary['available_cash'],
                'pval'       => $summary['portfolio_value'],
                'equity'     => $summary['total_account_value'],
                'invested'   => $summary['total_invested'],
                'unrealised' => $summary['total_unrealised_pnl'],
                'realised'   => $summary['total_realised_pnl']
            ]);
        }
    } catch (Throwable $e) {
        error_log('[Record Snapshot Error] ' . $e->getMessage());
    }
}

/**
 * Get historical portfolio snapshots for equity-over-time chart
 */
function get_portfolio_snapshots(int $limit = 30, ?int $userId = null): array {
    if ($userId === null) {
        $userId = function_exists('get_current_user_id') ? get_current_user_id() : 1;
    }
    if ($userId <= 0) {
        return [];
    }
    try {
        $pdo = get_db_connection();
        ensure_portfolio_snapshots_table($pdo);

        $stmt = $pdo->prepare("SELECT * FROM portfolio_snapshots WHERE user_id = :uid ORDER BY snapshot_date ASC LIMIT :lim");
        $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        if (!empty($rows)) {
            return $rows;
        }

        // If no recorded snapshots exist yet, record today's snapshot and return it
        record_daily_portfolio_snapshot($userId);
        $stmt = $pdo->prepare("SELECT * FROM portfolio_snapshots WHERE user_id = :uid ORDER BY snapshot_date ASC");
        $stmt->execute(['uid' => $userId]);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Fetch historical stock price data, moving averages, RSI, and rule-based outlook
 */
function get_stock_history_and_indicators(string $symbol, string $period = '30d', bool $forceMock = false): array {
    $symbol = trim(strtoupper($symbol));
    if ($symbol === '') {
        return ['success' => false, 'error' => 'Stock symbol cannot be empty.'];
    }

    $validPeriods = ['7d', '30d', '90d', '1y'];
    $period = in_array(strtolower($period), $validPeriods, true) ? strtolower($period) : '30d';

    $isMockEnv = (strtolower((string)getenv('MOCK_DATA')) === 'true') || $forceMock;
    $pythonCmd = get_python_command();
    $scriptPath = dirname(__DIR__) . '/python/stock_data.py';

    if (!file_exists($scriptPath)) {
        return ['success' => false, 'error' => 'Stock data retrieval script missing.'];
    }

    $escapedSymbol = escapeshellarg($symbol);
    $mockFlag = $isMockEnv ? ' --mock' : '';
    $cmd = "{$pythonCmd} " . escapeshellarg($scriptPath) . " {$escapedSymbol} --history --period {$period}{$mockFlag}";

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w']
    ];

    $process = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($process)) {
        return ['success' => false, 'error' => 'Unable to launch Python process.'];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    proc_close($process);

    $data = json_decode((string)$stdout, true);
    if (is_array($data) && !empty($data['success'])) {
        $origCurrency = strtoupper(trim((string)($data['currency'] ?? '')));
        if ($origCurrency === '') {
            return [
                'success' => false,
                'symbol'  => $symbol,
                'error'   => "Unable to identify currency metadata for '{$symbol}'."
            ];
        }

        $fx = get_exchange_rate_to_inr($origCurrency);
        if (empty($fx['success']) || (float)($fx['rate'] ?? 0) <= 0) {
            return [
                'success' => false,
                'symbol'  => $symbol,
                'error'   => $fx['error'] ?? "Exchange rate unavailable for {$origCurrency} to INR."
            ];
        }

        $rate = (float)$fx['rate'];
        $origCurrentPrice = isset($data['current_price']) ? (float)$data['current_price'] : null;

        $data['original_currency'] = $origCurrency;
        $data['original_currency_symbol'] = $data['currency_symbol'] ?? get_currency_display_symbol($origCurrency);
        $data['original_current_price'] = $origCurrentPrice;
        $data['exchange_rate'] = $rate;
        $data['fx_source'] = $fx['source'] ?? 'exchange_rates';

        if ($origCurrentPrice !== null) {
            $data['current_price'] = round($origCurrentPrice * $rate, 2);
        }

        // Convert historical series points to INR
        if (!empty($data['history']) && is_array($data['history']) && $rate != 1.0) {
            foreach ($data['history'] as &$pt) {
                if (isset($pt['close']) && $pt['close'] !== null) {
                    $pt['close'] = round((float)$pt['close'] * $rate, 2);
                }
                if (isset($pt['sma20']) && $pt['sma20'] !== null) {
                    $pt['sma20'] = round((float)$pt['sma20'] * $rate, 2);
                }
                if (isset($pt['sma50']) && $pt['sma50'] !== null) {
                    $pt['sma50'] = round((float)$pt['sma50'] * $rate, 2);
                }
            }
            unset($pt);
        }

        // Convert price-level metrics to INR
        if (!empty($data['metrics']) && is_array($data['metrics']) && $rate != 1.0) {
            foreach (['latest_close', 'sma20', 'sma50', 'period_change'] as $mKey) {
                if (isset($data['metrics'][$mKey]) && $data['metrics'][$mKey] !== null) {
                    $data['metrics'][$mKey] = round((float)$data['metrics'][$mKey] * $rate, 2);
                }
            }

            // Regenerate INR-consistent explanation if sufficient data
            if (!empty($data['outlook']['has_sufficient_data']) && isset($data['metrics']['latest_close'], $data['metrics']['sma20'], $data['metrics']['sma50'])) {
                $lc = number_format((float)$data['metrics']['latest_close'], 2, '.', '');
                $s20 = number_format((float)$data['metrics']['sma20'], 2, '.', '');
                $s50 = number_format((float)$data['metrics']['sma50'], 2, '.', '');
                $sig = $data['outlook']['signal'] ?? 'MIXED';
                if ($sig === 'POSITIVE') {
                    $data['outlook']['explanation'] = "Positive technical trend: The latest closing price (₹{$lc}) is above both the 20-day moving average (₹{$s20}) and the 50-day moving average (₹{$s50}). Values converted from {$origCurrency} at ₹" . number_format($rate, 2) . "/{$origCurrency}.";
                } elseif ($sig === 'NEGATIVE') {
                    $data['outlook']['explanation'] = "Negative technical trend: The latest closing price (₹{$lc}) is below both the 20-day moving average (₹{$s20}) and the 50-day moving average (₹{$s50}). Values converted from {$origCurrency} at ₹" . number_format($rate, 2) . "/{$origCurrency}.";
                } else {
                    $above20 = (float)$data['metrics']['latest_close'] >= (float)$data['metrics']['sma20'] ? 'above' : 'below';
                    $above50 = (float)$data['metrics']['latest_close'] >= (float)$data['metrics']['sma50'] ? 'above' : 'below';
                    $data['outlook']['explanation'] = "Mixed trend: The closing price (₹{$lc}) is {$above20} the 20-day MA (₹{$s20}) and {$above50} the 50-day MA (₹{$s50}). Values converted from {$origCurrency} at ₹" . number_format($rate, 2) . "/{$origCurrency}.";
                }
            }
        }

        $data['currency'] = 'INR';
        $data['currency_symbol'] = '₹';
        $data['converted_to_inr'] = true;
        return $data;
    }

    $errMsg = !empty($data['error']) ? $data['error'] : (!empty($stderr) ? trim($stderr) : "Unable to retrieve history for {$symbol}.");
    return [
        'success' => false,
        'symbol'  => $symbol,
        'error'   => $errMsg
    ];
}

/**
 * Get Comprehensive Stock Analysis Data for all held and previously traded stocks
 */
function get_all_traded_and_held_stocks_analysis(array $dateFilter = [], ?int $userId = null): array {
    if ($userId === null) {
        $userId = function_exists('get_current_user_id') ? get_current_user_id() : 1;
    }
    if ($userId <= 0) {
        return [];
    }
    $pdo = get_db_connection();

    // 1. Fetch currently open positions for THIS user
    $positionsStmt = $pdo->prepare("SELECT * FROM positions WHERE user_id = :uid ORDER BY symbol ASC");
    $positionsStmt->execute(['uid' => $userId]);
    $positionsList = $positionsStmt->fetchAll();
    $openPositionsBySymbol = [];
    foreach ($positionsList as $p) {
        $openPositionsBySymbol[$p['symbol']] = $p;
    }

    // 2. Fetch trade history statistics per symbol with optional date filter for THIS user
    $tradeSql = "SELECT 
                    symbol,
                    MAX(company_name) as company_name,
                    MAX(currency) as currency,
                    COUNT(*) as total_trades,
                    SUM(CASE WHEN trade_type = 'BUY' THEN quantity ELSE 0 END) as total_shares_bought,
                    SUM(CASE WHEN trade_type = 'BUY' THEN total_amount ELSE 0 END) as total_amount_bought,
                    SUM(CASE WHEN trade_type = 'SELL' THEN quantity ELSE 0 END) as total_shares_sold,
                    SUM(CASE WHEN trade_type = 'SELL' THEN total_amount ELSE 0 END) as total_amount_sold,
                    SUM(CASE WHEN trade_type = 'SELL' THEN realised_pnl ELSE 0 END) as total_realised_pnl,
                    SUM(CASE WHEN trade_type = 'SELL' AND realised_pnl > 0 THEN 1 ELSE 0 END) as win_trades,
                    SUM(CASE WHEN trade_type = 'SELL' AND realised_pnl < 0 THEN 1 ELSE 0 END) as loss_trades,
                    MAX(created_at) as last_trade_time
                FROM trades WHERE user_id = :uid";

    $params = ['uid' => $userId];
    if (!empty($dateFilter['start'])) {
        $tradeSql .= " AND created_at >= :start_date";
        $params['start_date'] = $dateFilter['start'];
    }
    if (!empty($dateFilter['end'])) {
        $tradeSql .= " AND created_at <= :end_date";
        $params['end_date'] = $dateFilter['end'];
    }

    $tradeSql .= " GROUP BY symbol ORDER BY symbol ASC";
    $tradeStmt = $pdo->prepare($tradeSql);
    $tradeStmt->execute($params);
    $tradeStatsList = $tradeStmt->fetchAll();
    $tradeStatsBySymbol = [];
    foreach ($tradeStatsList as $t) {
        $tradeStatsBySymbol[$t['symbol']] = $t;
    }

    // 3. Union of all distinct symbols (Open Positions + Traded Stocks)
    $allSymbols = array_unique(array_merge(
        array_keys($openPositionsBySymbol),
        array_keys($tradeStatsBySymbol)
    ));
    sort($allSymbols);

    if (empty($allSymbols)) {
        return [];
    }

    // 4. Batch fetch latest quotes for live pricing
    $quotes = get_batch_stock_quotes($allSymbols);

    $analysisRows = [];

    foreach ($allSymbols as $sym) {
        $isOpen = isset($openPositionsBySymbol[$sym]);
        $pos = $isOpen ? $openPositionsBySymbol[$sym] : null;
        $tradeStats = $tradeStatsBySymbol[$sym] ?? null;

        $qtyHeld = $pos ? (int)$pos['quantity'] : 0;
        $avgBuyPrice = $pos ? (float)$pos['average_buy_price'] : 0.0;
        $currency = $pos['currency'] ?? ($tradeStats['currency'] ?? 'INR');

        // Company Name resolution
        $companyName = $sym;
        if ($pos && !empty($pos['company_name'])) {
            $companyName = $pos['company_name'];
        } elseif ($tradeStats && !empty($tradeStats['company_name'])) {
            $companyName = $tradeStats['company_name'];
        }

        // Live quote resolution
        $quote = $quotes[$sym] ?? null;
        $marketPrice = null;
        $priceChange30d = null;
        $quoteSuccess = false;
        $lastUpdated = null;

        if ($quote && !empty($quote['success']) && (float)($quote['price'] ?? 0) > 0) {
            $marketPrice = (float)$quote['price'];
            $quoteSuccess = true;
            $lastUpdated = $quote['timestamp'] ?? date('Y-m-d H:i:s');
            if (!empty($quote['name'])) {
                $companyName = $quote['name'];
            }
            if (isset($quote['change_percent'])) {
                $priceChange30d = (float)$quote['change_percent'];
            }
        } else {
            // Check cache (and refresh conversion if non-INR original price stored)
            $cached = get_cached_stock_price($sym);
            if ($cached) {
                $cOrigCurr = strtoupper((string)($cached['original_currency'] ?? $cached['currency'] ?? 'INR'));
                $cOrigPrice = isset($cached['original_price']) && $cached['original_price'] !== null
                    ? (float)$cached['original_price']
                    : (float)$cached['price'];
                $marketPrice = (float)$cached['price'];
                if ($cOrigCurr !== 'INR' && $cOrigPrice > 0) {
                    $fx = get_exchange_rate_to_inr($cOrigCurr);
                    if (!empty($fx['success']) && (float)($fx['rate'] ?? 0) > 0) {
                        $marketPrice = round($cOrigPrice * (float)$fx['rate'], 2);
                    }
                }
                $lastUpdated = $cached['last_updated'];
                $quoteSuccess = true;
            } elseif ($avgBuyPrice > 0) {
                $marketPrice = $avgBuyPrice;
            }
        }

        // Financial calculations for open position
        $costBasis = $qtyHeld > 0 ? round($qtyHeld * $avgBuyPrice, 2) : 0.0;
        $marketVal = ($qtyHeld > 0 && $marketPrice !== null) ? round($qtyHeld * $marketPrice, 2) : 0.0;
        $unrealisedPnl = $qtyHeld > 0 ? round($marketVal - $costBasis, 2) : 0.0;
        $unrealisedReturnPct = ($qtyHeld > 0 && $costBasis > 0) ? round(($unrealisedPnl / $costBasis) * 100, 2) : 0.0;

        // Realised P&L from completed trades
        $realisedPnl = $tradeStats ? round((float)$tradeStats['total_realised_pnl'], 2) : 0.0;
        $winningTrades = $tradeStats ? (int)$tradeStats['win_trades'] : 0;
        $losingTrades = $tradeStats ? (int)$tradeStats['loss_trades'] : 0;
        $completedTrades = $winningTrades + $losingTrades;
        $winRate = $completedTrades > 0 ? round(($winningTrades / $completedTrades) * 100, 1) : null;

        // Total combined P&L for this stock
        $combinedPnl = round($realisedPnl + $unrealisedPnl, 2);

        $analysisRows[] = [
            'symbol'                 => $sym,
            'company_name'           => $companyName,
            'is_open'                => $isOpen,
            'status'                 => $isOpen ? 'OPEN' : 'CLOSED',
            'quantity'               => $qtyHeld,
            'average_buy_price'      => $avgBuyPrice > 0 ? $avgBuyPrice : null,
            'latest_market_price'    => $marketPrice,
            'cost_basis'             => $costBasis,
            'market_value'           => $marketVal,
            'unrealised_pnl'         => $isOpen ? $unrealisedPnl : 0.0,
            'unrealised_return_pct'  => $isOpen ? $unrealisedReturnPct : null,
            'realised_pnl'           => $realisedPnl,
            'combined_pnl'           => $combinedPnl,
            'price_change_recent'    => $priceChange30d,
            'winning_trades'         => $winningTrades,
            'losing_trades'          => $losingTrades,
            'win_rate'               => $winRate,
            'total_trades'           => $tradeStats ? (int)$tradeStats['total_trades'] : 0,
            'last_trade_time'        => $tradeStats ? $tradeStats['last_trade_time'] : ($pos['created_at'] ?? null),
            'quote_success'          => $quoteSuccess,
            'last_updated'           => $lastUpdated,
            'currency'               => $currency,
            // Placeholders for on-demand technical metrics (populated asynchronously or upon stock selection)
            'sma20'                  => null,
            'sma50'                  => null,
            'rsi14'                  => null,
            'volatility'             => null,
            'outlook_signal'         => null
        ];
    }

    return $analysisRows;
}

/**
 * Get Comprehensive Stock Analysis Portfolio Summary with date filtering
 */
function get_portfolio_analysis_summary(array $dateFilter = [], ?int $userId = null): array {
    if ($userId === null) {
        $userId = function_exists('get_current_user_id') ? get_current_user_id() : 1;
    }
    $account = get_account_balance($userId);
    $positions = get_open_positions($userId);
    $currency = $account['currency'];

    $availableCash = (float)$account['balance'];
    $initialBalance = (float)$account['initial_balance'];

    $totalInvested = 0.0;
    $totalMarketValue = 0.0;
    $totalUnrealisedPnl = 0.0;

    foreach ($positions as $p) {
        $totalInvested += (float)$p['invested_cost'];
        $totalMarketValue += (float)$p['market_value'];
        $totalUnrealisedPnl += (float)$p['unrealised_pnl'];
    }

    // Current Portfolio Equity = Available Virtual Cash + Current Market Value of Open Positions
    $currentEquity = round($availableCash + $totalMarketValue, 2);

    // Realised P&L and Completed Trades Statistics from Trades table for THIS user
    $pdo = get_db_connection();
    $tradeSql = "SELECT 
                    COUNT(*) as total_trades,
                    SUM(CASE WHEN trade_type = 'SELL' THEN 1 ELSE 0 END) as completed_trades,
                    SUM(CASE WHEN trade_type = 'SELL' AND realised_pnl > 0 THEN 1 ELSE 0 END) as profitable_trades,
                    SUM(CASE WHEN trade_type = 'SELL' AND realised_pnl < 0 THEN 1 ELSE 0 END) as losing_trades,
                    COALESCE(SUM(CASE WHEN trade_type = 'SELL' THEN realised_pnl ELSE 0 END), 0) as total_realised_pnl
                FROM trades WHERE user_id = :uid";

    $params = ['uid' => $userId];
    if (!empty($dateFilter['start'])) {
        $tradeSql .= " AND created_at >= :start_date";
        $params['start_date'] = $dateFilter['start'];
    }
    if (!empty($dateFilter['end'])) {
        $tradeSql .= " AND created_at <= :end_date";
        $params['end_date'] = $dateFilter['end'];
    }

    $stmt = $pdo->prepare($tradeSql);
    $stmt->execute($params);
    $tradeData = $stmt->fetch() ?: [];

    $totalRealisedPnl = round((float)($tradeData['total_realised_pnl'] ?? 0.0), 2);
    $completedTradesCount = (int)($tradeData['completed_trades'] ?? 0);
    $profitableTradesCount = (int)($tradeData['profitable_trades'] ?? 0);
    $losingTradesCount = (int)($tradeData['losing_trades'] ?? 0);

    // Total Profit/Loss = Realised Profit/Loss + Unrealised Profit/Loss
    $totalProfitLoss = round($totalRealisedPnl + $totalUnrealisedPnl, 2);

    // Overall Return Percentage = ((Current Portfolio Equity - Initial Virtual Balance) / Initial Virtual Balance) * 100
    $overallReturnPct = $initialBalance > 0 ? round((($currentEquity - $initialBalance) / $initialBalance) * 100, 2) : 0.0;

    // Win Rate = (profitable trades / completed trades) * 100
    $winRatePct = $completedTradesCount > 0 ? round(($profitableTradesCount / $completedTradesCount) * 100, 1) : null;

    // Best and Worst performing stock calculation for THIS user
    $stocksAnalysis = get_all_traded_and_held_stocks_analysis($dateFilter, $userId);
    $bestStock = null;
    $worstStock = null;

    if (!empty($stocksAnalysis)) {
        // Sort by combined profit/loss (realised + unrealised)
        $sortedByPnl = $stocksAnalysis;
        usort($sortedByPnl, function($a, $b) {
            return $b['combined_pnl'] <=> $a['combined_pnl'];
        });

        $top = $sortedByPnl[0];
        $bottom = end($sortedByPnl);

        $bestStock = [
            'symbol'       => $top['symbol'],
            'company_name' => $top['company_name'],
            'total_pnl'    => $top['combined_pnl'],
            'return_pct'   => $top['unrealised_return_pct'],
            'is_open'      => $top['is_open']
        ];

        $worstStock = [
            'symbol'       => $bottom['symbol'],
            'company_name' => $bottom['company_name'],
            'total_pnl'    => $bottom['combined_pnl'],
            'return_pct'   => $bottom['unrealised_return_pct'],
            'is_open'      => $bottom['is_open']
        ];
    }

    // Holdings ranked by current unrealised return percentage
    $rankedHoldings = array_filter($positions, function($p) {
        return (int)$p['quantity'] > 0;
    });
    usort($rankedHoldings, function($a, $b) {
        return $b['unrealised_pnl_percent'] <=> $a['unrealised_pnl_percent'];
    });

    return [
        'initial_balance'           => $initialBalance,
        'available_cash'            => $availableCash,
        'total_invested'            => round($totalInvested, 2),
        'portfolio_market_value'    => round($totalMarketValue, 2),
        'current_equity'            => $currentEquity,
        'total_realised_pnl'        => $totalRealisedPnl,
        'total_unrealised_pnl'      => round($totalUnrealisedPnl, 2),
        'total_pnl'                 => $totalProfitLoss,
        'overall_return_percent'    => $overallReturnPct,
        'completed_trades_count'    => $completedTradesCount,
        'profitable_trades_count'   => $profitableTradesCount,
        'losing_trades_count'       => $losingTradesCount,
        'win_rate_percent'          => $winRatePct,
        'best_stock'                => $bestStock,
        'worst_stock'               => $worstStock,
        'ranked_holdings'           => array_values($rankedHoldings),
        'currency'                  => $currency,
        'open_positions_count'      => count($positions)
    ];
}

/**
 * Generate CSV export of Stock Analysis and Portfolio Summary
 */
function export_stock_analysis_csv(array $dateFilter = [], ?int $userId = null): void {
    if ($userId === null) {
        $userId = function_exists('get_current_user_id') ? get_current_user_id() : 1;
    }
    $summary = get_portfolio_analysis_summary($dateFilter, $userId);
    $stocks = get_all_traded_and_held_stocks_analysis($dateFilter, $userId);
    $curr = $summary['currency'];

    $filename = 'stock_analysis_report_' . date('Ymd_His') . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $fp = fopen('php://output', 'w');

    // Section 1: Portfolio Performance Overview
    fputcsv($fp, ['=== STOCK PULSE PAPER-TRADING PORTFOLIO ANALYSIS REPORT ===']);
    fputcsv($fp, ['Generated At', date('Y-m-d H:i:s T')]);
    fputcsv($fp, ['Date Filter', !empty($dateFilter['label']) ? $dateFilter['label'] : 'All Time']);
    fputcsv($fp, []);

    fputcsv($fp, ['--- PORTFOLIO SUMMARY ---']);
    fputcsv($fp, ['Metric', 'Value', 'Currency / Unit']);
    fputcsv($fp, ['Initial Virtual Balance', number_format($summary['initial_balance'], 2), $curr]);
    fputcsv($fp, ['Available Virtual Cash', number_format($summary['available_cash'], 2), $curr]);
    fputcsv($fp, ['Total Invested (Open Positions)', number_format($summary['total_invested'], 2), $curr]);
    fputcsv($fp, ['Current Market Value (Open Positions)', number_format($summary['portfolio_market_value'], 2), $curr]);
    fputcsv($fp, ['Current Total Portfolio Equity', number_format($summary['current_equity'], 2), $curr]);
    fputcsv($fp, ['Total Realised Profit / Loss', number_format($summary['total_realised_pnl'], 2), $curr]);
    fputcsv($fp, ['Total Unrealised Profit / Loss', number_format($summary['total_unrealised_pnl'], 2), $curr]);
    fputcsv($fp, ['Total Combined Profit / Loss', number_format($summary['total_pnl'], 2), $curr]);
    fputcsv($fp, ['Overall Return Percentage', number_format($summary['overall_return_percent'], 2) . '%', '%']);
    fputcsv($fp, ['Completed Trades Count', (string)$summary['completed_trades_count'], 'Trades']);
    fputcsv($fp, ['Profitable Completed Trades', (string)$summary['profitable_trades_count'], 'Trades']);
    fputcsv($fp, ['Loss-Making Completed Trades', (string)$summary['losing_trades_count'], 'Trades']);
    fputcsv($fp, ['Win Rate', $summary['win_rate_percent'] !== null ? number_format($summary['win_rate_percent'], 1) . '%' : 'Not available', '%']);
    fputcsv($fp, ['Best-Performing Stock', $summary['best_stock'] ? "{$summary['best_stock']['symbol']} (" . format_money($summary['best_stock']['total_pnl'], $curr) . ")" : 'Not available', '']);
    fputcsv($fp, ['Worst-Performing Stock', $summary['worst_stock'] ? "{$summary['worst_stock']['symbol']} (" . format_money($summary['worst_stock']['total_pnl'], $curr) . ")" : 'Not available', '']);
    fputcsv($fp, []);

    // Section 2: Individual Stock Analysis Table
    fputcsv($fp, ['--- INDIVIDUAL STOCK ANALYSIS ---']);
    fputcsv($fp, [
        'Stock Symbol',
        'Company Name',
        'Position Status',
        'Quantity Held',
        'Average Purchase Price (' . $curr . ')',
        'Latest Market Price (' . $curr . ')',
        'Total Cost Basis (' . $curr . ')',
        'Current Market Value (' . $curr . ')',
        'Unrealised P&L (' . $curr . ')',
        'Unrealised Return (%)',
        'Realised P&L (' . $curr . ')',
        'Total Combined P&L (' . $curr . ')',
        'Completed Trades',
        'Win Rate (%)',
        'Last Market Update'
    ]);

    foreach ($stocks as $s) {
        fputcsv($fp, [
            $s['symbol'],
            $s['company_name'],
            $s['status'],
            (string)$s['quantity'],
            $s['average_buy_price'] !== null ? number_format($s['average_buy_price'], 2) : 'Not available',
            $s['latest_market_price'] !== null ? number_format($s['latest_market_price'], 2) : 'Not available',
            number_format($s['cost_basis'], 2),
            number_format($s['market_value'], 2),
            number_format($s['unrealised_pnl'], 2),
            $s['unrealised_return_pct'] !== null ? number_format($s['unrealised_return_pct'], 2) . '%' : 'Not available',
            number_format($s['realised_pnl'], 2),
            number_format($s['combined_pnl'], 2),
            (string)($s['winning_trades'] + $s['losing_trades']),
            $s['win_rate'] !== null ? number_format($s['win_rate'], 1) . '%' : 'Not available',
            $s['last_updated'] ?? 'Not available'
        ]);
    }

    fclose($fp);
    exit;
}
