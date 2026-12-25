<?php
/**
 * StockPlus - Market-Wide Individual Stock Research & Verdict Engine
 *
 * Strictly read-only research across ANY market stock (Indian & International).
 * Reuses existing Python yfinance bridge (`python/stock_data.py --search / --research`)
 * and existing INR currency conversion engine (`get_exchange_rate_to_inr`).
 */

declare(strict_types=1);

require_once __DIR__ . '/functions.php';

/**
 * Format large INR sums cleanly (Crores / Lakh Crores / Lakhs) with exact fallback
 */
function research_format_large_inr(?float $amountInr): string {
    if ($amountInr === null) {
        return 'Unavailable';
    }
    $abs = abs($amountInr);
    $sign = $amountInr < 0 ? '-' : '';
    if ($abs >= 1e12) {
        return $sign . '₹' . number_format($abs / 1e12, 2) . ' Lakh Cr';
    }
    if ($abs >= 1e7) {
        return $sign . '₹' . number_format($abs / 1e7, 2) . ' Cr';
    }
    if ($abs >= 1e5) {
        return $sign . '₹' . number_format($abs / 1e5, 2) . ' L';
    }
    return format_money($amountInr, 'INR');
}

/**
 * Search any company name or ticker symbol on Yahoo Finance
 */
function research_search_stocks(string $query): array {
    $query = trim($query);
    if ($query === '') {
        return ['success' => false, 'results' => [], 'error' => 'Please enter a company name or stock ticker.'];
    }

    $pythonCmd = get_python_command();
    $scriptPath = dirname(__DIR__) . '/python/stock_data.py';
    if (!file_exists($scriptPath)) {
        return ['success' => false, 'results' => [], 'error' => 'Market data script missing.'];
    }

    $cmd = "{$pythonCmd} " . escapeshellarg($scriptPath) . " --search " . escapeshellarg($query);
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return ['success' => false, 'results' => [], 'error' => 'Failed to execute market search.'];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    proc_close($proc);

    $data = json_decode((string)$stdout, true);
    if (is_array($data)) {
        return $data;
    }

    return [
        'success' => false,
        'results' => [],
        'error'   => !empty($stderr) ? trim($stderr) : 'No matching stocks found.'
    ];
}

/**
 * Generate plain-English explanations for technical indicators (not just raw numbers)
 */
