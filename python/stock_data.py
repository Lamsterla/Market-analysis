#!/usr/bin/env python3
"""
Stock Market Automated System - Yahoo Finance Data Retrieval
Fetches stock price, name, and currency using yfinance with built-in mock fallback for testing.
"""

import os
import sys
import json
import argparse
from datetime import datetime, timezone

# Ensure running under Python 3.12 64-bit where yfinance is installed
try:
    import yfinance as yf
except Exception:
    py312_exe = r"C:\Users\Arun Sah\AppData\Local\Programs\Python\Python312\python.exe"
    if os.path.exists(py312_exe) and sys.executable.lower() != py312_exe.lower():
        import subprocess
        _res = subprocess.run([py312_exe] + sys.argv, check=False)
        sys.exit(_res.returncode)
    yf = None

# Standard curated mock data for automated testing and offline resilience
MOCK_DATABASE = {
    "AAPL": {
        "symbol": "AAPL",
        "name": "Apple Inc.",
        "price": 235.50,
        "currency": "USD",
        "currency_symbol": "$",
        "change": 1.25,
        "change_percent": 0.53
    },
    "MSFT": {
        "symbol": "MSFT",
        "name": "Microsoft Corporation",
        "price": 425.80,
        "currency": "USD",
        "currency_symbol": "$",
        "change": -2.10,
        "change_percent": -0.49
    },
    "GOOGL": {
        "symbol": "GOOGL",
        "name": "Alphabet Inc.",
        "price": 182.40,
        "currency": "USD",
        "currency_symbol": "$",
        "change": 0.85,
        "change_percent": 0.47
    },
    "TSLA": {
        "symbol": "TSLA",
        "name": "Tesla, Inc.",
        "price": 218.90,
        "currency": "USD",
        "currency_symbol": "$",
        "change": 4.30,
        "change_percent": 2.00
    },
    "RELIANCE.NS": {
        "symbol": "RELIANCE.NS",
        "name": "Reliance Industries Limited",
        "price": 2740.25,
        "currency": "INR",
        "currency_symbol": "₹",
        "change": 14.50,
        "change_percent": 0.53
    },
    "TCS.NS": {
        "symbol": "TCS.NS",
        "name": "Tata Consultancy Services Limited",
        "price": 4125.00,
        "currency": "INR",
        "currency_symbol": "₹",
        "change": -12.00,
        "change_percent": -0.29
    },
    "INFY.NS": {
        "symbol": "INFY.NS",
        "name": "Infosys Limited",
        "price": 1890.60,
        "currency": "INR",
        "currency_symbol": "₹",
        "change": 8.75,
        "change_percent": 0.46
    },
    "HDFCBANK.NS": {
        "symbol": "HDFCBANK.NS",
        "name": "HDFC Bank Limited",
        "price": 1680.10,
        "currency": "INR",
        "currency_symbol": "₹",
        "change": -5.40,
        "change_percent": -0.32
    }
}


def get_currency_symbol(currency_code: str) -> str:
    """Return common display symbol for currency code."""
    mapping = {
        "INR": "₹",
        "USD": "$",
        "EUR": "€",
        "GBP": "£",
        "JPY": "¥",
        "CNY": "¥",
        "CNH": "¥",
        "CAD": "CA$",
        "AUD": "AU$",
        "HKD": "HK$",
        "SGD": "S$",
        "CHF": "CHF ",
        "KRW": "₩",
        "SEK": "kr",
        "NOK": "kr",
        "DKK": "kr",
        "ZAR": "R",
        "ILS": "₪",
        "BRL": "R$",
        "MXN": "MX$"
    }
    return mapping.get((currency_code or "").upper(), (currency_code or "").upper())


def normalize_currency_and_divisor(raw_currency, symbol: str = ""):
    """
    Normalize Yahoo Finance currency codes and handle subunit currencies
    (e.g., GBp/GBX -> GBP / 100, ILA -> ILS / 100, ZAc -> ZAR / 100).
    Returns (iso_currency, divisor, raw_currency) or (None, 1.0, None) if unknown.
    Never blindly assumes USD.
    """
    if isinstance(raw_currency, str) and raw_currency.strip():
        rc = raw_currency.strip()
        if rc in ("GBp", "GBX"):
            return ("GBP", 100.0, rc)
        if rc == "ILA":
            return ("ILS", 100.0, rc)
        if rc == "ZAc":
            return ("ZAR", 100.0, rc)
        return (rc.upper(), 1.0, rc)

    sym_up = (symbol or "").strip().upper()
    if sym_up.endswith(".NS") or sym_up.endswith(".BO"):
        return ("INR", 1.0, "INR")

    return (None, 1.0, None)


def fetch_mock_stock(symbol: str) -> dict:
    """Return mock stock quote for testing."""
    sym_upper = symbol.strip().upper()
    if sym_upper in MOCK_DATABASE:
        data = MOCK_DATABASE[sym_upper].copy()
        data["success"] = True
        data["is_mock"] = True
        data["timestamp"] = datetime.now(timezone.utc).isoformat()
        return data

    return {
        "success": False,
        "symbol": symbol,
        "error": f"Mock data for symbol '{symbol}' not found.",
        "is_mock": True,
        "timestamp": datetime.now(timezone.utc).isoformat()
    }


