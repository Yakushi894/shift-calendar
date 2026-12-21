<?php
header('Content-Type: text/html; charset=UTF-8');

error_reporting(E_ALL);
ini_set('display_errors', '0');

date_default_timezone_set('Asia/Tokyo');

/*
 * =====================================================================
 * 設定
 * =====================================================================
 */

// ここを自分の名前・人数分にしてください。
// 配列のキーは内部IDとして shift_data.json に保存されます。
// キー番号を変えると過去データと紐づかなくなるので注意してください。
$people = array(
    0 => '山田 太郎',
    1 => '佐藤 一郎',
    2 => '鈴木 二郎',
    3 => '高橋 三郎',
    4 => '伊藤 四郎',
    5 => '松本 五郎',
);

// 保存ファイル。このフォルダに書き込み権限が必要です。
$dataFile = __DIR__ . '/shift_data.json';
$holidayCacheFile = __DIR__ . '/holiday_cache.json';
$companyFile = __DIR__ . '/company_holidays.json';

// 日本の祝日APIを使う場合は true。
// オフライン環境などでエラーが出る場合は false にしてください。
$useRemoteHolidays = true;
$holidayApiUrl = 'https://holidays-jp.github.io/api/v1/date.json';
$holidayCacheTtl = 86400 * 30;


/*
 * =====================================================================
 * ユーティリティ
 * =====================================================================
 */

function e($text)
{
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
}


function parseInteger($value, $min, $max)
{
    if (!is_scalar($value)) {
        return null;
    }

    $value = trim((string)$value);

    if (!preg_match('/^[-+]?\d+$/', $value)) {
        return null;
    }

    $value = (int)$value;

    if ($value < $min || $value > $max) {
        return null;
    }

    return $value;
}


function requestInteger($name, $min, $max)
{
    $value = null;

    if (isset($_POST[$name])) {
        $value = parseInteger($_POST[$name], $min, $max);
    }

    if ($value === null && isset($_GET[$name])) {
        $value = parseInteger($_GET[$name], $min, $max);
    }

    return $value === null ? 0 : $value;
}


function resolveYearMonth()
{
    $year = requestInteger('year', 1900, 2100);
    $month = requestInteger('month', 1, 12);

    if (!checkdate($month, 1, $year)) {
        $year = (int)date('Y');
        $month = (int)date('n');
    }

    return array($year, $month);
}


function buildPeriods($year, $month)
{
    // 入力月の前月20日から、入力月の末日まで
    $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
    $prev = $first->modify('-1 month');

    $start = $prev->setDate((int)$prev->format('Y'), (int)$prev->format('n'), 20);
    $end = $first->modify('last day of this month');

    // 前月20日から当月20日まで
    $payStart = $start;
    $payEnd = $first->setDate((int)$year, (int)$month, 20);

    return array(
        'start' => $start,
        'end' => $end,
        'payStart' => $payStart,
        'payEnd' => $payEnd,
    );
}


/*
 * =====================================================================
 * 祝日
 * =====================================================================
 */

function knownStaticHolidays()
{
    static $holidaySet = null;

    if ($holidaySet !== null) {
        return $holidaySet;
    }

    // 主な2024年 - 2030年の祝日・振替休日・国民の休日
    $dates = array(
        // 2024年
        '2024-01-01',
        '2024-01-08',
        '2024-02-11',
        '2024-02-12',
        '2024-02-23',
        '2024-03-20',
        '2024-04-29',
        '2024-05-03',
        '2024-05-04',
        '2024-05-05',
        '2024-05-06',
        '2024-07-15',
        '2024-08-11',
        '2024-08-12',
        '2024-09-16',
        '2024-09-22',
        '2024-09-23',
        '2024-10-14',
        '2024-11-03',
        '2024-11-04',
        '2024-11-23',

        // 2025年
        '2025-01-01',
        '2025-01-13',
        '2025-02-11',
        '2025-02-23',
        '2025-02-24',
        '2025-03-20',
        '2025-04-29',
        '2025-05-03',
        '2025-05-04',
        '2025-05-05',
        '2025-05-06',
        '2025-07-21',
        '2025-08-11',
        '2025-09-15',
        '2025-09-23',
        '2025-10-13',
        '2025-11-03',
        '2025-11-23',
        '2025-11-24',

        // 2026年
        '2026-01-01',
        '2026-01-12',
        '2026-02-11',
        '2026-02-23',
        '2026-03-20',
        '2026-04-29',
        '2026-05-03',
        '2026-05-04',
        '2026-05-05',
        '2026-05-06',
        '2026-07-20',
        '2026-08-11',
        '2026-09-21',
        '2026-09-22',
        '2026-09-23',
        '2026-10-12',
        '2026-11-03',
        '2026-11-23',

        // 2027年
        '2027-01-01',
        '2027-01-11',
        '2027-02-11',
        '2027-02-23',
        '2027-03-21',
        '2027-03-22',
        '2027-04-29',
        '2027-05-03',
        '2027-05-04',
        '2027-05-05',
        '2027-07-19',
        '2027-08-11',
        '2027-09-20',
        '2027-09-23',
        '2027-10-11',
        '2027-11-03',
        '2027-11-23',

        // 2028年
        '2028-01-01',
        '2028-01-10',
        '2028-02-11',
        '2028-02-23',
        '2028-03-20',
        '2028-04-29',
        '2028-05-03',
        '2028-05-04',
        '2028-05-05',
        '2028-07-17',
        '2028-08-11',
        '2028-09-18',
        '2028-09-22',
        '2028-10-09',
        '2028-11-03',
        '2028-11-23',

        // 2029年
        '2029-01-01',
        '2029-01-08',
        '2029-02-11',
        '2029-02-12',
        '2029-02-23',
        '2029-03-20',
        '2029-04-29',
        '2029-04-30',
        '2029-05-03',
        '2029-05-04',
        '2029-05-05',
        '2029-07-16',
        '2029-08-11',
        '2029-09-17',
        '2029-09-23',
        '2029-09-24',
        '2029-10-08',
        '2029-11-03',
        '2029-11-23',

        // 2030年
        '2030-01-01',
        '2030-01-14',
        '2030-02-11',
        '2030-02-23',
        '2030-03-20',
        '2030-04-29',
        '2030-05-03',
        '2030-05-04',
        '2030-05-05',
        '2030-05-06',
        '2030-07-15',
        '2030-08-11',
        '2030-08-12',
        '2030-09-16',
        '2030-09-23',
        '2030-10-14',
        '2030-11-03',
        '2030-11-04',
        '2030-11-23'
    );

    $holidaySet = array();

    foreach ($dates as $date) {
        $holidaySet[$date] = true;
    }

    return $holidaySet;
}


function downloadString($url, $timeout = 3)
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);

        if ($ch !== false) {
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => $timeout,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3
            ));

            $res = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);

            if (is_string($res) && $res !== '' && ($code == 0 || ($code >= 200 && $code < 300))) {
                return $res;
            }
        }
    }

    $ctx = stream_context_create(array(
        'http' => array(
            'timeout' => $timeout,
            'follow_location' => 1
        )
    ));

    $res = @file_get_contents($url, false, $ctx);

    return is_string($res) ? $res : '';
}


