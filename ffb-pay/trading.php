<?php
// ==========================================
// 1. SECURE ENVIRONMENT LOADER
// ==========================================
$envFile = __DIR__ . '/.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue;
        list($name, $value) = explode('=', $line, 2);
        $_ENV[trim($name)] = trim($value);
    }
}

session_start();

if (!isset($_SESSION['usd_balance'])) {
    $_SESSION['usd_balance'] = 2363750.00; 
    $_SESSION['btc_balance'] = 0.00000000;
    $_SESSION['open_trade'] = null;
    $_SESSION['trade_logs'] = [];
    $_SESSION['open_binary'] = null;
    $_SESSION['binary_history'] = [];
    $_SESSION['chat_history'] = [];
    $_SESSION['trade_journal'] = [];
    $_SESSION['price_alerts'] = [];
}

$view = $_GET['view'] ?? 'terminal';
$page = $_GET['page'] ?? '';

// ==========================================
// 2. FFB QUANT ENGINE (BACKEND AI)
// ==========================================
class FFB_Quant_Engine {
    private function getKlines($interval, $limit = 100) {
        $ch = curl_init("https://api.binance.com/api/v3/klines?symbol=BTCUSDT&interval={$interval}&limit={$limit}");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0');
        $response = curl_exec($ch);
        curl_close($ch);
        return json_decode($response, true);
    }

    private function calculateEMA($prices, $period) {
        $k = 2 / ($period + 1);
        $ema = $prices[0];
        foreach ($prices as $price) { $ema = ($price - $ema) * $k + $ema; }
        return $ema;
    }

    private function calculateRSI($prices, $period = 14) {
        $gains = 0; $losses = 0;
        for ($i = count($prices) - $period; $i < count($prices); $i++) {
            $diff = $prices[$i] - $prices[$i-1];
            if ($diff >= 0) $gains += $diff; else $losses -= $diff;
        }
        $rs = $gains / ($losses ?: 1);
        return 100 - (100 / (1 + $rs));
    }

    private function detectMarketStructure($klines) {
        $highs = []; $lows = [];
        foreach ($klines as $k) { $highs[] = (float)$k[2]; $lows[] = (float)$k[3]; }
        $recentHighs = array_slice($highs, -20);
        $recentLows = array_slice($lows, -20);
        $isUptrend = $recentHighs[19] > $recentHighs[10] && $recentLows[19] > $recentLows[10];
        $isDowntrend = $recentHighs[19] < $recentHighs[10] && $recentLows[19] < $recentLows[10];
        return [
            'trend' => $isUptrend ? 'BULLISH' : ($isDowntrend ? 'BEARISH' : 'RANGING'),
            'recent_high' => end($recentHighs),
            'recent_low' => end($recentLows)
        ];
    }

    public function analyze() {
        $tf1m = $this->getKlines('1m', 50);
        $tf5m = $this->getKlines('5m', 50);
        if (!$tf1m || !$tf5m) return ['error' => 'API Limit Reached'];

        $close1m = array_map(fn($k) => (float)$k[4], $tf1m);
        $close5m = array_map(fn($k) => (float)$k[4], $tf5m);
        $currentPrice = end($close1m);

        $ema9_1m = $this->calculateEMA($close1m, 9);
        $ema21_1m = $this->calculateEMA($close1m, 21);
        $ema9_5m = $this->calculateEMA($close5m, 9);
        $ema21_5m = $this->calculateEMA($close5m, 21);

        $trend1m = $ema9_1m > $ema21_1m ? 'BULL' : 'BEAR';
        $trend5m = $ema9_5m > $ema21_5m ? 'BULL' : 'BEAR';

        $rsi = $this->calculateRSI($close1m);
        $volumes = array_map(fn($k) => (float)$k[5], $tf1m);
        $avgVolume = array_sum(array_slice($volumes, -20)) / 20;
        $currentVolume = end($volumes);
        $volumeSpike = $currentVolume > ($avgVolume * 1.5);
        $ms = $this->detectMarketStructure($tf1m);

        $signal = "WAIT"; $status = "SCANNING"; $confidence = 50; $reason = "Analyzing market conditions...";
        $sl = 0; $tp1 = 0; $tp2 = 0; $rr = 0;

        if ($trend1m === 'BULL' && $trend5m === 'BULL' && $ms['trend'] === 'BULLISH') {
            $signal = "BUY"; $confidence = 75 + ($volumeSpike ? 10 : 0);
            $reason = "Strong BULLISH momentum. Favorable for CALL.";
            $sl = $ms['recent_low'] * 0.999; $risk = $currentPrice - $sl;
            $tp1 = $currentPrice + ($risk * 1.5); $tp2 = $currentPrice + ($risk * 2.0);
            $rr = ($tp2 - $currentPrice) / ($currentPrice - $sl);
            if ($volumeSpike && $rr >= 2) { $status = "CONFIRMED"; }
            else { $status = "SETUP"; }
        } 
        elseif ($trend1m === 'BEAR' && $trend5m === 'BEAR' && $ms['trend'] === 'BEARISH') {
            $signal = "SELL"; $confidence = 75 + ($volumeSpike ? 10 : 0);
            $reason = "Strong BEARISH momentum. Favorable for PUT.";
            $sl = $ms['recent_high'] * 1.001; $risk = $sl - $currentPrice;
            $tp1 = $currentPrice - ($risk * 1.5); $tp2 = $currentPrice - ($risk * 2.0);
            $rr = ($currentPrice - $tp2) / ($sl - $currentPrice);
            if ($volumeSpike && $rr >= 2) { $status = "CONFIRMED"; }
            else { $status = "SETUP"; }
        }
        elseif (($trend1m === 'BULL' && $trend5m === 'BEAR') || ($trend1m === 'BEAR' && $trend5m === 'BULL')) {
            $signal = "WAIT"; $reason = "Conflicting timeframes. False breakout protection active."; $confidence = 30;
        }

        return [
            'signal' => $signal, 'status' => $status, 'confidence' => round($confidence), 'reason' => $reason,
            'price' => $currentPrice, 'rsi' => round($rsi, 1), 'volume_spike' => $volumeSpike,
            'market_structure' => $ms['trend'], 'sl' => round($sl, 2), 'tp1' => round($tp1, 2), 
            'tp2' => round($tp2, 2), 'rr' => round($rr, 2)
        ];
    }
}

// ==========================================
// 3. API ENDPOINTS
// ==========================================
if (isset($_GET['action']) && $_GET['action'] === 'get_history') {
    $interval = $_GET['interval'] ?? '1m';
    $ch = curl_init("https://api.binance.com/api/v3/klines?symbol=BTCUSDT&interval={$interval}&limit=100");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0');
    $response = curl_exec($ch);
    curl_close($ch);
    header('Content-Type: application/json');
    echo $response;
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'analyze') {
    $engine = new FFB_Quant_Engine();
    header('Content-Type: application/json');
    echo json_encode($engine->analyze());
    exit;
}