def fetch_live_stock(symbol: str) -> dict:
    """Fetch live market data using yfinance."""
    sym = symbol.strip().upper()
    try:
        import yfinance as yf
    except ImportError:
        return {
            "success": False,
            "symbol": sym,
            "error": "Python package 'yfinance' is not installed.",
            "timestamp": datetime.now(timezone.utc).isoformat()
        }

    try:
        ticker = yf.Ticker(sym)

        # Retrieve fast info first (low overhead)
        fast_info = getattr(ticker, "fast_info", None)
        price = None
        raw_currency = None

        if fast_info:
            try:
                price = fast_info.get("last_price", None) or fast_info.get("previous_close", None)
                raw_currency = fast_info.get("currency", None)
            except Exception:
                price = None

        name = sym
        change = 0.0
        change_pct = 0.0

        # Retrieve info when needed for price, name, or currency metadata
        info = {}
        try:
            info = ticker.info or {}
        except Exception:
            info = {}

        if price is None:
            price = (
                info.get("currentPrice") or
                info.get("regularMarketPrice") or
                info.get("previousClose") or
                info.get("bid") or
                info.get("ask")
            )
            name = info.get("shortName") or info.get("longName") or sym
            if not raw_currency:
                raw_currency = info.get("currency")
            prev_close = info.get("regularMarketPreviousClose") or info.get("previousClose")
            if price and prev_close:
                change = float(price) - float(prev_close)
                change_pct = (change / float(prev_close)) * 100
        else:
            name = info.get("shortName") or info.get("longName") or sym
            if not raw_currency:
                raw_currency = info.get("currency")
            prev_close = (fast_info.get("previous_close", None) if fast_info else None) or info.get("previousClose")
            if prev_close and price:
                change = float(price) - float(prev_close)
                change_pct = (change / float(prev_close)) * 100

        # If price is still None, attempt history(period='5d')
        if price is None or price <= 0:
            hist = ticker.history(period="5d")
            if not hist.empty and "Close" in hist.columns:
                price = float(hist["Close"].dropna().iloc[-1])
                if len(hist["Close"]) > 1:
                    prev = float(hist["Close"].dropna().iloc[-2])
                    change = price - prev
                    change_pct = (change / prev) * 100

        if price is None or price <= 0:
            return {
                "success": False,
                "symbol": sym,
                "error": f"Symbol '{sym}' not found or market data unavailable.",
                "timestamp": datetime.now(timezone.utc).isoformat()
            }

        currency, divisor, raw_curr_label = normalize_currency_and_divisor(raw_currency, sym)
        if not currency:
            return {
                "success": False,
                "symbol": sym,
                "error": f"Unable to detect currency metadata for '{sym}'.",
                "timestamp": datetime.now(timezone.utc).isoformat()
            }

        price = round(float(price) / divisor, 2)
        change = round(float(change) / divisor, 2)
        change_pct = round(float(change_pct), 2)

        return {
            "success": True,
            "symbol": sym,
            "name": name,
            "price": price,
            "currency": currency,
            "raw_currency": raw_curr_label,
            "currency_symbol": get_currency_symbol(currency),
            "change": change,
            "change_percent": change_pct,
            "is_mock": False,
            "timestamp": datetime.now(timezone.utc).isoformat()
        }

    except Exception as e:
        return {
            "success": False,
            "symbol": sym,
            "error": f"Failed to retrieve data for '{sym}': {str(e)}",
            "timestamp": datetime.now(timezone.utc).isoformat()
        }


