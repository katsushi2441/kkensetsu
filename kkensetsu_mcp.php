<?php
/**
 * Kurage 建設業許可 期限管理（kkensetsu）— MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし・2026-12-05）。
 *
 * サーバーに置いた kkensetsu_kanri.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI ができるのは、事務所の管理画面に登録した許可の期限の一覧（期限の近い順・何日以内かで絞る）と、1件の中身を読むことだけ。
 * 登録・変更・提出済みの記録・通知をする口は無い。呼び出しはサーバーの kkensetsu_data/api_log.jsonl に残る（日時・AI の名前・件数だけ）。
 *
 * サーバー側の準備: kkensetsu_config.php に api_token を入れる（空なら窓口は閉じている）
 *   'api_token' => '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）',
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kkensetsu \
 *     -e KK_URL=https://example.co.jp/kkensetsu_kanri.php \
 *     -e KK_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kkensetsu_mcp.php
 *
 * AI の名前を記録に残すとき: KK_AGENT=Claude
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = (getenv('KK_URL') ? getenv('KK_URL') : '');
$TOKEN = (getenv('KK_TOKEN') ? getenv('KK_TOKEN') : '');
$AGENT = (getenv('KK_AGENT') ? getenv('KK_AGENT') : 'AI');

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KK_URL と KK_TOKEN を環境変数で渡してください。\n例: claude mcp add kkensetsu -e KK_URL=https://example.co.jp/kkensetsu_kanri.php -e KK_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KK_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function kk_bridge_api($cmd, $args)
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(array('cmd' => $cmd, 'args' => $args ? $args : new stdClass(), 'agent' => $GLOBALS['AGENT']), JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'X-KK-Token: ' . $GLOBALS['TOKEN']),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ));
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return array(false, 'サーバーにつながりません: ' . $err); }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return array(false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KK_URL が kkensetsu_kanri.php を指しているか、kkensetsu_config.php に api_token があるかを確かめてください。'); }
    if (empty($j['ok'])) { return array(false, isset($j['error']) ? (string)$j['error'] : 'エラー（HTTP ' . $code . '）'); }
    return array(true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
}

function kk_schema_($props, $req = array()) { return array('type' => 'object', 'properties' => $props ? $props : new stdClass(), 'required' => $req); }
$TOOLS = array(
    array('name' => 'kensetsu_permits', 'description' => '登録してある顧客の建設業許可を、次の期限（更新申請・決算変更届）の近い順に。会社名・許可番号・許可行政庁・業種・許可日・有効期間の満了日・更新申請の期限・次の決算変更届の期限・次にやることとあと何日か（負なら期限切れ）。',
        'inputSchema' => kk_schema_(array('within_days' => array('type' => 'integer', 'description' => '次の期限があと何日以内のものだけ（例 90）'), 'keyword' => array('type' => 'string', 'description' => '会社名・許可番号・業種・メモに含む文字'),
            'limit' => array('type' => 'integer', 'description' => '件数（既定50・最大500）')))),
    array('name' => 'kensetsu_permit', 'description' => '許可1件の中身。期限の一覧（更新申請・決算変更届）と、連絡先・メモ・更新申請を出した日・決算変更届を出した決算期。',
        'inputSchema' => kk_schema_(array('id' => array('type' => 'integer', 'description' => 'kensetsu_permits の id')), array('id'))),
);
$MAP = array('kensetsu_permits' => 'permits', 'kensetsu_permit' => 'permit');

function kk_reply($id, $result) { fwrite(STDOUT, json_encode(array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result), JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function kk_reply_err($id, $code, $msg) { fwrite(STDOUT, json_encode(array('jsonrpc' => '2.0', 'id' => $id, 'error' => array('code' => $code, 'message' => $msg)), JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { kk_reply_err(null, -32700, 'Parse error'); continue; }
    $id = isset($m['id']) ? $m['id'] : null;
    $method = isset($m['method']) ? (string)$m['method'] : '';
    if ($id === null) { continue; }
    switch ($method) {
        case 'initialize':
            kk_reply($id, array('protocolVersion' => isset($m['params']['protocolVersion']) ? (string)$m['params']['protocolVersion'] : '2025-06-18', 'capabilities' => array('tools' => new stdClass()),
                'serverInfo' => array('name' => 'kkensetsu', 'version' => '1.0.0'),
                'instructions' => 'Kurage 建設業許可 期限管理（行政書士事務所などが顧客の建設業許可の更新申請・決算変更届の期限をまとめて管理する）の記録を読むだけの窓口です。今月・来月に期限が来る顧客を洗い出す、顧客への案内の文面を作る、書類の回収の段取りを考える、といった使い方をします。計算は目安で、受付と必要書類は許可行政庁の手引きによることを添えてください。登録・変更・提出済みの記録はできません。'));
            break;
        case 'ping': kk_reply($id, array()); break;
        case 'tools/list': kk_reply($id, array('tools' => $TOOLS)); break;
        case 'tools/call':
            $name = isset($m['params']['name']) ? (string)$m['params']['name'] : '';
            $args = isset($m['params']['arguments']) ? (array)$m['params']['arguments'] : array();
            if (!isset($MAP[$name])) { kk_reply($id, array('content' => array(array('type' => 'text', 'text' => 'この道具は使えません: ' . $name)), 'isError' => true)); break; }
            list($ok, $text) = kk_bridge_api($MAP[$name], $args);
            kk_reply($id, array('content' => array(array('type' => 'text', 'text' => $text)), 'isError' => !$ok));
            break;
        default: kk_reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