function loadHolidays()
{
    static $holidaySet = null;

    if ($holidaySet !== null) {
        return $holidaySet;
    }

    $holidaySet = knownStaticHolidays();

    global $holidayCacheFile, $holidayApiUrl, $useRemoteHolidays, $holidayCacheTtl;

    if (!$useRemoteHolidays || !is_string($holidayCacheFile) || $holidayCacheFile === '') {
        return $holidaySet;
    }

    $raw = '';
    $staleRaw = '';

    if (is_readable($holidayCacheFile)) {
        $cacheRaw = @file_get_contents($holidayCacheFile);

        if (is_string($cacheRaw)) {
            $staleRaw = $cacheRaw;
            $age = time() - (int)@filemtime($holidayCacheFile);

            if ($age < $holidayCacheTtl) {
                $raw = $cacheRaw;
            }
        }
    }

    if ($raw === '') {
        // 取得失敗のたびに毎リクエスト再試行して画面が固まらないよう、
        // 失敗したら1日あけて再試行する（マーカーで記録）
        $retryFile = $holidayCacheFile . '.retry';
        $lastFail = is_readable($retryFile) ? (int)@filemtime($retryFile) : 0;

        if (time() - $lastFail >= 86400) {
            $raw = downloadString($holidayApiUrl, 3);

            if ($raw !== '') {
                // 中身を検証してからキャッシュする（エラーページ等を
                // 30日分のキャッシュとして固定しないため）
                $probe = $raw;

                if (strlen($probe) >= 3 && substr($probe, 0, 3) === "\xEF\xBB\xBF") {
                    $probe = substr($probe, 3);
                }

                $check = json_decode(trim($probe), true);

                if (is_array($check) && $check !== array()) {
                    @file_put_contents($holidayCacheFile, $raw, LOCK_EX);
                    @unlink($retryFile);
                } else {
                    $raw = '';
                    @touch($retryFile);
                }
            } else {
                @touch($retryFile);
            }
        }

        if ($raw === '' && $staleRaw !== '') {
            $raw = $staleRaw;
        }
    }

    if (is_string($raw) && strlen($raw) >= 3 && substr($raw, 0, 3) === "\xEF\xBB\xBF") {
        $raw = substr($raw, 3);
    }

    if (is_string($raw)) {
        $raw = trim($raw);
    }

    if (is_string($raw) && $raw !== '') {
        $json = json_decode($raw, true);

        if (is_array($json)) {
            foreach ($json as $date => $name) {
                $date = (string)$date;

                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    $holidaySet[$date] = true;
                }
            }
        }
    }

    return $holidaySet;
}


/*
 * =====================================================================
 * 勤怠データ
 * =====================================================================
 */

function attendanceField($date, $personId)
{
    return 'att_' . preg_replace('/\D/', '', $date) . '_' . (int)$personId;
}


function readJsonFile($file)
{
    if (!is_readable($file)) {
        return array();
    }

    $raw = @file_get_contents($file);

    if (!is_string($raw) || $raw === '') {
        return array();
    }

    if (strlen($raw) >= 3 && substr($raw, 0, 3) === "\xEF\xBB\xBF") {
        $raw = substr($raw, 3);
    }

    $raw = trim($raw);

    if ($raw === '') {
        return array();
    }

    $decoded = json_decode($raw, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        return array();
    }

    return is_array($decoded) ? $decoded : array();
}


function writeJsonFile($file, $data)
{
    $json = json_encode($data);

    if ($json === false) {
        return false;
    }

    $dir = dirname($file);

    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }

    // 書き込み途中のファイルを他リクエストが読んで「データ無し」と
    // 誤認しないよう、一時ファイルへ書いてから rename で差し替える
    $tmp = $file . '.tmp.' . getmypid() . '.' . mt_rand();

    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }

    if (@rename($tmp, $file)) {
        return true;
    }

    @unlink($tmp);

    return @file_put_contents($file, $json, LOCK_EX) !== false;
}


/**
 * 会社休業日の指定文字列を [date => true] のセットに展開する。
 * 書式は calendar.php と同じ: 「2026-12-29」の単日、または
 * 「2026-12-29〜2027-01-03」の範囲を、カンマ・空白・改行で区切って複数指定。
 * 戻り値は array('set' => セット, 'bad' => 読めなかった指定の件数)。
 */
function parseCompanyHolidays($raw)
{
    $set = array();
    $bad = 0;

    if (!is_string($raw) || trim($raw) === '') {
        return array('set' => $set, 'bad' => 0);
    }

    $tokens = preg_split('/[\s,、，]+/u', trim($raw));

    if ($tokens === false) {
        $tokens = array();
    }

    foreach ($tokens as $tok) {
        if ($tok === '') {
            continue;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})[〜~](\d{4}-\d{2}-\d{2})$/u', $tok, $m)) {
            $from = DateTimeImmutable::createFromFormat('!Y-m-d', $m[1]);
            $to = DateTimeImmutable::createFromFormat('!Y-m-d', $m[2]);

            if ($from === false || $to === false
                || $from->format('Y-m-d') !== $m[1] || $to->format('Y-m-d') !== $m[2]
                || $to < $from || (int)$from->diff($to)->days + 1 > 62) {
                $bad++;
                continue;
            }

            for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
                $set[$d->format('Y-m-d')] = true;
            }
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tok)) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $tok);

            if ($d === false || $d->format('Y-m-d') !== $tok) {
                $bad++;
                continue;
            }

            $set[$tok] = true;
        } else {
            $bad++;
        }

        if (count($set) > 366) {
            break;
        }
    }

    return array('set' => $set, 'bad' => $bad);
}


function buildCalendarRows($start, $end, array $holidaySet, array $weekLabels, array $companySet = array(), array $exceptionSet = array())
{
    $rows = array();
    $d = $start;

    while ($d <= $end) {
        $date = $d->format('Y-m-d');
        $dow = (int)$d->format('w');
        $isHoliday = isset($holidaySet[$date]);
        $isCompany = !$isHoliday && isset($companySet[$date]);
        $isException = !$isHoliday && !$isCompany && isset($exceptionSet[$date]);

        $className = '';

        if ($isHoliday) {
            $className = 'holiday';
        } elseif ($isCompany) {
            $className = 'company';
        } elseif ($isException) {
            $className = 'exception';
        } elseif ($dow === 0) {
            $className = 'sunday';
        } elseif ($dow === 6) {
            $className = 'saturday';
        }

        $label = $d->format('m/d');

        if ($d->format('d') === '01' || $d->format('d') === '20') {
            $label = $d->format('y/m/d');
        }

        $rows[] = array(
            'date' => $date,
            'dow' => $dow,
            'isHoliday' => $isHoliday,
            'isCompany' => $isCompany,
            'isException' => $isException,
            'className' => $className,
            'label' => $label,
            'title' => $date
        );

        $d = $d->modify('+1 day');
    }

    return $rows;
}


function countAttendance(array $calendar, array $people, array $attendance, $periodStart, $periodEnd)
{
    $counts = array();
    $periodCounts = array();

    foreach ($people as $personId => $name) {
        $counts[$personId] = 0;
        $periodCounts[$personId] = 0;
    }

    foreach ($calendar as $row) {
        $date = $row['date'];

        if (!isset($attendance[$date]) || !is_array($attendance[$date])) {
            continue;
        }

        $inPeriod = ($date >= $periodStart && $date <= $periodEnd);

        foreach (array_keys($people) as $personId) {
            if (isset($attendance[$date][$personId]) && !empty($attendance[$date][$personId])) {
                $counts[$personId]++;

                if ($inPeriod) {
                    $periodCounts[$personId]++;
                }
            }
        }
    }

    return array($counts, $periodCounts);
}