def compute_technical_indicators(df, requested_period="30d"):
    """
    Compute SMA20, SMA50, RSI(14), Historical Volatility, and Rule-based Outlook
    from a pandas DataFrame with datetime index and 'Close' column.
    """
    import numpy as np
    import pandas as pd

    if df.empty or "Close" not in df.columns or len(df["Close"].dropna()) < 5:
        return None

    close = df["Close"].dropna()
    total_points = len(close)

    # 1. Moving Averages
    sma20_series = close.rolling(window=20, min_periods=1).mean()
    sma50_series = close.rolling(window=50, min_periods=1).mean()

    # 2. RSI (14-period)
    delta = close.diff()
    gain = delta.clip(lower=0)
    loss = -1 * delta.clip(upper=0)
    avg_gain = gain.rolling(window=14, min_periods=14).mean()
    avg_loss = loss.rolling(window=14, min_periods=14).mean()
    rs = avg_gain / avg_loss.replace(0, np.nan)
    rsi_series = 100 - (100 / (1 + rs))

    # 3. Volatility (Annualized standard deviation of daily returns)
    daily_returns = close.pct_change()
    if len(daily_returns.dropna()) > 2:
        volatility_annualized = float(daily_returns.std() * np.sqrt(252) * 100)
    else:
        volatility_annualized = 0.0

    latest_close = float(close.iloc[-1])
    latest_sma20 = float(sma20_series.iloc[-1]) if total_points >= 20 else None
    latest_sma50 = float(sma50_series.iloc[-1]) if total_points >= 50 else None
    latest_rsi = float(rsi_series.dropna().iloc[-1]) if not rsi_series.dropna().empty else None

    # 30-day price change
    idx_30d = max(0, total_points - 22)  # ~21-22 trading days in 30 calendar days
    close_30d_ago = float(close.iloc[idx_30d])
    change_30d_pct = round(((latest_close - close_30d_ago) / close_30d_ago) * 100, 2) if close_30d_ago > 0 else 0.0

    # 4. Filter chart data by requested period
    period_lower = requested_period.strip().lower()
    max_date = df.index.max()
    if period_lower == "7d":
        target_df = df[df.index >= (max_date - pd.Timedelta(days=7))]
        if len(target_df) < 2:
            target_df = df.tail(5)
    elif period_lower == "30d":
        target_df = df[df.index >= (max_date - pd.Timedelta(days=30))]
        if len(target_df) < 5:
            target_df = df.tail(22)
    elif period_lower == "90d":
        target_df = df[df.index >= (max_date - pd.Timedelta(days=90))]
        if len(target_df) < 10:
            target_df = df.tail(66)
    else:  # 1y or default
        target_df = df

    if target_df.empty:
        target_df = df.tail(30)

    period_start_close = float(target_df["Close"].dropna().iloc[0])
    period_change = round(latest_close - period_start_close, 2)
    period_change_pct = round((period_change / period_start_close) * 100, 2) if period_start_close > 0 else 0.0

    # Format points for charting
    history_points = []
    for dt, row in target_df.iterrows():
        dt_str = dt.strftime("%Y-%m-%d") if hasattr(dt, "strftime") else str(dt)[:10]
        c_val = round(float(row["Close"]), 2) if pd.notnull(row["Close"]) else None
        s20_val = round(float(sma20_series.loc[dt]), 2) if (dt in sma20_series and pd.notnull(sma20_series.loc[dt]) and total_points >= 20) else None
        s50_val = round(float(sma50_series.loc[dt]), 2) if (dt in sma50_series and pd.notnull(sma50_series.loc[dt]) and total_points >= 50) else None
        history_points.append({
            "date": dt_str,
            "close": c_val,
            "sma20": s20_val,
            "sma50": s50_val
        })

    # 5. Rule-Based Stock Outlook
    has_sufficient_data = (total_points >= 50) and (latest_sma20 is not None) and (latest_sma50 is not None)

    if not has_sufficient_data:
        signal = "INSUFFICIENT_DATA"
        signal_label = "Insufficient Historical Data"
        explanation = f"Insufficient trading history (only {total_points} trading sessions recorded). A minimum of 50 trading days is required to calculate reliable 20-day and 50-day moving averages."
    else:
        is_above_sma20 = latest_close >= latest_sma20
        is_above_sma50 = latest_close >= latest_sma50

        if is_above_sma20 and is_above_sma50:
            signal = "POSITIVE"
            signal_label = "Positive Technical Trend (Bullish)"
            explanation = (
                f"Positive technical trend: The latest closing price ({latest_close:.2f}) is above both the "
                f"20-day moving average ({latest_sma20:.2f}) and the 50-day moving average ({latest_sma50:.2f}). "
                f"This indicates positive historical momentum across short-term and medium-term horizons, but does not guarantee future gains."
            )
        elif (not is_above_sma20) and (not is_above_sma50):
            signal = "NEGATIVE"
            signal_label = "Negative Technical Trend (Bearish)"
            explanation = (
                f"Negative technical trend: The latest closing price ({latest_close:.2f}) is below both the "
                f"20-day moving average ({latest_sma20:.2f}) and the 50-day moving average ({latest_sma50:.2f}). "
                f"This indicates prevailing downward historical momentum, but does not guarantee future losses."
            )
        else:
            signal = "MIXED"
            signal_label = "Mixed Technical Signals (Neutral/Consolidation)"
            explanation = (
                f"Mixed trend: The closing price ({latest_close:.2f}) and moving averages disagree. "
                f"The stock is {'above' if is_above_sma20 else 'below'} the 20-day MA ({latest_sma20:.2f}) but "
                f"{'above' if is_above_sma50 else 'below'} the 50-day MA ({latest_sma50:.2f}), "
                f"reflecting potential consolidation or a transitional trend."
            )

    rsi_zone = "Neutral (30–70)"
    if latest_rsi is not None:
        if latest_rsi >= 70:
            rsi_zone = "Overbought (>= 70)"
        elif latest_rsi <= 30:
            rsi_zone = "Oversold (<= 30)"

    risks = (
        "Technical indicators (moving averages, RSI, volatility) reflect past trading history only. "
        "They do not account for fundamental corporate events, macroeconomic policy shifts, or unexpected market shocks, "
        "and should never be treated as guaranteed predictors of future price movements."
    )

    return {
        "history": history_points,
        "metrics": {
            "latest_close": round(latest_close, 2),
            "sma20": round(latest_sma20, 2) if latest_sma20 is not None else None,
            "sma50": round(latest_sma50, 2) if latest_sma50 is not None else None,
            "rsi14": round(latest_rsi, 2) if latest_rsi is not None else None,
            "volatility_annualized": round(volatility_annualized, 2),
            "period_change": period_change,
            "period_change_pct": period_change_pct,
            "change_30d_pct": change_30d_pct,
            "total_trading_days": total_points
        },
        "outlook": {
            "signal": signal,
            "signal_label": signal_label,
            "has_sufficient_data": has_sufficient_data,
            "rsi_zone": rsi_zone,
            "explanation": explanation,
            "risks": risks
        }
    }


def fetch_live_history(symbol: str, period: str = "1y") -> dict:
    """Fetch real historical stock data and compute technical indicators."""
    sym = symbol.strip().upper()
    try:
        import yfinance as yf
    except ImportError:
        return {
            "success": False,
            "symbol": sym,
            "error": "Python package 'yfinance' is not installed.",
            "timestamp": datetime.now(timezone.utc).isoformat()
        }

    try:
        ticker = yf.Ticker(sym)
        # Fetch 1y to have enough historical depth for SMA50 and RSI
        hist_df = ticker.history(period="1y")

        if hist_df.empty or "Close" not in hist_df.columns:
            return {
                "success": False,
                "symbol": sym,
                "error": f"No historical market data found for '{sym}'.",
                "timestamp": datetime.now(timezone.utc).isoformat()
            }

        # Name and currency resolution
        name = sym
        raw_currency = None
        try:
            fast_info = getattr(ticker, "fast_info", None)
            if fast_info:
                raw_currency = fast_info.get("currency", None)
        except Exception:
            pass
        try:
            info = ticker.info or {}
            name = info.get("shortName") or info.get("longName") or sym
            if not raw_currency:
                raw_currency = info.get("currency")
        except Exception:
            pass

        currency, divisor, raw_curr_label = normalize_currency_and_divisor(raw_currency, sym)
        if not currency:
            return {
                "success": False,
                "symbol": sym,
                "error": f"Unable to identify original currency metadata for '{sym}'.",
                "timestamp": datetime.now(timezone.utc).isoformat()
            }

        if divisor != 1.0:
            hist_df = hist_df.copy()
            hist_df["Close"] = hist_df["Close"] / divisor

        analysis = compute_technical_indicators(hist_df, period)
        if not analysis:
            return {
                "success": False,
                "symbol": sym,
                "error": f"Insufficient historical data points to compute analysis for '{sym}'.",
                "timestamp": datetime.now(timezone.utc).isoformat()
            }

        current_price = analysis["metrics"]["latest_close"]

        return {
            "success": True,
            "symbol": sym,
            "name": name,
            "currency": currency.upper(),
            "currency_symbol": get_currency_symbol(currency),
            "current_price": current_price,
            "period": period,
            "history": analysis["history"],
            "metrics": analysis["metrics"],
            "outlook": analysis["outlook"],
            "is_mock": False,
            "last_updated": datetime.now(timezone.utc).isoformat()
        }

    except Exception as e:
        return {
            "success": False,
            "symbol": sym,
            "error": f"Historical data retrieval failed for '{sym}': {str(e)}",
            "timestamp": datetime.now(timezone.utc).isoformat()
        }