function research_interpret_technicals(array $tech, float $currentPrice): array {
    $items = [];

    // 1. SMA 20
    $sma20 = $tech['sma20'] ?? null;
    if ($sma20 !== null) {
        $diff = (($currentPrice - $sma20) / $sma20) * 100.0;
        $items['sma20'] = [
            'label'  => 'SMA 20 (Short-Term)',
            'value'  => format_money($sma20, 'INR'),
            'signal' => $diff >= 0 ? 'Bullish' : 'Bearish',
            'detail' => $diff >= 0
                ? sprintf('Price is %.1f%% above its 20-day SMA, indicating positive short-term trend support.', $diff)
                : sprintf('Price is %.1f%% below its 20-day SMA, signaling near-term selling pressure.', abs($diff))
        ];
    } else {
        $items['sma20'] = ['label' => 'SMA 20 (Short-Term)', 'value' => 'Unavailable', 'signal' => 'Neutral', 'detail' => 'At least 20 trading sessions are needed to compute SMA 20.'];
    }

    // 2. SMA 50
    $sma50 = $tech['sma50'] ?? null;
    if ($sma50 !== null) {
        $diff = (($currentPrice - $sma50) / $sma50) * 100.0;
        $items['sma50'] = [
            'label'  => 'SMA 50 (Medium-Term)',
            'value'  => format_money($sma50, 'INR'),
            'signal' => $diff >= 0 ? 'Bullish' : 'Bearish',
            'detail' => $diff >= 0
                ? sprintf('Trading %.1f%% above the 50-day SMA shows constructive medium-term momentum.', $diff)
                : sprintf('Trading %.1f%% below the 50-day SMA points to medium-term weakness.', abs($diff))
        ];
    } else {
        $items['sma50'] = ['label' => 'SMA 50 (Medium-Term)', 'value' => 'Unavailable', 'signal' => 'Neutral', 'detail' => 'Insufficient 50-day history available.'];
    }

    // 3. SMA 200
    $sma200 = $tech['sma200'] ?? null;
    if ($sma200 !== null) {
        $diff = (($currentPrice - $sma200) / $sma200) * 100.0;
        $crossNote = '';
        if ($sma50 !== null) {
            $crossNote = ($sma50 > $sma200)
                ? ' 50-day SMA sits above 200-day SMA (Golden Cross alignment).'
                : ' 50-day SMA sits below 200-day SMA (Death Cross alignment).';
        }
        $items['sma200'] = [
            'label'  => 'SMA 200 (Long-Term)',
            'value'  => format_money($sma200, 'INR'),
            'signal' => $diff >= 0 ? 'Bullish' : 'Bearish',
            'detail' => ($diff >= 0
                ? sprintf('Price holds %.1f%% above its 200-day SMA (primary long-term uptrend).', $diff)
                : sprintf('Price trades %.1f%% below its 200-day SMA (long-term downtrend zone).', abs($diff))) . $crossNote
        ];
    } else {
        $items['sma200'] = ['label' => 'SMA 200 (Long-Term)', 'value' => 'Unavailable', 'signal' => 'Neutral', 'detail' => 'Requires at least 200 trading days of history.'];
    }

    // 4. EMA 20
    $ema20 = $tech['ema20'] ?? null;
    if ($ema20 !== null) {
        $diff = (($currentPrice - $ema20) / $ema20) * 100.0;
        $items['ema20'] = [
            'label'  => 'EMA 20 (Exponential MA)',
            'value'  => format_money($ema20, 'INR'),
            'signal' => $diff >= 0 ? 'Bullish' : 'Bearish',
            'detail' => $diff >= 0
                ? 'Price is above the faster-reacting 20-day EMA, showing recent buyers control momentum.'
                : 'Price slipped under the 20-day EMA, reflecting softening short-term demand.'
        ];
    } else {
        $items['ema20'] = ['label' => 'EMA 20 (Exponential MA)', 'value' => 'Unavailable', 'signal' => 'Neutral', 'detail' => 'EMA 20 data unavailable.'];
    }

    // 5. RSI (14)
    $rsi = $tech['rsi14'] ?? null;
    if ($rsi !== null) {
        if ($rsi >= 70) {
            $rsiSig = 'Bearish';
            $rsiDesc = 'RSI >= 70 signals overbought conditions; short-term pullback or consolidation risk is elevated.';
        } elseif ($rsi <= 30) {
            $rsiSig = 'Bullish';
            $rsiDesc = 'RSI <= 30 indicates oversold territory where selling exhaustion and technical bounces often occur.';
        } elseif ($rsi >= 55) {
            $rsiSig = 'Bullish';
            $rsiDesc = 'RSI in the 55–70 band indicates healthy bullish momentum without extreme overextension.';
        } elseif ($rsi >= 45) {
            $rsiSig = 'Neutral';
            $rsiDesc = 'RSI near 50 signals balanced buying and selling momentum (consolidation).';
        } else {
            $rsiSig = 'Bearish';
            $rsiDesc = 'RSI in the 30–45 range suggests weak buyer conviction and bearish tilt.';
        }
        $items['rsi'] = [
            'label'  => 'RSI (14-Period)',
            'value'  => number_format((float)$rsi, 1),
            'signal' => $rsiSig,
            'detail' => $rsiDesc
        ];
    } else {
        $items['rsi'] = ['label' => 'RSI (14-Period)', 'value' => 'Unavailable', 'signal' => 'Neutral', 'detail' => 'Insufficient bars for 14-day RSI.'];
    }

    // 6. MACD (12, 26, 9)
    $macd = $tech['macd'] ?? null;
    $macdSigLine = $tech['macd_signal'] ?? null;
    $macdHist = $tech['macd_hist'] ?? null;
    if ($macd !== null && $macdSigLine !== null) {
        $isBull = $macd > $macdSigLine;
        $items['macd'] = [
            'label'  => 'MACD (12, 26, 9)',
            'value'  => sprintf('%s (Sig: %s)', format_money((float)$macd, 'INR'), format_money((float)$macdSigLine, 'INR')),
            'signal' => $isBull ? 'Bullish' : 'Bearish',
            'detail' => $isBull
                ? sprintf('MACD line is above its signal line (Histogram: %s), signaling improving upward momentum.', format_money((float)($macdHist ?? 0), 'INR'))
                : sprintf('MACD line remains below its signal line (Histogram: %s), indicating cautious/downward momentum.', format_money((float)($macdHist ?? 0), 'INR'))
        ];
    } else {
        $items['macd'] = ['label' => 'MACD (12, 26, 9)', 'value' => 'Unavailable', 'signal' => 'Neutral', 'detail' => 'MACD values unavailable.'];
    }

    // 7. Bollinger Bands (20, 2)
    $bbU = $tech['bb_upper'] ?? null;
    $bbL = $tech['bb_lower'] ?? null;
    if ($bbU !== null && $bbL !== null && $bbU > $bbL) {
        $bbPos = (($currentPrice - $bbL) / ($bbU - $bbL)) * 100.0;
        if ($bbPos >= 90) {
            $bbSig = 'Neutral';
            $bbDet = 'Price is near/above the Upper Bollinger Band — strong trend strength, though near-term mean-reversion risk exists.';
        } elseif ($bbPos <= 15) {
            $bbSig = 'Bullish';
            $bbDet = 'Price sits near the Lower Bollinger Band, indicating stretched downside pressure.';
        } else {
            $bbSig = 'Neutral';
            $bbDet = sprintf('Price sits at %.0f%% within the Bollinger Band envelope (%s – %s).', $bbPos, format_money($bbL, 'INR'), format_money($bbU, 'INR'));
        }
        $items['bollinger'] = [
            'label'  => 'Bollinger Bands (20, 2)',
            'value'  => format_money($bbL, 'INR') . ' – ' . format_money($bbU, 'INR'),
            'signal' => $bbSig,
            'detail' => $bbDet
        ];
    } else {
        $items['bollinger'] = ['label' => 'Bollinger Bands (20, 2)', 'value' => 'Unavailable', 'signal' => 'Neutral', 'detail' => 'Insufficient bars for Bollinger Bands.'];
    }

    // 8. Historical Volatility
    $vol = $tech['volatility_annualized'] ?? null;
    if ($vol !== null) {
        if ($vol >= 45.0) {
            $volSig = 'Bearish';
            $volDet = sprintf('Annualized volatility of %.1f%% reflects wide daily swings and elevated price risk.', $vol);
        } elseif ($vol >= 25.0) {
            $volSig = 'Neutral';
            $volDet = sprintf('Annualized volatility of %.1f%% represents normal equity market fluctuation.', $vol);
        } else {
            $volSig = 'Bullish';
            $volDet = sprintf('Annualized volatility of %.1f%% indicates relatively steady, lower-turbulence price movement.', $vol);
        }
        $items['volatility'] = [
            'label'  => 'Historical Volatility',
            'value'  => number_format((float)$vol, 1) . '% / yr',
            'signal' => $volSig,
            'detail' => $volDet
        ];
    } else {
        $items['volatility'] = ['label' => 'Historical Volatility', 'value' => 'Unavailable', 'signal' => 'Neutral', 'detail' => 'Volatility data unavailable.'];
    }

    return $items;
}