function saveAttendanceFromRequest(array $calendar, array $people, array $attendance, $dataFile)
{
    $newAttendance = $attendance;

    foreach ($calendar as $row) {
        $date = $row['date'];

        if (!isset($newAttendance[$date]) || !is_array($newAttendance[$date])) {
            $newAttendance[$date] = array();
        }

        foreach (array_keys($people) as $personId) {
            $field = attendanceField($date, $personId);

            if (isset($_POST[$field]) && !empty($_POST[$field])) {
                $newAttendance[$date][$personId] = true;
            } else {
                unset($newAttendance[$date][$personId]);
            }
        }

        if (empty($newAttendance[$date])) {
            unset($newAttendance[$date]);
        }
    }

    if (writeJsonFile($dataFile, $newAttendance)) {
        return array(
            'isError' => false,
            'message' => '保存しました。'
        );
    }

    return array(
        'isError' => true,
        'message' => '保存に失敗しました。shift_data.jsonと同じフォルダに書き込み権限が必要です。'
    );
}


/*
 * =====================================================================
 * メイン処理
 * =====================================================================
 */

list($year, $month) = resolveYearMonth();
$period = buildPeriods($year, $month);

$start = $period['start'];
$end = $period['end'];
$payStart = $period['payStart'];
$payEnd = $period['payEnd'];

$weekLabels = array('日', '月', '火', '水', '木', '金', '土');

$holidays = loadHolidays();

// 例外出勤日として実際に効くのは「土日 かつ 祝日・会社休業日でない日」だけ
function effectiveExceptionSet(array $wkSet, array $holidaySet, array $companySet)
{
    $out = array();

    foreach (array_keys($wkSet) as $dstr) {
        $dd = DateTimeImmutable::createFromFormat('!Y-m-d', $dstr);

        if ($dd === false) {
            continue;
        }

        $dw = (int)$dd->format('w');

        if (($dw === 0 || $dw === 6) && !isset($holidaySet[$dstr]) && !isset($companySet[$dstr])) {
            $out[$dstr] = true;
        }
    }

    return $out;
}

$companyData = readJsonFile($companyFile);
$companyRaw = isset($companyData['ch']) && is_string($companyData['ch']) ? $companyData['ch'] : '';
$companyParsed = parseCompanyHolidays($companyRaw);
$companySet = $companyParsed['set'];
$wkRaw = isset($companyData['wk']) && is_string($companyData['wk']) ? $companyData['wk'] : '';
$wkParsed = parseCompanyHolidays($wkRaw);
$exceptionSet = effectiveExceptionSet($wkParsed['set'], $holidays, $companySet);

$calendar = buildCalendarRows($start, $end, $holidays, $weekLabels, $companySet, $exceptionSet);

$attendance = readJsonFile($dataFile);