def fetch_mock_history(symbol: str, period: str = "1y") -> dict:
    """Generate realistic mock historical series and indicators for offline testing."""
    import pandas as pd
    import numpy as np

    sym = symbol.strip().upper()
    mock_base = MOCK_DATABASE.get(sym)
    base_price = mock_base["price"] if mock_base else 150.00
    name = mock_base["name"] if mock_base else sym
    currency = mock_base["currency"] if mock_base else ("INR" if sym.endswith(".NS") else "USD")

    # Generate 120 weekdays of realistic historical prices
    dates = pd.bdate_range(end=datetime.now(timezone.utc), periods=120)
    np.random.seed(abs(hash(sym)) % 10000)

    # Mild upward or gentle oscillating trend
    trend = np.linspace(-0.05, 0.08, len(dates))
    noise = np.random.normal(0, 0.015, len(dates))
    multipliers = np.cumprod(1 + (trend / 100.0) + noise)
    prices = [round(float(base_price * (m / multipliers[-1])), 2) for m in multipliers]

    df = pd.DataFrame({"Close": prices}, index=dates)
    analysis = compute_technical_indicators(df, period)

    return {
        "success": True,
        "symbol": sym,
        "name": name,
        "currency": currency.upper(),
        "currency_symbol": get_currency_symbol(currency),
        "current_price": base_price,
        "period": period,
        "history": analysis["history"] if analysis else [],
        "metrics": analysis["metrics"] if analysis else {},
        "outlook": analysis["outlook"] if analysis else {},
        "is_mock": True,
        "last_updated": datetime.now(timezone.utc).isoformat()
    }


def fetch_fx_rate(base_currency: str, target_currency: str = "INR") -> dict:
    """Fetch live exchange rate from base_currency to target_currency using yfinance FX pair."""
    base = base_currency.strip().upper()
    target = target_currency.strip().upper()
    if base == target:
        return {"success": True, "base": base, "target": target, "rate": 1.0, "source": "identity"}

    try:
        import yfinance as yf
        pair_symbol = f"{base}{target}=X"
        ticker = yf.Ticker(pair_symbol)
        rate = None
        fast_info = getattr(ticker, "fast_info", None)
        if fast_info:
            rate = fast_info.get("last_price") or fast_info.get("previous_close")
        if rate is None or rate <= 0:
            hist = ticker.history(period="5d")
            if not hist.empty and "Close" in hist.columns:
                rate = float(hist["Close"].dropna().iloc[-1])

        if rate is not None and float(rate) > 0:
            return {
                "success": True,
                "base": base,
                "target": target,
                "rate": round(float(rate), 6),
                "source": f"yfinance:{pair_symbol}",
                "timestamp": datetime.now(timezone.utc).isoformat()
            }
        return {"success": False, "base": base, "target": target, "error": f"No FX quote found for {pair_symbol}."}
    except Exception as e:
        return {"success": False, "base": base, "target": target, "error": str(e)}


def _safe_float(val, divisor: float = 1.0):
    """Safely convert numeric/pandas values to rounded float or None."""
    try:
        import math
        if val is None:
            return None
        f = float(val)
        if math.isnan(f) or math.isinf(f):
            return None
        return round(f / divisor, 4 if abs(f / divisor) < 10 else 2)
    except Exception:
        return None


def search_tickers(query: str) -> dict:
    """Search Yahoo Finance equities by company name or ticker symbol."""
    q = (query or "").strip()
    if not q:
        return {"success": False, "error": "Please enter a company name or stock symbol."}

    try:
        import yfinance as yf
        results = []
        seen = set()

        if hasattr(yf, "Search"):
            try:
                sr = yf.Search(q, max_results=10)
                for item in (getattr(sr, "quotes", None) or []):
                    sym = (item.get("symbol") or "").strip().upper()
                    qtype = (item.get("quoteType") or "").upper()
                    if not sym or sym in seen:
                        continue
                    if qtype and qtype not in ("EQUITY", "ETF"):
                        continue
                    seen.add(sym)
                    results.append({
                        "symbol": sym,
                        "name": item.get("shortname") or item.get("longname") or sym,
                        "exchange": item.get("exchDisp") or item.get("exchange") or "",
                        "type": qtype or "EQUITY",
                        "sector": item.get("sector") or "",
                        "industry": item.get("industry") or ""
                    })
            except Exception:
                pass

        # Fallback: direct ticker validation if user typed exact symbol not returned by Search
        if not results and " " not in q:
            sym_try = q.upper()
            try:
                tk = yf.Ticker(sym_try)
                inf = tk.info or {}
                if inf.get("shortName") or inf.get("regularMarketPrice") or inf.get("currentPrice"):
                    results.append({
                        "symbol": sym_try,
                        "name": inf.get("shortName") or inf.get("longName") or sym_try,
                        "exchange": inf.get("exchange") or "",
                        "type": inf.get("quoteType") or "EQUITY",
                        "sector": inf.get("sector") or "",
                        "industry": inf.get("industry") or ""
                    })
            except Exception:
                pass

        if not results:
            return {
                "success": False,
                "query": q,
                "results": [],
                "error": f"No matching stocks found for '{q}'. Try a ticker like NVDA, MSFT, AAPL, RELIANCE.NS, or TCS.NS."
            }

        return {"success": True, "query": q, "results": results}
    except Exception as e:
        return {"success": False, "query": q, "results": [], "error": str(e)}


