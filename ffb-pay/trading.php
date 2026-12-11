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
        return [
            'key' => $_ENV['BYBIT_DEMO_API_KEY'] ?? '', 
            'secret' => $_ENV['BYBIT_DEMO_SECRET_KEY'] ?? '', 
            'url' => 'https://api-demo.bybit.com'
        ];
    } else {
        return [
            'key' => $_ENV['BYBIT_API_KEY'] ?? '', 
            'secret' => $_ENV['BYBIT_SECRET_KEY'] ?? '', 
            'url' => 'https://api.bybit.com'
        ];
    }
}

function getBybitBalance($isDemo) {
    $creds = getApiCredentials($isDemo);
    $apiKey = $creds['key']; $apiSecret = $creds['secret']; $baseUrl = $creds['url'];

    if (empty($apiKey) || empty($apiSecret)) return ['error' => 'Missing API Keys'];

    $timeCh = curl_init($baseUrl . "/v5/market/time");
    curl_setopt($timeCh, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($timeCh, CURLOPT_TIMEOUT, 5);
    $timeResponse = curl_exec($timeCh);
    curl_close($timeCh);
    
    if(!$timeResponse) return ['error' => 'Connection failed'];
    
    $timeResult = json_decode($timeResponse, true);
    $timestamp = isset($timeResult['time']) ? $timeResult['time'] : round(microtime(true) * 1000);
    
    $recvWindow = "20000"; 
    $queryString = "accountType=UNIFIED";
    $signatureStr = $timestamp . $apiKey . $recvWindow . $queryString;
    $signature = hash_hmac('sha256', $signatureStr, $apiSecret);

    $endpoint = $baseUrl . "/v5/account/wallet-balance?" . $queryString;
    $ch = curl_init($endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'X-BAPI-API-KEY: ' . $apiKey, 'X-BAPI-SIGN: ' . $signature,
        'X-BAPI-TIMESTAMP: ' . $timestamp, 'X-BAPI-RECV-WINDOW: ' . $recvWindow,
        'X-BAPI-SIGN-TYPE: 2', 'Content-Type: application/json'
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    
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
    if (isset($liveBal['error'])) {
        $balanceError = $liveBal['error'];
    } else if ($liveBal !== null) {
        $_SESSION['usd_balance'] = $liveBal['usd'];
        $_SESSION['btc_balance'] = $liveBal['btc'];
    }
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
        
        if ($trend1m === 'BULL' && $trend5m === 'BULL') {
            $signal = "BUY"; $confidence = 85; $reason = "Strong BULLISH momentum on 1m and 5m."; $status = "CONFIRMED";
        } elseif ($trend1m === 'BEAR' && $trend5m === 'BEAR') {
            $signal = "SELL"; $confidence = 85; $reason = "Strong BEARISH momentum on 1m and 5m."; $status = "CONFIRMED";
        } else { 
            $signal = "WAIT"; $reason = "Conflicting timeframes. High risk of chop."; $confidence = 30; 
        }
        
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
    $userMessage = trim($_POST['message']); $currentTf = $_POST['timeframe'] ?? '1m'; 
    $imageData = $_POST['image_data'] ?? ''; $apiKey = $_ENV['GROQ_API_KEY'] ?? '';
    if (empty($apiKey)) { echo json_encode(["reply" => "Mr. Felix, please add your Groq API key."]); exit; }
    
    $userContent = [];
    if (!empty($userMessage)) { $userContent[] = ["type" => "text", "text" => $userMessage]; } 
    else if (empty($imageData)) { $userContent[] = ["type" => "text", "text" => "Analyze this chart."]; }
    if (!empty($imageData)) { $userContent[] = ["type" => "image_url", "image_url" => ["url" => $imageData]]; }
    
    $_SESSION['chat_history'][] = ["role" => "user", "content" => $userMessage ?: "[Image Uploaded]"];
    
    $systemPrompt = "You are Professor Felix, Mr. Felix's elite quantitative trading advisor and senior software engineer. Address him as Mr. Felix. Keep answers highly intelligent, precise, and actionable. Do not use markdown like ** or #. Use plain text. Current timeframe: {$currentTf}. You are running inside his custom PHP terminal. Analyze market structure, risk management, and help him build his wealth.";
    
    $data = [ "model" => "qwen/qwen3.8-27b", "messages" => array_merge([["role" => "system", "content" => $systemPrompt]], array_slice($_SESSION['chat_history'], -5), [["role" => "user", "content" => $userContent]]), "max_tokens" => 900 ];
    
    $ch = curl_init("https://api.groq.com/openai/v1/chat/completions");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey]);
    $response = curl_exec($ch); curl_close($ch);
    $result = json_decode($response, true);
    if (isset($result['choices'][0]['message']['content'])) { 
        $reply = $result['choices'][0]['message']['content'];
        $_SESSION['chat_history'][] = ["role" => "assistant", "content" => $reply];
        echo json_encode(["reply" => $reply]); 
    } 
    else { echo json_encode(["reply" => "Error connecting to AI."]); }
    exit;
}

