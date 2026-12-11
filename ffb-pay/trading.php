<?php
ini_set('display_errors', 0); 
error_reporting(0);

// ==========================================
// 1. SECURE ENVIRONMENT LOADER & SESSION
// ==========================================
$envFile = __DIR__ . '/.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue;
        if (strpos($line, '=') === false) continue;
        list($name, $value) = explode('=', $line, 2);
        $_ENV[trim($name)] = trim($value);
    }
}

if (session_status() === PHP_SESSION_NONE) {
    session_save_path(sys_get_temp_dir());
    session_start();
}

// === FORCE RESET ===
if (isset($_GET['reset'])) {
    session_destroy();
    if(file_exists(__DIR__ . '/ffb_terminal.db')) { @unlink(__DIR__ . '/ffb_terminal.db'); }
    header("Location: index.php");
    exit;
}

// === MODE SWITCHER LOGIC ===
if (isset($_GET['toggle_mode'])) {
    $_SESSION['is_demo'] = !($_SESSION['is_demo'] ?? true);
    $_SESSION['usd_balance'] = 0.00; 
    $_SESSION['btc_balance'] = 0.00000000;
    $_SESSION['open_binary'] = []; 
    $_SESSION['last_balance_fetch'] = 0;
    header("Location: index.php");
    exit;
}

// ==========================================
// 2. DATABASE SETUP (SQLite)
// ==========================================
$dbFile = __DIR__ . '/ffb_terminal.db';
try {
    $db = new PDO('sqlite:' . $dbFile);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec("CREATE TABLE IF NOT EXISTS trades (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        type TEXT, entry_price REAL, amount_btc REAL,
        status TEXT DEFAULT 'OPEN', pnl REAL DEFAULT 0,
        created_at TEXT, closed_at TEXT
    )");
} catch (Exception $e) {}

if (!isset($_SESSION['usd_balance'])) {
    $_SESSION['usd_balance'] = 0.00; 
    $_SESSION['btc_balance'] = 0.00000000;
    $_SESSION['open_trade'] = null;
    $_SESSION['open_binary'] = []; 
    $_SESSION['chat_history'] = [];
    $_SESSION['last_balance_fetch'] = 0;
    $_SESSION['price_alerts'] = [];
    $_SESSION['is_demo'] = true; 
}
if (!isset($_SESSION['open_binary'])) { $_SESSION['open_binary'] = []; }

$view = $_GET['view'] ?? 'terminal';
$page = $_GET['page'] ?? '';
$isDemo = $_SESSION['is_demo'];

// ==========================================
// 3. BYBIT API CONFIG & BALANCE FETCHER
// ==========================================
function getApiCredentials($isDemo) {
    if ($isDemo) {
        return ['key' => $_ENV['BYBIT_DEMO_API_KEY'] ?? '', 'secret' => $_ENV['BYBIT_DEMO_SECRET_KEY'] ?? '', 'url' => 'https://api-demo.bybit.com'];
    } else {
        return ['key' => $_ENV['BYBIT_API_KEY'] ?? '', 'secret' => $_ENV['BYBIT_SECRET_KEY'] ?? '', 'url' => 'https://api.bybit.com'];
    }
}

function getBybitBalance($isDemo) {
    $creds = getApiCredentials($isDemo);
    $apiKey = $creds['key']; $apiSecret = $creds['secret']; $baseUrl = $creds['url'];
    if (empty($apiKey) || empty($apiSecret)) return ['error' => 'Missing API Keys'];
    $timeCh = curl_init($baseUrl . "/v5/market/time");
    curl_setopt($timeCh, CURLOPT_RETURNTRANSFER, true); curl_setopt($timeCh, CURLOPT_TIMEOUT, 5);
    $timeResponse = curl_exec($timeCh); curl_close($timeCh);
    if(!$timeResponse) return ['error' => 'Connection failed'];
    $timeResult = json_decode($timeResponse, true);
    $timestamp = isset($timeResult['time']) ? $timeResult['time'] : round(microtime(true) * 1000);
    $recvWindow = "20000"; $queryString = "accountType=UNIFIED";
    $signatureStr = $timestamp . $apiKey . $recvWindow . $queryString;
    $signature = hash_hmac('sha256', $signatureStr, $apiSecret);
    $endpoint = $baseUrl . "/v5/account/wallet-balance?" . $queryString;
    $ch = curl_init($endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-BAPI-API-KEY: ' . $apiKey, 'X-BAPI-SIGN: ' . $signature, 'X-BAPI-TIMESTAMP: ' . $timestamp, 'X-BAPI-RECV-WINDOW: ' . $recvWindow, 'X-BAPI-SIGN-TYPE: 2', 'Content-Type: application/json']);
    $response = curl_exec($ch); curl_close($ch);
    if(!$response) return ['error' => 'Fetch failed'];
    $result = json_decode($response, true);
    if (isset($result['retCode']) && $result['retCode'] === 0) {
        $usd = 0.00; $btc = 0.00000000;
        $coins = $result['result']['list'][0]['coin'] ?? [];
        foreach ($coins as $coin) {
            if ($coin['coin'] === 'USDT' || $coin['coin'] === 'USDC') { $usd += floatval($coin['walletBalance']); }
            if ($coin['coin'] === 'BTC') { $btc += floatval($coin['walletBalance']); }
        }
        return ['usd' => $usd, 'btc' => $btc];
    }
    return ['error' => 'API Rejected'];
}

$balanceError = null;
if (time() - $_SESSION['last_balance_fetch'] > 15) {
    $liveBal = getBybitBalance($isDemo);
    if (isset($liveBal['error'])) { $balanceError = $liveBal['error']; } 
    else if ($liveBal !== null) { $_SESSION['usd_balance'] = $liveBal['usd']; $_SESSION['btc_balance'] = $liveBal['btc']; }
    $_SESSION['last_balance_fetch'] = time();
}

// ==========================================
// 4. UPGRADED QUANT ENGINE & AI
// ==========================================
class FFB_Quant_Engine {
    private function getKlines($interval, $limit = 100) {
        $ch = curl_init("https://api.binance.com/api/v3/klines?symbol=BTCUSDT&interval={$interval}&limit={$limit}");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0'); curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        $response = curl_exec($ch); curl_close($ch); return json_decode($response, true);
    }
    private function calculateEMA($prices, $period) {
        $k = 2 / ($period + 1); $ema = $prices[0];
        foreach ($prices as $price) { $ema = ($price - $ema) * $k + $ema; }
        return $ema;
    }
    private function calculateRSI($prices, $period = 14) {
        $gains = 0; $losses = 0;
        for ($i = count($prices) - $period; $i < count($prices); $i++) {
            $diff = $prices[$i] - $prices[$i-1];
            if ($diff >= 0) $gains += $diff; else $losses -= $diff;
        }
        $rs = $gains / ($losses ?: 1); return 100 - (100 / (1 + $rs));
    }
    public function analyze() {
        $tf1m = $this->getKlines('1m', 50); $tf5m = $this->getKlines('5m', 50);
        if (!$tf1m || !$tf5m) return ['error' => 'API Limit'];
        $close1m = array_map(fn($k) => (float)$k[4], $tf1m); $close5m = array_map(fn($k) => (float)$k[4], $tf5m);
        $currentPrice = end($close1m);
        $ema9_1m = $this->calculateEMA($close1m, 9); $ema21_1m = $this->calculateEMA($close1m, 21);
        $trend1m = $ema9_1m > $ema21_1m ? 'BULL' : 'BEAR'; 
        $ema9_5m = $this->calculateEMA($close5m, 9); $ema21_5m = $this->calculateEMA($close5m, 21);
        $trend5m = $ema9_5m > $ema21_5m ? 'BULL' : 'BEAR';
        $rsi = $this->calculateRSI($close1m);
        $signal = "WAIT"; $status = "SCANNING"; $confidence = 50; $reason = "Analyzing...";
        
        if ($trend1m === 'BULL' && $trend5m === 'BULL') { $signal = "BUY"; $confidence = 85; $reason = "Strong BULLISH momentum on 1m and 5m."; $status = "CONFIRMED"; } 
        elseif ($trend1m === 'BEAR' && $trend5m === 'BEAR') { $signal = "SELL"; $confidence = 85; $reason = "Strong BEARISH momentum on 1m and 5m."; $status = "CONFIRMED"; } 
        else { $signal = "WAIT"; $reason = "Conflicting timeframes. High risk of chop."; $confidence = 30; }
        if ($rsi > 75) { $reason .= " Warning: Overbought RSI."; if($signal == 'BUY') $status = 'SETUP'; }
        elseif ($rsi < 25) { $reason .= " Warning: Oversold RSI."; if($signal == 'SELL') $status = 'SETUP'; }
        return ['signal' => $signal, 'status' => $status, 'confidence' => round($confidence), 'reason' => $reason, 'price' => $currentPrice, 'rsi' => round($rsi, 1)];
    }
}
if (isset($_GET['action']) && $_GET['action'] === 'analyze') { $engine = new FFB_Quant_Engine(); echo json_encode($engine->analyze()); exit; }

// ==========================================
// 5. SMART GROQ CHAT (PROFESSOR FELIX)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'chat') {
    $userMessage = trim($_POST['message']); $currentTf = $_POST['timeframe'] ?? '1m'; $imageData = $_POST['image_data'] ?? ''; $apiKey = $_ENV['GROQ_API_KEY'] ?? '';
    if (empty($apiKey)) { echo json_encode(["reply" => "Mr. Felix, please add your Groq API key."]); exit; }
    $userContent = [];
    if (!empty($userMessage)) { $userContent[] = ["type" => "text", "text" => $userMessage]; } else if (empty($imageData)) { $userContent[] = ["type" => "text", "text" => "Analyze this chart."]; }
    if (!empty($imageData)) { $userContent[] = ["type" => "image_url", "image_url" => ["url" => $imageData]]; }
    $_SESSION['chat_history'][] = ["role" => "user", "content" => $userMessage ?: "[Image Uploaded]"];
    $systemPrompt = "You are Professor Felix, Mr. Felix's elite quantitative trading advisor and senior software engineer. Address him as Mr. Felix. Keep answers highly intelligent, precise, and actionable. Do not use markdown like ** or #. Use plain text. Current timeframe: {$currentTf}. You are running inside his custom PHP terminal.";
    $data = [ "model" => "qwen/qwen3.8-27b", "messages" => array_merge([["role" => "system", "content" => $systemPrompt]], array_slice($_SESSION['chat_history'], -5), [["role" => "user", "content" => $userContent]]), "max_tokens" => 900 ];
    $ch = curl_init("https://api.groq.com/openai/v1/chat/completions");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey]);
    $response = curl_exec($ch); curl_close($ch); $result = json_decode($response, true);
    if (isset($result['choices'][0]['message']['content'])) { $reply = $result['choices'][0]['message']['content']; $_SESSION['chat_history'][] = ["role" => "assistant", "content" => $reply]; echo json_encode(["reply" => $reply]); } else { echo json_encode(["reply" => "Error connecting to AI."]); }
    exit;
}