def fetch_news_for_symbol(symbol: str, company_name: str = "") -> list:
    """Fetch real recent news items from Yahoo Finance Search and RSS feeds. Never fabricates news."""
    items = []
    seen_links = set()

    # Source 1: yfinance Search news
    try:
        import yfinance as yf
        if hasattr(yf, "Search"):
            sr = yf.Search(symbol, news_count=8)
            for n in (getattr(sr, "news", None) or []):
                title = (n.get("title") or "").strip()
                link = (n.get("link") or "").strip()
                if not title or not link or link in seen_links:
                    continue
                seen_links.add(link)
                pub_ts = n.get("providerPublishTime")
                pub_str = ""
                if pub_ts:
                    try:
                        pub_str = datetime.fromtimestamp(int(pub_ts), tz=timezone.utc).strftime("%Y-%m-%d %H:%M UTC")
                    except Exception:
                        pub_str = ""
                items.append({
                    "title": title,
                    "summary": (n.get("summary") or "").strip(),
                    "published_at": pub_str,
                    "source": (n.get("publisher") or "Yahoo Finance").strip(),
                    "link": link
                })
    except Exception:
        pass

    # Source 2: Yahoo Finance RSS feed (adds descriptions and fills gaps if Search returned few)
    if len(items) < 6:
        try:
            import urllib.request
            import urllib.parse
            import xml.etree.ElementTree as ET
            import html as html_lib
            import re

            rss_url = f"https://feeds.finance.yahoo.com/rss/2.0/headline?s={urllib.parse.quote(symbol)}&region=US&lang=en-US"
            req = urllib.request.Request(rss_url, headers={"User-Agent": "Mozilla/5.0"})
            with urllib.request.urlopen(req, timeout=6) as resp:
                xml_bytes = resp.read()
            root = ET.fromstring(xml_bytes)
            for item in root.findall(".//item"):
                if len(items) >= 8:
                    break
                title = (item.findtext("title") or "").strip()
                link = (item.findtext("link") or "").strip()
                desc = (item.findtext("description") or "").strip()
                pub = (item.findtext("pubDate") or "").strip()
                if desc:
                    desc = html_lib.unescape(re.sub(r"<[^>]+>", "", desc)).strip()
                    if len(desc) > 220:
                        desc = desc[:217].rstrip() + "..."
                if not title or not link:
                    continue
                if link in seen_links:
                    # Enrich summary if missing
                    for existing in items:
                        if existing["link"] == link and not existing["summary"] and desc:
                            existing["summary"] = desc
                    continue
                seen_links.add(link)
                items.append({
                    "title": title,
                    "summary": desc,
                    "published_at": pub,
                    "source": "Yahoo Finance RSS",
                    "link": link
                })
        except Exception:
            pass

    return items[:8]