// ==========================================
// 4. GROQ CHAT (VISION AI)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'chat') {
    $userMessage = trim($_POST['message']);
    $currentTf = $_POST['timeframe'] ?? '1m'; 
    $imageData = $_POST['image_data'] ?? ''; 
    $apiKey = $_ENV['GROQ_API_KEY'] ?? '';
    
    if (empty($apiKey)) { echo json_encode(["reply" => "Mr. Felix, please add your Groq API key."]); exit; }
    
    $userContent = [];
    if (!empty($userMessage)) {
        $userContent[] = ["type" => "text", "text" => $userMessage];
    } else if (empty($imageData)) {
        $userContent[] = ["type" => "text", "text" => "Analyze this chart."];
    }

    if (!empty($imageData)) {
        $userContent[] = ["type" => "image_url", "image_url" => ["url" => $imageData]];
    }

    $_SESSION['chat_history'][] = ["role" => "user", "content" => $userMessage ?: "[Image Uploaded]"];
    
    $systemPrompt = "You are Professor Felix, an expert crypto trading tutor and senior software engineer. Address the user as Mr. Felix. Keep answers concise. IMPORTANT: Do not use markdown bold (**) or markdown headers (#) in your responses. Use plain text with line breaks only. The user is currently looking at the {$currentTf} chart timeframe. You are running inside the FFB Quant Terminal, which he built with your help. If he asks about coding, explain PHP, JavaScript, or API integrations clearly.";
    
    // Updated Model names to Groq's current Vision models
    $model = !empty($imageData) ? "llama-3.2-11b-vision-preview" : "llama3-8b-8192";
    $messages = [["role" => "system", "content" => $systemPrompt]];
    
    foreach (array_slice($_SESSION['chat_history'], -5) as $hist) {
        if($hist['content'] !== "[Image Uploaded]") $messages[] = $hist;
    }
    
    $messages[] = ["role" => "user", "content" => $userContent];

    $data = [ "model" => $model, "messages" => $messages, "temperature" => 0.7, "max_tokens" => 900 ];

    $ch = curl_init("https://api.groq.com/openai/v1/chat/completions");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey]);
    $response = curl_exec($ch); 
    curl_close($ch);
    $result = json_decode($response, true);
    
    if (isset($result['choices'][0]['message']['content'])) {
        $aiReply = $result['choices'][0]['message']['content'];
        $_SESSION['chat_history'][] = ["role" => "assistant", "content" => $aiReply];
        echo json_encode(["reply" => $aiReply]);
    } else { 
        echo json_encode(["reply" => "Error from Groq: " . ($result['error']['message'] ?? 'Unknown error.')]); 
    }
    exit;
}

// ==========================================
// 5. TRADING LOGIC
// ==========================================
$message = ""; $messageType = "";