// ==========================================
// 6. BYBIT SPOT TRADING LOGIC
// ==========================================
function executeBybitSpot($side, $amount, $currentPrice, $isDemo) {
    $creds = getApiCredentials($isDemo); $apiKey = $creds['key']; $apiSecret = $creds['secret']; $baseUrl = $creds['url'];
    if (empty($apiKey) || empty($apiSecret)) return ["success" => false, "message" => "Missing API Keys"];
    $timeResult = json_decode(file_get_contents($baseUrl . "/v5/market/time"), true);
    $timestamp = isset($timeResult['time']) ? $timeResult['time'] : round(microtime(true) * 1000);
    $recvWindow = "20000"; $endpoint = $baseUrl . "/v5/order/create"; 
    $params = ["category" => "spot", "symbol" => "BTCUSDT", "side" => strtoupper($side), "orderType" => "Market"];
    if (strtoupper($side) === 'BUY') {
        $qtyString = number_format((float)$amount, 2, '.', ''); $params['qty'] = $qtyString; $params['marketUnit'] = "quoteCoin";
    } else {
        $btcQty = (float)$amount * 0.999; $btcQty = floor($btcQty * 1000000) / 1000000; $qtyString = number_format($btcQty, 6, '.', ''); 
        if ((float)$qtyString <= 0) return ["success" => false, "message" => "Trade amount too small to sell."];
        $params['qty'] = $qtyString;
    }
    $paramStr = json_encode($params); $signatureStr = $timestamp . $apiKey . $recvWindow . $paramStr; $signature = hash_hmac('sha256', $signatureStr, $apiSecret);
    $ch = curl_init($endpoint); curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $paramStr);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-BAPI-API-KEY: ' . $apiKey, 'X-BAPI-SIGN: ' . $signature, 'X-BAPI-TIMESTAMP: ' . $timestamp, 'X-BAPI-RECV-WINDOW: ' . $recvWindow, 'X-BAPI-SIGN-TYPE: 2', 'Content-Type: application/json']);
    $response = curl_exec($ch); curl_close($ch); $result = json_decode($response, true);
    if (isset($result['retCode']) && $result['retCode'] === 0) {
        $btcAmount = (strtoupper($side) === 'BUY') ? round($amount / $currentPrice, 6) : $amount;
        return ["success" => true, "message" => ($isDemo ? "DEMO" : "LIVE") . " EXECUTED!", "btc_amount" => $btcAmount];
    }
    return ["success" => false, "message" => "Bybit Error: " . ($result['retMsg'] ?? 'Unknown')];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] !== 'chat') {
    $action = $_POST['action']; $current_price = floatval($_POST['current_price'] ?? 60000); $trade_amount = floatval($_POST['stake'] ?? 10); 
    if ($action === 'binary_call' || $action === 'buy') {
        if ($_SESSION['usd_balance'] >= $trade_amount && $trade_amount > 0) {
            $tradeResult = executeBybitSpot("Buy", $trade_amount, $current_price, $isDemo);
            if ($tradeResult['success']) {
                $btc_bought = $tradeResult['btc_amount']; $tradeId = uniqid();
                $_SESSION['usd_balance'] -= $trade_amount; $_SESSION['btc_balance'] += $btc_bought;
                $_SESSION['open_binary'][$tradeId] = ['id' => $tradeId, 'direction' => 'BUY', 'entry_price' => $current_price, 'stake' => $trade_amount, 'btc_amount' => $btc_bought];
                $message = $tradeResult['message']; $messageType = "success";
            } else { $message = $tradeResult['message']; $messageType = "error"; }
        } else { $message = "Insufficient USDT."; $messageType = "error"; }
    } elseif ($action === 'binary_put' || $action === 'sell') {
        if ($_SESSION['btc_balance'] > 0) {
            $btc_to_sell = $_SESSION['btc_balance']; $tradeResult = executeBybitSpot("Sell", $btc_to_sell, $current_price, $isDemo);
            if ($tradeResult['success']) {
                $usd_earned = $btc_to_sell * $current_price; $_SESSION['usd_balance'] += $usd_earned; $_SESSION['btc_balance'] = 0; $_SESSION['open_binary'] = []; 
                $message = $tradeResult['message']; $messageType = "success";
            } else { $message = $tradeResult['message']; $messageType = "error"; }
        } else { $message = "No BTC balance."; $messageType = "error"; }
    } elseif ($action === 'cash_out_binary') {
        $tradeId = $_POST['trade_id'] ?? '';
        if (isset($_SESSION['open_binary'][$tradeId])) {
            $bet = $_SESSION['open_binary'][$tradeId]; $tradeResult = executeBybitSpot("Sell", $bet['btc_amount'], $current_price, $isDemo);
            if ($tradeResult['success']) {
                $usd_earned = $bet['btc_amount'] * $current_price; $_SESSION['usd_balance'] += $usd_earned; unset($_SESSION['open_binary'][$tradeId]); 
                $message = "POSITION CLOSED! Added $" . number_format($usd_earned, 2) . " to balance."; $messageType = "success";
            } else { $message = "Failed: " . $tradeResult['message']; $messageType = "error"; }
        }
    }
    if (isset($_POST['ajax'])) { header('Content-Type: application/json'); echo json_encode(["success" => ($messageType === "success"), "message" => $message, "open_binary" => $_SESSION['open_binary']]); exit; }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="theme-color" content="#000000">
    <link rel="manifest" href="manifest.json">
    <title>FFB Quant Terminal</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- TRADINGVIEW LIGHTWEIGHT CHARTS LIBRARY -->
    <script src="https://unpkg.com/lightweight-charts/dist/lightweight-charts.standalone.production.js"></script>
    <style>
        :root { 
            --bg-base: #000000; --bg-panel: #111318; --bg-hover: #1a1d24; --border-color: #232730; 
            --text-main: #ffffff; --text-muted: #8b95a5; --accent-green: #0ecb81; --accent-red: #f6465d; 
            --accent-blue: #2962ff; --accent-gold: #f3ba2f; --font-main: 'Inter', sans-serif; --font-mono: 'JetBrains Mono', monospace;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: var(--font-main); -webkit-tap-highlight-color: transparent; }
        body { background-color: var(--bg-base); color: var(--text-main); height: 100vh; height: 100dvh; display: flex; flex-direction: column; overflow: hidden; font-size: 13px; padding-bottom: env(safe-area-inset-bottom); }
        
        /* BYBIT TOP BAR & NAVIGATION */
        .bybit-top-nav { display: flex; justify-content: space-between; align-items: center; padding: 10px 15px; background: var(--bg-base); flex-shrink: 0; }
        .bybit-top-nav .nav-text { font-size: 15px; font-weight: 600; color: var(--text-muted); cursor: pointer; }
        .bybit-top-nav .nav-text.active { color: var(--text-main); font-weight: 700; }
        
        .main-content { flex: 1; overflow-y: auto; padding: 15px; display: flex; flex-direction: column; gap: 15px; }
        
        /* BYBIT BOTTOM BAR */
        .bybit-bottom-bar { position: fixed; bottom: 0; left: 0; width: 100%; background: var(--bg-base); border-top: 1px solid var(--border-color); display: flex; justify-content: space-around; padding: 8px 0; padding-bottom: calc(8px + env(safe-area-inset-bottom)); z-index: 1000; }
        .bybit-bottom-item { display: flex; flex-direction: column; align-items: center; gap: 4px; color: var(--text-muted); text-decoration: none; font-size: 11px; font-weight: 500; transition: 0.2s; width: 20%; }
        .bybit-bottom-item i { font-size: 20px; margin-bottom: 2px; }
        .bybit-bottom-item.active { color: var(--text-main); font-weight: 700; }
        .bybit-bottom-item:active { transform: scale(0.9); }

        /* BYBIT UI CARDS */
        .bybit-top-bar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
        .bybit-search { background: #f2f2f2; color: #000; border-radius: 20px; padding: 8px 15px; display: flex; align-items: center; gap: 10px; flex: 1; margin: 0 15px; font-size: 14px; font-weight: 600; }
        .bybit-icon-btn { font-size: 20px; color: var(--text-main); cursor: pointer; }
        
        .bybit-categories { display: flex; gap: 10px; overflow-x: auto; padding-bottom: 15px; scrollbar-width: none; }
        .bybit-categories::-webkit-scrollbar { display: none; }
        .bybit-cat-btn { background: transparent; color: var(--text-muted); border: none; font-size: 14px; font-weight: 600; padding: 8px 15px; border-radius: 20px; white-space: nowrap; cursor: pointer; }
        .bybit-cat-btn.active { background: #fff; color: #000; font-weight: 700; }
        
        .bybit-asset-card { margin-bottom: 20px; }
        .bybit-asset-title { font-size: 14px; color: var(--text-muted); display: flex; align-items: center; gap: 10px; margin-bottom: 5px; }
        .bybit-asset-value { font-size: 36px; font-weight: 700; font-family: var(--font-main); display: flex; align-items: center; gap: 10px; }
        .bybit-asset-value span { font-size: 16px; font-weight: 500; color: var(--text-muted); }
        .bybit-asset-pnl { font-size: 14px; color: var(--accent-green); font-weight: 600; margin-bottom: 15px; display: flex; align-items: center; gap: 5px;}
        .bybit-deposit-btn { background: #f7931a; color: #fff; border: none; padding: 10px 25px; border-radius: 20px; font-weight: 700; font-size: 14px; cursor: pointer; float: right; margin-top: -45px; }
        
        .bybit-quick-actions { display: flex; justify-content: space-between; margin-bottom: 25px; }
        .bybit-action-item { display: flex; flex-direction: column; align-items: center; gap: 8px; cursor: pointer; }
        .bybit-action-icon { width: 48px; height: 48px; background: #1a1d24; border-radius: 50%; display: flex; justify-content: center; align-items: center; font-size: 20px; color: var(--text-main); position: relative; }
        .bybit-action-label { font-size: 12px; color: var(--text-main); text-align: center; font-weight: 500;}
        .bybit-badge { position: absolute; top: -5px; right: -5px; background: #f3ba2f; color: #000; font-size: 9px; font-weight: bold; padding: 2px 5px; border-radius: 4px; }
        
        .bybit-grid-2x2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 20px; }
        .bybit-card { background: #111318; border-radius: 12px; padding: 15px; border: 1px solid #232730; }
        .bybit-card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; font-size: 14px; font-weight: 600; }
        .bybit-coin-row { display: flex; justify-content: space-between; align-items: center; }
        .bybit-coin-info { display: flex; align-items: center; gap: 10px; }
        .bybit-coin-icon { width: 24px; height: 24px; border-radius: 50%; display: flex; justify-content: center; align-items: center; font-size: 12px; font-weight: bold; color: #fff; }
        .bybit-coin-symbol { font-weight: 600; font-size: 13px; }
        .bybit-coin-change { font-size: 12px; font-weight: 600; }
        
        .bybit-tabs { display: flex; gap: 20px; border-bottom: 1px solid #232730; margin-bottom: 15px; overflow-x: auto; scrollbar-width: none; }
        .bybit-tabs::-webkit-scrollbar { display: none; }
        .bybit-tab { padding: 10px 0; color: var(--text-muted); font-weight: 600; font-size: 14px; cursor: pointer; border-bottom: 2px solid transparent; white-space: nowrap; }
        .bybit-tab.active { color: var(--text-main); border-bottom-color: var(--text-main); }
        
        .bybit-market-list { display: flex; flex-direction: column; gap: 15px; }
        .bybit-market-row { display: flex; justify-content: space-between; align-items: center; padding-bottom: 15px; border-bottom: 1px solid #232730; }
        .bybit-market-left { display: flex; align-items: center; gap: 12px; }
        .bybit-market-icon { width: 32px; height: 32px; border-radius: 50%; display: flex; justify-content: center; align-items: center; font-size: 16px; font-weight: bold; color: #fff; }
        .bybit-market-name { font-weight: 600; font-size: 14px; }
        .bybit-market-vol { font-size: 11px; color: var(--text-muted); }
        .bybit-market-right { text-align: right; }
        .bybit-market-price { font-weight: 600; font-size: 14px; font-family: var(--font-mono); }
        .bybit-market-btn { background: var(--accent-green); color: #fff; border: none; padding: 6px 12px; border-radius: 6px; font-size: 12px; font-weight: 600; margin-top: 4px; }

        /* TRADE PAGE SPECIFIC */
        .trade-top-nav { display: flex; gap: 15px; overflow-x: auto; padding: 10px 15px; scrollbar-width: none; background: var(--bg-base); border-bottom: 1px solid #232730;}
        .trade-top-nav::-webkit-scrollbar { display: none; }
        .trade-top-nav span { color: var(--text-muted); font-weight: 600; font-size: 15px; white-space: nowrap;}
        .trade-top-nav span.active { color: var(--text-main); }
        .trade-pair-header { display: flex; justify-content: space-between; align-items: center; padding: 10px 15px; }
        .trade-pair-header h2 { font-size: 24px; font-weight: 700; display: flex; align-items: center; gap: 5px; margin: 0; }
        .trade-pair-header h2 span { font-size: 12px; color: var(--text-muted); font-weight: 500; display: block; margin-top: -5px; }
        
        /* THE CHART CONTAINER */
        #chart-container { width: 100%; height: 350px; background: var(--bg-base); border-bottom: 1px solid var(--border-color); position: relative; }
        
        .trade-buy-sell-tabs { display: flex; gap: 10px; padding: 0 15px; margin-bottom: 15px; margin-top: 10px; }
        .trade-buy-sell-tabs button { flex: 1; padding: 10px; border-radius: 8px; border: none; font-weight: 600; font-size: 14px; cursor: pointer; background: rgba(14, 203, 129, 0.1); color: var(--accent-green); }
        .trade-buy-sell-tabs button.sell-tab { background: rgba(246, 70, 93, 0.1); color: var(--accent-red); }
        
        .trade-inputs { padding: 0 15px; display: flex; flex-direction: column; gap: 10px; }
        .trade-input-group { background: #1a1d24; border-radius: 8px; padding: 10px 15px; display: flex; flex-direction: column; gap: 5px; }
        .trade-input-group label { font-size: 12px; color: var(--text-muted); }
        .trade-input-group .input-row { display: flex; justify-content: space-between; align-items: center; }
        .trade-input-group input { background: transparent; border: none; color: var(--text-main); font-size: 18px; font-weight: 600; width: 100%; outline: none; font-family: var(--font-mono); }
        .trade-input-group span { color: var(--text-muted); font-weight: 600; font-size: 14px; }
        
        .trade-submit-btn { margin: 15px; padding: 15px; border-radius: 8px; border: none; font-weight: 700; font-size: 16px; cursor: pointer; background: var(--accent-green); color: #000; width: calc(100% - 30px); }

        /* PANELS FOR AI & CONVERTER */
        .panel { background: var(--bg-panel); border-radius: 16px; padding: 18px; border: 1px solid var(--border-color); margin-bottom: 15px;}
        .panel-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; }
        .panel-title { font-size: 13px; color: var(--text-muted); font-weight: 600; text-transform: uppercase; letter-spacing: 1px; display: flex; align-items: center; gap: 10px; }
        .ai-panel { border: 1px solid rgba(41, 98, 255, 0.2); background: linear-gradient(180deg, #0d111a 0%, var(--bg-panel) 100%); }
        .ai-signal-text { font-size: 24px; font-weight: 800; color: var(--accent-green); line-height: 1.2; margin-bottom: 5px; }
        .ai-subtext { font-size: 11px; color: var(--text-muted); margin-bottom: 15px; }
        .ai-icon-circle { width: 45px; height: 45px; background: var(--accent-blue); border-radius: 50%; display: flex; justify-content: center; align-items: center; font-weight: bold; color: #fff; font-size: 20px; }
        .ai-score-badge { margin-left: auto; font-family: var(--font-mono); font-weight: bold; padding: 5px 12px; border-radius: 6px; font-size: 12px; border: 1px solid; }
        .binary-controls { display: grid; grid-template-columns: 1fr 30px 1fr; align-items: center; margin-bottom: 10px; }
        .binary-input-group { display: flex; flex-direction: column; gap: 5px; }
        .binary-input-group label { font-size: 11px; color: var(--text-muted); text-transform: uppercase; font-weight: 600; }
        .binary-input-group input, .binary-input-group select { padding: 12px; font-size: 14px; background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); color: white; border-radius: 8px; }

        /* CHAT UI */
        .chat-page-wrapper { display: flex; flex-direction: column; height: 100dvh; width: 100%; background: var(--bg-base); padding: 15px; padding-bottom: 80px; }
        .chat-container { display: flex; flex-direction: column; flex: 1; background: var(--bg-panel); border-radius: 20px; border: 1px solid var(--border-color); overflow: hidden; width: 100%; max-width: 900px; margin: 0 auto; box-shadow: 0 10px 40px rgba(0,0,0,0.5); }
        .chat-header { padding: 20px; border-bottom: 1px solid var(--border-color); background: rgba(0,0,0,0.3); display: flex; align-items: center; gap: 15px; }
        .prof-avatar { width: 50px; height: 50px; background: linear-gradient(135deg, #f3ba2f, #d4a017); border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 800; color: #000; font-size: 20px; box-shadow: 0 0 20px rgba(243, 186, 47, 0.4); }
        .chat-window { flex: 1; padding: 20px; overflow-y: auto; display: flex; flex-direction: column; gap: 20px; background: var(--bg-base); }
        .msg { padding: 16px 20px; border-radius: 16px; font-size: 14px; max-width: 85%; line-height: 1.6; box-shadow: 0 4px 15px rgba(0,0,0,0.1); }
        .msg-ai { background: linear-gradient(135deg, rgba(41, 98, 255, 0.1), rgba(41, 98, 255, 0.05)); border-left: 4px solid var(--accent-blue); align-self: flex-start; border-radius: 0 16px 16px 16px; }
        .msg-user { background: var(--bg-hover); border-right: 4px solid var(--accent-gold); align-self: flex-end; border-radius: 16px 0 16px 16px; }
        .chat-input-area { padding: 20px; border-top: 1px solid var(--border-color); display: flex; gap: 15px; background: var(--bg-panel); align-items: center; position: relative; }
        .chat-input-area input[type="text"] { background: var(--bg-base); border: 1px solid var(--border-color); padding: 15px 20px; border-radius: 30px; color: white; outline: none; flex: 1; }
        .chat-input-area input[type="text"]:focus { border-color: var(--accent-gold); }
        .chat-input-area button { background: var(--accent-gold); color: #000; border: none; width: 50px; height: 50px; border-radius: 50%; display: flex; align-items: center; justify-content: center; cursor: pointer; transition: 0.2s; font-size: 18px; flex-shrink: 0; }

        /* HIDE SCROLLBARS BUT KEEP SCROLL */
        ::-webkit-scrollbar { display: none; }
    </style>
</head>
<body>

    <!-- TOP NAVIGATION FOR TRADE PAGE -->
    <?php if ($view === 'terminal' && $page !== 'ai_chat'): ?>
        <div class="bybit-top-nav" style="overflow-x: auto; scrollbar-width: none;">
            <span class="nav-text">Convert</span>
            <span class="nav-text active">Spot</span>
            <span class="nav-text">Futures</span>
            <span class="nav-text">Options</span>
            <span class="nav-text">Alpha</span>
        </div>
    <?php endif; ?>

    <?php if ($page === 'ai_chat'): ?>
        <!-- PROFESSOR AI PAGE -->
        <div class="chat-page-wrapper">
            <div class="chat-container">
                <div class="chat-header">
                    <div class="prof-avatar">AI</div>
                    <div>
                        <div style="font-size: 18px; font-weight: bold; color: var(--text-main);">Professor Felix</div>
                        <div style="font-size: 12px; color: var(--accent-green);"><i class="fas fa-circle" style="font-size: 8px;"></i> Upgraded AI Connected</div>
                    </div>
                    <div style="margin-left: auto;">
                        <a href="index.php" class="btn" style="width: auto; padding: 10px 18px; font-size: 13px; border: 1px solid var(--border-color); color: var(--text-main); text-decoration: none; background: rgba(255,255,255,0.05); border-radius: 20px;"><i class="fas fa-arrow-left"></i> Back</a>
                    </div>
                </div>
                <div class="chat-window" id="chat-window">
                    <div class="msg msg-ai">Hello Mr. Felix. I am connected. Upload chart screenshots or ask me any advanced trading question.</div>
                </div>
                
                <div class="chat-input-area">
                    <input type="file" id="image-upload" accept="image/*" style="display: none;" onchange="handleImageUpload(event)">
                    <button style="background: transparent; border: 1px solid var(--border-color); color: var(--accent-blue);" onclick="document.getElementById('image-upload').click()"><i class="fas fa-image"></i></button>
                    <input type="text" id="chat-input" placeholder="Ask Professor Felix..." onkeypress="if(event.key==='Enter') sendChatMessage()">
                    <button onclick="sendChatMessage()"><i class="fas fa-paper-plane"></i></button>
                </div>
            </div>
        </div>

    <?php elseif ($view === 'home'): ?>
        <!-- HOME PAGE -->
        <div class="main-content" style="padding-bottom: 80px;">
            <div class="bybit-top-bar">
                <i class="fas fa-user-circle bybit-icon-btn" style="font-size: 32px; color: var(--text-muted);"></i>
                <div class="bybit-search"><i class="fas fa-search"></i><span>MNT/USDT</span></div>
                <i class="fas fa-expand bybit-icon-btn"></i>
                <i class="fas fa-gift bybit-icon-btn" style="margin-left: 15px;"></i>
                <i class="fas fa-bell bybit-icon-btn" style="margin-left: 15px;"></i>
            </div>

            <div class="bybit-categories">
                <button class="bybit-cat-btn active">All</button>
                <button class="bybit-cat-btn">Stocks <span style="background:#f3ba2f; color:#000; padding:1px 5px; border-radius:4px; font-size:9px; position:relative; top:-6px;">New</span></button>
                <button class="bybit-cat-btn">Macro</button>
                <button class="bybit-cat-btn">Crypto</button>
                <button class="bybit-cat-btn">Earn</button>
            </div>

            <div class="bybit-asset-card">
                <div class="bybit-asset-title">Total Assets <i class="fas fa-eye"></i></div>
                <div class="bybit-asset-value" id="home-total-assets">
                    $<?php echo number_format($_SESSION['usd_balance'] + ($_SESSION['btc_balance'] * 48714.50), 2); ?> 
                    <span>USD <i class="fas fa-caret-down"></i></span>
                </div>
                <div class="bybit-asset-pnl">Today's P&L +0.30 USD (+3.03%) <i class="fas fa-chevron-down" style="font-size:10px; color:var(--text-muted);"></i></div>
                <button class="bybit-deposit-btn" onclick="window.location.href='https://www.bybit.com/user/assets/home/deposit'">Deposit</button>
            </div>

            <div class="bybit-quick-actions">
                <div class="bybit-action-item"><div class="bybit-action-icon"><i class="fas fa-exchange-alt"></i></div><div class="bybit-action-label">P2P<br>Trading</div></div>
                <div class="bybit-action-item"><div class="bybit-action-icon"><i class="fas fa-robot"></i></div><div class="bybit-action-label">Bybit AI</div></div>
                <div class="bybit-action-item"><div class="bybit-action-icon"><i class="fas fa-sync-alt"></i></div><div class="bybit-action-label">Convert</div></div>
                <div class="bybit-action-item"><div class="bybit-action-icon"><i class="fas fa-trophy"></i><span class="bybit-badge">HOT</span></div><div class="bybit-action-label">WSOT<br>2026</div></div>
                <div class="bybit-action-item"><div class="bybit-action-icon"><i class="fas fa-ellipsis-h"></i></div><div class="bybit-action-label">More</div></div>
            </div>

            <div class="bybit-grid-2x2">
                <div class="bybit-card">
                    <div class="bybit-card-header">ARK Holdings <i class="fas fa-chevron-right" style="color:var(--text-muted); font-size:12px;"></i></div>
                    <div class="bybit-coin-row"><div class="bybit-coin-info"><div class="bybit-coin-icon" style="background:#000; color:#fff;">A</div><div class="bybit-coin-symbol">AMD</div></div><div class="bybit-coin-change text-red">-1.88%</div></div>
                </div>
                <div class="bybit-card">
                    <div class="bybit-card-header">Semiconductors <i class="fas fa-chevron-right" style="color:var(--text-muted); font-size:12px;"></i></div>
                    <div class="bybit-coin-row"><div class="bybit-coin-info"><div class="bybit-coin-icon" style="background:#cc0000; color:#fff;">A</div><div class="bybit-coin-symbol">AVGO</div></div><div class="bybit-coin-change text-red">-1.82%</div></div>
                </div>
                <div class="bybit-card">
                    <div class="bybit-card-header">AI <i class="fas fa-chevron-right" style="color:var(--text-muted); font-size:12px;"></i></div>
                    <div class="bybit-coin-row"><div class="bybit-coin-info"><div class="bybit-coin-icon" style="background:#fff; color:#000;">A</div><div class="bybit-coin-symbol">ANT</div></div><div class="bybit-coin-change text-red">-0.94%</div></div>
                </div>
                <div class="bybit-card">
                    <div class="bybit-card-header">50% Fees <i class="fas fa-chevron-right" style="color:var(--text-muted); font-size:12px;"></i></div>
                    <div class="bybit-coin-row"><div class="bybit-coin-info"><div class="bybit-coin-icon" style="background:#f7931a; color:#fff;">₿</div><div class="bybit-coin-symbol">BTC/USDC</div></div><div class="bybit-coin-change text-green">+2.55%</div></div>
                </div>
            </div>

            <div class="bybit-tabs">
                <div class="bybit-tab">Favorites</div>
                <div class="bybit-tab active">Spot</div>
                <div class="bybit-tab">Futures</div>
                <div class="bybit-tab">Stocks</div>
                <div class="bybit-tab">Options</div>
            </div>
            
            <div class="bybit-tabs" style="border-bottom:none; margin-bottom:0;">
                <div class="bybit-tab" style="background:#1a1d24; border-radius:15px; padding:5px 15px; font-size:12px; color:#fff;">Crypto</div>
                <div class="bybit-tab" style="font-size:12px;">Tokenized Stocks</div>
                <div class="bybit-tab" style="font-size:12px;">New</div>
                <div class="bybit-tab" style="font-size:12px;">Gainers</div>
            </div>

            <div class="bybit-market-list" style="margin-top: 15px;">
                <div class="bybit-market-row">
                    <div class="bybit-market-left">
                        <div class="bybit-market-icon" style="background:#f7931a;">₿</div>
                        <div><div class="bybit-market-name">BTC / USDT <span style="background:#1a1d24; padding:2px 4px; border-radius:4px; font-size:10px; color:var(--text-muted);">10x</span></div><div class="bybit-market-vol">Bitcoin | 668.35M</div></div>
                    </div>
                    <div class="bybit-market-right">
                        <div class="bybit-market-price" id="mkt-btc-price">48,714.5</div>
                        <div class="bybit-market-btn" style="background:var(--accent-green);" id="mkt-btc-change">+9.06%</div>
                    </div>
                </div>
                <div class="bybit-market-row">
                    <div class="bybit-market-left">
                        <div class="bybit-market-icon" style="background:#14f195; color:#000;">S</div>
                        <div><div class="bybit-market-name">SOL / USDT <span style="background:#1a1d24; padding:2px 4px; border-radius:4px; font-size:10px; color:var(--text-muted);">10x</span></div><div class="bybit-market-vol">Solana | 40.06M</div></div>
                    </div>
                    <div class="bybit-market-right">
                        <div class="bybit-market-price" id="mkt-sol-price">62.45</div>
                        <div class="bybit-market-btn" style="background:var(--accent-green);" id="mkt-sol-change">+5.78%</div>
                    </div>
                </div>
            </div>
        </div>

    <?php elseif ($view === 'markets'): ?>
        <!-- MARKETS PAGE -->
        <div class="main-content" style="padding-bottom: 80px;">
            <div class="bybit-top-bar" style="justify-content: space-between;">
                <div class="bybit-search" style="margin: 0; background: #1a1d24; color: var(--text-muted);"><i class="fas fa-search"></i><span>MNT/USDT</span></div>
                <i class="fas fa-calendar-alt bybit-icon-btn" style="margin-left: 15px; font-size: 24px;"></i>
            </div>

            <div class="bybit-tabs" style="justify-content: space-between;">
                <div class="bybit-tab">Overview</div>
                <div class="bybit-tab">Watchlist</div>
                <div class="bybit-tab active">Spot</div>
                <div class="bybit-tab">Futures</div>
                <div class="bybit-tab">Stocks</div>
                <div class="bybit-tab">Options</div>
            </div>

            <div class="bybit-tabs" style="border-bottom:none; margin-bottom:0; align-items:center;">
                <div class="bybit-tab" style="background:#1a1d24; border-radius:15px; padding:5px 15px; font-size:12px; color:#fff;">Crypto</div>
                <div class="bybit-tab" style="font-size:12px;">Tokenized Stocks</div>
                <div class="bybit-tab" style="font-size:12px;">New</div>
                <div class="bybit-tab" style="font-size:12px;">Gainers</div>
                <div class="bybit-tab" style="margin-left:auto; font-size:16px; color:#fff;"><i class="fas fa-sliders-h"></i> USDT <i class="fas fa-caret-down"></i></div>
            </div>

            <div style="display:flex; justify-content:space-between; color:var(--text-muted); font-size:12px; margin: 15px 0 10px 0; font-weight:600;">
                <div>Trading Pairs <i class="fas fa-sort"></i> / Vol <i class="fas fa-sort"></i></div>
                <div>Price <i class="fas fa-sort"></i></div>
                <div>24H Change <i class="fas fa-sort"></i></div>
            </div>

            <div class="bybit-market-list">
                <div class="bybit-market-row">
                    <div class="bybit-market-left">
                        <div class="bybit-market-icon" style="background:#f7931a;">₿</div>
                        <div>
                            <div class="bybit-market-name">BTC / USDT <i class="fas fa-fire" style="color:#f7931a; font-size:10px;"></i></div>
                            <div class="bybit-market-vol">Bitcoin | 716.44M</div>
                        </div>
                    </div>
                    <div class="bybit-market-right" style="display:flex; align-items:center; gap:15px;">
                        <div style="text-align:right;">
                            <div class="bybit-market-price">46,686.5</div>
                            <div class="bybit-market-vol">46,686.5 USD</div>
                        </div>
                        <div class="bybit-market-btn" style="background:var(--accent-red);">-0.83%</div>
                    </div>
                </div>
                <div class="bybit-market-row">
                    <div class="bybit-market-left">
                        <div class="bybit-market-icon" style="background:#000; border:1px solid #333;">Q</div>
                        <div>
                            <div class="bybit-market-name">QNT / USDT</div>
                            <div class="bybit-market-vol">Quant | 809.58K</div>
                        </div>
                    </div>
                    <div class="bybit-market-right" style="display:flex; align-items:center; gap:15px;">
                        <div style="text-align:right;">
                            <div class="bybit-market-price">118.44</div>
                            <div class="bybit-market-vol">118.44 USD</div>
                        </div>
                        <div class="bybit-market-btn" style="background:var(--accent-green);">+0.48%</div>
                    </div>
                </div>
            </div>
        </div>

    <?php elseif ($view === 'assets'): ?>
        <!-- ASSETS PAGE -->
        <div class="main-content" style="padding-bottom: 80px;">
            <div class="bybit-top-bar" style="justify-content: flex-start; gap: 15px; padding-top: 10px;">
                <i class="fas fa-user-circle bybit-icon-btn" style="font-size: 32px; color: var(--text-muted);"></i>
                <div style="font-weight: bold; font-size: 16px;">jac***@*...</div>
                <i class="fas fa-caret-down bybit-icon-btn" style="font-size: 14px; margin-left: 5px;"></i>
                <i class="fas fa-bars bybit-icon-btn" style="margin-left: auto;"></i>
            </div>

            <div class="bybit-asset-card">
                <div class="bybit-asset-title">Total Assets <i class="fas fa-eye"></i></div>
                <div class="bybit-asset-value">
                    $<?php echo number_format($_SESSION['usd_balance'] + ($_SESSION['btc_balance'] * 48714.50), 2); ?> 
                    <span>USD <i class="fas fa-caret-down"></i></span>
                </div>
                <div style="font-size: 14px; color: var(--text-muted); margin-bottom: 10px; font-family: var(--font-mono);">≈ <?php echo number_format($_SESSION['btc_balance'], 8); ?> BTC <i class="far fa-question-circle"></i></div>
                <div class="bybit-asset-pnl" style="color: var(--text-muted);">Today's P&L -- <i class="fas fa-chevron-right" style="font-size:10px;"></i></div>
            </div>

            <div style="display: flex; gap: 20px; margin-bottom: 20px;">
                <div>
                    <div style="color: var(--text-muted); font-size: 12px; margin-bottom: 5px; font-weight:600;">Available balance</div>
                    <div style="font-weight: 700; font-size: 16px;">$<?php echo number_format($_SESSION['usd_balance'], 2); ?> USD</div>
                </div>
                <div>
                    <div style="color: var(--text-muted); font-size: 12px; margin-bottom: 5px; font-weight:600;">In Use</div>
                    <div style="font-weight: 700; font-size: 16px;">0.00 USD</div>
                </div>
            </div>

            <div class="bybit-quick-actions" style="justify-content: flex-start; gap: 25px; margin-bottom: 30px;">
                <div class="bybit-action-item">
                    <div class="bybit-action-icon" style="background:#f7931a;"><i class="fas fa-arrow-down" style="color:#fff;"></i></div>
                    <div class="bybit-action-label">Deposit</div>
                </div>
                <div class="bybit-action-item">
                    <div class="bybit-action-icon" style="background:transparent; border:1px solid var(--border-color);"><i class="fas fa-arrow-up"></i></div>
                    <div class="bybit-action-label">Withdraw</div>
                </div>
                <div class="bybit-action-item">
                    <div class="bybit-action-icon" style="background:transparent; border:1px solid var(--border-color);"><i class="fas fa-exchange-alt"></i></div>
                    <div class="bybit-action-label">Transfer</div>
                </div>
                <div class="bybit-action-item">
                    <div class="bybit-action-icon" style="background:transparent; border:1px solid var(--border-color);"><i class="fas fa-sync-alt"></i></div>
                    <div class="bybit-action-label">Convert</div>
                </div>
                <div class="bybit-action-item">
                    <div class="bybit-action-icon" style="background:transparent; border:1px solid var(--border-color);"><i class="fas fa-search-dollar"></i></div>
                    <div class="bybit-action-label">Earn</div>
                </div>
            </div>

            <div style="background: #1a1d24; border-radius: 12px; padding: 15px; margin-bottom: 20px; display:flex; align-items:center; gap:15px;">
                <div style="font-size: 28px;">🏆</div>
                <div style="font-weight: 600; font-size: 14px;">Your 2026 Recap is ready. Check now.</div>
                <div style="margin-left:auto; color:var(--text-muted);"><i class="fas fa-minus"></i></div>
            </div>

            <div class="bybit-tabs" style="justify-content: space-between; border-bottom: 1px solid #232730;">
                <div class="bybit-tab">Asset</div>
                <div class="bybit-tab active">Account</div>
                <div class="bybit-tab" style="margin-left:auto; font-size:16px;"><i class="fas fa-chart-pie"></i></div>
                <div class="bybit-tab" style="font-size:16px;"><i class="fas fa-cog"></i></div>
            </div>

            <div style="margin-top: 20px;">
                <div style="display:flex; justify-content:space-between; font-weight:700; font-size:16px; margin-bottom: 5px;">
                    <span>Unified Trading</span>
                    <span><?php echo number_format($_SESSION['usd_balance'], 2); ?> USD</span>
                </div>
                <div style="text-align:right; color:var(--text-muted); font-size:12px; margin-bottom: 25px;"><i class="fas fa-arrow-right"></i></div>

                <div style="display:flex; justify-content:space-between; font-weight:700; font-size:16px; margin-bottom: 5px;">
                    <span>Funding</span>
                    <span>0.00 USD</span>
                </div>
                <div style="text-align:right; color:var(--text-muted); font-size:12px; margin-bottom: 25px;"><i class="fas fa-arrow-right"></i></div>
                
                <div style="color:var(--text-muted); font-weight:700; font-size:14px; margin-bottom: 10px;">Third-party</div>
                <div style="display:flex; justify-content:space-between; font-weight:700; font-size:16px; margin-bottom: 5px;">
                    <span>MT5 CFD</span>
                    <span>0.00 USD</span>
                </div>
                <div style="text-align:right; color:var(--text-muted); font-size:12px; margin-bottom: 25px;"><i class="fas fa-arrow-right"></i></div>
            </div>
        </div>

    <?php elseif ($view === 'settings'): ?>
        <!-- SETTINGS PAGE -->
        <div class="main-content" style="padding-bottom: 80px;">
            <h2 style="font-size: 24px; font-weight: 700; margin-bottom: 20px;">Settings</h2>
            <div style="background: var(--bg-panel); border-radius: 16px; padding: 20px; border: 1px solid var(--border-color);">
                <h3 style="margin-bottom: 15px; font-size: 16px;">API Integrations</h3>
                <label style="display: block; margin-bottom: 8px; color: var(--text-muted); font-size: 12px;">Bybit Demo API Key</label>
                <input type="password" style="width: 100%; padding: 12px; background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); border-radius: 8px; color: white; margin-bottom: 15px;" value="<?php echo isset($_ENV['BYBIT_DEMO_API_KEY']) ? '••••••••••••••••••••••••••••' : 'Not Set'; ?>" readonly>
                
                <label style="display: block; margin-bottom: 8px; color: var(--text-muted); font-size: 12px;">Bybit Live API Key</label>
                <input type="password" style="width: 100%; padding: 12px; background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); border-radius: 8px; color: white; margin-bottom: 15px;" value="<?php echo isset($_ENV['BYBIT_API_KEY']) ? '••••••••••••••••••••••••••••' : 'Not Set'; ?>" readonly>
                
                <a href="?reset=1" style="display: inline-block; padding: 10px 20px; background: var(--accent-red); color: white; text-decoration: none; border-radius: 8px; font-weight: bold; margin-top: 10px;">Force Reset Session</a>
            </div>
        </div>

    <?php else: ?>
        <!-- TRADE PAGE (MAIN TERMINAL) -->
        <div class="main-content" style="padding: 0; padding-bottom: 80px;">
            
            <div class="trade-pair-header">
                <div>
                    <h2>BTC/USDT <i class="fas fa-caret-down" style="font-size:16px;"></i></h2>
                    <span>Bitcoin</span>
                </div>
                <div style="text-align:right;">
                    <div style="color:var(--accent-green); font-weight:bold; font-size:12px; border:1px solid var(--accent-green); padding:2px 8px; border-radius:10px; display:inline-block;">MM 0.00%</div>
                </div>
            </div>

            <!-- THE CHART CONTAINER -->
            <div id="chart-container"></div>

            <div class="trade-buy-sell-tabs">
                <button>Buy</button>
                <button class="sell-tab">Sell</button>
            </div>

            <div class="trade-inputs">
                <div class="trade-input-group">
                    <label>Price</label>
                    <div class="input-row">
                        <input type="text" value="46650" id="trade-price-input">
                        <span>USDT</span>
                    </div>
                </div>
                <div class="trade-input-group">
                    <label>Quantity</label>
                    <div class="input-row">
                        <input type="text" value="0.000063" id="trade-qty-input">
                        <span>BTC</span>
                    </div>
                </div>
                
                <div style="display:flex; justify-content:space-between; margin-top:10px; font-size:12px; color:var(--text-muted);">
                    <span>Available</span>
                    <span><?php echo number_format($_SESSION['usd_balance'], 6); ?> USDT</span>
                </div>
                <div style="display:flex; justify-content:space-between; margin-top:5px; font-size:12px; color:var(--text-muted);">
                    <span>Order Value</span>
                    <span>2.96 USDT</span>
                </div>
            </div>

            <button class="trade-submit-btn" onclick="executeBinary('binary_call')">Buy</button>

            <!-- PROFESSOR AI & CONVERTER -->
            <div style="padding: 15px;">
                <div class="panel ai-panel" style="margin-bottom: 15px;">
                    <div class="panel-header">
                        <div class="panel-title"><i class="fas fa-robot"></i> Quant AI Advisor</div>
                        <div id="ai-status-badge" class="ai-score-badge text-blue">SCANNING</div>
                    </div>
                    <div style="display: flex; gap: 15px; align-items: center; margin-bottom: 15px;">
                        <div class="ai-icon-circle">AI</div>
                        <div>
                            <div class="ai-signal-text" id="ai-signal">WAIT</div>
                            <div class="ai-subtext" id="ai-subtext">Analyzing market...</div>
                        </div>
                    </div>
                </div>

                <!-- Live Converter -->
                <div class="panel" style="border: 1px solid rgba(14, 203, 129, 0.4); background: linear-gradient(180deg, rgba(14, 203, 129, 0.05) 0%, var(--bg-panel) 100%); flex-shrink: 0;">
                    <div class="panel-header"><div class="panel-title" style="color: var(--accent-green);"><i class="fas fa-exchange-alt"></i> Live Converter</div></div>
                    <div class="binary-controls">
                        <div class="binary-input-group">
                            <label>From</label>
                            <select id="conv-from" class="alert-select" style="margin-bottom: 5px;" onchange="updateConverter()"><option value="BTC">BTC</option><option value="USDT">USDT ($)</option></select>
                            <input type="number" id="conv-amount" class="alert-input" value="0.00020479" placeholder="0.00" oninput="updateConverter()">
                        </div>
                        <div style="text-align: center; color: var(--text-muted); margin-top: 15px;"><i class="fas fa-arrows-alt-h"></i></div>
                        <div class="binary-input-group">
                            <label>To</label>
                            <select id="conv-to" class="alert-select" style="margin-bottom: 5px;"><option value="USDT">USDT ($)</option><option value="BTC">BTC</option></select>
                            <input type="text" id="conv-result" class="alert-input" value="0.00" readonly style="background: rgba(14, 203, 129, 0.1); color: var(--accent-green); border-color: var(--accent-green);">
                        </div>
                    </div>
                    <button class="btn" style="background: var(--accent-gold); color: #000; font-weight: bold; padding: 12px;" onclick="updateConverter()">Quote</button>
                </div>
                
                <?php if ($balanceError): ?>
                    <div style="background: #f6465d; color: white; padding: 15px; border-radius: 8px; font-weight: bold; margin-top: 15px;">
                        <i class="fas fa-exclamation-triangle"></i> WARNING: <?php echo htmlspecialchars($balanceError); ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- BOTTOM NAVIGATION BAR -->
    <div class="bybit-bottom-bar">
        <a href="index.php?view=home" class="bybit-bottom-item <?php echo ($view === 'home') ? 'active' : ''; ?>">
            <i class="fas fa-home"></i> Home
        </a>
        <a href="index.php?view=markets" class="bybit-bottom-item <?php echo ($view === 'markets') ? 'active' : ''; ?>">
            <i class="fas fa-chart-line"></i> Markets
        </a>
        <a href="index.php" class="bybit-bottom-item <?php echo ($view === 'terminal' && $page !== 'ai_chat') ? 'active' : ''; ?>">
            <i class="fas fa-exchange-alt"></i> Trade
        </a>
        <a href="index.php?view=tradfi" class="bybit-bottom-item <?php echo ($view === 'tradfi') ? 'active' : ''; ?>">
            <i class="fas fa-chart-pie"></i> TradFi
        </a>
        <a href="index.php?view=assets" class="bybit-bottom-item <?php echo ($view === 'assets') ? 'active' : ''; ?>">
            <i class="fas fa-wallet"></i> Assets
        </a>
        <a href="index.php?page=ai_chat" class="bybit-bottom-item <?php echo ($page === 'ai_chat') ? 'active' : ''; ?>">
            <i class="fas fa-graduation-cap"></i> AI
        </a>
    </div>

    <!-- JAVASCRIPT FOR LIVE DATA & CHART RENDERING -->
    <script>
        let currentPrice = 0;
        let ws = null; 
        let isTabActive = true;
        let chart, candleSeries;

        // --- HOME / MARKETS PAGE LIVE PRICE TICKER ---
        if (window.location.search.includes('view=home') || window.location.search.includes('view=markets')) {
            const mktWs = new WebSocket('wss://stream.bybit.com/v5/public/spot');
            mktWs.onopen = () => { mktWs.send(JSON.stringify({ "op": "subscribe", "args": ["tickers.BTCUSDT", "tickers.SOLUSDT"] })); };
            mktWs.onmessage = (event) => {
                const data = JSON.parse(event.data);
                if (data.topic === 'tickers.BTCUSDT' && document.getElementById('mkt-btc-price')) {
                    const price = parseFloat(data.data.lastPrice).toLocaleString('en-US', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
                    const change = (parseFloat(data.data.price24hPcnt) * 100).toFixed(2);
                    document.getElementById('mkt-btc-price').innerText = price;
                    const changeEl = document.getElementById('mkt-btc-change');
                    changeEl.innerText = (change > 0 ? '+' : '') + change + '%';
                    changeEl.style.background = change >= 0 ? 'var(--accent-green)' : 'var(--accent-red)';
                }
                if (data.topic === 'tickers.SOLUSDT' && document.getElementById('mkt-sol-price')) {
                    const price = parseFloat(data.data.lastPrice).toFixed(2);
                    const change = (parseFloat(data.data.price24hPcnt) * 100).toFixed(2);
                    document.getElementById('mkt-sol-price').innerText = price;
                    const changeEl = document.getElementById('mkt-sol-change');
                    changeEl.innerText = (change > 0 ? '+' : '') + change + '%';
                    changeEl.style.background = change >= 0 ? 'var(--accent-green)' : 'var(--accent-red)';
                }
            };
        }

        // --- TERMINAL PAGE LOGIC WITH TRADINGVIEW CHART ---
        if (document.getElementById('chart-container')) {
            // 1. Initialize the TradingView Lightweight Chart
            const chartContainer = document.getElementById('chart-container');
            chart = LightweightCharts.createChart(chartContainer, {
                width: chartContainer.clientWidth,
                height: chartContainer.clientHeight,
                layout: { backgroundColor: '#000000', textColor: '#8b95a5' },
                grid: { vertLines: { color: '#232730' }, horzLines: { color: '#232730' } },
                crosshair: { mode: LightweightCharts.CrosshairMode.Normal },
                rightPriceScale: { borderColor: '#232730' },
                timeScale: { borderColor: '#232730', timeVisible: true },
            });

            // 2. Add the Candlestick Series
            candleSeries = chart.addCandlestickSeries({
                upColor: '#0ecb81', downColor: '#f6465d',
                borderDownColor: '#f6465d', borderUpColor: '#0ecb81',
                wickDownColor: '#f6465d', wickUpColor: '#0ecb81',
            });

            // 3. Fetch Historical Klines via REST
            async function fetchHistory() {
                try {
                    const response = await fetch('https://api.bybit.com/v5/market/kline?category=spot&symbol=BTCUSDT&interval=1&limit=100');
                    const resData = await response.json();
                    if (resData.result && resData.result.list) {
                        const historyData = resData.result.list.map(item => ({
                            time: parseInt(item[0]) / 1000,
                            open: parseFloat(item[1]),
                            high: parseFloat(item[2]),
                            low: parseFloat(item[3]),
                            close: parseFloat(item[4]),
                        })).reverse();
                        candleSeries.setData(historyData);
                    }
                } catch (e) { console.error("History fetch error:", e); }
            }

            // 4. Connect WebSocket for Live Kline Updates
            ws = new WebSocket('wss://stream.bybit.com/v5/public/spot');
            ws.onopen = () => { 
                // Subscribe to both trades (for price) and klines (for chart)
                ws.send(JSON.stringify({ "op": "subscribe", "args": ["publicTrade.BTCUSDT", "kline.1.BTCUSDT"] })); 
            };
            ws.onmessage = (event) => {
                if (!isTabActive) return;
                const data = JSON.parse(event.data);
                
                // Handle live Trades (update input box)
                if (data.topic === 'publicTrade.BTCUSDT') {
                    const price = parseFloat(data.data[0].p);
                    currentPrice = price;
                    document.getElementById('trade-price-input').value = price.toFixed(2);
                    
                    if(document.getElementById('conv-rate')) {
                        document.getElementById('conv-rate').innerText = price.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                        updateConverter();
                    }
                    
                    const usd = <?php echo $_SESSION['usd_balance']; ?>;
                    const btc = <?php echo $_SESSION['btc_balance']; ?>;
                    const equity = usd + (btc * price);
                    updateMediaSession(price, equity);
                }
                
                // Handle live Klines (update chart)
                if (data.topic === 'kline.1.BTCUSDT') {
                    const kline = data.data[0];
                    const candleData = {
                        time: parseInt(kline.start) / 1000,
                        open: parseFloat(kline.open),
                        high: parseFloat(kline.high),
                        low: parseFloat(kline.low),
                        close: parseFloat(kline.close),
                    };
                    candleSeries.update(candleData);
                }
            };

            // 5. Load initial data
            fetchHistory();

            // 6. Handle window resize
            window.addEventListener('resize', () => {
                if (chartContainer && chart) {
                    chart.applyOptions({ width: chartContainer.clientWidth, height: chartContainer.clientHeight });
                }
            });

            window.updateConverter = function() {
                const fromCoin = document.getElementById('conv-from').value;
                const toCoin = document.getElementById('conv-to').value;
                const amount = parseFloat(document.getElementById('conv-amount').value) || 0;
                const resultInput = document.getElementById('conv-result');
                const rate = currentPrice; 
                if (rate <= 0) return;

                if (fromCoin === toCoin) {
                    document.getElementById('conv-to').value = fromCoin === 'BTC' ? 'USDT' : 'BTC';
                    return updateConverter(); 
                }

                let finalAmount = 0;
                if (fromCoin === 'BTC' && toCoin === 'USDT') { finalAmount = amount * rate; resultInput.value = finalAmount.toFixed(2); } 
                else if (fromCoin === 'USDT' && toCoin === 'BTC') { finalAmount = amount / rate; resultInput.value = finalAmount.toFixed(8); }
            }

            window.executeBinary = function(action) {
                const stake = document.getElementById('trade-qty-input').value;
                const btn = event.target;
                btn.innerText = "PROCESSING...";
                btn.disabled = true;
                const formData = new FormData();
                formData.append('action', action); formData.append('current_price', currentPrice);
                formData.append('stake', 2.96);
                formData.append('ajax', '1');
                fetch('index.php', { method: 'POST', body: formData }).then(res => res.json()).then(data => { 
                    if (data.success) {
                        alert("Order Placed Successfully!");
                        window.location.reload(); 
                    } 
                    else { alert(data.message); btn.innerText = "Buy"; btn.disabled = false; }
                });
            }
        }

        // --- PROFESSOR AI CHAT LOGIC ---
        window.sendChatMessage = function() {
            const input = document.getElementById('chat-input'); const msg = input.value.trim();
            if (!msg) return;
            const chatWindow = document.getElementById('chat-window');
            chatWindow.innerHTML += `<div class="msg-user" style="padding: 16px; border-radius: 16px; background: var(--bg-hover); align-self: flex-end;">${msg}</div>`;
            input.value = ''; chatWindow.scrollTop = chatWindow.scrollHeight;
            const formData = new FormData();
            formData.append('action', 'chat'); formData.append('message', msg);
            fetch('index.php', { method: 'POST', body: formData }).then(res => res.json()).then(data => {
                chatWindow.innerHTML += `<div class="msg-ai" style="padding: 16px; border-radius: 16px; background: rgba(41, 98, 255, 0.1); border-left: 4px solid var(--accent-blue);">${data.reply}</div>`;
                chatWindow.scrollTop = chatWindow.scrollHeight; 
            });
        }

        // --- iOS DYNAMIC ISLAND ---
        const silentAudio = new Audio('data:audio/wav;base64,UklGRigAAABXQVZFZm10IBIAAAABAAEARKwAAIhYAQACABAAAABkYXRhAgAAAAEA');
        silentAudio.loop = true;
        function updateMediaSession(price, equity) {
            if ('mediaSession' in navigator) {
                navigator.mediaSession.metadata = new MediaMetadata({
                    title: `BTC: $${price.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`,
                    artist: `Total Equity: $${equity.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`,
                    album: 'FFB Terminal',
                    artwork: [{ src: 'https://via.placeholder.com/512/9b5de5/ffffff?text=BTC', sizes: '512x512', type: 'image/png' }]
                });
                navigator.mediaSession.setActionHandler('play', () => { silentAudio.play(); navigator.mediaSession.playbackState = "playing"; });
                navigator.mediaSession.setActionHandler('pause', () => { silentAudio.pause(); navigator.mediaSession.playbackState = "paused"; });
            }
        }
        document.body.addEventListener('click', function initMediaSession() {
            if ('mediaSession' in navigator && silentAudio.paused) {
                silentAudio.play().then(() => {
                    navigator.mediaSession.playbackState = "playing";
                    document.body.removeEventListener('click', initMediaSession);
                }).catch(e => console.log("Audio blocked", e));
            }
        }, { once: false });
    </script>
</body>
</html>