/**
 * Transparent Rule-Based AI STOCK VERDICT Engine (STRONG BUY / BUY / HOLD / AVOID / STRONG AVOID)
 */
function research_generate_ai_verdict(array $overview, array $tech, array $fin, array $news): array {
    $score = 0.0; // -10 to +10 scale
    $positives = [];
    $negatives = [];
    $missing = [];

    $price = (float)($overview['current_price'] ?? 0);
    $sma20 = $tech['sma20'] ?? null;
    $sma50 = $tech['sma50'] ?? null;
    $sma200 = $tech['sma200'] ?? null;
    $rsi = $tech['rsi14'] ?? null;
    $macd = $tech['macd'] ?? null;
    $macdSig = $tech['macd_signal'] ?? null;
    $vol = $tech['volatility_annualized'] ?? null;

    // 1. Technical Trend Factor
    if ($sma20 !== null && $sma50 !== null) {
        if ($price > $sma20 && $price > $sma50) {
            $score += 1.5;
            $positives[] = 'Price trades above both its 20-day and 50-day moving averages (short/medium uptrend).';
        } elseif ($price < $sma20 && $price < $sma50) {
            $score -= 1.5;
            $negatives[] = 'Price trades below both its 20-day and 50-day moving averages (weakness in short/medium trend).';
        } else {
            $positives[] = 'Short- and medium-term moving averages show mixed consolidation signals.';
        }
    } else {
        $missing[] = 'Short/medium-term moving averages (SMA 20 / SMA 50)';
    }

    if ($sma200 !== null) {
        if ($price > $sma200) {
            $score += 1.5;
            $positives[] = 'Long-term primary trend remains intact above the 200-day SMA.';
        } else {
            $score -= 1.5;
            $negatives[] = 'Stock sits below its 200-day SMA, signaling longer-term technical resistance overhead.';
        }
    } else {
        $missing[] = '200-day SMA long-term baseline';
    }

    // 2. Momentum (RSI & MACD)
    if ($rsi !== null) {
        if ($rsi >= 72) {
            $score -= 0.75;
            $negatives[] = sprintf('RSI at %.1f is overbought (>= 72), increasing short-term pullback risk.', $rsi);
        } elseif ($rsi <= 30) {
            $score += 0.75;
            $positives[] = sprintf('RSI at %.1f indicates oversold conditions with potential mean-reversion value.', $rsi);
        } elseif ($rsi >= 50) {
            $score += 0.75;
            $positives[] = sprintf('Healthy momentum profile with RSI at %.1f.', $rsi);
        } else {
            $score -= 0.5;
            $negatives[] = sprintf('Soft buying momentum with RSI below 50 (%.1f).', $rsi);
        }
    }

    if ($macd !== null && $macdSig !== null) {
        if ($macd > $macdSig) {
            $score += 1.0;
            $positives[] = 'Bullish MACD crossover/alignment (MACD above signal line).';
        } else {
            $score -= 1.0;
            $negatives[] = 'Bearish MACD momentum (MACD remains below its signal line).';
        }
    }

    // 3. Fundamental Health & Valuation
    $pe = $fin['pe_ratio'] ?? null;
    $margins = $fin['profit_margins_pct'] ?? null;
    $dte = $fin['debt_to_equity'] ?? null;
    $eps = $fin['eps'] ?? null;

    if ($pe !== null) {
        if ($pe > 0 && $pe <= 28) {
            $score += 1.25;
            $positives[] = sprintf('Reasonable valuation at %.1fx trailing P/E ratio.', $pe);
        } elseif ($pe > 45) {
            $score -= 1.0;
            $negatives[] = sprintf('Elevated valuation multiple (%.1fx trailing P/E) leaves less margin for execution misses.', $pe);
        } elseif ($pe <= 0) {
            $score -= 1.5;
            $negatives[] = 'Negative or non-positive P/E ratio reflects weak/negative trailing earnings.';
        }
    } else {
        $missing[] = 'Trailing P/E Ratio';
    }

    if ($margins !== null) {
        if ($margins >= 15.0) {
            $score += 1.25;
            $positives[] = sprintf('Strong net profitability with %.1f%% profit margin.', $margins);
        } elseif ($margins < 0) {
            $score -= 1.5;
            $negatives[] = sprintf('Negative profit margin (%.1f%%) shows ongoing operating losses.', $margins);
        } elseif ($margins < 5.0) {
            $score -= 0.5;
            $negatives[] = sprintf('Thin profit margins (%.1f%%) offer narrow earnings cushion.', $margins);
        }
    } else {
        $missing[] = 'Profit Margin data';
    }

    if ($eps !== null && $eps > 0) {
        $positives[] = sprintf('Positive trailing EPS of %s.', format_money((float)$eps, 'INR'));
    } elseif ($eps !== null && $eps < 0) {
        $score -= 1.0;
        $negatives[] = sprintf('Negative trailing EPS (%s).', format_money((float)$eps, 'INR'));
    }

    if ($dte !== null) {
        if ($dte > 150.0) {
            $score -= 1.0;
            $negatives[] = sprintf('High leverage (Debt-to-Equity ratio at %.1f%%) raises balance-sheet sensitivity.', $dte);
        } elseif ($dte <= 60.0) {
            $score += 0.75;
            $positives[] = sprintf('Conservative balance-sheet leverage (Debt-to-Equity: %.1f%%).', $dte);
        }
    } else {
        $missing[] = 'Debt-to-Equity ratio';
    }

    // Check multi-year revenue & net income growth in annual_trends
    $annual = $fin['annual_trends'] ?? [];
    if (count($annual) >= 2) {
        $first = $annual[0];
        $last = end($annual);
        if (!empty($first['revenue']) && !empty($last['revenue']) && $last['revenue'] > $first['revenue']) {
            $revGrowthPct = (($last['revenue'] - $first['revenue']) / abs($first['revenue'])) * 100.0;
            $score += 1.0;
            $positives[] = sprintf('Multi-year revenue expansion (+%.0f%% from %s to %s).', $revGrowthPct, $first['period'], $last['period']);
        } elseif (!empty($first['revenue']) && !empty($last['revenue']) && $last['revenue'] < $first['revenue']) {
            $score -= 0.75;
            $negatives[] = sprintf('Multi-year revenue contraction from %s to %s.', $first['period'], $last['period']);
        }
    } else {
        $missing[] = 'Multi-year annual income statement trends';
    }

    // 4. Volatility & Risk Level
    $riskLevel = 'Medium';
    if ($vol !== null) {
        if ($vol >= 42.0 || ($dte !== null && $dte > 150.0)) {
            $riskLevel = 'High';
            $score -= 0.75;
            $negatives[] = sprintf('Elevated annualized volatility (%.1f%%) creates larger short-term price swings.', $vol);
        } elseif ($vol <= 22.0 && ($dte === null || $dte <= 80.0)) {
            $riskLevel = 'Low';
            $score += 0.5;
            $positives[] = sprintf('Relatively controlled annualized volatility (%.1f%%).', $vol);
        }
    } else {
        $missing[] = 'Historical volatility figure';
    }

    // News presence check
    if (empty($news)) {
        $missing[] = 'Recent company-specific news headlines';
    } else {
        $positives[] = sprintf('%d recent market news article(s) available for event context.', count($news));
    }

    // Map numeric score to one of the 5 strict verdicts
    if ($score >= 4.5) {
        $verdict = 'STRONG BUY';
        $verdictGroup = 'BUY';
    } elseif ($score >= 1.75) {
        $verdict = 'BUY';
        $verdictGroup = 'BUY';
    } elseif ($score >= -1.5) {
        $verdict = 'HOLD';
        $verdictGroup = 'HOLD';
    } elseif ($score >= -4.25) {
        $verdict = 'AVOID';
        $verdictGroup = 'AVOID';
    } else {
        $verdict = 'STRONG AVOID';
        $verdictGroup = 'AVOID';
    }

    // Outlooks
    $shortTermOutlook = 'Neutral consolidation expected near current levels.';
    if ($sma20 !== null && $macd !== null && $macdSig !== null) {
        if ($price > $sma20 && $macd > $macdSig) {
            $shortTermOutlook = ($rsi !== null && $rsi >= 70)
                ? 'Bullish short-term momentum, though overbought RSI suggests waiting for dips rather than chasing spikes.'
                : 'Constructive short-term setup backed by price holding above 20-day SMA and positive MACD alignment.';
        } elseif ($price < $sma20 && $macd < $macdSig) {
            $shortTermOutlook = 'Cautious short-term bias while price remains capped under the 20-day SMA with negative MACD momentum.';
        }
    }

    $longTermOutlook = 'Insufficient long-term fundamental or 200-day trend data to form a high-confidence multi-year view.';
    if ($sma200 !== null || count($annual) >= 2) {
        $strongFund = ($margins !== null && $margins >= 10.0) && (count($annual) >= 2 && end($annual)['revenue'] > $annual[0]['revenue']);
        if ($strongFund && ($sma200 === null || $price >= $sma200 * 0.90)) {
            $longTermOutlook = 'Healthy multi-year fundamentals and profitability support a constructive long-term thesis, subject to disciplined position sizing.';
        } elseif ($margins !== null && $margins < 0) {
            $longTermOutlook = 'Negative earnings margins and weak profitability currently weigh on long-term fundamental quality.';
        } else {
            $longTermOutlook = 'Mixed long-term picture; monitor upcoming quarterly earnings and price action relative to the 200-day SMA (' . ($sma200 ? format_money($sma200, 'INR') : 'Unavailable') . ').';
        }
    }

    $reasoning = sprintf(
        'Based on available technical indicators, fundamental metrics, volatility profile, and market data for %s (%s), the composite rule-based assessment yields a %s (%s) verdict (Score: %+.2f). ',
        $overview['name'],
        $overview['symbol'],
        $verdict,
        $verdictGroup,
        $score
    );
    if (!empty($positives) && !empty($negatives)) {
        $reasoning .= 'Strengths include ' . lcfirst($positives[0]) . ' However, risks remain: ' . lcfirst($negatives[0]);
    } elseif (!empty($positives)) {
        $reasoning .= 'Key supporting driver: ' . $positives[0];
    } elseif (!empty($negatives)) {
        $reasoning .= 'Primary concern: ' . $negatives[0];
    }

    return [
        'verdict'            => $verdict,
        'verdict_group'      => $verdictGroup,
        'composite_score'    => round($score, 2),
        'reasoning'          => $reasoning,
        'positive_factors'   => $positives ?: ['No clear positive catalysts identified from currently available data.'],
        'negative_factors'   => $negatives ?: ['No major negative risk flags detected in currently available metrics.'],
        'missing_data'       => $missing,
        'risk_level'         => $riskLevel,
        'short_term_outlook' => $shortTermOutlook,
        'long_term_outlook'  => $longTermOutlook,
    ];
}

