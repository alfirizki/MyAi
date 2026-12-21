<?php
/**
 * Provider tiruan OpenAI-compatible untuk pengembangan/E2E (TANPA biaya, tanpa jaringan).
 * Jalankan: php -S 127.0.0.1:9090 tools/mock-provider.php
 * Lalu di admin → Provider: URL http://127.0.0.1:9090/v1 (butuh chatai.allowPrivateProviderHosts = true).
 */
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/google/token') { // tiruan endpoint token Google untuk uji login Google
    $code = json_decode((string) base64_decode($_POST['code'] ?? ''), true);
    if (($_POST['client_secret'] ?? '') !== 'mock-google-secret' || empty($_POST['code_verifier']) || ! is_array($code)) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid_grant']);
        return;
    }
    $b64 = static fn ($v) => rtrim(strtr(base64_encode(json_encode($v)), '+/', '-_'), '=');
    $claims = $code + ['iss' => 'https://accounts.google.com', 'aud' => $_POST['client_id'], 'iat' => time(), 'exp' => time() + 3600, 'email_verified' => true];
    echo json_encode(['access_token' => 'x', 'id_token' => $b64(['alg' => 'RS256']) . '.' . $b64($claims) . '.sig', 'token_type' => 'Bearer']);
    return;
}
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer mock-key') {
    http_response_code(401);
    echo json_encode(['error' => ['message' => 'invalid api key']]);
    return;
}
if ($path === '/v1/models') {
    echo json_encode(['object' => 'list', 'data' => [['id' => 'mock-chat'], ['id' => 'mock-vision'], ['id' => 'mock-down'], ['id' => 'mock-embed'], ['id' => 'mock-image']]]);
    return;
}
if ($path === '/v1/embeddings') {
    $req = json_decode(file_get_contents('php://input'), true);
    $inputs = is_array($req['input']) ? $req['input'] : [$req['input']];
    $data = [];
    $tokens = 0;
    foreach ($inputs as $i => $t) {
        $h = hash('sha256', (string) $t, true);
        $vec = [];
        for ($k = 0; $k < ($req['dimensions'] ?? 8); $k++) {
            $vec[] = round((ord($h[$k % 32]) - 128) / 128, 4);
        }
        $data[] = ['object' => 'embedding', 'index' => $i, 'embedding' => $vec];
        $tokens += (int) ceil(strlen((string) $t) / 4);
    }
    echo json_encode(['object' => 'list', 'data' => $data, 'model' => $req['model'], 'usage' => ['prompt_tokens' => $tokens, 'total_tokens' => $tokens]]);
    return;
}
if ($path === '/v1/moderations') {
    $req = json_decode(file_get_contents('php://input'), true);
    $bad = str_contains(strtolower((string) $req['input']), 'bom rakitan');
    echo json_encode(['results' => [['flagged' => $bad, 'categories' => ['violence' => $bad, 'hate' => false]]]]);
    return;
}
if ($path === '/v1/chat/completions') {
    $req = json_decode(file_get_contents('php://input'), true);
    $system = $req['messages'][0]['content'] ?? '';
    $system = is_string($system) ? $system : '';
    $last = end($req['messages'])['content'];
    $text = is_array($last) ? ($last[0]['text'] ?? '') : $last;
    if (! empty($req['tools'])) { // uji function calling: panggil tool pertama, lalu jawab setelah hasil tool dikirim
        $lastMsg = end($req['messages']);
        if (($lastMsg['role'] ?? '') === 'tool') {
            $answer = 'Hasil tool: ' . $lastMsg['content'];
            $call = null;
        } else {
            $answer = '';
            $call = ['id' => 'call_mock1', 'type' => 'function', 'function' => ['name' => $req['tools'][0]['function']['name'], 'arguments' => '{"kota":"Pekanbaru"}']];
        }
        $usage = ['prompt_tokens' => 50, 'completion_tokens' => 12, 'total_tokens' => 62];
        if (! empty($req['stream'])) {
            header('Content-Type: text/event-stream');
            $c = static fn ($delta, $finish = null) => 'data: ' . json_encode(['choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]]) . "\n\n";
            if ($call) {
                echo $c(['tool_calls' => [['index' => 0, 'id' => $call['id'], 'type' => 'function', 'function' => ['name' => $call['function']['name'], 'arguments' => '']]]]);
                echo $c(['tool_calls' => [['index' => 0, 'function' => ['arguments' => $call['function']['arguments']]]]]);
                echo $c([], 'tool_calls');
            } else {
                echo $c(['content' => $answer]);
                echo $c([], 'stop');
            }
            echo 'data: ' . json_encode(['choices' => [], 'usage' => $usage]) . "\n\ndata: [DONE]\n\n";
            return;
        }
        echo json_encode(['choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $call ? null : $answer] + ($call ? ['tool_calls' => [$call]] : []),
            'finish_reason' => $call ? 'tool_calls' : 'stop']], 'usage' => $usage]);
        return;
    }
    if (($req['model'] ?? '') === 'mock-down') { // uji failover
        http_response_code(503);
        echo json_encode(['error' => ['message' => 'upstream overloaded']]);
        return;
    }
    if (str_contains($text, 'BADPARAM')) { // uji galat validasi upstream (tidak boleh failover)
        http_response_code(400);
        echo json_encode(['error' => ['message' => 'Invalid value for temperature']]);
        return;
    }
    if (str_contains($text, 'LAMBAT')) {
        sleep(3);
    }
    if (str_contains($text, 'DIAM20')) { // uji heartbeat SSE: model lama sebelum token pertama
        sleep(20);
    }
    if (str_contains($system, 'PPTX')) {
        $answer = "# Rencana Proyek\n\n## Latar Belakang\n- Kebutuhan pelanggan meningkat\n- Proses manual lambat\n\n## Solusi\n- Otomasi alur kerja\n- Dasbor terpusat\n\n## Jadwal\n- Q1: desain\n- Q2: implementasi";
    } elseif (str_contains($system, 'XLSX')) {
        $answer = "## Penjualan\n\n| Bulan | Unit | Pendapatan |\n|---|---|---|\n| Januari | 120 | 3600000 |\n| Februari | 150 | 4500000 |\n| Maret | =1+1 | 5100000 |";
    } else {
        $answer = "## Jawaban\n\nAnda menulis: **" . mb_substr(preg_replace('/\s+/', ' ', $text), 0, 400) . "**\n\n- Poin satu\n- Poin dua\n\n| Kolom | Nilai |\n|---|---|\n| A | 1 |\n\n```php\necho 'halo';\n```";
    }
    if (str_contains($system, 'Skill aktif: UI Frontend')) {
        $answer = "Berikut halamannya:\n\n```html\n<!doctype html><html lang=\"id\"><head><meta charset=\"utf-8\"><title>Kopi</title><style>body{font-family:sans-serif;margin:0}header{background:#5b4ff5;color:#fff;padding:48px}button{padding:10px 16px}</style></head><body><header><h1>Kopi Nusantara</h1><p>Biji pilihan, disangrai segar.</p><button onclick=\"this.textContent='Terima kasih!'\">Pesan</button></header></body></html>\n```\n\nDesain memakai warna aksen ungu dan tombol interaktif.";
    }
    if (str_contains($text, 'PARAMS')) { // uji parameter yang diteruskan ke upstream
        $answer = json_encode(array_diff_key($req, ['messages' => 1]));
    }
    if (str_contains($text, 'Hasil pencarian web')) {
        $answer = "## Ringkasan\n\nTren meningkat [1]. Data lain mendukung [2].\n\n## Sumber\n[1] Sumber satu\n[2] Sumber dua";
    }
    $prompt = (int) ceil(strlen(json_encode($req['messages'])) / 4);
    if (! empty($req['stream'])) {
        header('Content-Type: text/event-stream');
        $slow = str_contains($text, 'PANJANG'); // uji tombol Stop
        $answer = $slow ? str_repeat($answer . "\n\n", 8) : $answer;
        foreach (preg_split('/(?<=\s)/u', $answer) as $piece) {
            echo 'data: ' . json_encode(['choices' => [['delta' => ['content' => $piece]]]]) . "\n\n";
            @ob_flush(); flush(); usleep($slow ? 60000 : 15000);
        }
        $completion = (int) ceil(strlen($answer) / 4);
        echo 'data: ' . json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop']]]) . "\n\n";
        echo 'data: ' . json_encode(['choices' => [], 'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $prompt + $completion]]) . "\n\n";
        echo "data: [DONE]\n\n";
        return;
    }
    $completion = (int) ceil(strlen($answer) / 4);
    echo json_encode(['id' => 'cmpl-mock', 'object' => 'chat.completion', 'model' => $req['model'],
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $answer], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $prompt + $completion]]);
    return;
}
if ($path === '/v1/images/generations') {
    $req = json_decode(file_get_contents('php://input'), true);
    $img = imagecreatetruecolor(512, 512);
    for ($y = 0; $y < 512; $y++) { imageline($img, 0, $y, 511, $y, imagecolorallocate($img, 91 + intdiv($y, 8), 79, 245 - intdiv($y, 4))); }
    imagestring($img, 5, 20, 240, mb_substr($req['prompt'] ?? '', 0, 40), imagecolorallocate($img, 255, 255, 255));
    ob_start(); imagepng($img); $png = ob_get_clean();
    echo json_encode(['created' => time(), 'data' => [['b64_json' => base64_encode($png), 'revised_prompt' => 'Ilustrasi: ' . ($req['prompt'] ?? '')]]]);
    return;
}
http_response_code(404);
echo json_encode(['error' => ['message' => 'not found']]);