$saveMessage = '';
$saveMessageIsError = false;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && isset($_POST['action']) && $_POST['action'] === 'company') {
    $rawCompany = isset($_POST['company_holidays']) && is_string($_POST['company_holidays'])
        ? trim($_POST['company_holidays']) : '';
    $rawWk = isset($_POST['work_exceptions']) && is_string($_POST['work_exceptions'])
        ? trim($_POST['work_exceptions']) : '';

    if (strlen($rawCompany) > 2000 || strlen($rawWk) > 2000) {
        $saveMessage = '会社休業日・例外出勤日の指定が長すぎます（各2000文字まで）。';
        $saveMessageIsError = true;
    } else {
        $parsed = parseCompanyHolidays($rawCompany);
        $parsedWk = parseCompanyHolidays($rawWk);

        $lockFp = @fopen($companyFile . '.lock', 'c');

        if ($lockFp !== false) {
            flock($lockFp, LOCK_EX);
        }

        if (writeJsonFile($companyFile, array('ch' => $rawCompany, 'wk' => $rawWk))) {
            $companyRaw = $rawCompany;
            $companySet = $parsed['set'];
            $wkRaw = $rawWk;
            $wkParsed = $parsedWk;
            $exceptionSet = effectiveExceptionSet($parsedWk['set'], $holidays, $companySet);
            $calendar = buildCalendarRows($start, $end, $holidays, $weekLabels, $companySet, $exceptionSet);
            $saveMessage = '会社休業日・例外出勤日を保存しました。';

            $badTotal = $parsed['bad'] + $parsedWk['bad'];

            if ($badTotal > 0) {
                $saveMessage .= '（読めない指定が ' . $badTotal . ' 件あり、無視しました）';
            }

            $saveMessageIsError = false;
        } else {
            $saveMessage = '会社休業日・例外出勤日の保存に失敗しました。company_holidays.jsonと同じフォルダに書き込み権限が必要です。';
            $saveMessageIsError = true;
        }

        if ($lockFp !== false) {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && !(isset($_POST['action']) && $_POST['action'] === 'company')) {
    $postedYear = isset($_POST['year']) ? parseInteger($_POST['year'], 1900, 2100) : null;
    $postedMonth = isset($_POST['month']) ? parseInteger($_POST['month'], 1, 12) : null;

    if ($postedYear === $year && $postedMonth === $month) {
        // 同時に保存が走っても互いの更新を消し合わないよう、
        // 「最新を読み直す→保存する」を排他ロックで囲む
        $lockFp = @fopen($dataFile . '.lock', 'c');

        if ($lockFp !== false) {
            flock($lockFp, LOCK_EX);
        }

        $attendance = readJsonFile($dataFile);
        $result = saveAttendanceFromRequest($calendar, $people, $attendance, $dataFile);
        $saveMessage = $result['message'];
        $saveMessageIsError = $result['isError'];

        if (!$saveMessageIsError) {
            $attendance = readJsonFile($dataFile);
        }

        if ($lockFp !== false) {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    } else {
        $saveMessage = '表示期間と送信内容が一致しません。年・月を表示してから入力してください。';
        $saveMessageIsError = true;
    }
}

list($counts, $periodCounts) = countAttendance(
    $calendar,
    $people,
    $attendance,
    $payStart->format('Y-m-d'),
    $payEnd->format('Y-m-d')
);
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>シフトカレンダー</title>
<style>
:root {
    --bg: #f5f7fb;
    --panel: #ffffff;
    --text: #111827;
    --muted: #4b5563;
    --border: #cbd5e1;
    --border-strong: #94a3b8;
    --accent: #1d4ed8;
    --accent-hover: #1e40af;
    --success: #16a34a;
    --success-bg: #ecfdf5;
    --success-border: #34d399;
    --success-text: #065f46;
    --error-bg: #fef2f2;
    --error-border: #ef4444;
    --error-text: #991b1b;
    --holiday: #fff7cc;
    --holiday-text: #8a5a00;
    --company: #d1fae5;
    --company-text: #065f46;
    --sun: #ffe4e6;
    --sun-text: #991b1b;
    --sat: #dbeafe;
    --sat-text: #1e3a8a;
}

* {
    box-sizing: border-box;
}

html {
    -webkit-text-size-adjust: 100%;
}

body {
    margin: 0;
    background: var(--bg);
    color: var(--text);
    font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI",
        Roboto, "Hiragino Kaku Gothic ProN", "Yu Gothic", Meiryo, sans-serif;
    line-height: 1.45;
    font-size: 14px;
}

.app {
    max-width: 1400px;
    margin: 0 auto;
    padding: 16px;
}

.card {
    background: var(--panel);
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 14px;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.07);
    margin-bottom: 14px;
}

h1 {
    margin: 0 0 10px;
    font-size: 20px;
    line-height: 1.3;
}

h2 {
    margin: 0 0 8px;
    font-size: 16px;
}

p {
    margin: 6px 0;
}

.muted {
    color: var(--muted);
    font-size: 12px;
}

.alert {
    border-radius: 10px;
    padding: 10px 12px;
    margin: 10px 0;
    font-size: 13px;
}

.alert.success {
    background: var(--success-bg);
    border: 1px solid var(--success-border);
    color: var(--success-text);
}

.alert.error {
    background: var(--error-bg);
    border: 1px solid var(--error-border);
    color: var(--error-text);
}

.controls {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 10px;
}

.field {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 110px;
}

.field label {
    font-size: 12px;
    color: var(--muted);
}

input[type="number"],
input[type="text"],
select,
button,
.btn {
    border: 1px solid var(--border-strong);
    border-radius: 10px;
    padding: 8px 10px;
    font-size: 14px;
    min-height: 40px;
    background: #fff;
    color: var(--text);
}

input[type="number"] {
    width: 120px;
}

select {
    width: 110px;
}

button,
.btn {
    cursor: pointer;
    font-weight: 600;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    white-space: nowrap;
}

.btn-primary {
    background: var(--accent);
    color: #fff;
    border-color: var(--accent);
}

.btn-primary:hover {
    background: var(--accent-hover);
    border-color: var(--accent-hover);
}

.btn-secondary {
    background: #e2e8f0;
    color: #0f172a;
    border-color: #cbd5e1;
}

.btn-secondary:hover {
    background: #cbd5e1;
}

button:disabled {
    opacity: 0.7;
    cursor: wait;
}

input:focus-visible,
select:focus-visible,
button:focus-visible,
.btn:focus-visible {
    outline: 3px solid #93c5fd;
    outline-offset: 2px;
}

.info-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 16px;
    font-size: 13px;
}

.info-item {
    min-width: 240px;
}

.info-item strong {
    font-size: 12px;
    color: var(--muted);
    display: block;
}

.legend {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 10px;
    font-size: 12px;
    color: var(--muted);
}

.legend span {
    display: inline-flex;
    align-items: center;
    gap: 5px;
}

.swatch {
    width: 14px;
    height: 14px;
    display: inline-block;
    border: 1px solid var(--border-strong);
    border-radius: 4px;
}

.swatch.holiday {
    background: var(--holiday);
}

.swatch.company {
    background: var(--company);
}

.swatch.exception {
    background: #fef3c7;
}

.exception,
th.exception,
td.exception,
td.check-cell.exception {
    background: #fef3c7;
    color: #92400e;
}

details.settings {
    margin-top: 10px;
}

details.settings summary {
    cursor: pointer;
    font-weight: 700;
    font-size: 13px;
}

.modal-tabs {
    display: flex;
    gap: 8px;
    margin-bottom: 10px;
    flex-wrap: wrap;
}

.modal-tabs button.active {
    background: var(--accent);
    border-color: var(--accent);
    color: #fff;
}

.swatch.sunday {
    background: var(--sun);
}

.swatch.saturday {
    background: var(--sat);
}

.table-wrap {
    overflow: auto;
    -webkit-overflow-scrolling: touch;
    overscroll-behavior-x: contain;
    border: 1px solid var(--border);
    border-radius: 12px;
    background: var(--panel);
    margin-top: 8px;
}

table {
    border-collapse: separate;
    border-spacing: 0;
    width: max-content;
    min-width: 100%;
    background: var(--panel);
}

th,
td {
    border-right: 1px solid var(--border);
    border-bottom: 1px solid var(--border);
    padding: 6px;
    text-align: center;
    vertical-align: middle;
    white-space: nowrap;
    font-size: 12px;
    min-height: 36px;
    background: #fff;
}

thead th {
    background: #f8fafc;
    font-weight: 600;
}

.name-col,
.name-cell {
    position: sticky;
    left: 0;
    z-index: 10;
    min-width: 190px;
    width: 190px;
    text-align: left;
    padding: 8px;
    white-space: normal;
    overflow-wrap: anywhere;
    box-shadow: 1px 0 0 var(--border);
}

thead .name-col {
    z-index: 30;
    background: #f8fafc;
}

.name-cell {
    background: var(--panel);
}

.day-col {
    min-width: 46px;
}

.holiday-col {
    min-width: 26px;
}

.modal {
    position: fixed;
    inset: 0;
    z-index: 60;
    display: flex;
    align-items: flex-start;
    justify-content: center;
}

.modal[hidden] {
    display: none;
}

.modal-backdrop {
    position: absolute;
    inset: 0;
    background: rgba(15, 23, 42, 0.45);
}

.modal-panel {
    position: relative;
    background: var(--panel);
    border-radius: 12px;
    margin: 24px 12px;
    padding: 14px;
    max-width: 780px;
    width: 100%;
    max-height: calc(100vh - 48px);
    overflow: auto;
    box-shadow: 0 12px 32px rgba(15, 23, 42, 0.25);
    text-align: left;
}

.modal-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 8px;
}

.modal-head b {
    font-size: 15px;
}

.modal-nav,
.modal-btns {
    display: inline-flex;
    gap: 8px;
}

.modal .btn {
    min-height: 34px;
    padding: 5px 10px;
    font-size: 12.5px;
}

.modal-presets {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 10px;
}

.modal-months {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(215px, 1fr));
    gap: 12px;
}

.mtitle2 {
    font-weight: 800;
    font-size: 13.5px;
    margin-bottom: 4px;
}

table.mini {
    width: 100%;
    min-width: 0;
    border-collapse: collapse;
    table-layout: fixed;
    background: var(--panel);
}

.mini th,
.mini td {
    border: 1px solid var(--border);
    min-width: 0;
    height: 36px;
    text-align: center;
    vertical-align: middle;
    padding: 1px;
    font-size: 12.5px;
    white-space: normal;
}

.mini td {
    cursor: pointer;
}

.mini td:empty {
    border: none;
    cursor: default;
}

.mini td.sun {
    color: var(--sun-text);
}

.mini td.sat {
    color: var(--sat-text);
}

.mini td.sel {
    background: #059669;
    color: #fff;
    font-weight: 800;
}

.mini td.selwk {
    background: #d97706;
    color: #fff;
    font-weight: 800;
}

.mini td.selwk .hn {
    color: #fde68a;
}

.mini td.ng {
    background: #f1f5f9;
    color: #b6bec9;
    cursor: not-allowed;
}

.mini .hn {
    font-size: 8.5px;
    line-height: 1.15;
    color: var(--holiday-text);
    font-weight: 700;
}

.mini td.sel .hn {
    color: #d1fae5;
}

.modal-foot {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    margin-top: 12px;
    flex-wrap: wrap;
}

.check-cell {
    padding: 0;
    min-width: 46px;
}

.holiday,
th.holiday,
td.holiday,
td.check-cell.holiday {
    background: var(--holiday);
    color: var(--holiday-text);
}

.company,
th.company,
td.company,
td.check-cell.company {
    background: var(--company);
    color: var(--company-text);
}

.sunday,
th.sunday,
td.sunday,
td.check-cell.sunday {
    background: var(--sun);
    color: var(--sun-text);
}

.saturday,
th.saturday,
td.saturday,
td.check-cell.saturday {
    background: var(--sat);
    color: var(--sat-text);
}

.cell {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 34px;
    min-width: 38px;
    padding: 0;
    cursor: pointer;
    background: transparent;
}