function executeBybitLiveTrade($side, $qty, $price) {
    $apiKey = $_ENV['BYBIT_API_KEY'] ?? '';
    $apiSecret = $_ENV['BYBIT_SECRET_KEY'] ?? '';
    if (empty($apiKey) || empty($apiSecret)) { return ["success" => true, "message" => "SIMULATED $side: " . number_format($qty, 6) . " BTC"]; }

    $timestamp = round(microtime(true) * 1000);
    $recvWindow = "5000";
    $endpoint = "https://api.bybit.com/v5/order/create";
    $qtyString = number_format((float)$qty, 6, '.', '');
    $params = ["category" => "spot", "symbol" => "BTCUSDT", "side" => strtoupper($side), "orderType" => "Market", "qty" => $qtyString];
    $paramStr = json_encode($params);
    $signatureStr = $timestamp . $apiKey . $recvWindow . $paramStr;
    $signature = hash_hmac('sha256', $signatureStr, $apiSecret);

    $ch = curl_init($endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $paramStr);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'X-BAPI-API-KEY: ' . $apiKey, 'X-BAPI-SIGN: ' . $signature,
        'X-BAPI-TIMESTAMP: ' . $timestamp, 'X-BAPI-RECV-WINDOW: ' . $recvWindow,
        'Content-Type: application/json'
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    $result = json_decode($response, true);
    
    if (isset($result['retCode']) && $result['retCode'] === 0) return ["success" => true, "message" => "LIVE EXECUTED!"];
    else return ["success" => false, "message" => "Bybit Error: " . ($result['retMsg'] ?? 'Unknown')];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] !== 'chat') {
    $action = $_POST['action'];
    $current_price = floatval($_POST['current_price'] ?? 60000);

    if ($action === 'buy' || $action === 'sell') {
        $trade_amount = floatval($_POST['amount'] ?? 100); 
        if ($action === 'buy' && $_SESSION['open_trade'] === null && $_SESSION['usd_balance'] >= $trade_amount) {
            $btc_bought = round($trade_amount / $current_price, 6); 
            $tradeResult = executeBybitLiveTrade("Buy", $btc_bought, $current_price);
            if ($tradeResult['success']) {
                $_SESSION['usd_balance'] -= $trade_amount;
                $_SESSION['btc_balance'] += $btc_bought;
                $_SESSION['open_trade'] = ['entry_price' => $current_price, 'amount_btc' => $btc_bought];
                
                $_SESSION['trade_journal'][] = [
                    'type' => 'SPOT BUY', 'price' => $current_price, 'amount' => $btc_bought, 'pnl' => 0, 'time' => date('H:i:s')
                ];
                
                $message = $tradeResult['message']; $messageType = "success";
            } else { $message = $tradeResult['message']; $messageType = "error"; }
        } 
        elseif ($action === 'sell' && $_SESSION['open_trade'] !== null) {
            $btc_to_sell = round($_SESSION['btc_balance'], 6);
            $tradeResult = executeBybitLiveTrade("Sell", $btc_to_sell, $current_price);
            if ($tradeResult['success']) {
                $usd_earned = $btc_to_sell * $current_price;
                $profit = $usd_earned - ($_SESSION['open_trade']['amount_btc'] * $_SESSION['open_trade']['entry_price']);
                $_SESSION['usd_balance'] += $usd_earned;
                $_SESSION['btc_balance'] = 0;
                $_SESSION['open_trade'] = null;
                
                $_SESSION['trade_journal'][] = [
                    'type' => 'SPOT SELL', 'price' => $current_price, 'amount' => $btc_to_sell, 'pnl' => $profit, 'time' => date('H:i:s')
                ];
                
                $message = $tradeResult['message'] . " PnL: $" . number_format($profit, 2); $messageType = "success";
            } else { $message = $tradeResult['message']; $messageType = "error"; }
        } else { $message = "Insufficient funds."; $messageType = "error"; }
    }
    elseif ($action === 'binary_call' || $action === 'binary_put') {
        $stake = floatval($_POST['stake'] ?? 10);
        if ($_SESSION['open_binary'] === null && $_SESSION['usd_balance'] >= $stake && $stake > 0) {
            $duration = intval($_POST['duration']);
            $direction = ($action === 'binary_call') ? 'CALL' : 'PUT';
            $_SESSION['usd_balance'] -= $stake;
            $_SESSION['open_binary'] = ['direction' => $direction, 'entry_price' => $current_price, 'stake' => $stake, 'expiry' => time() + $duration];
            $message = "Binary $direction placed for " . ($duration / 60) . " mins!"; $messageType = "success";
        } else { $message = "Invalid stake."; $messageType = "error"; }
    }
    elseif ($action === 'cash_out_binary') {
        if ($_SESSION['open_binary'] !== null) {
            $bet = $_SESSION['open_binary'];
            $isWin = ($bet['direction'] === 'CALL' && $current_price > $bet['entry_price']) || ($bet['direction'] === 'PUT' && $current_price < $bet['entry_price']);
            $payoutMultiplier = $isWin ? 1.50 : 0.50;
            $payout = $bet['stake'] * $payoutMultiplier;
            $profit = $payout - $bet['stake'];
            $_SESSION['usd_balance'] += $payout;
            $_SESSION['open_binary'] = null;
            
            $_SESSION['trade_journal'][] = [
                'type' => 'BINARY ' . $bet['direction'], 'price' => $current_price, 'amount' => $bet['stake'], 'pnl' => $profit, 'time' => date('H:i:s')
            ];

            $message = "Cashed Out! PnL: $" . number_format($profit, 2); $messageType = "success";
        }
    }
    elseif ($action === 'resolve_binary') {
        if ($_SESSION['open_binary'] !== null) {
            $bet = $_SESSION['open_binary'];
            $isWin = ($bet['direction'] === 'CALL' && $current_price > $bet['entry_price']) || ($bet['direction'] === 'PUT' && $current_price < $bet['entry_price']);
            $payout = $isWin ? ($bet['stake'] * 1.90) : 0;
            $_SESSION['usd_balance'] += $payout;
            $profit = $payout - $bet['stake'];
            $_SESSION['open_binary'] = null;
            
            $_SESSION['trade_journal'][] = [
                'type' => 'BINARY EXPIRY', 'price' => $current_price, 'amount' => $bet['stake'], 'pnl' => $profit, 'time' => date('H:i:s')
            ];

            $message = $isWin ? "WIN! +$" . number_format($profit, 2) : "LOSS. -$" . number_format($bet['stake'], 2);
            $messageType = $isWin ? "success" : "error";
        }
    }
    elseif ($action === 'set_alert') {
        $target = floatval($_POST['target'] ?? 0);
        $condition = $_POST['condition'] ?? 'above';
        if ($target > 0) {
            $_SESSION['price_alerts'][] = ['target' => $target, 'condition' => $condition];
            $message = "Alert set for $condition $" . number_format($target, 2); $messageType = "success";
        }
    }

    if (isset($_POST['ajax'])) {
        header('Content-Type: application/json');
        echo json_encode(["success" => ($messageType === "success"), "message" => $message]);
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <title>FFB Quant Terminal | Premium</title>
    
    <link rel="manifest" href="manifest.json">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <style>
        :root { 
            --bg-base: #060709; 
            --bg-panel: #111318; 
            --bg-hover: #1a1d24;
            --border-color: #232730; 
            --text-main: #ffffff; 
            --text-muted: #8b95a5; 
            --accent-green: #0ecb81; 
            --accent-red: #f6465d; 
            --accent-blue: #2962ff; 
            --accent-gold: #f3ba2f; 
            --font-main: 'Inter', sans-serif;
            --font-mono: 'JetBrains Mono', monospace;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; font-family: var(--font-main); -webkit-tap-highlight-color: transparent; }
        body { background-color: var(--bg-base); color: var(--text-main); height: 100vh; height: 100dvh; display: flex; overflow: hidden; font-size: 13px; }

        /* --- SIDEBAR --- */
        .sidebar { width: 75px; background: var(--bg-panel); border-right: 1px solid var(--border-color); display: flex; flex-direction: column; align-items: center; padding: 20px 0; gap: 25px; z-index: 10; flex-shrink: 0; }
        .sidebar-logo { width: 45px; height: 45px; background: linear-gradient(135deg, var(--accent-gold), #b8860b); border-radius: 12px; display: flex; align-items: center; justify-content: center; font-weight: 800; color: #000; font-size: 20px; margin-bottom: 20px; box-shadow: 0 0 20px rgba(243, 186, 47, 0.4); }
        .nav-item { color: var(--text-muted); font-size: 20px; cursor: pointer; padding: 14px; border-radius: 10px; transition: all 0.2s; text-decoration: none; display: flex; justify-content: center; width: 50px; }
        .nav-item:hover, .nav-item.active { background: rgba(255,255,255,0.05); color: var(--accent-gold); }
        .nav-item.active { border-left: 3px solid var(--accent-gold); border-radius: 0 10px 10px 0; }

        /* --- MAIN LAYOUT --- */
        .main-content { flex: 1; display: flex; flex-direction: column; overflow-y: auto; padding: 15px; gap: 15px; height: 100%; }
        
        /* --- TOP BAR --- */
        .top-bar { display: flex; justify-content: space-between; align-items: center; padding-bottom: 10px; flex-shrink: 0; }
        .ticker-info { display: flex; align-items: baseline; gap: 15px; }
        .ticker-symbol { font-size: 24px; font-weight: 700; display: flex; align-items: center; gap: 10px; }
        .btc-icon { width: 26px; height: 26px; background: #f7931a; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; color: white; font-weight: bold; font-size: 15px;}
        .ticker-price { font-size: 28px; font-family: var(--font-mono); font-weight: 700; color: var(--accent-green); }
        
        /* --- DESKTOP GRID LAYOUT --- */
        .dashboard-grid { 
            display: grid; 
            grid-template-columns: 1fr 380px; 
            gap: 15px; 
            flex: 1;
            min-height: 0;
        }
        
        .left-column { display: flex; flex-direction: column; gap: 15px; min-height: 0; }
        .right-column { display: flex; flex-direction: column; gap: 15px; overflow-y: auto; padding-right: 5px; }

        /* --- PANEL STYLING --- */
        .panel { 
            background: var(--bg-panel); 
            border-radius: 16px; 
            padding: 18px; 
            box-shadow: 0 4px 25px rgba(0,0,0,0.3); 
            display: flex; 
            flex-direction: column; 
            border: 1px solid var(--border-color);
        }
        .panel-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; }
        .panel-title { font-size: 13px; color: var(--text-muted); font-weight: 600; text-transform: uppercase; letter-spacing: 1px; display: flex; align-items: center; gap: 10px; }

        /* --- CHART AREA --- */
        .chart-panel { flex: 1; padding: 15px; min-height: 350px; }
        #chart-container { flex: 1; width: 100%; position: relative; border-radius: 12px; overflow: hidden; background: var(--bg-base); }
        canvas { position: absolute; top: 0; left: 0; width: 100%; height: 100%; display: block; }

        /* --- TIMEFRAME SELECTOR --- */
        .timeframe-selector { display: flex; gap: 5px; background: var(--bg-base); padding: 3px; border-radius: 6px; overflow-x: auto; max-width: 100%; scrollbar-width: none; }
        .timeframe-selector::-webkit-scrollbar { display: none; }
        .tf-btn { background: transparent; border: none; color: var(--text-muted); padding: 4px 8px; border-radius: 4px; cursor: pointer; font-size: 11px; font-weight: 600; transition: 0.2s; white-space: nowrap;}
        .tf-btn.active { background: var(--bg-hover); color: var(--accent-gold); }

        /* --- 1. BINARY OPTIONS PANEL --- */
        .binary-panel { border: 1px solid rgba(243, 186, 47, 0.4); background: linear-gradient(145deg, #1a1810 0%, var(--bg-panel) 100%); box-shadow: 0 8px 30px rgba(243, 186, 47, 0.1); flex-shrink: 0; }
        .binary-panel .panel-title { color: var(--accent-gold); font-size: 14px; }
        
        .binary-controls { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-top: 10px; margin-bottom: 15px; }
        .binary-input-group { display: flex; flex-direction: column; gap: 5px; }
        .binary-input-group label { font-size: 11px; color: var(--text-muted); text-transform: uppercase; font-weight: 600; }
        .binary-input-group input, .binary-input-group select { padding: 12px; font-size: 14px; background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); color: white; border-radius: 8px; }
        
        .binary-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
        .btn-binary-call { background: linear-gradient(135deg, #0ecb81, #06a566); color: #fff; padding: 15px; font-size: 16px; border-radius: 10px; font-weight: 700; border: none; cursor: pointer; box-shadow: 0 4px 15px rgba(14, 203, 129, 0.3); transition: 0.2s; }
        .btn-binary-put { background: linear-gradient(135deg, #f6465d, #c93043); color: #fff; padding: 15px; font-size: 16px; border-radius: 10px; font-weight: 700; border: none; cursor: pointer; box-shadow: 0 4px 15px rgba(246, 70, 93, 0.3); transition: 0.2s; }
        .btn-binary-call:active, .btn-binary-put:active { transform: scale(0.98); }

        .active-binary-box { background: rgba(243, 186, 47, 0.1); border: 1px solid var(--accent-gold); padding: 15px; border-radius: 12px; text-align: center; font-family: var(--font-mono); }
        .timer-display { font-size: 32px; font-weight: bold; color: var(--accent-gold); margin: 5px 0; text-shadow: 0 0 15px rgba(243,186,47,0.5); }

        /* --- 2. AI PANEL --- */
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

        /* --- 3. PRICE ALERTS PANEL --- */
        .alert-panel { border: 1px solid rgba(41, 98, 255, 0.5); background: linear-gradient(180deg, rgba(41, 98, 255, 0.05) 0%, var(--bg-panel) 100%); flex-shrink: 0; }
        .alert-panel .panel-title { color: var(--accent-blue); font-size: 14px; }
        .alert-controls { display: flex; gap: 10px; margin-bottom: 15px; }
        .alert-select { background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); color: white; padding: 12px; border-radius: 8px; font-size: 14px; flex: 1; outline: none; }
        .alert-input { background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); color: white; padding: 12px; border-radius: 8px; font-size: 14px; flex: 1; outline: none; }
        .btn-alert { background: rgba(41, 98, 255, 0.1); border: 1px solid var(--accent-blue); color: var(--accent-blue); padding: 12px; border-radius: 8px; font-size: 14px; font-weight: bold; cursor: pointer; transition: 0.2s; width: 100%; }
        .btn-alert:hover { background: rgba(41, 98, 255, 0.2); }

        /* --- 4. SPOT EXECUTION PANEL --- */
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
        .bg-green { background: rgba(14, 203, 129, 0.15); border: 1px solid var(--accent-green); color: var(--accent-green); }

        /* --- NEW PAGE STYLES --- */
        .page-container { display: flex; flex-direction: column; gap: 15px; padding-bottom: 80px; }
        .page-header { font-size: 24px; font-weight: 700; margin-bottom: 10px; color: var(--text-main); }
        
        .market-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 15px; }
        .market-card { background: var(--bg-panel); padding: 15px; border-radius: 12px; border: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; }
        
        .journal-table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .journal-table th { text-align: left; padding: 10px; border-bottom: 1px solid var(--border-color); color: var(--text-muted); font-size: 12px; }
        .journal-table td { padding: 12px 10px; border-bottom: 1px solid var(--border-color); font-family: var(--font-mono); font-size: 13px; }
        
        .settings-group { background: var(--bg-panel); padding: 20px; border-radius: 12px; border: 1px solid var(--border-color); margin-bottom: 15px; }
        .settings-label { display: block; margin-bottom: 8px; color: var(--text-muted); font-size: 12px; }
        .settings-input { width: 100%; padding: 12px; background: rgba(0,0,0,0.4); border: 1px solid var(--border-color); border-radius: 8px; color: white; margin-bottom: 15px; }

        /* --- PROFESSOR FELIX CHAT PAGE --- */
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
        .chat-input-area button:hover { transform: scale(1.05); }
        
        .btn-image-upload { background: transparent !important; border: 1px solid var(--border-color) !important; color: var(--accent-blue) !important; }
        
        #image-preview-container { display: none; position: absolute; bottom: 80px; left: 20px; background: var(--bg-panel); padding: 5px; border-radius: 8px; border: 1px solid var(--accent-blue); z-index: 10; }
        #image-preview { height: 50px; border-radius: 4px; }
        #clear-image-btn { background: var(--accent-red); color: white; border: none; border-radius: 50%; width: 20px; height: 20px; position: absolute; top: -10px; right: -10px; cursor: pointer; font-size: 10px; padding: 0; width: 20px; height: 20px; display: flex; align-items: center; justify-content: center;}

        /* --- CHAT FORMATTING --- */
        .msg-ai b, .msg-ai strong { color: var(--accent-gold); font-weight: 700; }

        /* --- RESPONSIVE MOBILE --- */
        @media (max-width: 1024px) {
            body { height: 100dvh; overflow: hidden; } 
            .main-content { padding: 10px; padding-top: 40px; overflow-y: auto; padding-bottom: 80px; }
            
            .dashboard-grid { display: flex; flex-direction: column; gap: 15px; }
            .left-column, .right-column { display: contents; }
            
            .chart-panel { order: 0; min-height: 320px; height: 320px; flex: none; }
            .binary-panel { order: 1; }
            .ai-panel { order: 2; }
            .alert-panel { order: 3; }
            .spot-panel { order: 4; }

            .chat-page-wrapper { padding: 10px; padding-top: 40px; padding-bottom: 70px; }
            .chat-container { border-radius: 16px; }
            .binary-controls { grid-template-columns: 1fr; }
        }
        
        @media (max-width: 768px) {
            body { flex-direction: column; }
            .sidebar { position: fixed; bottom: 0; left: 0; width: 100%; height: 70px; flex-direction: row; justify-content: space-around; padding: 0 10px; border-right: none; border-top: 1px solid var(--border-color); z-index: 100; background: var(--bg-panel); }
            .sidebar-logo { display: none; }
            .nav-item { width: auto; padding: 12px; border-left: none !important; border-bottom: none !important; }
            .nav-item.active { color: var(--accent-gold); background: rgba(255,255,255,0.05); border-radius: 10px; }
            .top-bar { flex-direction: column; align-items: flex-start; gap: 10px; }
            .trade-buttons { flex-direction: column; }
        }
    </style>
</head>
<body>

    <div class="sidebar">
        <div class="sidebar-logo">F</div>
        <a href="trading.php" class="nav-item <?php echo ($view === 'terminal' && $page !== 'ai_chat') ? 'active' : ''; ?>" title="Terminal"><i class="fas fa-chart-line"></i></a>
        <a href="trading.php?view=markets" class="nav-item <?php echo ($view === 'markets') ? 'active' : ''; ?>" title="Market Radar"><i class="fas fa-globe"></i></a>
        <a href="trading.php?view=portfolio" class="nav-item <?php echo ($view === 'portfolio') ? 'active' : ''; ?>" title="Portfolio"><i class="fas fa-wallet"></i></a>
        <a href="trading.php?view=journal" class="nav-item <?php echo ($view === 'journal') ? 'active' : ''; ?>" title="Trade Journal"><i class="fas fa-book"></i></a>
        <a href="trading.php?page=ai_chat" class="nav-item <?php echo ($page === 'ai_chat') ? 'active' : ''; ?>" title="Professor Felix"><i class="fas fa-graduation-cap"></i></a>
        <a href="trading.php?view=settings" class="nav-item <?php echo ($view === 'settings') ? 'active' : ''; ?>" title="Settings"><i class="fas fa-cog"></i></a>
    </div>

    <?php if ($page === 'ai_chat'): ?>
        <div class="chat-page-wrapper">
            <div class="chat-container">
                <div class="chat-header">
                    <div class="prof-avatar">AI</div>
                    <div>
                        <div style="font-size: 18px; font-weight: bold; color: var(--text-main);">Professor Felix</div>
                        <div style="font-size: 12px; color: var(--accent-green);"><i class="fas fa-circle" style="font-size: 8px;"></i> Groq Vision AI Connected</div>
                    </div>
                    <div style="margin-left: auto;">
                        <a href="trading.php" class="btn" style="width: auto; padding: 10px 18px; font-size: 13px; border: 1px solid var(--border-color); color: var(--text-main); text-decoration: none; background: rgba(255,255,255,0.05); border-radius: 20px;"><i class="fas fa-arrow-left"></i> Back</a>
                    </div>
                </div>
                <div class="chat-window" id="chat-window">
                    <div class="msg msg-ai">Hello Mr. Felix. I am connected to the Quant Engine and ready to assist you. You can now upload chart screenshots for me to analyze, or ask me any trading question.</div>
                </div>
                
                <div class="chat-input-area">
                    <input type="file" id="image-upload" accept="image/*" style="display: none;" onchange="handleImageUpload(event)">
                    
                    <button class="btn-image-upload" onclick="document.getElementById('image-upload').click()"><i class="fas fa-image"></i></button>
                    
                    <input type="text" id="chat-input" placeholder="Ask Professor Felix..." onkeypress="handleChatEnter(event)">
                    
                    <button onclick="sendChatMessage()"><i class="fas fa-paper-plane"></i></button>
                    
                    <div id="image-preview-container">
                        <img id="image-preview">
                        <button id="clear-image-btn" onclick="clearImage()"><i class="fas fa-times"></i></button>
                    </div>
                </div>
            </div>
        </div>

    <?php elseif ($view === 'markets'): ?>
        <div class="main-content">
            <div class="page-container">
                <div class="page-header"><i class="fas fa-globe text-blue"></i> Market Radar</div>
                <div class="market-grid">
                    <div class="market-card">
                        <div><div style="font-weight:bold; font-size:16px;">BTC/USDT</div><div class="text-muted" style="font-size:12px;">Bitcoin</div></div>
                        <div class="text-green" style="font-family:var(--font-mono); font-size:16px;">$60,614.40</div>
                    </div>
                    <div class="market-card">
                        <div><div style="font-weight:bold; font-size:16px;">ETH/USDT</div><div class="text-muted" style="font-size:12px;">Ethereum</div></div>
                        <div class="text-green" style="font-family:var(--font-mono); font-size:16px;">$3,345.20</div>
                    </div>
                    <div class="market-card">
                        <div><div style="font-weight:bold; font-size:16px;">SOL/USDT</div><div class="text-muted" style="font-size:12px;">Solana</div></div>
                        <div class="text-red" style="font-family:var(--font-mono); font-size:16px;">$142.10</div>
                    </div>
                    <div class="market-card">
                        <div><div style="font-weight:bold; font-size:16px;">XRP/USDT</div><div class="text-muted" style="font-size:12px;">Ripple</div></div>
                        <div class="text-green" style="font-family:var(--font-mono); font-size:16px;">$0.5240</div>
                    </div>
                </div>
            </div>
        </div>

    <?php elseif ($view === 'portfolio'): ?>
        <div class="main-content">
            <div class="page-container">
                <div class="page-header"><i class="fas fa-wallet text-green"></i> Portfolio Overview</div>
                <div class="panel" style="border-color: var(--accent-green);">
                    <div class="panel-title">Total Estimated Value</div>
                    <div style="font-size: 36px; font-family: var(--font-mono); font-weight: bold; margin-top: 10px;" class="text-green">
                        $<?php echo number_format($_SESSION['usd_balance'] + ($_SESSION['btc_balance'] * 60614.40), 2); ?>
                    </div>
                </div>
                <div class="market-grid">
                    <div class="market-card">
                        <div><div style="font-weight:bold; font-size:16px;">USDT Balance</div><div class="text-muted" style="font-size:12px;">Tether</div></div>
                        <div style="font-family:var(--font-mono); font-size:16px;">$<?php echo number_format($_SESSION['usd_balance'], 2); ?></div>
                    </div>
                    <div class="market-card">
                        <div><div style="font-weight:bold; font-size:16px;">BTC Balance</div><div class="text-muted" style="font-size:12px;">Bitcoin</div></div>
                        <div style="font-family:var(--font-mono); font-size:16px;"><?php echo number_format($_SESSION['btc_balance'], 6); ?> BTC</div>
                    </div>
                </div>
            </div>
        </div>

    <?php elseif ($view === 'journal'): ?>
        <div class="main-content">
            <div class="page-container">
                <div class="page-header"><i class="fas fa-book text-gold"></i> Trade Journal</div>
                <div class="panel" style="overflow-x: auto;">
                    <?php if (empty($_SESSION['trade_journal'])): ?>
                        <div style="text-align: center; color: var(--text-muted); padding: 20px;">No trades taken yet. Execute a trade on the terminal to see your history here.</div>
                    <?php else: ?>
                        <table class="journal-table">
                            <thead>
                                <tr>
                                    <th>Time</th>
                                    <th>Type</th>
                                    <th>Price</th>
                                    <th>Amount</th>
                                    <th>PnL</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (array_reverse($_SESSION['trade_journal']) as $log): ?>
                                <tr>
                                    <td><?php echo $log['time']; ?></td>
                                    <td style="font-weight: bold;"><?php echo $log['type']; ?></td>
                                    <td>$<?php echo number_format($log['price'], 2); ?></td>
                                    <td><?php echo number_format($log['amount'], 6); ?></td>
                                    <td class="<?php echo ($log['pnl'] >= 0) ? 'text-green' : 'text-red'; ?>">
                                        <?php echo ($log['pnl'] >= 0 ? '+' : '') . number_format($log['pnl'], 2); ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>
        </div>

    <?php elseif ($view === 'settings'): ?>
        <div class="main-content">
            <div class="page-container">
                <div class="page-header"><i class="fas fa-cog text-muted"></i> Terminal Settings</div>
                
                <div class="settings-group">
                    <h3 style="margin-bottom: 15px; font-size: 16px;">API Integrations</h3>
                    <label class="settings-label">Bybit API Key</label>
                    <input type="password" class="settings-input" value="••••••••••••••••••••••••••••" readonly>
                    
                    <label class="settings-label">Bybit Secret Key</label>
                    <input type="password" class="settings-input" value="••••••••••••••••••••••••••••" readonly>

                    <label class="settings-label">Groq API Key (Professor Felix)</label>
                    <input type="password" class="settings-input" value="••••••••••••••••••••••••••••" readonly>
                    
                    <div style="font-size: 11px; color: var(--text-muted);">*For security, API keys must be updated directly in the .env file in your Codespace.</div>
                </div>

                <div class="settings-group">
                    <h3 style="margin-bottom: 15px; font-size: 16px;">Preferences</h3>
                    <label class="settings-label">Default Chart Timeframe</label>
                    <select class="settings-input">
                        <option>1 Minute (1m)</option>
                        <option>5 Minutes (5m)</option>
                        <option>15 Minutes (15m)</option>
                    </select>
                    
                    <button class="btn btn-buy" style="margin-top: 10px;" onclick="alert('Settings saved successfully!')">Save Preferences</button>
                </div>
            </div>
        </div>

    <?php else: ?>
        <div class="main-content">
            <div class="top-bar">
                <div class="ticker-info">
                    <div class="ticker-symbol"><span class="btc-icon">₿</span> BTC/USDT</div>
                    <div class="ticker-price" id="live-price">Loading...</div>
                </div>
                <div style="display: flex; gap: 15px; align-items: center;">
                    <div style="text-align: right;">
                        <div style="font-size: 11px; color: var(--text-muted);">Total Equity</div>
                        <div style="font-family: var(--font-mono); font-weight: bold; font-size: 16px;" id="total-equity">$0.00</div>
                    </div>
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
                                <button class="tf-btn" onclick="changeTimeframe('30m', this)">30m</button>
                                <button class="tf-btn" onclick="changeTimeframe('1h', this)">1h</button>
                                <button class="tf-btn" onclick="changeTimeframe('4h', this)">4h</button>
                                <button class="tf-btn" onclick="changeTimeframe('1d', this)">1d</button>
                            </div>
                        </div>
                        <div id="chart-container"><canvas id="priceChart"></canvas></div>
                    </div>
                </div>

                <div class="right-column">
                    <div class="panel binary-panel">
                        <div class="panel-header">
                            <div class="panel-title"><i class="fas fa-bolt"></i> Binary Options</div>
                            <span style="font-size: 11px; background: var(--accent-gold); color: #000; padding: 2px 8px; border-radius: 4px; font-weight: bold;">90% Payout</span>
                        </div>
                        
                        <div id="binary-active-area" style="display: <?php echo ($_SESSION['open_binary'] ? 'block' : 'none'); ?>;">
                            <div class="active-binary-box">
                                <div style="font-size: 11px; color: var(--text-muted); letter-spacing: 1px;">ACTIVE POSITION</div>
                                <div style="font-size: 18px; font-weight: bold; margin-top: 5px;">
                                    <?php echo $_SESSION['open_binary']['direction'] ?? ''; ?> @ $<?php echo number_format($_SESSION['open_binary']['entry_price'] ?? 0, 2); ?>
                                </div>
                                <div class="live-pnl" id="binary-pnl">Cash Out: $0.00</div>
                                <div class="timer-display" id="binary-timer">00:00</div>
                                <button class="btn btn-gold" style="width:100%; padding: 12px; font-size: 16px; background: var(--accent-gold); color: black; font-weight: bold;" onclick="cashOutBinary()">CASH OUT NOW</button>
                            </div>
                        </div>

                        <div id="binary-form-area" style="display: <?php echo ($_SESSION['open_binary'] ? 'none' : 'block'); ?>;">
                            <div class="binary-controls">
                                <div class="binary-input-group">
                                    <label>Duration</label>
                                    <select id="binary-duration">
                                        <option value="60">1 Minute</option>
                                        <option value="300">5 Minutes</option>
                                        <option value="600">10 Minutes</option>
                                        <option value="1200">20 Minutes</option>
                                        <option value="3000">50 Minutes</option>
                                        <option value="3600">1 Hour</option>
                                        <option value="10800">3 Hours</option>
                                        <option value="18000">5 Hours</option>
                                    </select>
                                </div>
                                <div class="binary-input-group">
                                    <label>Investment ($)</label>
                                    <input type="number" id="binary-stake" value="1000" min="1" placeholder="Stake">
                                </div>
                            </div>
                            <div class="binary-actions">
                                <button class="btn-binary-call" onclick="executeBinary('binary_call')">CALL <i class="fas fa-arrow-up"></i></button>
                                <button class="btn-binary-put" onclick="executeBinary('binary_put')">PUT <i class="fas fa-arrow-down"></i></button>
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
                            <div class="ai-stat-row">
                                <span class="ai-stat-label">Confidence</span>
                                <span class="ai-stat-value" id="ai-confidence">--</span>
                            </div>
                            <div id="ai-reason" style="font-size: 11px; color: var(--text-muted); line-height: 1.4; margin-top: 5px;">
                                *AI signals are based on live SMA and MACD crossovers. Always do your own research.
                            </div>
                        </div>
                    </div>

                    <div class="panel alert-panel">
                        <div class="panel-header">
                            <div class="panel-title"><i class="fas fa-bell"></i> Price Alerts</div>
                        </div>
                        <div class="alert-controls">
                            <select id="alert-condition" class="alert-select">
                                <option value="above">Above</option>
                                <option value="below">Below</option>
                            </select>
                            <input type="number" id="alert-target" class="alert-input" placeholder="Target Price">
                        </div>
                        <button class="btn-alert" onclick="setAlert()">Set Alert</button>
                    </div>

                    <div class="panel spot-panel">
                        <div class="panel-header">
                            <div class="panel-title"><i class="fas fa-wallet"></i> Spot Execution</div>
                        </div>
                        
                        <div class="wallet-grid">
                            <div class="wallet-item">
                                <span class="wallet-label">USDT Balance</span>
                                <div class="wallet-value" id="usd-balance">$<?php echo number_format($_SESSION['usd_balance'], 2); ?></div>
                            </div>
                            <div class="wallet-item">
                                <span class="wallet-label">BTC Balance</span>
                                <div class="wallet-value" id="btc-balance"><?php echo number_format($_SESSION['btc_balance'], 6); ?></div>
                            </div>
                        </div>

                        <div style="background: rgba(255,255,255,0.02); border: 1px solid var(--border-color); padding: 12px; border-radius: 8px; margin-bottom: 15px;">
                            <div style="display: flex; justify-content: space-between; margin-bottom: 5px;">
                                <span class="wallet-label">Risk Allocation</span>
                                <span class="wallet-label text-blue" id="calculated-risk">1% = $132.50</span>
                            </div>
                            <input type="range" id="risk-slider" min="1" max="10" value="1" oninput="calculateRisk()">
                        </div>
                        
                        <div class="trade-buttons">
                            <button class="btn btn-buy" onclick="executeTrade('buy')">BUY / LONG</button>
                            <button class="btn btn-sell" onclick="executeTrade('sell')">SELL / SHORT</button>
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
        let openBinary = <?php echo json_encode($_SESSION['open_binary']); ?>; 
        let aiState = { signal: 'WAIT', status: 'SCANNING' };
        let currentView = '<?php echo $view; ?>';
        let currentPage = '<?php echo $page; ?>';

        if (currentView === 'terminal' && currentPage !== 'ai_chat') {
            const canvas = document.getElementById('priceChart');
            const ctx = canvas.getContext('2d');

            function resizeCanvas() {
                const rect = canvas.parentElement.getBoundingClientRect();
                const dpr = window.devicePixelRatio || 1;
                canvas.width = rect.width * dpr;
                canvas.height = rect.height * dpr;
                ctx.scale(dpr, dpr);
                drawChart();
            }
            
            let resizeTimeout;
            window.addEventListener('resize', () => { clearTimeout(resizeTimeout); resizeTimeout = setTimeout(resizeCanvas, 150); });

            window.changeTimeframe = async function(tf, btnElement) {
                currentTimeframe = tf;
                document.querySelectorAll('.tf-btn').forEach(btn => { btn.classList.remove('active'); });
                btnElement.classList.add('active');
                await loadInitialData();
            }

            async function loadInitialData() {
                try {
                    const response = await fetch(`?action=get_history&interval=${currentTimeframe}`);
                    const data = await response.json();
                    if (!Array.isArray(data)) throw new Error("Invalid data");

                    chartData = data.map(c => ({
                        time: c[0], open: parseFloat(c[1]), high: parseFloat(c[2]),
                        low: parseFloat(c[3]), close: parseFloat(c[4]), volume: parseFloat(c[5])
                    }));
                    
                    if(chartData.length > 0) {
                        currentPrice = chartData[chartData.length - 1].close;
                        updatePriceUI(currentPrice);
                        drawChart();
                    }
                    
                    connectWebSocket();
                    calculateRisk();
                    if (openBinary) startBinaryTimer();
                } catch (e) { console.error("Data Error:", e); }
            }

            function drawChart() {
                if (chartData.length === 0) return;
                const rect = canvas.parentElement.getBoundingClientRect();
                const width = rect.width - 70; const height = rect.height - 30; 
                ctx.clearRect(0, 0, canvas.width, canvas.height);

                const visibleData = chartData.slice(-50);
                let minPrice = Infinity, maxPrice = -Infinity, maxVolume = 0;

                visibleData.forEach(c => {
                    if (c.low < minPrice) minPrice = c.low;
                    if (c.high > maxPrice) maxPrice = c.high;
                    if (c.volume > maxVolume) maxVolume = c.volume;
                });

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

                    ctx.beginPath(); ctx.strokeStyle = color; ctx.lineWidth = 1;
                    ctx.moveTo(x, highY); ctx.lineTo(x, lowY); ctx.stroke();

                    ctx.fillStyle = color;
                    const bodyHeight = Math.max(1, Math.abs(openY - closeY));
                    ctx.fillRect(x - candleWidth/2, Math.min(openY, closeY), candleWidth, bodyHeight);

                    const volHeight = (candle.volume / maxVolume) * volumeHeight;
                    ctx.fillStyle = isGreen ? 'rgba(14, 203, 129, 0.3)' : 'rgba(246, 70, 93, 0.3)';
                    ctx.fillRect(x - candleWidth/2, height - volHeight, candleWidth, volHeight);
                });

                const currentY = padding + ((maxPrice - currentPrice) / priceRange) * (chartHeight - padding*2);
                ctx.beginPath(); ctx.setLineDash([5, 5]); ctx.strokeStyle = '#f3ba2f';
                ctx.moveTo(0, currentY); ctx.lineTo(width, currentY); ctx.stroke(); ctx.setLineDash([]); 
            }

            function connectWebSocket() {
                const ws = new WebSocket('wss://stream.bybit.com/v5/public/spot');
                ws.onopen = () => { ws.send(JSON.stringify({ "op": "subscribe", "args": ["publicTrade.BTCUSDT"] })); };
                ws.onmessage = (event) => {
                    const data = JSON.parse(event.data);
                    if (data.topic === 'publicTrade.BTCUSDT') {
                        const price = parseFloat(data.data[0].p);
                        currentPrice = price;
                        updatePriceUI(price);
                        
                        if (chartData.length > 0) {
                            chartData[chartData.length - 1].close = price;
                            chartData[chartData.length - 1].high = Math.max(chartData[chartData.length - 1].high, price);
                            chartData[chartData.length - 1].low = Math.min(chartData[chartData.length - 1].low, price);
                            drawChart();
                            updateBinaryPnL(price);
                        }
                    }
                };
            }

            function updatePriceUI(price) {
                document.getElementById('live-price').innerText = '$' + price.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                calculateEquity(price);
            }

            function calculateEquity(price) {
                const usd = <?php echo $_SESSION['usd_balance']; ?>;
                const btc = <?php echo $_SESSION['btc_balance']; ?>;
                const equity = usd + (btc * price);
                document.getElementById('total-equity').innerText = '$' + equity.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            }

            async function runQuantAI() {
                try {
                    const response = await fetch('?action=analyze');
                    const data = await response.json();
                    if (data.error) return;
                    aiState = data;

                    const badge = document.getElementById('ai-status-badge');
                    badge.innerText = data.status;
                    if (data.status === 'CONFIRMED') { badge.className = 'ai-score-badge bg-green'; }
                    else if (data.status === 'SETUP') { badge.className = 'ai-score-badge text-gold'; }
                    else { badge.className = 'ai-score-badge text-muted'; }

                    const signalEl = document.getElementById('ai-signal');
                    signalEl.innerText = data.signal;
                    signalEl.className = data.signal === 'BUY' ? 'ai-signal-text text-green' : (data.signal === 'SELL' ? 'ai-signal-text text-red' : 'ai-signal-text text-blue');
                    
                    document.getElementById('ai-subtext').innerText = data.reason;
                    document.getElementById('ai-confidence').innerText = `${data.confidence}%`;
                    
                    if(data.status !== 'WAIT') {
                        document.getElementById('ai-reason').innerHTML = `Risk/Reward: 1:${data.rr}<br>SL: $${data.sl} | TP: $${data.tp2}`;
                    } else {
                        document.getElementById('ai-reason').innerText = "*AI signals are based on live SMA and MACD crossovers. Always do your own research.";
                    }

                } catch (e) { console.error("AI Error:", e); }
            }

            window.updateBinaryPnL = function(price) {
                if (!openBinary || !document.getElementById('binary-pnl')) return;
                const pnlEl = document.getElementById('binary-pnl');
                let isWinning = (openBinary.direction === 'CALL' && price > openBinary.entry_price) || (openBinary.direction === 'PUT' && price < openBinary.entry_price);
                const cashOutValue = isWinning ? (openBinary.stake * 1.50) : (openBinary.stake * 0.50);
                const profit = cashOutValue - openBinary.stake;
                
                if (profit >= 0) { pnlEl.innerText = `Cash Out: +$${profit.toFixed(2)}`; pnlEl.className = 'live-pnl text-green'; }
                else { pnlEl.innerText = `Cash Out: -$${Math.abs(profit).toFixed(2)}`; pnlEl.className = 'live-pnl text-red'; }
            }

            window.executeBinary = function(action) {
                const duration = document.getElementById('binary-duration').value;
                const stake = document.getElementById('binary-stake').value;
                const formData = new FormData();
                formData.append('action', action);
                formData.append('current_price', currentPrice);
                formData.append('duration', duration);
                formData.append('stake', stake);
                formData.append('ajax', '1');
                fetch('trading.php', { method: 'POST', body: formData })
                .then(res => res.json()).then(data => { if (data.success) window.location.reload(); else alert(data.message); });
            }

            window.cashOutBinary = function() {
                const formData = new FormData();
                formData.append('action', 'cash_out_binary');
                formData.append('current_price', currentPrice);
                formData.append('ajax', '1');
                fetch('trading.php', { method: 'POST', body: formData })
                .then(res => res.json()).then(data => { alert(data.message); window.location.reload(); });
            }

            function startBinaryTimer() {
                if (!openBinary || !document.getElementById('binary-timer')) return;
                const timerEl = document.getElementById('binary-timer');
                const expiry = openBinary.expiry * 1000;
                const interval = setInterval(() => {
                    const now = new Date().getTime(); const distance = expiry - now;
                    if (distance < 0) { clearInterval(interval); timerEl.innerText = "SETTLING..."; resolveBinary(); return; }
                    const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
                    const seconds = Math.floor((distance % (1000 * 60)) / 1000);
                    timerEl.innerText = `${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
                }, 1000);
            }

            function resolveBinary() {
                const formData = new FormData();
                formData.append('action', 'resolve_binary');
                formData.append('current_price', currentPrice);
                formData.append('ajax', '1');
                fetch('trading.php', { method: 'POST', body: formData }).then(res => res.json()).then(data => { alert(data.message); window.location.reload(); });
            }

            window.setAlert = function() {
                const condition = document.getElementById('alert-condition').value;
                const target = document.getElementById('alert-target').value;
                if(!target) return alert("Please enter a target price.");
                
                const formData = new FormData();
                formData.append('action', 'set_alert');
                formData.append('condition', condition);
                formData.append('target', target);
                formData.append('ajax', '1');
                
                fetch('trading.php', { method: 'POST', body: formData })
                .then(res => res.json()).then(data => { 
                    if (data.success) alert(data.message); 
                    else alert(data.message); 
                });
            }

            function calculateRisk() {
                const sliderVal = document.getElementById('risk-slider').value;
                const balance = <?php echo $_SESSION['usd_balance']; ?>;
                const riskAmount = (balance * (sliderVal / 100)).toFixed(2);
                document.getElementById('calculated-risk').innerText = `${sliderVal}% = $${riskAmount}`;
            }

            window.executeTrade = function(action) {
                const formData = new FormData();
                formData.append('action', action);
                formData.append('current_price', currentPrice);
                formData.append('amount', document.getElementById('calculated-risk').innerText.split('$')[1]);
                formData.append('ajax', '1');
                
                fetch('trading.php', { method: 'POST', body: formData })
                .then(res => res.json()).then(data => {
                    if (data.success) alert(data.message), window.location.reload();
                    else alert(data.message);
                });
            }
            
            resizeCanvas();
            loadInitialData();
            setInterval(runQuantAI, 5000);
            setTimeout(runQuantAI, 1000);
        }

        // CHAT LOGIC (Vision AI)
        let selectedImageBase64 = "";

        window.handleImageUpload = function(event) {
            const file = event.target.files[0];
            if (!file) return;

            const reader = new FileReader();
            reader.onload = function(e) {
                const img = new Image();
                img.onload = function() {
                    const canvas = document.createElement('canvas');
                    const MAX_WIDTH = 800; 
                    const scaleSize = MAX_WIDTH / img.width;
                    canvas.width = MAX_WIDTH;
                    canvas.height = img.height * scaleSize;
                    
                    const ctx = canvas.getContext('2d');
                    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
                    
                    selectedImageBase64 = canvas.toDataURL('image/jpeg', 0.7);
                    
                    document.getElementById('image-preview').src = selectedImageBase64;
                    document.getElementById('image-preview-container').style.display = 'block';
                };
                img.src = e.target.result;
            };
            reader.readAsDataURL(file);
        }

        window.clearImage = function() {
            selectedImageBase64 = "";
            document.getElementById('image-upload').value = "";
            document.getElementById('image-preview-container').style.display = 'none';
        }

        window.handleChatEnter = function(e) { if (e.key === 'Enter') sendChatMessage(); }

        window.sendChatMessage = function() {
            const input = document.getElementById('chat-input');
            const msg = input.value.trim();
            
            if (!msg && !selectedImageBase64) return;
            
            const chatWindow = document.getElementById('chat-window');
            chatWindow.innerHTML += `<div class="msg msg-user">${msg || '[Image Uploaded]'}</div>`;
            input.value = ''; 
            chatWindow.scrollTop = chatWindow.scrollHeight;
            
            const tempId = 'temp-' + Date.now();
            chatWindow.innerHTML += `<div class="msg msg-ai" id="${tempId}">Professor Felix is analyzing...</div>`;
            chatWindow.scrollTop = chatWindow.scrollHeight;

            const formData = new FormData();
            formData.append('action', 'chat');
            formData.append('message', msg);
            formData.append('timeframe', currentTimeframe);
            
            if (selectedImageBase64) {
                formData.append('image_data', selectedImageBase64);
            }

            fetch('trading.php', { method: 'POST', body: formData })
            .then(res => res.json()).then(data => {
                const tempElement = document.getElementById(tempId);
                if (tempElement) tempElement.remove();
                
                // Auto-format markdown bold to HTML bold
                let formattedReply = data.reply.replace(/\*\*(.*?)\*\*/g, '<b>$1</b>');
                // Auto-format markdown headers (like ###) to plain text
                formattedReply = formattedReply.replace(/^#+\s*/gm, '');
                
                chatWindow.innerHTML += `<div class="msg msg-ai">${formattedReply}</div>`;
                chatWindow.scrollTop = chatWindow.scrollHeight;
                clearImage(); 
            })
            .catch(err => { 
                const tempElement = document.getElementById(tempId); 
                if (tempElement) tempElement.innerText = "Connection error."; 
            });
        }
    </script>
</body>
</html>