/**
 * Fetch comprehensive stock research in INR with technical interpretations and AI Stock Verdict
 */
function research_get_stock_analysis(string $queryOrSymbol, string $period = '1m'): array {
    $queryOrSymbol = trim($queryOrSymbol);
    if ($queryOrSymbol === '') {
        return ['success' => false, 'error' => 'Please enter a stock symbol or company name.'];
    }

    $validPeriods = ['1d', '7d', '1m', '30d', '3m', '90d', '6m', '1y', '5y'];
    $pNorm = in_array(strtolower($period), $validPeriods, true) ? strtolower($period) : '1m';
    if ($pNorm === '30d') $pNorm = '1m';
    if ($pNorm === '90d') $pNorm = '3m';

    $pythonCmd = get_python_command();
    $scriptPath = dirname(__DIR__) . '/python/stock_data.py';
    if (!file_exists($scriptPath)) {
        return ['success' => false, 'error' => 'Stock data retrieval script missing.'];
    }

    $cmd = "{$pythonCmd} " . escapeshellarg($scriptPath) . " " . escapeshellarg($queryOrSymbol) . " --research --period " . escapeshellarg($pNorm);
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return ['success' => false, 'error' => 'Unable to launch market research process.'];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    proc_close($proc);

    $raw = json_decode((string)$stdout, true);
    if (!is_array($raw) || empty($raw['success'])) {
        return [
            'success' => false,
            'error'   => $raw['error'] ?? (!empty($stderr) ? trim($stderr) : "Unable to retrieve stock research for '{$queryOrSymbol}'.")
        ];
    }

    $quoteCurrency = strtoupper(trim((string)($raw['currency'] ?? '')));
    $fx = get_exchange_rate_to_inr($quoteCurrency);
    if (empty($fx['success']) || (float)($fx['rate'] ?? 0) <= 0) {
        return [
            'success' => false,
            'error'   => $fx['error'] ?? "Live exchange rate unavailable for {$quoteCurrency} to INR."
        ];
    }
    $rate = (float)$fx['rate'];

    // Financial statements currency may differ from quote currency for ADRs/global stocks
    $finCurrency = strtoupper(trim((string)($raw['financials']['financial_currency'] ?? $quoteCurrency)));
    $finFx = ($finCurrency === $quoteCurrency) ? $fx : get_exchange_rate_to_inr($finCurrency);
    $finRate = (!empty($finFx['success']) && (float)($finFx['rate'] ?? 0) > 0) ? (float)$finFx['rate'] : null;

    // 1. Convert Overview to INR
    $ov = $raw['overview'];
    $origPrice = (float)$ov['current_price'];
    $ov['original_currency'] = $quoteCurrency;
    $ov['original_currency_symbol'] = get_currency_display_symbol($quoteCurrency);
    $ov['original_price'] = $origPrice;
    $ov['exchange_rate'] = $rate;
    $ov['fx_source'] = $fx['source'] ?? 'exchange_rates';

    foreach (['current_price', 'previous_close', 'change', 'day_high', 'day_low', 'fifty_two_week_high', 'fifty_two_week_low', 'market_cap'] as $k) {
        if (isset($ov[$k]) && $ov[$k] !== null) {
            $ov[$k] = round((float)$ov[$k] * $rate, 2);
        }
    }
    $ov['currency'] = 'INR';
    $ov['currency_symbol'] = '₹';

    // 2. Convert Chart Series to INR
    $chart = $raw['chart'] ?? [];
    if ($rate != 1.0) {
        foreach ($chart as &$pt) {
            foreach (['close', 'sma20', 'sma50', 'sma200', 'ema20', 'bb_upper', 'bb_lower'] as $ck) {
                if (isset($pt[$ck]) && $pt[$ck] !== null) {
                    $pt[$ck] = round((float)$pt[$ck] * $rate, 2);
                }
            }
        }
        unset($pt);
    }

    // 3. Convert Price-Based Technical Indicators to INR
    $tech = $raw['technicals'] ?? [];
    if ($rate != 1.0) {
        foreach (['latest_close', 'sma20', 'sma50', 'sma200', 'ema20', 'ema50', 'macd', 'macd_signal', 'macd_hist', 'bb_upper', 'bb_middle', 'bb_lower'] as $tk) {
            if (isset($tech[$tk]) && $tech[$tk] !== null) {
                $tech[$tk] = round((float)$tech[$tk] * $rate, 2);
            }
        }
    }

    // 4. Convert Financials to INR cleanly
    $fin = $raw['financials'] ?? [];
    $fin['original_financial_currency'] = $finCurrency;
    if ($finRate !== null) {
        foreach (['revenue', 'net_income', 'eps', 'forward_eps', 'dividend_rate'] as $fk) {
            if (isset($fin[$fk]) && $fin[$fk] !== null) {
                $fin[$fk] = round((float)$fin[$fk] * $finRate, 2);
            }
        }
        foreach (['annual_trends', 'quarterly_trends'] as $trendKey) {
            if (!empty($fin[$trendKey]) && is_array($fin[$trendKey])) {
                foreach ($fin[$trendKey] as &$tr) {
                    if (isset($tr['revenue']) && $tr['revenue'] !== null) {
                        $tr['revenue'] = round((float)$tr['revenue'] * $finRate, 2);
                    }
                    if (isset($tr['net_income']) && $tr['net_income'] !== null) {
                        $tr['net_income'] = round((float)$tr['net_income'] * $finRate, 2);
                    }
                }
                unset($tr);
            }
        }
        $fin['converted_to_inr'] = true;
    } else {
        // Handle missing FX gracefully for financial statements currency
        foreach (['revenue', 'net_income', 'eps', 'forward_eps', 'dividend_rate'] as $fk) {
            $fin[$fk] = null;
        }
        $fin['annual_trends'] = [];
        $fin['quarterly_trends'] = [];
        $fin['converted_to_inr'] = false;
    }

    $news = $raw['news'] ?? [];
    $techAnalysis = research_interpret_technicals($tech, (float)$ov['current_price']);
    $verdict = research_generate_ai_verdict($ov, $tech, $fin, $news);

    return [
        'success'            => true,
        'symbol'             => $raw['symbol'],
        'period'             => $pNorm,
        'currency'           => 'INR',
        'currency_symbol'    => '₹',
        'overview'           => $ov,
        'chart'              => $chart,
        'technicals'         => $tech,
        'technical_analysis' => $techAnalysis,
        'financials'         => $fin,
        'news'               => $news,
        'verdict'            => $verdict,
        'last_updated'       => $raw['last_updated'] ?? date('c'),
    ];
}