// ==========================================
// 6. BYBIT SPOT TRADING LOGIC
// ==========================================
function executeBybitSpot($side, $amount, $currentPrice, $isDemo) {
    $creds = getApiCredentials($isDemo);
    $apiKey = $creds['key']; $apiSecret = $creds['secret']; $baseUrl = $creds['url'];

    if (empty($apiKey) || empty($apiSecret)) return ["success" => false, "message" => "Missing API Keys"];
    
    $timeResult = json_decode(file_get_contents($baseUrl . "/v5/market/time"), true);
    $timestamp = isset($timeResult['time']) ? $timeResult['time'] : round(microtime(true) * 1000);
    $recvWindow = "20000"; 
    $endpoint = $baseUrl . "/v5/order/create"; 
    
    $params = ["category" => "spot", "symbol" => "BTCUSDT", "side" => strtoupper($side), "orderType" => "Market"];

    if (strtoupper($side) === 'BUY') {
        $qtyString = number_format((float)$amount, 2, '.', '');
        $params['qty'] = $qtyString;
        $params['marketUnit'] = "quoteCoin";
    } else {
        $btcQty = (float)$amount * 0.999;
        $btcQty = floor($btcQty * 1000000) / 1000000;
        $qtyString = number_format($btcQty, 6, '.', ''); 
        if ((float)$qtyString <= 0) {
            return ["success" => false, "message" => "Trade amount too small to sell (below Bybit minimum)."];
        }
        $params['qty'] = $qtyString;
    }

    $paramStr = json_encode($params); 
    $signatureStr = $timestamp . $apiKey . $recvWindow . $paramStr; 
    $signature = hash_hmac('sha256', $signatureStr, $apiSecret);
    
    $ch = curl_init($endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $paramStr);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-BAPI-API-KEY: ' . $apiKey, 'X-BAPI-SIGN: ' . $signature, 'X-BAPI-TIMESTAMP: ' . $timestamp, 'X-BAPI-RECV-WINDOW: ' . $recvWindow, 'X-BAPI-SIGN-TYPE: 2', 'Content-Type: application/json']);
    $response = curl_exec($ch); curl_close($ch); $result = json_decode($response, true);
    
    if (isset($result['retCode']) && $result['retCode'] === 0) {
        $btcAmount = (strtoupper($side) === 'BUY') ? round($amount / $currentPrice, 6) : $amount;
        return ["success" => true, "message" => ($isDemo ? "DEMO" : "LIVE") . " EXECUTED!", "btc_amount" => $btcAmount];
    }
    return ["success" => false, "message" => "Bybit Error: " . ($result['retMsg'] ?? 'Unknown')];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] !== 'chat') {
    $action = $_POST['action']; $current_price = floatval($_POST['current_price'] ?? 60000);
    $trade_amount = floatval($_POST['stake'] ?? 10); 

    if ($action === 'binary_call' || $action === 'buy') {
        if ($_SESSION['usd_balance'] >= $trade_amount && $trade_amount > 0) {
            $tradeResult = executeBybitSpot("Buy", $trade_amount, $current_price, $isDemo);
            if ($tradeResult['success']) {
                $btc_bought = $tradeResult['btc_amount'];
                $tradeId = uniqid();
                $_SESSION['usd_balance'] -= $trade_amount; 
                $_SESSION['btc_balance'] += $btc_bought;
                $_SESSION['open_binary'][$tradeId] = [
                    'id' => $tradeId, 'direction' => 'BUY', 'entry_price' => $current_price, 
                    'stake' => $trade_amount, 'btc_amount' => $btc_bought
                ];
                $message = $tradeResult['message']; $messageType = "success";
            } else { $message = $tradeResult['message']; $messageType = "error"; }
        } else { $message = "Insufficient USDT."; $messageType = "error"; }
    } 
    elseif ($action === 'binary_put' || $action === 'sell') {
        if ($_SESSION['btc_balance'] > 0) {
            $btc_to_sell = $_SESSION['btc_balance'];
            $tradeResult = executeBybitSpot("Sell", $btc_to_sell, $current_price, $isDemo);
            if ($tradeResult['success']) {
                $usd_earned = $btc_to_sell * $current_price;
                $_SESSION['usd_balance'] += $usd_earned;
                $_SESSION['btc_balance'] = 0;
                $_SESSION['open_binary'] = []; 
                $message = $tradeResult['message']; $messageType = "success";
            } else { $message = $tradeResult['message']; $messageType = "error"; }
        } else { $message = "No BTC balance."; $messageType = "error"; }
    }
    elseif ($action === 'cash_out_binary') {
        $tradeId = $_POST['trade_id'] ?? '';
        if (isset($_SESSION['open_binary'][$tradeId])) {
            $bet = $_SESSION['open_binary'][$tradeId]; 
            $tradeResult = executeBybitSpot("Sell", $bet['btc_amount'], $current_price, $isDemo);
            if ($tradeResult['success']) {
                $usd_earned = $bet['btc_amount'] * $current_price;
                $_SESSION['usd_balance'] += $usd_earned; 
                unset($_SESSION['open_binary'][$tradeId]); 
                $message = "POSITION CLOSED! Added $" . number_format($usd_earned, 2) . " to balance."; $messageType = "success";
            } else { $message = "Failed: " . $tradeResult['message']; $messageType = "error"; }
        }
    }
    elseif ($action === 'cancel_binary') {
        $tradeId = $_POST['trade_id'] ?? '';
        if (isset($_SESSION['open_binary'][$tradeId])) {
            $bet = $_SESSION['open_binary'][$tradeId]; 
            $tradeResult = executeBybitSpot("Sell", $bet['btc_amount'], $current_price, $isDemo);
            if ($tradeResult['success']) {
                $_SESSION['usd_balance'] += ($bet['btc_amount'] * $current_price);
                unset($_SESSION['open_binary'][$tradeId]);
                $message = "Cancelled. Sold BTC back to USDT."; $messageType = "success";
            } else { $message = "Cancel failed: " . $tradeResult['message']; $messageType = "error"; }
        }
    }
    elseif ($action === 'set_alert') {
        $target = floatval($_POST['target'] ?? 0);
        $condition = $_POST['condition'] ?? 'above';
        if ($target > 0) {
            $_SESSION['price_alerts'][] = ['target' => $target, 'condition' => $condition];
            $message = "Alert set!"; $messageType = "success";
        }
    }
    
    if (isset($_POST['ajax'])) {
        header('Content-Type: application/json'); 
        echo json_encode([
            "success" => ($messageType === "success"), 
            "message" => $message,
            "open_binary" => $_SESSION['open_binary']
        ]); 
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="theme-color" content="#060709">
    <link rel="manifest" href="manifest.json">
    <title>FFB Quant Terminal</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { 
            --bg-base: #060709; --bg-panel: #111318; --bg-hover: #1a1d24; --border-color: #232730; 
            --text-main: #ffffff; --text-muted: #8b95a5; --accent-green: #0ecb81; --accent-red: #f6465d; 
            --accent-blue: #2962ff; --accent-gold: #f3ba2f; --font-main: 'Inter', sans-serif; --font-mono: 'JetBrains Mono', monospace;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: var(--font-main); -webkit-tap-highlight-color: transparent; }
        body { background-color: var(--bg-base); color: var(--text-main); height: 100vh; height: 100dvh; display: flex; overflow: hidden; font-size: 13px; padding-top: env(safe-area-inset-top); padding-bottom: env(safe-area-inset-bottom); }
        
        .sidebar { width: 75px; background: var(--bg-panel); border-right: 1px solid var(--border-color); display: flex; flex-direction: column; align-items: center; padding: 20px 0; gap: 25px; z-index: 10; flex-shrink: 0; }
        .sidebar-logo { width: 45px; height: 45px; background: linear-gradient(135deg, var(--accent-gold), #b8860b); border-radius: 12px; display: flex; align-items: center; justify-content: center; font-weight: 800; color: #000; font-size: 20px; margin-bottom: 20px; box-shadow: 0 0 20px rgba(243, 186, 47, 0.4); }
        .nav-item { color: var(--text-muted); font-size: 20px; cursor: pointer; padding: 14px; border-radius: 10px; transition: all 0.2s; text-decoration: none; display: flex; justify-content: center; width: 50px; }
        .nav-item:hover, .nav-item.active { background: rgba(255,255,255,0.05); color: var(--accent-gold); }
        .nav-item.active { border-left: 3px solid var(--accent-gold); border-radius: 0 10px 10px 0; }
        
        .main-content { flex: 1; display: flex; flex-direction: column; overflow-y: auto; padding: 15px; gap: 15px; height: 100%; }
        
        /* BYBIT STYLE UI STYLES */
        .bybit-top-bar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; }
        .bybit-search { background: #1a1d24; border-radius: 20px; padding: 8px 15px; display: flex; align-items: center; gap: 10px; flex: 1; margin: 0 15px; color: var(--text-muted); font-size: 14px; }
        .bybit-icon-btn { font-size: 20px; color: var(--text-main); cursor: pointer; }
        
        .bybit-categories { display: flex; gap: 10px; overflow-x: auto; padding-bottom: 15px; scrollbar-width: none; }
        .bybit-categories::-webkit-scrollbar { display: none; }
        .bybit-cat-btn { background: transparent; color: var(--text-muted); border: none; font-size: 14px; font-weight: 600; padding: 8px 15px; border-radius: 20px; white-space: nowrap; cursor: pointer; }
        .bybit-cat-btn.active { background: #000; color: #fff; }
        
        .bybit-asset-card { margin-bottom: 20px; }
        .bybit-asset-title { font-size: 14px; color: var(--text-muted); display: flex; align-items: center; gap: 10px; margin-bottom: 5px; }
        .bybit-asset-value { font-size: 36px; font-weight: 700; font-family: var(--font-mono); display: flex; align-items: center; gap: 10px; }
        .bybit-asset-pnl { font-size: 14px; color: var(--accent-green); font-weight: 600; margin-bottom: 15px; }
        .bybit-deposit-btn { background: #f7931a; color: #fff; border: none; padding: 8px 20px; border-radius: 20px; font-weight: 600; font-size: 14px; cursor: pointer; float: right; margin-top: -40px; }
        
        .bybit-quick-actions { display: flex; justify-content: space-between; margin-bottom: 25px; }
        .bybit-action-item { display: flex; flex-direction: column; align-items: center; gap: 8px; cursor: pointer; }
        .bybit-action-icon { width: 50px; height: 50px; background: #1a1d24; border-radius: 50%; display: flex; justify-content: center; align-items: center; font-size: 20px; color: var(--text-main); position: relative; }
        .bybit-action-label { font-size: 12px; color: var(--text-muted); }
        .bybit-badge { position: absolute; top: -5px; right: -5px; background: var(--accent-gold); color: #000; font-size: 9px; font-weight: bold; padding: 2px 5px; border-radius: 4px; }
        
        .bybit-grid-2x2 { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-bottom: 20px; }
        .bybit-card { background: #111318; border-radius: 12px; padding: 15px; border: 1px solid #232730; }
        .bybit-card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; font-size: 14px; font-weight: 600; }
        .bybit-coin-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
        .bybit-coin-info { display: flex; align-items: center; gap: 10px; }
        .bybit-coin-icon { width: 24px; height: 24px; border-radius: 50%; display: flex; justify-content: center; align-items: center; font-size: 12px; font-weight: bold; color: #fff; }
        .bybit-coin-symbol { font-weight: 600; font-size: 13px; }
        .bybit-coin-change { font-size: 12px; font-weight: 600; }
        
        .bybit-tabs { display: flex; gap: 20px; border-bottom: 1px solid #232730; margin-bottom: 15px; overflow-x: auto; scrollbar-width: none; }
        .bybit-tabs::-webkit-scrollbar { display: none; }
        .bybit-tab { padding: 10px 0; color: var(--text-muted); font-weight: 600; font-size: 14px; cursor: pointer; border-bottom: 2px solid transparent; white-space: nowrap; }
        .bybit-tab.active { color: var(--text-main); border-bottom-color: var(--accent-gold); }
        
        .bybit-market-list { display: flex; flex-direction: column; gap: 15px; }
        .bybit-market-row { display: flex; justify-content: space-between; align-items: center; padding-bottom: 15px; border-bottom: 1px solid #232730; }
        .bybit-market-left { display: flex; align-items: center; gap: 12px; }
        .bybit-market-icon { width: 32px; height: 32px; border-radius: 50%; display: flex; justify-content: center; align-items: center; font-size: 16px; font-weight: bold; color: #fff; }
        .bybit-market-name { font-weight: 600; font-size: 14px; }
        .bybit-market-vol { font-size: 11px; color: var(--text-muted); }
        .bybit-market-right { text-align: right; }
        .bybit-market-price { font-weight: 600; font-size: 14px; font-family: var(--font-mono); }
        .bybit-market-btn { background: var(--accent-green); color: #fff; border: none; padding: 6px 12px; border-radius: 6px; font-size: 12px; font-weight: 600; margin-top: 4px; }

        /* TERMINAL STYLES */
        .top-bar { display: flex; justify-content: space-between; align-items: center; padding-bottom: 10px; flex-shrink: 0; }
        .ticker-info { display: flex; align-items: baseline; gap: 15px; }
        .ticker-symbol { font-size: 24px; font-weight: 700; display: flex; align-items: center; gap: 10px; }
        .btc-icon { width: 26px; height: 26px; background: #f7931a; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; color: white; font-weight: bold; font-size: 15px;}
        .ticker-price { font-size: 28px; font-family: var(--font-mono); font-weight: 700; color: var(--accent-green); }
        .dashboard-grid { display: grid; grid-template-columns: 1fr 380px; gap: 15px; flex: 1; min-height: 0; }
        .left-column { display: flex; flex-direction: column; gap: 15px; min-height: 0; }
        .right-column { display: flex; flex-direction: column; gap: 15px; overflow-y: auto; padding-right: 5px; }
        .panel { background: var(--bg-panel); border-radius: 16px; padding: 18px; box-shadow: 0 4px 25px rgba(0,0,0,0.3); display: flex; flex-direction: column; border: 1px solid var(--border-color); }
        .panel-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; }
        .panel-title { font-size: 13px; color: var(--text-muted); font-weight: 600; text-transform: uppercase; letter-spacing: 1px; display: flex; align-items: center; gap: 10px; }
        .chart-panel { flex: 1; padding: 15px; min-height: 350px; }
        #chart-container { flex: 1; width: 100%; position: relative; border-radius: 12px; overflow: hidden; background: var(--bg-base); }
        canvas { position: absolute; top: 0; left: 0; width: 100%; height: 100%; display: block; }
        .timeframe-selector { display: flex; gap: 5px; background: var(--bg-base); padding: 3px; border-radius: 6px; overflow-x: auto; max-width: 100%; scrollbar-width: none; }
        .timeframe-selector::-webkit-scrollbar { display: none; }
        .tf-btn { background: transparent; border: none; color: var(--text-muted); padding: 4px 8px; border-radius: 4px; cursor: pointer; font-size: 11px; font-weight: 600; transition: 0.2s; white-space: nowrap;}
        .tf-btn.active { background: var(--bg-hover); color: var(--accent-gold); }
        .binary-panel { border: 1px solid rgba(243, 186, 47, 0.4); background: linear-gradient(145deg, #1a1810 0%, var(--bg-panel) 100%); box-shadow: 0 8px 30px rgba(243, 186, 47, 0.1); flex-shrink: 0; }
        .binary-panel .panel-title { color: var(--accent-gold); font-size: 14px; }
        .binary-controls { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-top: 10px; margin-bottom: 15px; }
        .binary-input-group { display: flex; flex-direction: column; gap: 5px; }
        .binary-input-group label { font-size: 11px; color: var(--text-muted); text-transform: uppercase; font-weight: 600; }
        .binary-input-group input, .binary-input-group select { padding: 12px; font-size: 14px; background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); color: white; border-radius: 8px; }
        .binary-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
        .btn-binary-call { background: linear-gradient(135deg, #0ecb81, #06a566); color: #fff; padding: 15px; font-size: 16px; border-radius: 10px; font-weight: 700; border: none; cursor: pointer; box-shadow: 0 4px 15px rgba(14, 203, 129, 0.3); transition: 0.2s; }
        .btn-binary-put { background: linear-gradient(135deg, #f6465d, #c93043); color: #fff; padding: 15px; font-size: 16px; border-radius: 10px; font-weight: 700; border: none; cursor: pointer; box-shadow: 0 4px 15px rgba(246, 70, 93, 0.3); transition: 0.2s; }
        
        .active-binary-box { background: rgba(243, 186, 47, 0.1); border: 1px solid var(--accent-gold); padding: 15px; border-radius: 12px; text-align: center; font-family: var(--font-mono); position: relative; margin-bottom: 10px;}
        
        .ai-panel { border: 1px solid rgba(41, 98, 255, 0.2); background: linear-gradient(180deg, #0d111a 0%, var(--bg-panel) 100%); position: relative; overflow: hidden; flex-shrink: 0; }
        .ai-panel::before { content: ''; position: absolute; top: -50px; left: -50px; width: 150px; height: 150px; background: radial-gradient(circle, rgba(41,98,255,0.15) 0%, transparent 70%); border-radius: 50%; }
        .ai-panel .panel-title { color: var(--accent-blue); font-size: 14px; }
        .ai-signal-text { font-size: 24px; font-weight: 800; color: var(--accent-green); line-height: 1.2; margin-bottom: 5px; }
        .ai-subtext { font-size: 11px; color: var(--text-muted); margin-bottom: 15px; }
        .ai-icon-circle { width: 45px; height: 45px; background: var(--accent-blue); border-radius: 50%; display: flex; justify-content: center; align-items: center; font-weight: bold; color: #fff; font-size: 20px; box-shadow: 0 0 15px rgba(41,98,255,0.4); }
        .ai-score-badge { margin-left: auto; font-family: var(--font-mono); font-weight: bold; padding: 5px 12px; border-radius: 6px; font-size: 12px; border: 1px solid; }
        .ai-details-box { background: rgba(0,0,0,0.3); padding: 12px; border-radius: 10px; border: 1px solid var(--border-color); }
        .ai-stat-row { display: flex; justify-content: space-between; font-size: 12px; border-bottom: 1px dashed var(--border-color); padding-bottom: 8px; margin-bottom: 8px;}
        .ai-stat-row:last-child { border-bottom: none; padding-bottom: 0; margin-bottom: 0;}
        .ai-stat-label { color: var(--text-muted); }
        .ai-stat-value { font-family: var(--font-mono); font-weight: 600; }
        
        .alert-panel { border: 1px solid rgba(41, 98, 255, 0.5); background: linear-gradient(180deg, rgba(41, 98, 255, 0.05) 0%, var(--bg-panel) 100%); flex-shrink: 0; }
        .alert-panel .panel-title { color: var(--accent-blue); font-size: 14px; }
        .alert-controls { display: flex; gap: 10px; margin-bottom: 15px; }
        .alert-select { background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); color: white; padding: 12px; border-radius: 8px; font-size: 14px; flex: 1; outline: none; }
        .alert-input { background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); color: white; padding: 12px; border-radius: 8px; font-size: 14px; flex: 1; outline: none; }
        .btn-alert { background: rgba(41, 98, 255, 0.1); border: 1px solid var(--accent-blue); color: var(--accent-blue); padding: 12px; border-radius: 8px; font-size: 14px; font-weight: bold; cursor: pointer; transition: 0.2s; width: 100%; }
        
        .spot-panel { border: 1px solid rgba(14, 203, 129, 0.4); background: linear-gradient(180deg, rgba(14, 203, 129, 0.05) 0%, var(--bg-panel) 100%); flex-shrink: 0; }
        .spot-panel .panel-title { color: var(--accent-green); }
        .wallet-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 15px;}
        .wallet-item { background: rgba(0,0,0,0.3); padding: 12px; border-radius: 8px; border: 1px solid var(--border-color); }
        .wallet-label { font-size: 11px; color: var(--text-muted); margin-bottom: 4px; display: block; }
        .wallet-value { font-size: 16px; font-family: var(--font-mono); font-weight: 700; color: var(--text-main); }
        input[type="range"] { width: 100%; accent-color: var(--accent-blue); margin-top: 5px; }
        .btn { padding: 12px; border: none; border-radius: 8px; font-size: 14px; font-weight: 600; cursor: pointer; transition: all 0.2s; font-family: var(--font-main); display: flex; justify-content: center; align-items: center; gap: 8px; width: 100%;}
        .btn:active { transform: scale(0.98); }
        .btn-buy { background: linear-gradient(to right, #0ecb81, #0ba66a); color: #fff; }
        .btn-sell { background: linear-gradient(to right, #f6465d, #d13a4e); color: #fff; }
        .trade-buttons { display: flex; gap: 10px; }
        .text-green { color: var(--accent-green) !important; }
        .text-red { color: var(--accent-red) !important; }
        .text-blue { color: var(--accent-blue) !important; }
        .text-gold { color: var(--accent-gold) !important; }
        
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
        
        @media (max-width: 1024px) {
            body { height: 100dvh; overflow: hidden; } 
            .main-content { padding: 10px; padding-top: 10px; overflow-y: auto; padding-bottom: 80px; }
            .dashboard-grid { display: flex; flex-direction: column; gap: 15px; }
            .left-column, .right-column { display: contents; }
            .chart-panel { order: 0; min-height: 350px; height: 50vh; flex: none; }
            .binary-panel { order: 1; }
            .ai-panel { order: 2; }
            .alert-panel { order: 3; }
            .spot-panel { order: 4; }
            .binary-controls { grid-template-columns: 1fr; }
        }
        
        @media (max-width: 768px) {
            body { flex-direction: column; }
            .sidebar { position: fixed; bottom: 0; left: 0; width: 100%; height: 70px; flex-direction: row; justify-content: space-around; padding: 0 10px; border-right: none; border-top: 1px solid var(--border-color); z-index: 100; background: var(--bg-panel); padding-bottom: env(safe-area-inset-bottom); }
            .sidebar-logo { display: none; }
            .nav-item { width: auto; padding: 12px; border-left: none !important; border-bottom: none !important; }
            .nav-item.active { color: var(--accent-gold); background: rgba(255,255,255,0.05); border-radius: 10px; }
            .top-bar { flex-direction: column; align-items: flex-start; gap: 10px; }
            .bybit-grid-2x2 { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

    <div class="sidebar">
        <div class="sidebar-logo">F</div>
        <a href="index.php" class="nav-item <?php echo ($view === 'terminal' && $page !== 'ai_chat') ? 'active' : ''; ?>"><i class="fas fa-chart-line"></i></a>
        <a href="?view=markets" class="nav-item <?php echo ($view === 'markets') ? 'active' : ''; ?>"><i class="fas fa-globe"></i></a>
        <a href="?view=portfolio" class="nav-item <?php echo ($view === 'portfolio') ? 'active' : ''; ?>"><i class="fas fa-user-circle"></i></a>
        <a href="?view=journal" class="nav-item <?php echo ($view === 'journal') ? 'active' : ''; ?>"><i class="fas fa-book"></i></a>
        <a href="?page=ai_chat" class="nav-item <?php echo ($page === 'ai_chat') ? 'active' : ''; ?>"><i class="fas fa-graduation-cap"></i></a>
        <a href="?view=settings" class="nav-item <?php echo ($view === 'settings') ? 'active' : ''; ?>"><i class="fas fa-cog"></i></a>
    </div>

    <?php if ($page === 'ai_chat'): ?>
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

    <?php elseif ($view === 'markets'): ?>
        <!-- BYBIT STYLE MARKET RADAR PAGE -->
        <div class="main-content" style="background: var(--bg-base);">
            <div class="bybit-top-bar">
                <i class="fas fa-user-circle bybit-icon-btn" style="font-size: 32px; color: var(--text-muted);"></i>
                <div class="bybit-search">
                    <i class="fas fa-search"></i>
                    <span>LINK/USDT</span>
                </div>
                <i class="fas fa-expand bybit-icon-btn"></i>
                <i class="fas fa-gift bybit-icon-btn" style="margin-left: 15px;"></i>
                <i class="fas fa-bell bybit-icon-btn" style="margin-left: 15px;"></i>
            </div>

            <div class="bybit-categories">
                <button class="bybit-cat-btn active">All</button>
                <button class="bybit-cat-btn">Stocks <span style="background:var(--accent-gold); color:#000; padding:1px 5px; border-radius:4px; font-size:9px; position:relative; top:-6px;">New</span></button>
                <button class="bybit-cat-btn">Macro</button>
                <button class="bybit-cat-btn">Crypto</button>
                <button class="bybit-cat-btn">Earn</button>
            </div>

            <div class="bybit-asset-card">
                <div class="bybit-asset-title">
                    Total Assets <i class="fas fa-eye"></i>
                </div>
                <div class="bybit-asset-value">
                    $<?php echo number_format($_SESSION['usd_balance'] + ($_SESSION['btc_balance'] * 48714.50), 2); ?> 
                    <span style="font-size: 16px; color: var(--text-muted); margin-left: 5px;">USD <i class="fas fa-caret-down"></i></span>
                </div>
                <div class="bybit-asset-pnl">
                    Today's P&L +0.55 USD (+5.56%) <i class="fas fa-chevron-down"></i>
                </div>
                <button class="bybit-deposit-btn" onclick="window.location.href='https://www.bybit.com/user/assets/home/deposit'">Deposit</button>
            </div>

            <div class="bybit-quick-actions">
                <div class="bybit-action-item">
                    <div class="bybit-action-icon"><i class="fas fa-exchange-alt"></i></div>
                    <div class="bybit-action-label">P2P<br>Trading</div>
                </div>
                <div class="bybit-action-item">
                    <div class="bybit-action-icon"><i class="fas fa-robot"></i></div>
                    <div class="bybit-action-label">Bybit AI</div>
                </div>
                <div class="bybit-action-item">
                    <div class="bybit-action-icon"><i class="fas fa-sync-alt"></i></div>
                    <div class="bybit-action-label">Convert</div>
                </div>
                <div class="bybit-action-item">
                    <div class="bybit-action-icon">
                        <i class="fas fa-trophy"></i>
                        <span class="bybit-badge">HOT</span>
                    </div>
                    <div class="bybit-action-label">WSOT<br>2026</div>
                </div>
                <div class="bybit-action-item">
                    <div class="bybit-action-icon"><i class="fas fa-ellipsis-h"></i></div>
                    <div class="bybit-action-label">More</div>
                </div>
            </div>

            <div class="bybit-grid-2x2">
                <div class="bybit-card">
                    <div class="bybit-card-header">Stock <i class="fas fa-chevron-right" style="color:var(--text-muted); font-size:12px;"></i></div>
                    <div class="bybit-coin-row">
                        <div class="bybit-coin-info">
                            <div class="bybit-coin-icon" style="background:#fff; color:#000;">A</div>
                            <div class="bybit-coin-symbol">ANTUSDT</div>
                        </div>
                        <div class="bybit-coin-change text-green">+6.05%</div>
                    </div>
                </div>
                <div class="bybit-card">
                    <div class="bybit-card-header">Semiconductors <i class="fas fa-chevron-right" style="color:var(--text-muted); font-size:12px;"></i></div>
                    <div class="bybit-coin-row">
                        <div class="bybit-coin-info">
                            <div class="bybit-coin-icon" style="background:#000; color:#fff;">AMD</div>
                            <div class="bybit-coin-symbol">AMD</div>
                        </div>
                        <div class="bybit-coin-change text-green">+3.76%</div>
                    </div>
                </div>
                <div class="bybit-card">
                    <div class="bybit-card-header">AI <i class="fas fa-chevron-right" style="color:var(--text-muted); font-size:12px;"></i></div>
                    <div class="bybit-coin-row">
                        <div class="bybit-coin-info">
                            <div class="bybit-coin-icon" style="background:#2962ff; color:#fff;">C</div>
                            <div class="bybit-coin-symbol">CRWV</div>
                        </div>
                        <div class="bybit-coin-change text-green">+4.93%</div>
                    </div>
                </div>
                <div class="bybit-card">
                    <div class="bybit-card-header">Memory <i class="fas fa-chevron-right" style="color:var(--text-muted); font-size:12px;"></i></div>
                    <div class="bybit-coin-row">
                        <div class="bybit-coin-info">
                            <div class="bybit-coin-icon" style="background:#0076ce; color:#fff;">D</div>
                            <div class="bybit-coin-symbol">DELL</div>
                        </div>
                        <div class="bybit-coin-change text-green">+2.70%</div>
                    </div>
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
                <div class="bybit-tab" style="background:#1a1d24; border-radius:15px; padding:5px 15px; font-size:12px;">Crypto</div>
                <div class="bybit-tab" style="font-size:12px;">Tokenized Stocks</div>
                <div class="bybit-tab" style="font-size:12px;">New</div>
                <div class="bybit-tab" style="font-size:12px;">Gainers</div>
            </div>

            <div class="bybit-market-list" style="margin-top: 15px;">
                <div class="bybit-market-row">
                    <div class="bybit-market-left">
                        <div class="bybit-market-icon" style="background:#f7931a;">₿</div>
                        <div>
                            <div class="bybit-market-name">BTC / USDT <span style="background:#1a1d24; padding:2px 4px; border-radius:4px; font-size:10px; color:var(--text-muted);">10x</span></div>
                            <div class="bybit-market-vol">Bitcoin | 668.35M</div>
                        </div>
                    </div>
                    <div class="bybit-market-right">
                        <div class="bybit-market-price" id="mkt-btc-price">50,664.2</div>
                        <div class="bybit-market-btn" style="background:var(--accent-green);" id="mkt-btc-change">+9.06%</div>
                    </div>
                </div>
                <div class="bybit-market-row">
                    <div class="bybit-market-left">
                        <div class="bybit-market-icon" style="background:#14f195; color:#000;">S</div>
                        <div>
                            <div class="bybit-market-name">SOL / USDT <span style="background:#1a1d24; padding:2px 4px; border-radius:4px; font-size:10px; color:var(--text-muted);">10x</span></div>
                            <div class="bybit-market-vol">Solana | 40.06M</div>
                        </div>
                    </div>
                    <div class="bybit-market-right">
                        <div class="bybit-market-price" id="mkt-sol-price">62.45</div>
                        <div class="bybit-market-btn" style="background:var(--accent-green);" id="mkt-sol-change">+5.78%</div>
                    </div>
                </div>
            </div>
            
            <div style="height: 80px;"></div>
        </div>

    <?php elseif ($view === 'portfolio'): ?>
        <!-- PREMIUM PROFILE & CONVERTER PAGE -->
        <div class="main-content">
            <div class="page-header"><i class="fas fa-user-circle text-gold"></i> Profile & Assets</div>
            
            <div class="portfolio-card" style="background: linear-gradient(145deg, #1a1810 0%, var(--bg-panel) 100%); border: 1px solid var(--accent-gold); padding: 20px; border-radius: 16px; margin-bottom: 20px; text-align: center; box-shadow: 0 8px 30px rgba(243, 186, 47, 0.1);">
                <div class="portfolio-title" style="font-size: 14px; color: var(--text-muted); margin-bottom: 10px;">Total Assets (USD)</div>
                <div class="portfolio-value" style="font-size: 36px; font-family: var(--font-mono); font-weight: bold; color: var(--accent-gold); margin-bottom: 10px;">$<?php echo number_format($_SESSION['usd_balance'] + ($_SESSION['btc_balance'] * 48714.50), 2); ?></div>
                <div style="font-size:13px; color:var(--text-muted);">Est. Value in BTC: <?php echo number_format($_SESSION['btc_balance'], 6); ?> BTC</div>
            </div>

            <div class="action-grid" style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 20px;">
                <a href="https://www.bybit.com/p2p/" target="_blank" class="action-btn" style="background: var(--bg-panel); border: 1px solid var(--border-color); border-radius: 12px; padding: 15px 10px; text-align: center; text-decoration: none; color: var(--text-main); display: flex; flex-direction: column; align-items: center; gap: 8px; transition: 0.2s;">
                    <i class="fas fa-exchange-alt" style="font-size: 20px; color: var(--accent-gold);"></i><span style="font-size: 11px; font-weight: 600;">P2P</span>
                </a>
                <a href="https://www.bybit.com/user/assets/home/deposit" target="_blank" class="action-btn" style="background: var(--bg-panel); border: 1px solid var(--border-color); border-radius: 12px; padding: 15px 10px; text-align: center; text-decoration: none; color: var(--text-main); display: flex; flex-direction: column; align-items: center; gap: 8px; transition: 0.2s;">
                    <i class="fas fa-arrow-down" style="font-size: 20px; color: var(--accent-gold);"></i><span style="font-size: 11px; font-weight: 600;">Deposit</span>
                </a>
                <a href="https://www.bybit.com/user/assets/home/withdraw" target="_blank" class="action-btn" style="background: var(--bg-panel); border: 1px solid var(--border-color); border-radius: 12px; padding: 15px 10px; text-align: center; text-decoration: none; color: var(--text-main); display: flex; flex-direction: column; align-items: center; gap: 8px; transition: 0.2s;">
                    <i class="fas fa-arrow-up" style="font-size: 20px; color: var(--accent-gold);"></i><span style="font-size: 11px; font-weight: 600;">Withdraw</span>
                </a>
                <a href="https://www.bybit.com/user/assets/home/transfer" target="_blank" class="action-btn" style="background: var(--bg-panel); border: 1px solid var(--border-color); border-radius: 12px; padding: 15px 10px; text-align: center; text-decoration: none; color: var(--text-main); display: flex; flex-direction: column; align-items: center; gap: 8px; transition: 0.2s;">
                    <i class="fas fa-arrows-alt-h" style="font-size: 20px; color: var(--accent-gold);"></i><span style="font-size: 11px; font-weight: 600;">Transfer</span>
                </a>
            </div>

            <div class="panel" style="border-color: var(--accent-gold); background: var(--bg-panel); border-radius: 16px; padding: 18px; border: 1px solid var(--accent-gold);">
                <div class="panel-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;"><div class="panel-title text-gold" style="font-size: 13px; color: var(--accent-gold); font-weight: 600; text-transform: uppercase; letter-spacing: 1px;">Instant Converter</div></div>
                <div style="display:flex; flex-direction:column; gap:10px;">
                    <div style="background:var(--bg-base); padding:12px; border-radius:8px; display:flex; justify-content:space-between;">
                        <span style="color:var(--text-muted);">From (USDT)</span>
                        <span style="font-family:var(--font-mono); font-weight:bold;">$<?php echo number_format($_SESSION['usd_balance'], 2); ?></span>
                    </div>
                    <div style="text-align:center; color:var(--text-muted);"><i class="fas fa-arrow-down"></i></div>
                    <div style="background:var(--bg-base); padding:12px; border-radius:8px; display:flex; justify-content:space-between;">
                        <span style="color:var(--text-muted);">To (BTC)</span>
                        <span style="font-family:var(--font-mono); font-weight:bold;"><?php echo number_format($_SESSION['btc_balance'], 6); ?> BTC</span>
                    </div>
                    <button class="btn btn-buy" style="margin-top:10px; background: linear-gradient(to right, #0ecb81, #0ba66a); color: #fff; padding: 12px; border: none; border-radius: 8px; font-weight: 600;" onclick="alert('Please use the Bybit App or the terminal quick trade to convert.')">Convert Now</button>
                </div>
            </div>

            <div class="panel" style="margin-top: 15px; background: var(--bg-panel); border-radius: 16px; padding: 18px; border: 1px solid var(--border-color);">
                <div class="panel-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;"><div class="panel-title" style="font-size: 13px; color: var(--text-muted); font-weight: 600; text-transform: uppercase; letter-spacing: 1px;">Wallet Breakdown</div></div>
                <div class="wallet-grid" style="display: grid; grid-template-columns: 1fr; gap: 10px; margin-bottom: 15px;">
                    <div class="wallet-item" style="background: rgba(0,0,0,0.3); padding: 12px; border-radius: 8px; border: 1px solid var(--border-color); display:flex; justify-content:space-between; align-items:center;">
                        <div>
                            <span class="wallet-label" style="font-size: 11px; color: var(--text-muted); margin-bottom: 4px; display: block;">USDT Balance (Tether)</span>
                            <div class="wallet-value" style="font-size: 16px; font-family: var(--font-mono); font-weight: 700; color: var(--text-main);">$<?php echo number_format($_SESSION['usd_balance'], 2); ?></div>
                        </div>
                        <i class="fas fa-coins" style="color:var(--accent-green); font-size:24px;"></i>
                    </div>
                    <div class="wallet-item" style="background: rgba(0,0,0,0.3); padding: 12px; border-radius: 8px; border: 1px solid var(--border-color); display:flex; justify-content:space-between; align-items:center;">
                        <div>
                            <span class="wallet-label" style="font-size: 11px; color: var(--text-muted); margin-bottom: 4px; display: block;">BTC Balance (Bitcoin)</span>
                            <div class="wallet-value" style="font-size: 16px; font-family: var(--font-mono); font-weight: 700; color: var(--text-main);"><?php echo number_format($_SESSION['btc_balance'], 6); ?></div>
                        </div>
                        <i class="fab fa-bitcoin" style="color:#f7931a; font-size:24px;"></i>
                    </div>
                </div>
            </div>
        </div>

    <?php elseif ($view === 'journal'): ?>
        <div class="main-content">
            <div class="page-header" style="font-size: 24px; font-weight: 700; margin-bottom: 10px; color: var(--text-main); display: flex; justify-content: space-between; align-items: center;"><i class="fas fa-book text-gold"></i> Trade Journal</div>
            <div class="panel" style="background: var(--bg-panel); border-radius: 16px; padding: 18px; border: 1px solid var(--border-color);">
                <div style="text-align: center; color: var(--text-muted); padding: 30px 10px;">
                    <i class="fas fa-history" style="font-size: 40px; margin-bottom: 15px; opacity: 0.5;"></i><br>
                    Trade history is currently being pulled directly from Bybit.<br>
                    <a href="https://www.bybit.com/user/assets/order" target="_blank" style="color: var(--accent-gold); margin-top: 10px; display: inline-block;">View Full History on Bybit</a>
                </div>
            </div>
        </div>

    <?php elseif ($view === 'settings'): ?>
        <div class="main-content">
            <div class="page-header" style="font-size: 24px; font-weight: 700; margin-bottom: 10px; color: var(--text-main); display: flex; justify-content: space-between; align-items: center;"><i class="fas fa-cog text-muted"></i> Terminal Settings</div>
            <div class="panel" style="background: var(--bg-panel); border-radius: 16px; padding: 18px; border: 1px solid var(--border-color);">
                <div style="padding: 20px 0;">
                    <h3 style="margin-bottom: 15px; font-size: 16px;">API Integrations</h3>
                    <label style="display: block; margin-bottom: 8px; color: var(--text-muted); font-size: 12px;">Bybit Demo API Key</label>
                    <input type="password" style="width: 100%; padding: 12px; background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); border-radius: 8px; color: white; margin-bottom: 15px;" value="<?php echo isset($_ENV['BYBIT_DEMO_API_KEY']) ? '••••••••••••••••••••••••••••' : 'Not Set'; ?>" readonly>
                    
                    <label style="display: block; margin-bottom: 8px; color: var(--text-muted); font-size: 12px;">Bybit Live API Key</label>
                    <input type="password" style="width: 100%; padding: 12px; background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); border-radius: 8px; color: white; margin-bottom: 15px;" value="<?php echo isset($_ENV['BYBIT_API_KEY']) ? '••••••••••••••••••••••••••••' : 'Not Set'; ?>" readonly>

                    <label style="display: block; margin-bottom: 8px; color: var(--text-muted); font-size: 12px;">Groq API Key</label>
                    <input type="password" style="width: 100%; padding: 12px; background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); border-radius: 8px; color: white; margin-bottom: 15px;" value="••••••••••••••••••••••••••••" readonly>
                    
                    <a href="?reset=1" class="btn btn-sell" style="width: auto; padding: 10px 20px; text-decoration: none; display: inline-block; background: linear-gradient(to right, #f6465d, #d13a4e); color: #fff; border: none; border-radius: 8px; font-weight: 600;">Force Reset Session</a>
                </div>
            </div>
        </div>

    <?php else: ?>
        <!-- MAIN TERMINAL PAGE -->
        <div class="main-content">
            <?php if ($balanceError): ?>
                <div style="background: #f6465d; color: white; padding: 15px; border-radius: 8px; font-weight: bold; margin-bottom: 10px;">
                    <i class="fas fa-exclamation-triangle"></i> WARNING: <?php echo htmlspecialchars($balanceError); ?>
                    <br><br><a href="?toggle_mode=1" style="color: yellow; text-decoration: underline;">Switch Modes</a>
                </div>
            <?php endif; ?>
            
            <div class="top-bar">
                <div class="ticker-info">
                    <div class="ticker-symbol"><span class="btc-icon">₿</span> BTC/USDT</div>
                    <div class="ticker-price" id="live-price">Loading...</div>
                </div>
                <div style="text-align: right;">
                    <div style="font-size: 11px; color: var(--text-muted);">Total Equity</div>
                    <div style="font-family: var(--font-mono); font-weight: bold; font-size: 16px;" id="total-equity">$0.00</div>
                </div>
            </div>

            <div class="dashboard-grid">
                <div class="left-column">
                    <div class="panel chart-panel">
                        <div class="panel-header">
                            <div class="panel-title"><i class="fas fa-chart-area"></i> Advanced Chart</div>
                            <div class="timeframe-selector">
                                <button class="tf-btn active" onclick="changeTimeframe('1m', this)">1m</button>
                                <button class="tf-btn" onclick="changeTimeframe('5m', this)">5m</button>
                                <button class="tf-btn" onclick="changeTimeframe('15m', this)">15m</button>
                                <button class="tf-btn" onclick="changeTimeframe('1h', this)">1h</button>
                            </div>
                        </div>
                        <div id="chart-container"><canvas id="priceChart"></canvas></div>
                    </div>
                </div>

                <div class="right-column">
                    <div class="panel binary-panel">
                        <div class="panel-header"><div class="panel-title"><i class="fas fa-bolt"></i> Quick Trade</div></div>
                        
                        <div id="active-trades-container">
                            <?php if (!empty($_SESSION['open_binary'])): ?>
                                <?php foreach ($_SESSION['open_binary'] as $tradeId => $bet): ?>
                                    <div class="active-binary-box" id="trade-box-<?php echo $tradeId; ?>">
                                        <button class="btn" style="position: absolute; top: 10px; right: 10px; width: auto; padding: 5px 10px; background: var(--accent-red); color: white; border-radius: 4px; font-size: 12px;" onclick="cancelBinary('<?php echo $tradeId; ?>')">X</button>
                                        <div style="font-size: 11px; color: var(--text-muted); letter-spacing: 1px;">ACTIVE POSITION</div>
                                        <div style="font-size: 18px; font-weight: bold; margin-top: 5px;">
                                            <?php echo $bet['direction']; ?> @ $<?php echo number_format($bet['entry_price'], 2); ?>
                                        </div>
                                        <div class="live-pnl" id="binary-pnl-<?php echo $tradeId; ?>">Current Value: $0.00</div>
                                        <button class="btn btn-gold" style="width:100%; padding: 12px; font-size: 16px; background: var(--accent-gold); color: black; font-weight: bold; margin-top: 10px;" onclick="cashOutBinary('<?php echo $tradeId; ?>')">CLOSE POSITION</button>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>

                        <div id="binary-form-area">
                            <div class="binary-controls">
                                <div class="binary-input-group">
                                    <label>Amount (USDT)</label>
                                    <input type="number" id="binary-stake" value="10" min="1" placeholder="USDT Amount">
                                </div>
                            </div>
                            <div class="binary-actions">
                                <button class="btn-binary-call" onclick="executeBinary('binary_call')">BUY / LONG <i class="fas fa-arrow-up"></i></button>
                                <button class="btn-binary-put" onclick="executeBinary('binary_put')">SELL / SHORT <i class="fas fa-arrow-down"></i></button>
                            </div>
                        </div>
                    </div>

                    <div class="panel ai-panel">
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
                        <div class="ai-details-box">
                            <div class="ai-stat-row"><span class="ai-stat-label">Confidence</span><span class="ai-stat-value" id="ai-confidence">--</span></div>
                            <div id="ai-reason" style="font-size: 11px; color: var(--text-muted); line-height: 1.4; margin-top: 5px;">*AI signals are based on live SMA and MACD crossovers.</div>
                        </div>
                    </div>

                    <div class="panel alert-panel">
                        <div class="panel-header"><div class="panel-title"><i class="fas fa-bell"></i> Price Alerts</div></div>
                        <div class="alert-controls">
                            <select id="alert-condition" class="alert-select"><option value="above">Above</option><option value="below">Below</option></select>
                            <input type="number" id="alert-target" class="alert-input" placeholder="Target Price">
                        </div>
                        <button class="btn-alert" onclick="setAlert()">Set Alert</button>
                    </div>

                    <!-- NEW LIVE CONVERTER PANEL -->
                    <div class="panel" style="border: 1px solid rgba(14, 203, 129, 0.4); background: linear-gradient(180deg, rgba(14, 203, 129, 0.05) 0%, var(--bg-panel) 100%); flex-shrink: 0;">
                        <div class="panel-header"><div class="panel-title" style="color: var(--accent-green);"><i class="fas fa-exchange-alt"></i> Live Converter</div></div>
                        
                        <div class="binary-controls" style="grid-template-columns: 1fr 30px 1fr; align-items: center; margin-bottom: 10px;">
                            <div class="binary-input-group">
                                <label>From</label>
                                <select id="conv-from" class="alert-select" style="margin-bottom: 5px;" onchange="updateConverter()">
                                    <option value="BTC">BTC</option>
                                    <option value="USDT">USDT ($)</option>
                                </select>
                                <input type="number" id="conv-amount" class="alert-input" value="0.00020479" placeholder="0.00" oninput="updateConverter()">
                            </div>
                            <div style="text-align: center; color: var(--text-muted); margin-top: 15px;">
                                <i class="fas fa-arrows-alt-h"></i>
                            </div>
                            <div class="binary-input-group">
                                <label>To</label>
                                <select id="conv-to" class="alert-select" style="margin-bottom: 5px;">
                                    <option value="USDT">USDT ($)</option>
                                    <option value="BTC">BTC</option>
                                </select>
                                <input type="text" id="conv-result" class="alert-input" value="0.00" readonly style="background: rgba(14, 203, 129, 0.1); color: var(--accent-green); border-color: var(--accent-green);">
                            </div>
                        </div>

                        <div style="font-size: 11px; color: var(--text-muted); text-align: center; margin-bottom: 10px;">
                            1 BTC ≈ <span id="conv-rate" style="color: var(--text-main);">Loading...</span> USDT <span class="text-green" style="background: rgba(14, 203, 129, 0.2); padding: 2px 6px; border-radius: 4px;">0 Transaction Fees</span>
                        </div>
                        
                        <button class="btn" style="background: var(--accent-gold); color: #000; font-weight: bold; padding: 12px;" onclick="updateConverter()">Quote</button>
                    </div>

                    <div class="panel spot-panel">
                        <div class="panel-header"><div class="panel-title"><i class="fas fa-wallet"></i> Spot Execution</div></div>
                        <div class="wallet-grid">
                            <div class="wallet-item">
                                <span class="wallet-label">USDT Balance</span>
                                <div class="wallet-value" id="usd-balance">$<?php echo number_format($_SESSION['usd_balance'], 2); ?></div>
                            </div>
                            <div class="wallet-item"><span class="wallet-label">BTC Balance</span><div class="wallet-value" id="btc-balance"><?php echo number_format($_SESSION['btc_balance'], 6); ?></div></div>
                        </div>

                        <a href="?toggle_mode=1" class="btn" style="background: <?php echo $isDemo ? 'var(--accent-gold)' : 'var(--bg-hover)'; ?>; color: <?php echo $isDemo ? '#000' : 'var(--text-main)'; ?>; border: 1px solid <?php echo $isDemo ? 'var(--accent-gold)' : 'var(--border-color)'; ?>; margin-bottom: 15px; text-decoration: none;">
                            <i class="fas <?php echo $isDemo ? 'fa-flask' : 'fa-bolt'; ?>"></i> 
                            Switch to <?php echo $isDemo ? 'LIVE' : 'DEMO'; ?> Account
                        </a>
                        
                        <div class="trade-buttons">
                            <button class="btn btn-buy" onclick="executeBinary('binary_call')">BUY / LONG</button>
                            <button class="btn btn-sell" onclick="executeBinary('binary_put')">SELL / SHORT</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <script>
        let currentPrice = 0;
        let chartData = []; 
        let currentTimeframe = '1m';
        let ws = null; 
        let wsReconnectTimer = null;
        let isTabActive = true;

        // --- MARKET PAGE SPECIFIC WEBSOCKET (Runs only on Markets View) ---
        if (window.location.search.includes('view=markets')) {
            const mktWs = new WebSocket('wss://stream.bybit.com/v5/public/spot');
            mktWs.onopen = () => {
                mktWs.send(JSON.stringify({ "op": "subscribe", "args": ["tickers.BTCUSDT", "tickers.SOLUSDT"] }));
            };
            mktWs.onmessage = (event) => {
                const data = JSON.parse(event.data);
                if (data.topic === 'tickers.BTCUSDT') {
                    const price = parseFloat(data.data.lastPrice).toLocaleString('en-US', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
                    const change = (parseFloat(data.data.price24hPcnt) * 100).toFixed(2);
                    document.getElementById('mkt-btc-price').innerText = price;
                    const changeEl = document.getElementById('mkt-btc-change');
                    changeEl.innerText = (change > 0 ? '+' : '') + change + '%';
                    changeEl.style.background = change >= 0 ? 'var(--accent-green)' : 'var(--accent-red)';
                }
                if (data.topic === 'tickers.SOLUSDT') {
                    const price = parseFloat(data.data.lastPrice).toFixed(2);
                    const change = (parseFloat(data.data.price24hPcnt) * 100).toFixed(2);
                    document.getElementById('mkt-sol-price').innerText = price;
                    const changeEl = document.getElementById('mkt-sol-change');
                    changeEl.innerText = (change > 0 ? '+' : '') + change + '%';
                    changeEl.style.background = change >= 0 ? 'var(--accent-green)' : 'var(--accent-red)';
                }
            };
        }

        // --- TERMINAL PAGE LOGIC ---
        if (document.getElementById('priceChart')) {
            const canvas = document.getElementById('priceChart');
            const ctx = canvas.getContext('2d');
            
            let resizeTimeout;
            window.addEventListener('resize', () => { 
                clearTimeout(resizeTimeout); 
                resizeTimeout = setTimeout(() => { resizeCanvas(); drawChart(); }, 300); 
            });
            
            window.addEventListener('orientationchange', () => {
                setTimeout(() => { resizeCanvas(); drawChart(); }, 500); 
            });

            function resizeCanvas() {
                const rect = canvas.parentElement.getBoundingClientRect();
                const dpr = window.devicePixelRatio || 1;
                canvas.width = rect.width * dpr; 
                canvas.height = rect.height * dpr;
                ctx.scale(dpr, dpr); 
                drawChart();
            }

            window.changeTimeframe = async function(tf, btnElement) {
                currentTimeframe = tf;
                document.querySelectorAll('.tf-btn').forEach(btn => { btn.classList.remove('active'); });
                btnElement.classList.add('active');
                await loadInitialData();
            }

            async function loadInitialData() {
                try {
                    let bybitInterval = '1';
                    if (currentTimeframe === '5m') bybitInterval = '5';
                    else if (currentTimeframe === '15m') bybitInterval = '15';
                    else if (currentTimeframe === '1h') bybitInterval = '60';

                    const response = await fetch(`https://api.bybit.com/v5/market/kline?category=spot&symbol=BTCUSDT&interval=${bybitInterval}&limit=100`);
                    const resData = await response.json();
                    
                    if (!resData.result || !resData.result.list) throw new Error("Invalid data");
                    const rawData = resData.result.list.reverse();
                    
                    chartData = rawData.map(c => ({ 
                        time: parseInt(c[0] / 1000), 
                        open: parseFloat(c[1]), 
                        high: parseFloat(c[2]), 
                        low: parseFloat(c[3]), 
                        close: parseFloat(c[4]), 
                        volume: parseFloat(c[5]) 
                    }));

                    if(chartData.length > 0) {
                        currentPrice = chartData[chartData.length - 1].close;
                        updatePriceUI(currentPrice);
                        resizeCanvas(); 
                        drawChart();
                    }
                    connectWebSocket();
                    runQuantAI();
                } catch (e) { console.error("Data Error:", e); }
            }

            function drawChart() {
                if (chartData.length === 0) return;
                const rect = canvas.parentElement.getBoundingClientRect();
                const width = rect.width - 70; const height = rect.height - 30; 
                ctx.clearRect(0, 0, canvas.width, canvas.height);
                const visibleData = chartData.slice(-50);
                let minPrice = Infinity, maxPrice = -Infinity, maxVolume = 0;
                visibleData.forEach(c => { if (c.low < minPrice) minPrice = c.low; if (c.high > maxPrice) maxPrice = c.high; if (c.volume > maxVolume) maxVolume = c.volume; });
                const priceRange = maxPrice - minPrice || 1;
                const padding = 20; const chartHeight = height - 60; const volumeHeight = 40; 
                const candleWidth = Math.max(2, (width / visibleData.length) * 0.7);
                const spacing = width / visibleData.length;
                
                ctx.strokeStyle = 'rgba(42, 46, 53, 0.5)'; ctx.lineWidth = 1;
                for(let i=0; i<=4; i++) {
                    let y = padding + (i * (chartHeight - padding*2) / 4);
                    ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(width, y); ctx.stroke();
                    ctx.fillStyle = '#8b95a5'; ctx.font = '10px JetBrains Mono';
                    let priceVal = maxPrice - (i * priceRange / 4);
                    ctx.fillText('$' + priceVal.toFixed(0), width + 8, y + 4);
                }
                
                visibleData.forEach((candle, i) => {
                    const x = (i * spacing) + (spacing / 2);
                    const mapY = (price) => padding + ((maxPrice - price) / priceRange) * (chartHeight - padding*2);
                    const openY = mapY(candle.open), closeY = mapY(candle.close);
                    const highY = mapY(candle.high), lowY = mapY(candle.low);
                    const isGreen = candle.close >= candle.open;
                    const color = isGreen ? '#0ecb81' : '#f6465d';
                    
                    ctx.beginPath(); ctx.strokeStyle = color; ctx.lineWidth = 1; ctx.moveTo(x, highY); ctx.lineTo(x, lowY); ctx.stroke();
                    ctx.fillStyle = color;
                    const bodyHeight = Math.max(1, Math.abs(openY - closeY));
                    ctx.fillRect(x - candleWidth/2, Math.min(openY, closeY), candleWidth, bodyHeight);
                    
                    const volHeight = (candle.volume / maxVolume) * volumeHeight;
                    ctx.fillStyle = isGreen ? 'rgba(14, 203, 129, 0.3)' : 'rgba(246, 70, 93, 0.3)';
                    ctx.fillRect(x - candleWidth/2, height - volHeight, candleWidth, volHeight);
                });

                const currentY = padding + ((maxPrice - currentPrice) / priceRange) * (chartHeight - padding*2);
                ctx.beginPath(); ctx.setLineDash([5, 5]); ctx.strokeStyle = '#f3ba2f'; ctx.moveTo(0, currentY); ctx.lineTo(width, currentY); ctx.stroke(); ctx.setLineDash([]); 

                if (Object.keys(openBinaries).length > 0) {
                    Object.values(openBinaries).forEach(binary => {
                        const entryY = padding + ((maxPrice - binary.entry_price) / priceRange) * (chartHeight - padding*2);
                        ctx.beginPath(); ctx.setLineDash([]); 
                        ctx.strokeStyle = binary.direction === 'BUY' ? '#2962ff' : '#f6465d'; 
                        ctx.lineWidth = 2; ctx.moveTo(0, entryY); ctx.lineTo(width, entryY); ctx.stroke();
                        ctx.fillStyle = ctx.strokeStyle; ctx.font = 'bold 10px Inter';
                        ctx.fillText((binary.direction === 'BUY' ? 'BUY: $' : 'SELL: $') + binary.entry_price.toFixed(2), 10, entryY - 5);
                    });
                }
            }

            function connectWebSocket() {
                if (ws) { ws.close(); }
                if (wsReconnectTimer) clearTimeout(wsReconnectTimer);
                
                ws = new WebSocket('wss://stream.bybit.com/v5/public/spot');
                ws.onopen = () => { 
                    ws.send(JSON.stringify({ "op": "subscribe", "args": ["publicTrade.BTCUSDT"] })); 
                };
                ws.onmessage = (event) => {
                    if (!isTabActive) return;
                    const data = JSON.parse(event.data);
                    if (data.topic === 'publicTrade.BTCUSDT') {
                        const price = parseFloat(data.data[0].p);
                        currentPrice = price;
                        updatePriceUI(price);
                        
                        if (chartData.length > 0) {
                            const lastCandle = chartData[chartData.length - 1];
                            let tfMs = 60000; 
                            if (currentTimeframe === '5m') tfMs = 300000;
                            else if (currentTimeframe === '15m') tfMs = 900000;
                            else if (currentTimeframe === '1h') tfMs = 3600000;
                            
                            const now = Date.now();
                            const candleTimeMs = lastCandle.time * 1000; 
                            
                            if (now >= candleTimeMs + tfMs) {
                                chartData.push({ time: lastCandle.time + (tfMs / 1000), open: price, high: price, low: price, close: price, volume: 0 });
                                if (chartData.length > 100) chartData.shift();
                            } else {
                                lastCandle.close = price;
                                lastCandle.high = Math.max(lastCandle.high, price);
                                lastCandle.low = Math.min(lastCandle.low, price);
                            }
                            drawChart();
                            updateBinaryPnL(price);
                            
                            // --- DYNAMIC ISLAND UPDATE ---
                            const usd = <?php echo $_SESSION['usd_balance']; ?>;
                            const btc = <?php echo $_SESSION['btc_balance']; ?>;
                            const equity = usd + (btc * price);
                            updateMediaSession(price, equity);
                        }
                    }
                };
                ws.onclose = () => { 
                    if (isTabActive) { wsReconnectTimer = setTimeout(connectWebSocket, 3000); }
                };
            }

            function updatePriceUI(price) {
                document.getElementById('live-price').innerText = '$' + price.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                const usd = <?php echo $_SESSION['usd_balance']; ?>;
                const btc = <?php echo $_SESSION['btc_balance']; ?>;
                const equity = usd + (btc * price);
                document.getElementById('total-equity').innerText = '$' + equity.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                
                if(document.getElementById('conv-rate')) {
                    document.getElementById('conv-rate').innerText = price.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                    updateConverter();
                }
            }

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
                if (fromCoin === 'BTC' && toCoin === 'USDT') {
                    finalAmount = amount * rate;
                    resultInput.value = finalAmount.toFixed(2);
                } else if (fromCoin === 'USDT' && toCoin === 'BTC') {
                    finalAmount = amount / rate;
                    resultInput.value = finalAmount.toFixed(8);
                }
            }

            window.updateBinaryPnL = function(price) {
                if (Object.keys(openBinaries).length === 0) return;
                Object.values(openBinaries).forEach(binary => {
                    const pnlEl = document.getElementById('binary-pnl-' + binary.id);
                    if (!pnlEl) return;
                    
                    let currentValue = binary.btc_amount * price; 
                    let profit = currentValue - binary.stake;
                    
                    if (profit >= 0) {
                        pnlEl.innerText = `Current Value: +$${currentValue.toFixed(2)}`;
                        pnlEl.className = 'live-pnl text-green';
                    } else {
                        pnlEl.innerText = `Current Value: $${currentValue.toFixed(2)}`;
                        pnlEl.className = 'live-pnl text-red';
                    }
                });
            };

            window.executeBinary = function(action) {
                const stake = document.getElementById('binary-stake').value;
                const btn = event.target;
                btn.innerText = "PROCESSING...";
                btn.disabled = true;
                const formData = new FormData();
                formData.append('action', action); formData.append('current_price', currentPrice);
                formData.append('stake', stake); formData.append('ajax', '1');
                fetch('index.php', { method: 'POST', body: formData }).then(res => res.json()).then(data => { 
                    if (data.success) {
                        localStorage.setItem('ffb_open_trades', JSON.stringify(data.open_binary));
                        window.location.reload(); 
                    } 
                    else { alert(data.message); btn.innerText = action === 'binary_call' ? "BUY / LONG ↑" : "SELL / SHORT ↓"; btn.disabled = false; }
                });
            }

            window.cashOutBinary = function(tradeId) {
                if (!confirm("Are you sure you want to close this spot position?")) return;
                const box = document.getElementById('trade-box-' + tradeId);
                const btn = box ? box.querySelector('.btn-gold') : null;
                let originalText = "CLOSE POSITION";
                if (btn) { originalText = btn.innerText; btn.innerText = "CLOSING..."; btn.disabled = true; }

                const formData = new FormData();
                formData.append('action', 'cash_out_binary'); formData.append('trade_id', tradeId);
                formData.append('current_price', currentPrice); formData.append('ajax', '1');
                fetch('index.php', { method: 'POST', body: formData }).then(res => res.json()).then(data => { 
                    alert(data.message); 
                    if(data.success) { 
                        localStorage.removeItem('ffb_open_trades');
                        window.location.reload(); 
                    } else { if (btn) { btn.innerText = originalText; btn.disabled = false; } }
                });
            }

            window.cancelBinary = function(tradeId) {
                if (!confirm("Are you sure you want to sell this position?")) return;
                const formData = new FormData();
                formData.append('action', 'cancel_binary'); formData.append('trade_id', tradeId); formData.append('current_price', currentPrice); formData.append('ajax', '1');
                fetch('index.php', { method: 'POST', body: formData }).then(res => res.json()).then(data => { 
                    alert(data.message); 
                    localStorage.removeItem('ffb_open_trades');
                    window.location.reload(); 
                });
            }

            async function runQuantAI() {
                try {
                    const response = await fetch('?action=analyze');
                    const data = await response.json();
                    if (data.error) return;
                    const badge = document.getElementById('ai-status-badge');
                    badge.innerText = data.status;
                    if (data.status === 'CONFIRMED') { badge.className = 'ai-score-badge bg-green'; }
                    else if (data.status === 'SETUP') { badge.className = 'ai-score-badge text-gold'; }
                    else { badge.className = 'ai-score-badge text-muted'; }
                    const signalEl = document.getElementById('ai-signal');
                    signalEl.innerText = data.signal;
                    signalEl.className = data.signal === 'BUY' ? 'ai-signal-text text-green' : (data.signal === 'SELL' ? 'ai-signal-text text-red' : 'ai-signal-text text-blue');
                    document.getElementById('ai-subtext').innerText = data.reason;
                } catch (e) { console.error("AI Error:", e); }
            }
            setInterval(runQuantAI, 5000);

            resizeCanvas(); loadInitialData(); 
        }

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

        // ==========================================
        // iOS DYNAMIC ISLAND & LOCK SCREEN MEDIA CONTROLS
        // ==========================================
        
        // 1. Create a silent audio track to keep the session alive
        const silentAudio = new Audio('data:audio/wav;base64,UklGRigAAABXQVZFZm10IBIAAAABAAEARKwAAIhYAQACABAAAABkYXRhAgAAAAEA');
        silentAudio.loop = true;

        // 2. The function to update the media session info
        function updateMediaSession(price, equity) {
            if ('mediaSession' in navigator) {
                navigator.mediaSession.metadata = new MediaMetadata({
                    title: `BTC: $${price.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`,
                    artist: `Total Equity: $${equity.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`,
                    album: 'FFB Quant Terminal',
                    artwork: [
                        { src: 'https://via.placeholder.com/96/9b5de5/ffffff?text=BTC', sizes: '96x96', type: 'image/png' },
                        { src: 'https://via.placeholder.com/128/9b5de5/ffffff?text=BTC', sizes: '128x128', type: 'image/png' },
                        { src: 'https://via.placeholder.com/192/9b5de5/ffffff?text=BTC', sizes: '192x192', type: 'image/png' },
                        { src: 'https://via.placeholder.com/512/9b5de5/ffffff?text=BTC', sizes: '512x512', type: 'image/png' }
                    ]
                });

                navigator.mediaSession.setActionHandler('play', () => { 
                    silentAudio.play(); 
                    navigator.mediaSession.playbackState = "playing";
                });
                navigator.mediaSession.setActionHandler('pause', () => { 
                    silentAudio.pause(); 
                    navigator.mediaSession.playbackState = "paused";
                });
                navigator.mediaSession.setActionHandler('previoustrack', () => {
                    // Optional: Refresh price
                });
                navigator.mediaSession.setActionHandler('nexttrack', () => {
                    // Optional: Refresh price
                });
            }
        }

        // 3. Start the session when the user first clicks anywhere on the page
        document.body.addEventListener('click', function initMediaSession() {
            if ('mediaSession' in navigator && silentAudio.paused) {
                silentAudio.play().then(() => {
                    navigator.mediaSession.playbackState = "playing";
                    document.body.removeEventListener('click', initMediaSession);
                }).catch(e => console.log("Audio play blocked by browser", e));
            }
        }, { once: false });
    </script>
</body>
</html>