def _extract_income_trends(stmt_df, divisor: float = 1.0, is_quarterly: bool = False) -> list:
    """Extract Revenue & Net Income trends from yfinance income statement DataFrame."""
    trends = []
    try:
        if stmt_df is None or stmt_df.empty:
            return trends
        rev_row = None
        for cand in ("Total Revenue", "Operating Revenue", "Revenue"):
            if cand in stmt_df.index:
                rev_row = cand
                break
        ni_row = None
        for cand in ("Net Income", "Net Income Common Stockholders", "Net Income Continuous Operations"):
            if cand in stmt_df.index:
                ni_row = cand
                break

        cols = list(stmt_df.columns)[:4]
        for col in reversed(cols):
            period_label = col.strftime("%Y-%m-%d") if hasattr(col, "strftime") else str(col)[:10]
            if not is_quarterly and hasattr(col, "strftime"):
                period_label = "FY " + col.strftime("%Y")
            elif is_quarterly and hasattr(col, "strftime"):
                q_num = ((col.month - 1) // 3) + 1
                period_label = f"Q{q_num} {col.strftime('%Y')}"

            rev_val = _safe_float(stmt_df.loc[rev_row, col], divisor) if rev_row else None
            ni_val = _safe_float(stmt_df.loc[ni_row, col], divisor) if ni_row else None
            if rev_val is not None or ni_val is not None:
                trends.append({
                    "period": period_label,
                    "revenue": rev_val,
                    "net_income": ni_val
                })
    except Exception:
        pass
    return trends


def fetch_comprehensive_stock_research(query_or_symbol: str, period: str = "1m") -> dict:
    """
    Fetch complete company overview, multi-timeframe price series, full technical indicators
    (SMA20/50/200, EMA20/50, RSI14, MACD, Bollinger Bands, Historical Volatility),
    financials & quarterly/annual trends, and real company news for ANY market stock.
    """
    import numpy as np
    import pandas as pd

    try:
        import yfinance as yf
    except ImportError:
        return {"success": False, "error": "Python package 'yfinance' is not installed."}

    raw_q = (query_or_symbol or "").strip()
    if not raw_q:
        return {"success": False, "error": "Please enter a company name or ticker symbol."}

    # Resolve symbol: if spaces or lowercase name query, search first
    sym = raw_q.upper()
    if " " in raw_q or (not raw_q.isupper() and "." not in raw_q and len(raw_q) > 5):
        sr = search_tickers(raw_q)
        if sr.get("success") and sr.get("results"):
            sym = sr["results"][0]["symbol"]
    else:
        # Try direct ticker first; fallback to search if no price/info found
        try:
            test_info = yf.Ticker(sym).info or {}
            if not (test_info.get("shortName") or test_info.get("regularMarketPrice") or test_info.get("currentPrice")):
                sr = search_tickers(raw_q)
                if sr.get("success") and sr.get("results"):
                    sym = sr["results"][0]["symbol"]
        except Exception:
            sr = search_tickers(raw_q)
            if sr.get("success") and sr.get("results"):
                sym = sr["results"][0]["symbol"]

    try:
        ticker = yf.Ticker(sym)
        fast_info = getattr(ticker, "fast_info", None)
        info = {}
        try:
            info = ticker.info or {}
        except Exception:
            info = {}

        # Currency detection (same subunit-safe logic, never assumes USD)
        raw_currency = (fast_info.get("currency", None) if fast_info else None) or info.get("currency")
        currency, divisor, raw_curr_label = normalize_currency_and_divisor(raw_currency, sym)
        if not currency:
            return {"success": False, "symbol": sym, "error": f"Unable to find stock data or currency metadata for '{query_or_symbol}'."}

        # Fetch daily history (2y, or 5y if 5y chart requested) for full SMA200/MACD/BB accuracy
        p_norm = period.strip().lower()
        hist_fetch_period = "5y" if p_norm == "5y" else "2y"
        daily_df = ticker.history(period=hist_fetch_period)
        if daily_df.empty or "Close" not in daily_df.columns:
            return {"success": False, "symbol": sym, "error": f"No historical market data available for '{sym}'."}

        if divisor != 1.0:
            daily_df = daily_df.copy()
            for col_name in ("Open", "High", "Low", "Close"):
                if col_name in daily_df.columns:
                    daily_df[col_name] = daily_df[col_name] / divisor

        close = daily_df["Close"].dropna()
        total_pts = len(close)
        if total_pts < 2:
            return {"success": False, "symbol": sym, "error": f"Insufficient market data for '{sym}'."}

        # Technical Indicators on Daily Close Series
        sma20_s = close.rolling(window=20, min_periods=20).mean()
        sma50_s = close.rolling(window=50, min_periods=50).mean()
        sma200_s = close.rolling(window=200, min_periods=200).mean()
        ema20_s = close.ewm(span=20, adjust=False).mean()
        ema50_s = close.ewm(span=50, adjust=False).mean()

        # Bollinger Bands (20-day SMA +/- 2 SD)
        std20_s = close.rolling(window=20, min_periods=20).std()
        bb_upper_s = sma20_s + (2.0 * std20_s)
        bb_lower_s = sma20_s - (2.0 * std20_s)

        # RSI (14)
        delta = close.diff()
        gain = delta.clip(lower=0)
        loss = -1 * delta.clip(upper=0)
        avg_gain = gain.rolling(window=14, min_periods=14).mean()
        avg_loss = loss.rolling(window=14, min_periods=14).mean()
        rs = avg_gain / avg_loss.replace(0, np.nan)
        rsi_s = 100 - (100 / (1 + rs))

        # MACD (12, 26, 9)
        ema12_s = close.ewm(span=12, adjust=False).mean()
        ema26_s = close.ewm(span=26, adjust=False).mean()
        macd_s = ema12_s - ema26_s
        macd_signal_s = macd_s.ewm(span=9, adjust=False).mean()
        macd_hist_s = macd_s - macd_signal_s

        # Historical Volatility (annualized)
        daily_ret = close.pct_change().dropna()
        vol_annual = float(daily_ret.std() * np.sqrt(252) * 100) if len(daily_ret) > 2 else None

        # Determine chart data points for the requested timeframe
        chart_points = []
        if p_norm == "1d":
            intraday_df = ticker.history(period="1d", interval="5m")
            if not intraday_df.empty and "Close" in intraday_df.columns:
                if divisor != 1.0:
                    intraday_df = intraday_df.copy()
                    intraday_df["Close"] = intraday_df["Close"] / divisor
                for dt, row in intraday_df.iterrows():
                    dt_str = dt.strftime("%H:%M") if hasattr(dt, "strftime") else str(dt)[11:16]
                    chart_points.append({
                        "date": dt_str,
                        "close": round(float(row["Close"]), 2) if pd.notnull(row["Close"]) else None,
                        "sma20": None,
                        "sma50": None,
                        "sma200": None,
                        "ema20": None,
                        "bb_upper": None,
                        "bb_lower": None
                    })

        if not chart_points:
            max_dt = daily_df.index.max()
            days_map = {"1d": 1, "7d": 7, "1m": 30, "30d": 30, "3m": 90, "90d": 90, "6m": 180, "1y": 365, "5y": 1825}
            lookback_days = days_map.get(p_norm, 30)
            target_df = daily_df[daily_df.index >= (max_dt - pd.Timedelta(days=lookback_days))]
            if len(target_df) < 2:
                target_df = daily_df.tail(5)
            # For 5y downsample cleanly to max ~260 points while preserving latest bar
            if p_norm == "5y" and len(target_df) > 260:
                step = max(1, len(target_df) // 250)
                sampled = target_df.iloc[::step]
                if target_df.index[-1] not in sampled.index:
                    sampled = pd.concat([sampled, target_df.iloc[[-1]]])
                target_df = sampled

            for dt, row in target_df.iterrows():
                dt_str = dt.strftime("%Y-%m-%d") if hasattr(dt, "strftime") else str(dt)[:10]
                chart_points.append({
                    "date": dt_str,
                    "close": round(float(row["Close"]), 2) if pd.notnull(row["Close"]) else None,
                    "sma20": round(float(sma20_s.loc[dt]), 2) if (dt in sma20_s and pd.notnull(sma20_s.loc[dt])) else None,
                    "sma50": round(float(sma50_s.loc[dt]), 2) if (dt in sma50_s and pd.notnull(sma50_s.loc[dt])) else None,
                    "sma200": round(float(sma200_s.loc[dt]), 2) if (dt in sma200_s and pd.notnull(sma200_s.loc[dt])) else None,
                    "ema20": round(float(ema20_s.loc[dt]), 2) if (dt in ema20_s and pd.notnull(ema20_s.loc[dt])) else None,
                    "bb_upper": round(float(bb_upper_s.loc[dt]), 2) if (dt in bb_upper_s and pd.notnull(bb_upper_s.loc[dt])) else None,
                    "bb_lower": round(float(bb_lower_s.loc[dt]), 2) if (dt in bb_lower_s and pd.notnull(bb_lower_s.loc[dt])) else None,
                })

        # Latest price & overview fields
        latest_close = float(close.iloc[-1])
        live_price = _safe_float(
            (fast_info.get("last_price") if fast_info else None)
            or info.get("currentPrice")
            or info.get("regularMarketPrice"),
            divisor
        ) or round(latest_close, 2)

        prev_close = _safe_float(
            (fast_info.get("previous_close") if fast_info else None)
            or info.get("previousClose")
            or (float(close.iloc[-2]) * divisor if len(close) > 1 else None),
            divisor
        )
        day_change = round(live_price - prev_close, 2) if (prev_close and prev_close > 0) else 0.0
        day_change_pct = round((day_change / prev_close) * 100, 2) if (prev_close and prev_close > 0) else 0.0

        day_high = _safe_float(info.get("dayHigh") or (fast_info.get("day_high") if fast_info else None), divisor)
        day_low = _safe_float(info.get("dayLow") or (fast_info.get("day_low") if fast_info else None), divisor)
        w52_high = _safe_float(info.get("fiftyTwoWeekHigh") or (fast_info.get("year_high") if fast_info else None), divisor)
        w52_low = _safe_float(info.get("fiftyTwoWeekLow") or (fast_info.get("year_low") if fast_info else None), divisor)

        # Fallback 52w high/low from daily history if info missed them
        if w52_high is None and total_pts >= 10:
            w52_high = round(float(close.tail(252).max()), 2)
        if w52_low is None and total_pts >= 10:
            w52_low = round(float(close.tail(252).min()), 2)

        # Financials note: marketCap, totalRevenue, netIncomeToCommon in yfinance info are already in major reporting currency (not GBp pence),
        # while EPS & dividendRate are per-share; handle safely
        ex_div_raw = info.get("exDividendDate")
        ex_div_str = None
        if isinstance(ex_div_raw, (int, float)) and ex_div_raw > 0:
            try:
                ex_div_str = datetime.fromtimestamp(int(ex_div_raw), tz=timezone.utc).strftime("%Y-%m-%d")
            except Exception:
                ex_div_str = None

        inc_stmt = None
        q_inc_stmt = None
        try:
            inc_stmt = ticker.income_stmt
        except Exception:
            pass
        try:
            q_inc_stmt = ticker.quarterly_income_stmt
        except Exception:
            pass

        fin_currency = (info.get("financialCurrency") or currency).upper()

        overview = {
            "symbol": sym,
            "name": info.get("shortName") or info.get("longName") or sym,
            "description": info.get("longBusinessSummary") or "",
            "sector": info.get("sector") or "",
            "industry": info.get("industry") or "",
            "exchange": info.get("fullExchangeName") or info.get("exchange") or "",
            "website": info.get("website") or "",
            "current_price": round(live_price, 2),
            "previous_close": round(prev_close, 2) if prev_close is not None else None,
            "change": day_change,
            "change_percent": day_change_pct,
            "day_high": day_high,
            "day_low": day_low,
            "fifty_two_week_high": w52_high,
            "fifty_two_week_low": w52_low,
            "market_cap": _safe_float(info.get("marketCap"), 1.0),
            "volume": info.get("volume") or info.get("regularMarketVolume") or (int(daily_df["Volume"].iloc[-1]) if "Volume" in daily_df.columns else None),
            "currency": currency,
            "raw_currency": raw_curr_label,
            "currency_symbol": get_currency_display_symbol(currency) if "get_currency_display_symbol" in globals() else get_currency_symbol(currency),
        }

        technicals = {
            "latest_close": round(latest_close, 2),
            "sma20": round(float(sma20_s.iloc[-1]), 2) if pd.notnull(sma20_s.iloc[-1]) else None,
            "sma50": round(float(sma50_s.iloc[-1]), 2) if pd.notnull(sma50_s.iloc[-1]) else None,
            "sma200": round(float(sma200_s.iloc[-1]), 2) if pd.notnull(sma200_s.iloc[-1]) else None,
            "ema20": round(float(ema20_s.iloc[-1]), 2) if pd.notnull(ema20_s.iloc[-1]) else None,
            "ema50": round(float(ema50_s.iloc[-1]), 2) if pd.notnull(ema50_s.iloc[-1]) else None,
            "rsi14": round(float(rsi_s.dropna().iloc[-1]), 2) if not rsi_s.dropna().empty else None,
            "macd": round(float(macd_s.iloc[-1]), 2) if pd.notnull(macd_s.iloc[-1]) else None,
            "macd_signal": round(float(macd_signal_s.iloc[-1]), 2) if pd.notnull(macd_signal_s.iloc[-1]) else None,
            "macd_hist": round(float(macd_hist_s.iloc[-1]), 2) if pd.notnull(macd_hist_s.iloc[-1]) else None,
            "bb_upper": round(float(bb_upper_s.iloc[-1]), 2) if pd.notnull(bb_upper_s.iloc[-1]) else None,
            "bb_middle": round(float(sma20_s.iloc[-1]), 2) if pd.notnull(sma20_s.iloc[-1]) else None,
            "bb_lower": round(float(bb_lower_s.iloc[-1]), 2) if pd.notnull(bb_lower_s.iloc[-1]) else None,
            "volatility_annualized": round(vol_annual, 2) if vol_annual is not None else None,
            "period_change_pct": round(((chart_points[-1]["close"] - chart_points[0]["close"]) / chart_points[0]["close"]) * 100, 2) if (chart_points and chart_points[0]["close"] and chart_points[-1]["close"]) else None,
            "total_trading_days": total_pts,
        }

        financials = {
            "financial_currency": fin_currency,
            "revenue": _safe_float(info.get("totalRevenue"), 1.0),
            "net_income": _safe_float(info.get("netIncomeToCommon"), 1.0),
            "eps": _safe_float(info.get("trailingEps"), divisor),
            "forward_eps": _safe_float(info.get("forwardEps"), divisor),
            "pe_ratio": _safe_float(info.get("trailingPE"), 1.0),
            "forward_pe": _safe_float(info.get("forwardPE"), 1.0),
            "debt_to_equity": _safe_float(info.get("debtToEquity"), 1.0),
            "profit_margins_pct": round(float(info["profitMargins"]) * 100, 2) if info.get("profitMargins") is not None else None,
            "operating_margins_pct": round(float(info["operatingMargins"]) * 100, 2) if info.get("operatingMargins") is not None else None,
            "roe_pct": round(float(info["returnOnEquity"]) * 100, 2) if info.get("returnOnEquity") is not None else None,
            "dividend_rate": _safe_float(info.get("dividendRate"), divisor),
            "dividend_yield_pct": round(float(info["dividendYield"]), 2) if info.get("dividendYield") is not None else None,
            "ex_dividend_date": ex_div_str,
            "annual_trends": _extract_income_trends(inc_stmt, 1.0, False),
            "quarterly_trends": _extract_income_trends(q_inc_stmt, 1.0, True),
        }

        news = fetch_news_for_symbol(sym, overview["name"])

        return {
            "success": True,
            "symbol": sym,
            "period": p_norm,
            "currency": currency,
            "overview": overview,
            "chart": chart_points,
            "technicals": technicals,
            "financials": financials,
            "news": news,
            "last_updated": datetime.now(timezone.utc).isoformat()
        }

    except Exception as e:
        return {
            "success": False,
            "symbol": sym,
            "error": f"Market research retrieval failed for '{sym}': {str(e)}"
        }


def main():
    parser = argparse.ArgumentParser(description="Fetch stock market data via yfinance")
    parser.add_argument("symbol", nargs="?", default="", help="Stock ticker symbol (e.g., AAPL, RELIANCE.NS)")
    parser.add_argument("--batch", help="Comma-separated list of symbols to fetch")
    parser.add_argument("--fx", help="Fetch exchange rate from CURRENCY to INR (e.g., --fx USD)")
    parser.add_argument("--search", help="Search Yahoo Finance tickers by company name or symbol")
    parser.add_argument("--research", action="store_true", help="Fetch full company research, indicators, financials, and news")
    parser.add_argument("--history", action="store_true", help="Fetch historical data, indicators, and outlook")
    parser.add_argument("--period", default="30d", help="Historical timeframe (1d, 7d, 1m, 3m, 6m, 1y, 5y)")
    parser.add_argument("--mock", action="store_true", help="Force mock data return for testing")

    args = parser.parse_args()

    # Mode 0A: FX Rate lookup via yfinance
    if args.fx:
        result = fetch_fx_rate(args.fx, "INR")
        print(json.dumps(result, indent=2))
        if not result.get("success"):
            sys.exit(1)
        return

    # Mode 0B: Search tickers by company name or symbol
    if args.search:
        result = search_tickers(args.search)
        print(json.dumps(result, indent=2))
        if not result.get("success"):
            sys.exit(1)
        return

    # Mode 0C: Comprehensive individual stock market research
    if args.research:
        query_val = args.symbol.strip()
        if not query_val:
            print(json.dumps({"success": False, "error": "No stock symbol or company name provided."}))
            sys.exit(1)
        result = fetch_comprehensive_stock_research(query_val, args.period)
        print(json.dumps(result, indent=2))
        if not result.get("success"):
            sys.exit(1)
        return

    # Mode 1: Historical Data & Technical Analysis
    if args.history:
        symbol = args.symbol.strip().upper()
        if not symbol:
            print(json.dumps({
                "success": False,
                "error": "No stock symbol provided for history.",
                "timestamp": datetime.now(timezone.utc).isoformat()
            }))
            sys.exit(1)

        if args.mock:
            result = fetch_mock_history(symbol, args.period)
        else:
            result = fetch_live_history(symbol, args.period)
            if not result.get("success") and symbol in MOCK_DATABASE:
                mock_res = fetch_mock_history(symbol, args.period)
                mock_res["fallback_triggered"] = True
                mock_res["original_error"] = result.get("error")
                result = mock_res

        print(json.dumps(result, indent=2))
        if not result.get("success"):
            sys.exit(1)
        return

    # Mode 2: Batch quotes
    if args.batch:
        symbols = [s.strip().upper() for s in args.batch.split(",") if s.strip()]
        results = {}
        for s in symbols:
            if args.mock:
                results[s] = fetch_mock_stock(s)
            else:
                res = fetch_live_stock(s)
                if not res.get("success") and s in MOCK_DATABASE:
                    mock_res = fetch_mock_stock(s)
                    mock_res["fallback_triggered"] = True
                    results[s] = mock_res
                else:
                    results[s] = res

        print(json.dumps({"success": True, "batch": results}, indent=2))
        return

    # Mode 3: Single stock quote (Existing default)
    symbol = args.symbol.strip().upper()
    if not symbol:
        print(json.dumps({
            "success": False,
            "error": "No stock symbol provided.",
            "timestamp": datetime.now(timezone.utc).isoformat()
        }))
        sys.exit(1)

    if args.mock:
        result = fetch_mock_stock(symbol)
    else:
        result = fetch_live_stock(symbol)
        if not result.get("success") and symbol in MOCK_DATABASE:
            mock_res = fetch_mock_stock(symbol)
            mock_res["fallback_triggered"] = True
            mock_res["original_error"] = result.get("error")
            result = mock_res

    print(json.dumps(result, indent=2))
    if not result.get("success"):
        sys.exit(1)


if __name__ == "__main__":
    main()