.cell:hover {
    background: rgba(29, 78, 216, 0.08);
}

input[type="checkbox"] {
    -webkit-appearance: none;
    appearance: none;
    width: 22px;
    height: 22px;
    margin: 0;
    border: 2px solid var(--border-strong);
    border-radius: 6px;
    background: #fff;
    position: relative;
    cursor: pointer;
    transition: background 0.12s ease, border-color 0.12s ease, transform 0.12s ease;
}

input[type="checkbox"]:checked {
    background: var(--success);
    border-color: var(--success);
}

input[type="checkbox"]::after {
    content: "";
    position: absolute;
    left: 27%;
    top: 5%;
    width: 30%;
    height: 58%;
    border: solid #fff;
    border-width: 0 3px 3px 0;
    transform: rotate(45deg) scale(0.9);
    opacity: 0;
}

input[type="checkbox"]:checked::after {
    opacity: 1;
    transform: rotate(45deg) scale(1);
}

input[type="checkbox"]:focus-visible {
    outline: 3px solid #93c5fd;
    outline-offset: 2px;
}

.save-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-top: 10px;
}

.summary-card {
    overflow: auto;
}

.summary-table {
    width: 100%;
    max-width: 900px;
}

.summary-table th,
.summary-table td {
    min-width: 150px;
    padding: 10px;
}

.summary-table .name-col,
.summary-table .name-cell {
    position: static;
    min-width: 150px;
    width: auto;
    box-shadow: none;
}

body.has-save-bar {
    padding-bottom: 0;
}

@media (max-width: 767px) {
    .app {
        padding: 10px;
    }

    .card {
        border-radius: 10px;
        padding: 10px;
        margin-bottom: 10px;
    }

    h1 {
        font-size: 18px;
    }

    h2 {
        font-size: 15px;
    }

    body {
        font-size: 13px;
    }

    .controls {
        gap: 8px;
    }

    .field {
        min-width: calc(50% - 8px);
    }

    input[type="number"],
    select,
    button,
    .btn {
        width: 100%;
        min-height: 44px;
        font-size: 15px;
        border-radius: 10px;
    }

    input[type="number"],
    select {
        width: 100%;
    }

    .info-item {
        min-width: 100%;
    }

    th,
    td {
        padding: 0;
        font-size: 11px;
        min-height: 34px;
    }

    .name-col,
    .name-cell {
        min-width: 92px;
        width: 92px;
        font-size: 11px;
        padding: 5px;
        line-height: 1.25;
    }

    .day-col,
    .check-cell {
        min-width: 30px;
    }

    .holiday-col {
        min-width: 22px;
    }

    .cell {
        min-width: 30px;
        min-height: 34px;
    }

    input[type="checkbox"] {
        width: 24px;
        height: 24px;
    }

    .save-bar {
        position: sticky;
        bottom: 0;
        z-index: 50;
        background: var(--panel);
        border-top: 1px solid var(--border);
        padding: 10px;
        margin: 10px -10px -10px;
        box-shadow: 0 -4px 12px rgba(15, 23, 42, 0.08);
    }

    .save-bar .btn-primary {
        flex: 1 1 auto;
        min-width: 180px;
        min-height: 46px;
    }

    .summary-table,
    .summary-table th,
    .summary-table td {
        min-width: 0;
        font-size: 12px;
    }

    .summary-table .name-col,
    .summary-table .name-cell {
        min-width: 90px;
    }
}

@media (max-width: 420px) {
    .name-col,
    .name-cell {
        min-width: 82px;
        width: 82px;
        font-size: 10px;
    }

    .day-col,
    .check-cell {
        min-width: 26px;
    }

    .cell {
        min-width: 26px;
        min-height: 32px;
    }

    input[type="checkbox"] {
        width: 22px;
        height: 22px;
    }
}
</style>
</head>
<body>

