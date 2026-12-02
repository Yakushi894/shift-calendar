<?php
/**
 * 環境チェック: ブラウザで http://192.168.1.1/cd/check_env.php にアクセス
 */
declare(strict_types=1);
ini_set('display_errors', '1');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Tokyo');

echo '<meta charset="utf-8"><h2>環境チェック</h2><pre>';

echo "PHPバージョン: " . PHP_VERSION . " → " .
     (PHP_VERSION_ID >= 70400 ? "OK (7.4以上)" : "NG: 古いPHPです。index.phpは7.4以上が必要") . "\n\n";

echo "allow_url_fopen: " . (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN) ? "On (OK)" : "Off → API取得に失敗します(php.iniで有効化)") . "\n\n";

$cacheDir = __DIR__ . '/cache';
if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);
echo "cacheフォルダ作成: " . (is_dir($cacheDir) ? "OK" : "NG: 手動で作成し書き込み権限を与えてください") . "\n";
echo "cache書き込み可: " . (is_dir($cacheDir) && is_writable($cacheDir) ? "OK" : "NG") . "\n\n";

echo "Nager.Date API 接続テスト: ";
$t0 = microtime(true);
$ctx  = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]);
$body = @file_get_contents('https://date.nager.at/api/v3/PublicHolidays/' . date('Y') . '/JP', false, $ctx);
$ms   = (int)((microtime(true) - $t0) * 1000);
if ($body === false) {
    echo "失敗 → ファイアウォール/プロキシ/インターネット接続を確認してください\n";
    if (isset($http_response_header)) print_r($http_response_header);
} else {
    $data = json_decode($body, true);
    if (is_array($data)) {
        echo "成功 ({$ms}ms, 祝日 " . count($data) . "件)\n";
    } else {
        echo "失敗 → 応答がJSONではありませんでした（HTTPエラーページ等の可能性）\n";
    }
}
echo '</pre>';