<div class="app">

  <header class="card">
    <h1>シフトカレンダー</h1>

    <?php if ($saveMessage !== ''): ?>
      <div class="alert <?= $saveMessageIsError ? 'error' : 'success' ?>">
        <?php echo e($saveMessage); ?>
      </div>
    <?php endif; ?>

    <form id="period-form" method="get" action="" class="controls">
      <div class="field">
        <label for="year-input">年</label>
        <input
          id="year-input"
          name="year"
          type="number"
          min="1900"
          max="2100"
          value="<?php echo e($year); ?>"
          inputmode="numeric"
          required
        >
      </div>

      <div class="field">
        <label for="month-select">月</label>
        <select id="month-select" name="month" required>
          <?php for ($m = 1; $m <= 12; $m++): ?>
            <option value="<?php echo $m; ?>" <?php echo ((int)$month === $m) ? 'selected' : ''; ?>>
              <?php echo $m; ?>月
            </option>
          <?php endfor; ?>
        </select>
      </div>

      <button type="submit" class="btn btn-primary">表示</button>

      <a id="this-month-link" class="btn btn-secondary" href="?year=<?php echo e(date('Y')); ?>&month=<?php echo e(date('n')); ?>">
        今月へ
      </a>
    </form>

    <details class="settings">
      <summary>会社休業日・例外出勤日の設定（休業 <?php echo count($companySet); ?>日／例外出勤 <?php echo count($wkParsed['set']); ?>日）</summary>
      <form id="company-form" method="post" action="" class="controls" style="margin-top:10px">
        <input type="hidden" name="action" value="company">
        <div class="field" style="flex:1 1 340px">
          <label for="company-input">会社休業日（年末年始・GW・お盆など、全員共通）</label>
          <input
            id="company-input"
            name="company_holidays"
            type="text"
            value="<?php echo e($companyRaw); ?>"
            placeholder="例: 2026-12-29〜2027-01-03, 2026-08-13"
          >
        </div>
        <div class="field" style="flex:1 1 260px">
          <label for="work-input">例外出勤日（土日に会社が動く日）</label>
          <input
            id="work-input"
            name="work_exceptions"
            type="text"
            value="<?php echo e($wkRaw); ?>"
            placeholder="例: 2026-12-26, 2027-01-09"
          >
        </div>
        <button type="submit" class="btn btn-secondary">設定を保存</button>
        <button type="button" id="ch-open" class="btn btn-secondary">カレンダーから選ぶ</button>
      </form>
      <p class="muted">
        日付（2026-12-29）または範囲（2026-12-29〜2027-01-03）をカンマ区切りで複数指定できます。
        祝日と重なる日は祝日が優先されます。空にして保存すると全て解除されます。
        例外出勤日は土日で祝日・会社休業日でない日だけが有効で、その日は土日色ではなく通常表示（薄いオレンジ）になり、マーク行に「出」が出ます。
        指定は shift_data.json とは別の company_holidays.json に保存されます。
      </p>
    </details>

    <div class="modal" id="ch-modal" hidden data-holidays='<?php echo e(json_encode(array_keys($holidays))); ?>'>
      <div class="modal-backdrop" data-ch-close></div>
      <div class="modal-panel">
        <div class="modal-head">
          <b>会社休業日・例外出勤日を選ぶ</b>
          <span class="modal-nav">
            <button type="button" id="ch-prev" class="btn btn-secondary">« 前の月</button>
            <button type="button" id="ch-next" class="btn btn-secondary">次の月 »</button>
          </span>
        </div>
        <div class="modal-tabs">
          <button type="button" id="ch-tab-ch" class="btn btn-secondary active">会社休業日</button>
          <button type="button" id="ch-tab-wk" class="btn btn-secondary">例外出勤日（土日）</button>
        </div>
        <div class="modal-presets" id="ch-presets">
          <button type="button" id="ch-add-nenmatsu" class="btn btn-secondary">年末年始（12/29〜1/3）を追加</button>
          <button type="button" id="ch-add-obon" class="btn btn-secondary">お盆（8/13〜8/15）を追加</button>
          <button type="button" id="ch-clear" class="btn btn-secondary">全て解除</button>
        </div>
        <div class="modal-months" id="ch-months"></div>
        <div class="modal-foot">
          <span id="ch-count"></span>
          <span class="modal-btns">
            <button type="button" id="ch-cancel" class="btn btn-secondary">キャンセル</button>
            <button type="button" id="ch-apply" class="btn btn-primary">決定して保存</button>
          </span>
        </div>
        <p class="muted">日をクリックするとON/OFFが切り替わります。例外出勤日タブでは、土日で祝日・会社休業日でない日だけが選べます（平日と祝日はグレー表示で選択不可）。同じ日を両方には指定できません（後から選んだ側が優先されます）。「決定して保存」でそのまま保存されます。</p>
      </div>
    </div>
  </header>

  <section class="card">
    <h2>表示期間</h2>

    <div class="info-grid">
      <div class="info-item">
        <strong>表示期間</strong>
        <?php echo e($start->format('Y-m-d')); ?>
        -
        <?php echo e($end->format('Y-m-d')); ?>
      </div>

      <div class="info-item">
        <strong>集計期間</strong>
        <?php echo e($payStart->format('Y-m-d')); ?>
        -
        <?php echo e($payEnd->format('Y-m-d')); ?>
      </div>
    </div>

    <p class="muted">
      スマホでは横スクロールになります。左の名前列は固定されています。
    </p>

    <div class="legend">
      <span><i class="swatch holiday"></i>祝日</span>
      <span><i class="swatch company"></i>会社休業日</span>
      <span><i class="swatch exception"></i>例外出勤日</span>
      <span><i class="swatch sunday"></i>日曜</span>
      <span><i class="swatch saturday"></i>土曜</span>
    </div>
  </section>

  <form id="attendance-form" method="post" action="" autocomplete="off">
    <input type="hidden" name="year" value="<?php echo e($year); ?>">
    <input type="hidden" name="month" value="<?php echo e($month); ?>">

    <section class="card">
      <h2>出勤入力</h2>

      <div class="table-wrap">
        <table class="shift-table">
          <thead>
            <tr>
              <th rowspan="3" class="name-col">名前</th>

              <?php foreach ($calendar as $row): ?>
                <th class="day-col <?php echo e($row['className']); ?>">
                  <span title="<?php echo e($row['title']); ?>">
                    <?php echo e($row['label']); ?>
                  </span>
                </th>
              <?php endforeach; ?>
            </tr>

            <tr>
              <?php foreach ($calendar as $row): ?>
                <th class="day-col <?php echo e($row['className']); ?>">
                  <?php echo e($weekLabels[$row['dow']]); ?>
                </th>
              <?php endforeach; ?>
            </tr>

            <tr>
              <?php foreach ($calendar as $row): ?>
                <th class="day-col holiday-col <?php echo e($row['className']); ?>">
                  <?php if ($row['isHoliday']): ?>
                    祝
                  <?php elseif (!empty($row['isCompany'])): ?>
                    休
                  <?php elseif (!empty($row['isException'])): ?>
                    出
                  <?php else: ?>
                    &nbsp;
                  <?php endif; ?>
                </th>
              <?php endforeach; ?>
            </tr>
          </thead>

          <tbody>
            <?php foreach ($people as $personId => $personName): ?>
              <?php $personId = (int)$personId; ?>

              <tr>
                <th scope="row" class="name-cell">
                  <?php echo e($personName); ?>
                </th>

                <?php foreach ($calendar as $row): ?>
                  <?php
                    $fieldName = attendanceField($row['date'], $personId);

                    $checked = false;

                    if (
                        isset($attendance[$row['date']]) &&
                        is_array($attendance[$row['date']]) &&
                        isset($attendance[$row['date']][$personId]) &&
                        !empty($attendance[$row['date']][$personId])
                    ) {
                        $checked = true;
                    }

                    $tdClass = 'check-cell';

                    if ($row['className'] !== '') {
                        $tdClass .= ' ' . $row['className'];
                    }
                  ?>

                  <td class="<?php echo e($tdClass); ?>">
                    <label class="cell">
                      <input
                        type="checkbox"
                        name="<?php echo e($fieldName); ?>"
                        data-date="<?php echo e($row['date']); ?>" data-person="<?php echo e($personId); ?>"
                        value="1"
                        aria-label="<?php echo e($row['title'] . ' / ' . $personName); ?>"
                        <?php echo $checked ? 'checked="checked"' : ''; ?>
                      >
                    </label>
                  </td>
                <?php endforeach; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="save-bar">
        <button type="submit" class="btn btn-primary">保存</button>
        <span class="muted" id="save-status">チェック後、必ず保存してください。</span>
      </div>
    </section>
  </form>

  <section class="card summary-card" data-pay-start="<?php echo e($payStart->format('Y-m-d')); ?>" data-pay-end="<?php echo e($payEnd->format('Y-m-d')); ?>">
    <h2>出勤回数</h2>

    <div class="table-wrap">
      <table class="summary-table">
        <thead>
          <tr>
            <th class="name-col">名前</th>
            <th>表示期間内の出勤回数</th>
            <th>前月20日から当月20日までの出勤回数</th>
          </tr>
        </thead>

        <tbody>
          <?php foreach ($people as $personId => $personName): ?>
            <?php $personId = (int)$personId; ?>

            <tr>
              <th scope="row" class="name-cell">
                <?php echo e($personName); ?>
              </th>

              <td data-summary-total="<?php echo e($personId); ?>">
                <?php echo isset($counts[$personId]) ? e($counts[$personId]) : 0; ?>
              </td>

              <td data-summary-period="<?php echo e($personId); ?>">
                <?php echo isset($periodCounts[$personId]) ? e($periodCounts[$personId]) : 0; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

</div>

<script>
(function () {
  "use strict";

  var hasChanges = false;
  var navigating = false;
  var lastUrl = window.location.href;

  function snapshotScroll() {
    var wraps = Array.prototype.slice.call(document.querySelectorAll(".table-wrap")).map(function (w) {
      return w.scrollLeft;
    });
    return { y: window.scrollY || 0, wraps: wraps };
  }

  function restoreScroll(snap) {
    if (!snap) return;
    var wraps = document.querySelectorAll(".table-wrap");
    snap.wraps.forEach(function (v, i) {
      if (wraps[i]) wraps[i].scrollLeft = v;
    });
    window.scrollTo(0, snap.y);
  }

  function setSaveStatus(text) {
    var el = document.getElementById("save-status");
    if (el && text) el.textContent = text;
  }

  // チェックの付け外しに合わせて、出勤回数をその場で再計算する（保存は従来どおり保存ボタン）
  function updateCounts() {
    var summary = document.querySelector(".summary-card");
    if (!summary) return;
    var payStart = summary.getAttribute("data-pay-start") || "";
    var payEnd = summary.getAttribute("data-pay-end") || "";
    var totals = {};
    var periods = {};
    document.querySelectorAll('#attendance-form input[type="checkbox"][data-person]').forEach(function (cb) {
      var pid = cb.getAttribute("data-person");
      if (!(pid in totals)) { totals[pid] = 0; periods[pid] = 0; }
      if (cb.checked) {
        totals[pid]++;
        var d = cb.getAttribute("data-date") || "";
        if (payStart && payEnd && d >= payStart && d <= payEnd) periods[pid]++;
      }
    });
    Object.keys(totals).forEach(function (pid) {
      var t = document.querySelector('[data-summary-total="' + pid + '"]');
      if (t) t.textContent = String(totals[pid]);
      var p = document.querySelector('[data-summary-period="' + pid + '"]');
      if (p) p.textContent = String(periods[pid]);
    });
  }

  function setInputsDisabled(disabled) {
    document.querySelectorAll(".app input, .app button, .app select, .app textarea").forEach(function (el) {
      el.disabled = disabled;
    });
  }

  // 取得したHTMLの .app だけを差し替える。ページ全体のリロードはしない
  // 戻り値: "ok"（差し替え完了） / "fail"（取得・差し替えに失敗） / "busy"（処理中）
  function loadInPlace(url, fetchOptions, push) {
    if (navigating) return Promise.resolve("busy");
    navigating = true;
    setInputsDisabled(true);
    var isPost = fetchOptions && fetchOptions.method === "POST";
    return fetch(url, Object.assign({ credentials: "same-origin", headers: { "X-Requested-With": "fetch" } }, fetchOptions || {}))
      .then(function (res) {
        if (!res.ok) throw new Error("HTTP " + res.status);
        return res.text().then(function (htmlText) { return { htmlText: htmlText, finalUrl: res.url || url }; });
      })
      .then(function (result) {
        var doc = new DOMParser().parseFromString(result.htmlText, "text/html");
        var newApp = doc.querySelector(".app");
        var oldApp = document.querySelector(".app");
        if (!newApp || !oldApp) throw new Error("app not found");
        var alertEl = doc.querySelector(".alert");
        var alertText = alertEl ? alertEl.textContent.trim() : "";
        var alertIsError = alertEl ? alertEl.classList.contains("error") : false;
        var snap = snapshotScroll();
        oldApp.innerHTML = newApp.innerHTML;
        if (doc.title) document.title = doc.title;
        restoreScroll(snap);
        // サーバー側で保存に失敗した場合は「未保存」のままにする
        hasChanges = isPost && alertIsError;
        if (isPost && alertText) setSaveStatus(alertText);
        if (push) {
          try { history.pushState(null, "", result.finalUrl); } catch (e) {}
          lastUrl = result.finalUrl;
        }
        return "ok";
      })
      .catch(function () { return "fail"; })
      .then(function (status) {
        navigating = false;
        if (status !== "ok") setInputsDisabled(false);
        return status;
      });
  }

  function buildGetUrl(form) {
    var params = new URLSearchParams(new FormData(form)).toString();
    var base = form.getAttribute("action") || window.location.pathname;
    return base + "?" + params;
  }

  function setBusy(form, text) {
    if (!form) return;
    var btn = form.querySelector('button[type="submit"]');
    if (btn && !btn.disabled) {
      btn.disabled = true;
      btn.textContent = text;
    }
  }

  document.addEventListener("change", function (event) {
    if (event.target && event.target.type === "checkbox") {
      hasChanges = true;
      setSaveStatus("未保存の変更があります。保存を押してください。");
      updateCounts();
    }
  });

  // 表示フォーム（GET）と保存フォーム（POST）はどちらも割り込んで非同期に処理する
  // 差し替え後も効くよう、フォームではなく document 側で受ける
  document.addEventListener("submit", function (event) {
    var form = event.target;
    if (!form || (form.id !== "attendance-form" && form.id !== "period-form" && form.id !== "company-form")) return;
    event.preventDefault();
    if (navigating) return;
    var isSave = form.id === "attendance-form" || form.id === "company-form";
    if (!isSave && hasChanges && !window.confirm("保存していない変更があります。破棄して表示を切り替えますか？")) return;
    setBusy(form, isSave ? "保存中..." : "読み込み中...");
    var url = isSave ? (form.getAttribute("action") || window.location.href) : buildGetUrl(form);
    var opts = isSave ? { method: "POST", body: new FormData(form) } : { method: "GET" };
    loadInPlace(url, opts, !isSave).then(function (status) {
      if (status === "fail") {
        // 非同期が使えない環境では従来どおり通常送信にフォールバック
        if (isSave) { form.submit(); } else { window.location.href = url; }
      }
    });
  });

  document.addEventListener("click", function (event) {
    var a = event.target && event.target.closest ? event.target.closest("#this-month-link") : null;
    if (!a) return;
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    if (navigating) return;
    if (hasChanges && !window.confirm("保存していない変更があります。破棄して今月へ移動しますか？")) return;
    loadInPlace(a.href, { method: "GET" }, true).then(function (status) {
      if (status === "fail") window.location.href = a.href;
    });
  });

  window.addEventListener("popstate", function () {
    var target = window.location.href;
    if (hasChanges && !window.confirm("保存していない変更があります。破棄して移動しますか？")) {
      try { history.pushState(null, "", lastUrl); } catch (e) { window.location.href = lastUrl; }
      return;
    }
    loadInPlace(target, { method: "GET" }, false).then(function (status) {
      if (status === "ok") {
        lastUrl = target;
      } else {
        window.location.href = target;
      }
    });
  });

  /* ===== 会社休業日ピッカー =====
     選択はポップアップ内のJSだけで持ち、「決定して保存」で入力欄へ
     書き戻してから会社休業日フォームを送信する（保存処理は従来どおり）。 */
  var chSel = null;   // 会社休業日の選択集合
  var wkSel = null;   // 例外出勤日の選択集合
  var chMode = "ch";  // 編集中のタブ（"ch" | "wk"）
  var chCursor = null;

  function chPad(n) { return (n < 10 ? "0" : "") + n; }
  function chFmt(y, m, d) { return y + "-" + chPad(m + 1) + "-" + chPad(d); }
  function chAddDays(s, n) {
    var p = s.split("-");
    var t = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2] + n));
    return chFmt(t.getUTCFullYear(), t.getUTCMonth(), t.getUTCDate());
  }
  function chParse(raw) {
    var set = {};
    if (!raw) return set;
    raw.split(/[\s,、，]+/).forEach(function (tok) {
      if (!tok) return;
      var m = tok.match(/^(\d{4}-\d{2}-\d{2})[〜~](\d{4}-\d{2}-\d{2})$/);
      if (m) {
        var cur = m[1], guard = 0;
        while (cur <= m[2] && guard++ < 400) { set[cur] = true; cur = chAddDays(cur, 1); }
      } else if (/^\d{4}-\d{2}-\d{2}$/.test(tok)) {
        set[tok] = true;
      }
    });
    return set;
  }
  function chSerialize(set) {
    var dates = Object.keys(set).sort();
    var out = [], start = null, prev = null;
    function flush() { if (start !== null) out.push(start === prev ? start : start + "〜" + prev); }
    dates.forEach(function (d) {
      if (start === null) { start = prev = d; return; }
      if (chAddDays(prev, 1) === d) { prev = d; return; }
      flush(); start = prev = d;
    });
    flush();
    return out.join(", ");
  }
  function chActiveSet() { return chMode === "wk" ? wkSel : chSel; }
  function chHolSet() {
    var hol = {};
    var modal = document.getElementById("ch-modal");
    try {
      JSON.parse(modal.getAttribute("data-holidays") || "[]").forEach(function (d) { hol[d] = true; });
    } catch (e) { hol = {}; }
    return hol;
  }
  function chBlocked(ds, dow, hol) {
    // 例外出勤日にできるのは「土日 かつ 祝日でなく、会社休業日にも入っていない日」だけ
    if (chMode !== "wk") return false;
    var weekend = (dow === 0 || dow === 6);
    return !weekend || !!hol[ds] || !!chSel[ds];
  }
  function chRender() {
    var box = document.getElementById("ch-months");
    if (!box || !chCursor || !chSel || !wkSel) return;
    var hol = chHolSet();
    var tabCh = document.getElementById("ch-tab-ch");
    var tabWk = document.getElementById("ch-tab-wk");
    if (tabCh) tabCh.className = "btn btn-secondary" + (chMode === "ch" ? " active" : "");
    if (tabWk) tabWk.className = "btn btn-secondary" + (chMode === "wk" ? " active" : "");
    var presets = document.getElementById("ch-presets");
    if (presets) presets.style.display = chMode === "ch" ? "" : "none";
    var sel = chActiveSet();
    var html = "";
    for (var k = 0; k < 3; k++) {
      var base = new Date(chCursor.getFullYear(), chCursor.getMonth() + k, 1);
      var y = base.getFullYear(), mo = base.getMonth();
      var firstDow = new Date(y, mo, 1).getDay();
      var lastDay = new Date(y, mo + 1, 0).getDate();
      html += '<div><div class="mtitle2">' + y + "年" + (mo + 1) + '月</div><table class="mini"><tr><th>日</th><th>月</th><th>火</th><th>水</th><th>木</th><th>金</th><th>土</th></tr><tr>';
      var col = 0, i, d;
      for (i = 0; i < firstDow; i++) { html += "<td></td>"; col++; }
      for (d = 1; d <= lastDay; d++) {
        var ds = chFmt(y, mo, d);
        var dow = new Date(y, mo, d).getDay();
        var cls = [];
        if (sel[ds]) cls.push(chMode === "wk" ? "selwk" : "sel");
        if (chBlocked(ds, dow, hol)) cls.push("ng");
        if (dow === 0) cls.push("sun");
        if (dow === 6) cls.push("sat");
        var name = hol[ds] ? '<div class="hn">祝</div>' : "";
        html += '<td class="' + cls.join(" ") + '" data-chday="' + ds + '"><div>' + d + "</div>" + name + "</td>";
        col++;
        if (col === 7 && d < lastDay) { html += "</tr><tr>"; col = 0; }
      }
      while (col > 0 && col < 7) { html += "<td></td>"; col++; }
      html += "</tr></table></div>";
    }
    box.innerHTML = html;
    document.getElementById("ch-count").textContent =
      "選択中: " + (chMode === "wk" ? "例外出勤日 " : "会社休業日 ") + Object.keys(sel).length + "日";
  }
  function chOpenPicker() {
    var modal = document.getElementById("ch-modal");
    if (!modal) return;
    try {
      var input = document.getElementById("company-input");
      var wkInput = document.getElementById("work-input");
      chSel = chParse(input ? input.value : "");
      wkSel = chParse(wkInput ? wkInput.value : "");
      chMode = "ch";
      var yEl = document.getElementById("year-input");
      var mEl = document.getElementById("month-select");
      var now = new Date();
      var yy = yEl && /^\d{4}$/.test(yEl.value) ? +yEl.value : now.getFullYear();
      var mm = mEl && /^\d{1,2}$/.test(mEl.value) ? +mEl.value : now.getMonth() + 1;
      chCursor = new Date(yy, mm - 2, 1);
      modal.removeAttribute("hidden");
      modal.style.display = "flex";
      chRender();
    } catch (err) {
      modal.removeAttribute("hidden");
      modal.style.display = "flex";
      var cnt = document.getElementById("ch-count");
      if (cnt) cnt.textContent = "エラー: " + (err && err.message ? err.message : err);
    }
  }
  function chClosePicker() {
    var modal = document.getElementById("ch-modal");
    if (modal) {
      modal.setAttribute("hidden", "");
      modal.style.display = "none";
    }
  }
  document.addEventListener("click", function (ev) {
    var t = ev.target;
    if (!t || !t.closest) return;
    if (t.closest("#ch-open")) { ev.preventDefault(); chOpenPicker(); return; }
    if (t.closest("[data-ch-close]") || t.closest("#ch-cancel")) { chClosePicker(); return; }
    if (!chSel || !wkSel) return;
    if (t.closest("#ch-tab-ch")) { chMode = "ch"; chRender(); return; }
    if (t.closest("#ch-tab-wk")) { chMode = "wk"; chRender(); return; }
    if (t.closest("#ch-prev")) { chCursor = new Date(chCursor.getFullYear(), chCursor.getMonth() - 1, 1); chRender(); return; }
    if (t.closest("#ch-next")) { chCursor = new Date(chCursor.getFullYear(), chCursor.getMonth() + 1, 1); chRender(); return; }
    if (t.closest("#ch-clear")) {
      if (chMode === "wk") { wkSel = {}; } else { chSel = {}; }
      chRender(); return;
    }
    if (t.closest("#ch-add-nenmatsu")) {
      if (chMode !== "ch") return;
      var y = chCursor.getFullYear();
      ["12-29", "12-30", "12-31"].forEach(function (md) { chSel[y + "-" + md] = true; delete wkSel[y + "-" + md]; });
      ["01-01", "01-02", "01-03"].forEach(function (md) { chSel[(y + 1) + "-" + md] = true; delete wkSel[(y + 1) + "-" + md]; });
      chRender(); return;
    }
    if (t.closest("#ch-add-obon")) {
      if (chMode !== "ch") return;
      var y2 = chCursor.getFullYear();
      ["08-13", "08-14", "08-15"].forEach(function (md) { chSel[y2 + "-" + md] = true; delete wkSel[y2 + "-" + md]; });
      chRender(); return;
    }
    if (t.closest("#ch-apply")) {
      var input = document.getElementById("company-input");
      var wkInput = document.getElementById("work-input");
      var form = document.getElementById("company-form");
      if (input) input.value = chSerialize(chSel);
      if (wkInput) wkInput.value = chSerialize(wkSel);
      chClosePicker();
      if (form) {
        if (form.requestSubmit) { form.requestSubmit(); }
        else { form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })); }
      }
      return;
    }
    var cell = t.closest("[data-chday]");
    if (cell) {
      var ds = cell.getAttribute("data-chday");
      var dow = new Date(+ds.slice(0, 4), +ds.slice(5, 7) - 1, +ds.slice(8, 10)).getDay();
      if (chBlocked(ds, dow, chHolSet())) return;
      var sel = chActiveSet();
      var other = chMode === "wk" ? chSel : wkSel;
      if (sel[ds]) { delete sel[ds]; } else { sel[ds] = true; delete other[ds]; }
      if (chMode === "wk") { wkSel = sel; } else { chSel = sel; }
      chRender();
    }
  });
  document.addEventListener("keydown", function (ev) {
    if (ev.key === "Escape") chClosePicker();
  });

  var chOpenBtn = document.getElementById("ch-open");
  if (chOpenBtn) {
    chOpenBtn.addEventListener("click", function (ev) {
      ev.preventDefault();
      chOpenPicker();
    });
  }

  window.addEventListener("beforeunload", function (event) {
    if (hasChanges) {
      event.preventDefault();
      event.returnValue = "";
    }
  });
})();
</script>

</body>
</html>
