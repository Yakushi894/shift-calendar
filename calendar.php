<?php
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Tokyo');

/* =====================================================================
 * カレンダー出勤集計アプリ（単一ファイル / 外部ライブラリ不要 / PHP 7.4〜8.x）
 *
 * ・年月はピッカーで自由に変更可能（前月/今日/次月リンクあり）
 * ・日数計算の期間: 前月21日〜当月20日（30日）
 * ・カレンダー表示: 前月・当月全体（利便性のため。計算対象外は斜線グレー）
 * ・初期表示: 休日指定した曜日は「休」、それ以外は期間内すべて「出勤」
 * ・クリック循環: 休 → 出勤 → 振替休日 → 有給 → 休
 * ・集計: 所定労働日数(平日−祝日) / 休み数(土日祝) / 出勤集計(出勤+振替休日)
 *         / 指定曜日出現数(土日祝含む) / 残り日数
 * ・差分 = 休み数（土日祝） − 指定曜日の出現数（土日祝含む）
 *          − 振替休日の日数   ← 出勤集計のうち「振替休日」の場合のみ減算
 * ・祝日: 日本の祝日のみ Nager.Date API で取得（年単位キャッシュ、失敗時フォールバック）
 * ===================================================================== */

/* ========================= 状態の定義 ========================= */

const STATE_REST = 0;   // 休（初期状態）
const STATE_WORK = 1;   // 出勤
const STATE_COMP = 2;   // 振替休日
const STATE_PAID = 3;   // 有給

const STATE_LABELS = [
    STATE_REST => '休',
    STATE_WORK => '出勤',
    STATE_COMP => '振替休日',
    STATE_PAID => '有給',
];

/** クリック時の循環順: 休 → 出勤 → 振替休日 → 有給 → 休 */
const STATE_CYCLE = [STATE_REST, STATE_WORK, STATE_COMP, STATE_PAID];

const WEEKDAY_LABELS = [1 => '月', 2 => '火', 3 => '水', 4 => '木', 5 => '金', 6 => '土', 7 => '日'];

/* ========================= 共通ユーティリティ ========================= */

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function ymd(DateTimeImmutable $d): string
{
    return $d->format('Y-m-d');
}

function signedInt(int $n): string
{
    return ($n >= 0 ? '+' : '') . $n;
}

/** 某月の「第n番目の曜日」を返す（$weekdayは 0=日 1=月 ... 6=土） */
function nthWeekdayOfMonth(int $year, int $month, int $weekday, int $nth): DateTimeImmutable
{
    $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
    $offset = ($weekday - (int)$first->format('w') + 7) % 7;
    return $first->modify('+' . ($offset + 7 * ($nth - 1)) . ' days');
}

/* ========================= 祝日の取得 ========================= */

/** API失敗時の内蔵フォールバック（2022〜2035年の概算） */
function fallbackHolidays(int $year, array &$warnings): array
{
    // [year => [春分, 秋分]]
    $equinox = [
        2022 => ['03-21', '09-23'], 2023 => ['03-21', '09-23'],
        2024 => ['03-20', '09-22'], 2025 => ['03-20', '09-23'],
        2026 => ['03-20', '09-23'], 2027 => ['03-21', '09-23'],
        2028 => ['03-20', '09-22'], 2029 => ['03-20', '09-23'],
        2030 => ['03-20', '09-23'], 2031 => ['03-21', '09-23'],
        2032 => ['03-20', '09-22'], 2033 => ['03-20', '09-23'],
        2034 => ['03-20', '09-23'], 2035 => ['03-21', '09-23'],
    ];
    if (!isset($equinox[$year])) {
        $warnings[] = "{$year}年の祝日データを取得できませんでした（API失敗、フォールバック表は2022〜2035年のみ対応）。";
        return [];
    }

    $hol = [];
    $put = static function (string $date, string $name) use (&$hol): void {
        $hol[$date] = $name;
    };
    $put($year . '-01-01', '元旦');
    $put(ymd(nthWeekdayOfMonth($year, 1, 1, 2)), '成人の日');
    $put($year . '-02-11', '建国記念の日');
    $put($year . '-02-23', '天皇誕生日');
    $put($year . '-' . $equinox[$year][0], '春分の日');
    $put($year . '-04-29', '昭和の日');
    $put($year . '-05-03', '憲法記念日');
    $put($year . '-05-04', 'みどりの日');
    $put($year . '-05-05', 'こどもの日');
    $put(ymd(nthWeekdayOfMonth($year, 7, 1, 3)), '海の日');
    $put($year . '-08-11', '山の日');
    $put(ymd(nthWeekdayOfMonth($year, 9, 1, 3)), '敬老の日');
    $put($year . '-' . $equinox[$year][1], '秋分の日');
    $put(ymd(nthWeekdayOfMonth($year, 10, 1, 2)), 'スポーツの日');
    $put($year . '-11-03', '文化の日');
    $put($year . '-11-23', '勤労感謝の日');

    // 国民の休日: 祝日に挟まれた平日（日曜は元々休日のため対象外）
    foreach (array_keys($hol) as $date) {
        $mid = (new DateTimeImmutable($date))->modify('+1 day');
        $next = $mid->modify('+1 day');
        if (!isset($hol[ymd($mid)]) && isset($hol[ymd($next)]) && (int)$mid->format('w') !== 0) {
            $hol[ymd($mid)] = '国民の休日';
        }
    }

    // 振替休日: 祝日が日曜 → 以後の非日曜・非祝日
    $result = $hol;
    foreach ($hol as $date => $name) {
        $d = new DateTimeImmutable($date);
        if ((int)$d->format('w') !== 0) {
            continue;
        }
        $cand = $d->modify('+1 day');
        while (isset($result[ymd($cand)]) || (int)$cand->format('w') === 0) {
            $cand = $cand->modify('+1 day');
        }
        $result[ymd($cand)] = '振替休日';
    }

    $warnings[] = "{$year}年は内蔵フォールバック祝日表（概算）を使用しています。API疎通時に再確認してください。";
    return $result;
}

/** 日本の祝日を API → キャッシュ → フォールバックの順で取得 */
function holidaysForYear(int $year, array &$warnings): array
{
    static $memo = [];
    if (isset($memo[$year])) {
        return $memo[$year];
    }

    $cacheDir = __DIR__ . DIRECTORY_SEPARATOR . 'cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'holidays_' . $year . '.json';

    if (is_readable($cacheFile)) {
        $data = json_decode((string)file_get_contents($cacheFile), true);
        if (is_array($data) && isset($data['year'], $data['holidays'])
            && (int)$data['year'] === $year && is_array($data['holidays'])) {
            $memo[$year] = $data['holidays'];
            return $memo[$year];
        }
    }

    $hol = [];
    $url = 'https://date.nager.at/api/v3/PublicHolidays/' . $year . '/JP';
    $ctx = stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true]]);
    $json = @file_get_contents($url, false, $ctx);
    if ($json !== false) {
        $rows = json_decode($json, true);
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $date = (string)($row['date'] ?? '');
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    $hol[$date] = (string)($row['localName'] ?? '祝日');
                }
            }
        }
    }

    if ($hol === []) {
        $hol = fallbackHolidays($year, $warnings);
    } else {
        @file_put_contents(
            $cacheFile,
            json_encode(['year' => $year, 'fetched' => date('c'), 'holidays' => $hol], JSON_UNESCAPED_UNICODE)
        );
    }

    $memo[$year] = $hol;
    return $hol;
}

/* ========================= URL生成 ========================= */

function buildUrl(array $params): string
{
    $script = $_SERVER['SCRIPT_NAME'] ?? 'index.php';
    $query = http_build_query($params);
    return $script . ($query !== '' ? '?' . $query : '');
}

function nextState(int $state): int
{
    $pos = array_search($state, STATE_CYCLE, true);
    return STATE_CYCLE[((int)$pos + 1) % count(STATE_CYCLE)];
}

/** 日付クリック時のURL（初期状態に戻る場合はパラメータから除去） */
function dayUrl(string $date, string $ym, array $wdSet, array $overrides, array $records, string $chRaw, string $wkRaw = '', string $jhRaw = ''): string
{
    if (isset($records[$date])) {
        $next = nextState($records[$date]['state']);
        if ($next === $records[$date]['default']) {
            unset($overrides[$date]);
        } else {
            $overrides[$date] = $next;
        }
        ksort($overrides);
    }
    $params = ['ym' => $ym, 'wd' => array_keys($wdSet), 'st' => $overrides];
    if ($chRaw !== '') {
        $params['ch'] = $chRaw;
    }
    if ($wkRaw !== '') {
        $params['wk'] = $wkRaw;
    }
    if ($jhRaw !== '') {
        $params['jh'] = $jhRaw;
    }
    return buildUrl($params);
}

/* ========================= 入力パラメータ ========================= */

function inputYearMonth(array $get, DateTimeImmutable $today): string
{
    $rawYm = $get['ym'] ?? null;
    $ym = is_string($rawYm) ? $rawYm : $today->format('Y-m');
    return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym) ? $ym : $today->format('Y-m');
}

/** 休日指定曜日の集合 [weekday => true] */
function inputWeekdays(array $get): array
{
    $set = [];
    if (isset($get['wd']) && is_array($get['wd'])) {
        foreach ($get['wd'] as $v) {
            $v = (int)$v;
            if ($v >= 1 && $v <= 7) {
                $set[$v] = true;
            }
        }
    }
    ksort($set);
    return $set;
}

/**
 * 日付指定（単日／範囲、カンマ・空白・改行区切り）を [date => $label] に展開する共通処理。
 * 読めない指定は警告して無視する。
 */
function parseDateSpec($raw, string $label, string $kindName, array &$warnings): array
{
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }
    $tokens = preg_split('/[\s,、，]+/u', trim($raw)) ?: [];
    $map = [];
    $bad = 0;
    foreach ($tokens as $tok) {
        if ($tok === '') {
            continue;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[〜~](\d{4}-\d{2}-\d{2})$/u', $tok, $m)) {
            $from = DateTimeImmutable::createFromFormat('!Y-m-d', $m[1]);
            $to = DateTimeImmutable::createFromFormat('!Y-m-d', $m[2]);
            if (!$from || !$to || $from->format('Y-m-d') !== $m[1] || $to->format('Y-m-d') !== $m[2]
                || $to < $from || (int)$from->diff($to)->days + 1 > 62) {
                $bad++;
                continue;
            }
            for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
                $map[ymd($d)] = $label;
            }
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tok)) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $tok);
            if (!$d || $d->format('Y-m-d') !== $tok) {
                $bad++;
                continue;
            }
            $map[$tok] = $label;
        } else {
            $bad++;
        }
        if (count($map) > 366) {
            break;
        }
    }
    if ($bad > 0) {
        $warnings[] = "{$kindName}の指定に読めないものが {$bad} 件あり、無視しました（書式: 2026-12-29、または 2026-12-29〜2027-01-03）。";
    }
    ksort($map);
    return $map;
}

/**
 * 会社休業日の指定（ch パラメータ）を [date => '会社休業日'] に展開する。
 * 書式: 「2026-12-29」の単日、または「2026-12-29〜2027-01-03」の範囲を、
 * カンマ・空白・改行で区切って複数指定できる。
 */
function inputCompanyHolidays(array $get, array &$warnings): array
{
    return parseDateSpec($get['ch'] ?? null, '会社休業日', '会社休業日', $warnings);
}

/**
 * 萬栄ジェット休業日の指定（jh パラメータ）を [date => 'ジェット休業日'] に展開する。
 * 書式は会社休業日と同じ。会社休業日とは別枠で管理し、休みとしての扱いは同じ。
 */
function inputJetHolidays(array $get, array &$warnings): array
{
    return parseDateSpec($get['jh'] ?? null, 'ジェット休業日', 'ジェット休業日', $warnings);
}

/**
 * 例外出勤日の指定（wk パラメータ）を [date => '例外出勤日'] に展開する。
 * 書式は会社休業日と同じ。実際に効くのは土日で祝日・会社休業日でない日だけ
 * （効かない指定は呼び出し側で除外する）。
 */
function inputWorkdayExceptions(array $get, array &$warnings): array
{
    return parseDateSpec($get['wk'] ?? null, '例外出勤日', '例外出勤日', $warnings);
}

/** 手動設定の上書き [date => state] */
function inputOverrides(array $get): array
{
    $out = [];
    if (isset($get['st']) && is_array($get['st'])) {
        foreach ($get['st'] as $date => $v) {
            $date = (string)$date;
            $v = (int)$v;
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && $v >= STATE_REST && $v <= STATE_PAID) {
                $out[$date] = $v;
            }
        }
    }
    return $out;
}

/* ========================= 期間境界 ========================= */

/** @return array{period_start:DateTimeImmutable, period_end:DateTimeImmutable, disp_start:DateTimeImmutable, disp_end:DateTimeImmutable} */
function periodBounds(string $ym): array
{
    $monthStart = new DateTimeImmutable($ym . '-01');
    $prevStart = $monthStart->modify('first day of previous month');
    return [
        'period_start' => new DateTimeImmutable($prevStart->format('Y-m') . '-21'),
        'period_end'   => new DateTimeImmutable($ym . '-20'),
        'disp_start'   => $prevStart,
        'disp_end'     => $monthStart->modify('last day of this month'),
    ];
}

/* ========================= 各日の状態構築 ========================= */

/**
 * 計算期間内の各日を「カレンダー上の区分 + クリック状態」として構築する
 * @return array<string, array{weekday:int, is_holiday:bool, is_workday:bool, default:int, state:int}>
 */
function buildDayRecords(
    DateTimeImmutable $periodStart,
    DateTimeImmutable $periodEnd,
    array $holidayMap,
    array $wdSet,
    array $overrides,
    array $workExceptionSet = []
): array {
    $records = [];
    for ($cur = $periodStart; $cur <= $periodEnd; $cur = $cur->modify('+1 day')) {
        $date = ymd($cur);
        $weekday = (int)$cur->format('N');            // 1=月 … 7=日
        $isHoliday = isset($holidayMap[$date]);
        $isException = isset($workExceptionSet[$date]);  // 例外出勤日（土日だが会社が動く日）
        $isWorkday = (($weekday <= 5) && !$isHoliday) || $isException;  // 所定労働日（平日−祝日＋例外出勤）
        // 初期状態は営業日カレンダーどおり：土日祝・休業日と指定曜日は「休」、
        // それ以外の営業日は「出勤」。例外出勤日は常に出勤。
        $default = $isException
            ? STATE_WORK
            : ((!$isWorkday || isset($wdSet[$weekday])) ? STATE_REST : STATE_WORK);

        $records[$date] = [
            'weekday'      => $weekday,
            'is_holiday'   => $isHoliday,
            'is_exception' => $isException,
            'is_workday'   => $isWorkday,
            'default'      => $default,
            'state'        => $overrides[$date] ?? $default,
        ];
    }
    return $records;
}

/* ========================= 集計 ========================= */

/**
 * 期間内の記録から各種集計を作る。
 * 差分 = 休み数（土日祝） − 指定曜日の出現数（土日祝含む） − 振替休日数
 * （出勤集計のうち「振替休日」の場合のみ差分から減算する）
 */
function aggregateStats(array $records, array $wdSet, string $todayStr): array
{
    $stats = [
        'scheduled' => 0,            // 所定労働日数（平日−祝日）
        'scheduled_from_today' => 0, // 本日〜期間末の所定労働日数
        'rest_total' => 0,           // 休み数（土日祝）
        'rest_detail' => ['sat' => 0, 'sun' => 0, 'weekday_hol' => 0],
        'attend_total' => 0,         // 出勤集計（出勤+振替休日）
        'attend_comp' => 0,          // うち振替休日
        'paid_leave' => 0,           // 有給（別建て）
        'attend_by' => ['week' => 0, 'sat' => 0, 'sun' => 0, 'hol' => 0],
        'wd_occ' => [],              // 曜日出現数 [weekday => ['total','weekday','rest']]
    ];
    for ($w = 1; $w <= 7; $w++) {
        $stats['wd_occ'][$w] = ['total' => 0, 'weekday' => 0, 'rest' => 0];
    }

    foreach ($records as $date => $rec) {
        $wd = $rec['weekday'];

        // カレンダー上の区分（クリック状態に依らない固定的な集計）
        if ($rec['is_workday']) {
            $stats['scheduled']++;
            if ($date >= $todayStr) {
                $stats['scheduled_from_today']++;
            }
        } else {
            $stats['rest_total']++;
            if ($wd === 6) {
                $stats['rest_detail']['sat']++;
            } elseif ($wd === 7) {
                $stats['rest_detail']['sun']++;
            } else {
                $stats['rest_detail']['weekday_hol']++;
            }
        }

        // 曜日出現数（土日祝を含む）
        $stats['wd_occ'][$wd]['total']++;
        $stats['wd_occ'][$wd][$rec['is_workday'] ? 'weekday' : 'rest']++;

        // 出勤集計（出勤と振替休日を計上、有給は別建て）
        switch ($rec['state']) {
            case STATE_WORK:
            case STATE_COMP:
                $stats['attend_total']++;
                if ($rec['state'] === STATE_COMP) {
                    $stats['attend_comp']++;
                }
                if ($wd === 6) {
                    $stats['attend_by']['sat']++;
                } elseif ($wd === 7) {
                    $stats['attend_by']['sun']++;
                } elseif ($rec['is_holiday']) {
                    $stats['attend_by']['hol']++;
                } else {
                    $stats['attend_by']['week']++;
                }
                break;
            case STATE_PAID:
                $stats['paid_leave']++;
                break;
        }
    }

    $stats['attend_plain'] = $stats['attend_total'] - $stats['attend_comp'];

    $stats['wd_occ_selected'] = 0;
    foreach (array_keys($wdSet) as $w) {
        $stats['wd_occ_selected'] += $stats['wd_occ'][$w]['total'];
    }

    // 指定曜日（平日）に祝日・会社休業日が重なる日は、土日に会社休業日が
    // 重なる場合と同じく差分へは数えない（元々その曜日の休みのため）。
    $stats['overlap'] = 0;
    foreach ($records as $rec) {
        if (!empty($rec['is_holiday']) && $rec['weekday'] <= 5 && isset($wdSet[$rec['weekday']])) {
            $stats['overlap']++;
        }
    }

    // ★ 差分: 休み数 − 指定曜日出現数 −（振替休日がある場合のみその日数を減算）− 指定曜日の祝日・会社休業
    $stats['diff'] = $stats['rest_total'] - $stats['wd_occ_selected'] - $stats['attend_comp'] - $stats['overlap'];

    return $stats;
}

/** 本日からの残り（カレンダー日数 / 所定労働日数） */
function remainingInfo(
    DateTimeImmutable $today,
    DateTimeImmutable $periodStart,
    DateTimeImmutable $periodEnd,
    int $periodTotalDays,
    array $stats
): array {
    if ($today < $periodStart) {
        return [$periodTotalDays, $stats['scheduled']];
    }
    if ($today > $periodEnd) {
        return [0, 0];
    }
    return [(int)$today->diff($periodEnd)->days + 1, $stats['scheduled_from_today']];
}

/* ========================= カレンダー描画 ========================= */

function renderMonth(
    DateTimeImmutable $monthStart,
    DateTimeImmutable $periodStart,
    DateTimeImmutable $periodEnd,
    array $records,
    array $holidayMap,
    string $ym,
    array $wdSet,
    array $overrides,
    string $todayStr,
    array $companySet,
    string $chRaw,
    array $workExceptionSet = [],
    string $wkRaw = '',
    array $jetSet = [],
    string $jhRaw = ''
): string {
    $monthEnd = $monthStart->modify('last day of this month');

    $ovStart = ($monthStart > $periodStart) ? $monthStart : $periodStart;
    $ovEnd = ($monthEnd < $periodEnd) ? $monthEnd : $periodEnd;
    $badge = ($ovStart <= $ovEnd)
        ? '<span class="badge calc">計算対象 ' . $ovStart->format('n/j') . '〜' . $ovEnd->format('n/j') . '</span>'
        : '';

    $html = '<div class="month">'
        . '<div class="mtitle">' . $monthStart->format('Y年n月') . $badge . '</div>'
        . '<table><thead><tr>'
        . '<th class="sun">日</th><th>月</th><th>火</th><th>水</th><th>木</th><th>金</th><th class="sat">土</th>'
        . '</tr></thead><tbody><tr>';

    for ($i = 0, $blank = (int)$monthStart->format('w'); $i < $blank; $i++) {
        $html .= '<td class="blank"></td>';
    }

    for ($cur = $monthStart; $cur <= $monthEnd; $cur = $cur->modify('+1 day')) {
        $date = ymd($cur);
        $w = (int)$cur->format('w'); // 0=日
        $rec = $records[$date] ?? null;
        $inPeriod = ($rec !== null);
        $isToday = ($date === $todayStr);

        $cls = [];
        if (!$inPeriod) {
            $cls[] = 'out';
        }
        if ($w === 0) {
            $cls[] = 'sun';
        }
        if ($w === 6) {
            $cls[] = 'sat';
        }
        if ($isToday) {
            $cls[] = 'today';
        }
        if ($inPeriod) {
            $cls[] = 'st' . $rec['state'];
        }

        $inner = '<span class="d">' . (int)$cur->format('j') . '</span>';
        if (isset($workExceptionSet[$date])) {
            $inner .= '<span class="chip exc">例外出勤</span>';
        }
        if (isset($holidayMap[$date])) {
            $chipCls = isset($companySet[$date]) ? 'comp' : (isset($jetSet[$date]) ? 'jet' : 'hol');
            $inner .= '<span class="chip ' . $chipCls . '">' . h($holidayMap[$date]) . '</span>';
        }
        if ($inPeriod) {
            $inner .= '<span class="chip stbg' . $rec['state'] . '">' . h(STATE_LABELS[$rec['state']]) . '</span>';
        }
        if ($isToday) {
            $inner .= '<span class="chip now">本日</span>';
        }

        if ($inPeriod) {
            $href = dayUrl($date, $ym, $wdSet, $overrides, $records, $chRaw, $wkRaw, $jhRaw);
            $cell = '<a class="mark" href="' . h($href) . '">' . $inner . '</a>';
        } else {
            $cell = '<div class="mark">' . $inner . '</div>';
        }
        $html .= '<td class="' . h(implode(' ', $cls)) . '">' . $cell . '</td>';

        if ($w === 6 && $cur < $monthEnd) {
            $html .= '</tr><tr>';
        }
    }

    $endDow = (int)$monthEnd->format('w');
    if ($endDow !== 6) {
        $html .= str_repeat('<td class="blank"></td>', 6 - $endDow);
    }
    return $html . '</tr></tbody></table></div>';
}

/* ========================= メイン処理 ========================= */

$appWarnings = [];
$today = new DateTimeImmutable('today');
$todayStr = ymd($today);

$ym = inputYearMonth($_GET, $today);
$monthStart = new DateTimeImmutable($ym . '-01');
$wdSet = inputWeekdays($_GET);
$rawState = inputOverrides($_GET);
$chRaw = isset($_GET['ch']) && is_string($_GET['ch']) ? trim($_GET['ch']) : '';
$wkRaw = isset($_GET['wk']) && is_string($_GET['wk']) ? trim($_GET['wk']) : '';
$jhRaw = isset($_GET['jh']) && is_string($_GET['jh']) ? trim($_GET['jh']) : '';

$bounds = periodBounds($ym);
$periodStart = $bounds['period_start'];
$periodEnd = $bounds['period_end'];
$dispStart = $bounds['disp_start'];
$dispEnd = $bounds['disp_end'];
$periodTotalDays = (int)$periodStart->diff($periodEnd)->days + 1;

// 祝日マップ（表示期間にまたがる年分）
$holidayMap = [];
for ($y = (int)$dispStart->format('Y'); $y <= (int)$dispEnd->format('Y'); $y++) {
    foreach (holidaysForYear($y, $appWarnings) as $date => $name) {
        $holidayMap[$date] = $name;
    }
}

// 会社休業日（祝日でない日にだけ重ね、祝日と同じく休み数へ算入する）
$companyMap = inputCompanyHolidays($_GET, $appWarnings);
$companySet = [];
foreach ($companyMap as $date => $name) {
    if (!isset($holidayMap[$date])) {
        $holidayMap[$date] = $name;
        $companySet[$date] = true;
    }
}

// 萬栄ジェット休業日（祝日・会社休業日でない日にだけ重ね、休みとしての扱いは会社休業日と同じ）
$jetMap = inputJetHolidays($_GET, $appWarnings);
$jetSet = [];
foreach ($jetMap as $date => $name) {
    if (!isset($holidayMap[$date])) {
        $holidayMap[$date] = $name;
        $jetSet[$date] = true;
    }
}

// 例外出勤日（土日で、祝日・会社休業日のいずれでもない日だけが有効。
// 有効な日は所定労働日に数え、初期状態も「出勤」になる）
$wkMap = inputWorkdayExceptions($_GET, $appWarnings);
$workExceptionSet = [];
foreach (array_keys($wkMap) as $date) {
    $dow = (int)(new DateTimeImmutable($date))->format('N');
    if ($dow >= 6 && !isset($holidayMap[$date])) {
        $workExceptionSet[$date] = true;
    }
}

// 期間内の各日の状態と集計
$records = buildDayRecords($periodStart, $periodEnd, $holidayMap, $wdSet, $rawState, $workExceptionSet);
$stats = aggregateStats($records, $wdSet, $todayStr);
[$remainDays, $remainSched] = remainingInfo($today, $periodStart, $periodEnd, $periodTotalDays, $stats);

// 次回フォームに引き継ぐのは期間内の上書きのみ
$overrideState = array_intersect_key($rawState, array_flip(array_keys($records)));

// 月ナビゲーション
$prevYm = $monthStart->modify('first day of previous month')->format('Y-m');
$nextYm = $monthStart->modify('first day of next month')->format('Y-m');
$todayYm = $today->format('Y-m');

// 曜日別集計の合計（テーブル描画用）
$wdSumWeekday = 0;
$wdSumRest = 0;
foreach (array_keys($wdSet) as $w) {
    $wdSumWeekday += $stats['wd_occ'][$w]['weekday'];
    $wdSumRest += $stats['wd_occ'][$w]['rest'];
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>出勤集計カレンダー（<?= h($periodStart->format('Y/n/j')) ?>〜<?= h($periodEnd->format('n/j')) ?>）</title>
<style>
:root{
  --bg:#f4f6f9; --card:#fff; --line:#dfe4ec; --txt:#212631; --sub:#68717f;
  --pri:#2563eb; --pri2:#1d4ed8;
  --st0:#94a3b8; --st1:#f59e0b; --st1bg:#fff7ea; --st2:#8b5cf6; --st2bg:#f5f1ff;
  --st3:#0ea5e9; --st3bg:#eff9ff; --hol:#e11d48; --today:#f97316;
}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--txt);
  font-family:"Hiragino Sans","Noto Sans JP","Yu Gothic",Meiryo,sans-serif;font-size:14px}
.wrap{max-width:1180px;margin:0 auto;padding:16px}
h1{font-size:20px;margin:0 0 4px}
.sub{color:var(--sub);font-size:12px;margin-bottom:12px}
.toolbar{background:var(--card);border:1px solid var(--line);border-radius:10px;
  padding:12px 14px;margin-bottom:14px;display:flex;flex-wrap:wrap;gap:14px;align-items:center}
.toolbar label.grp{font-weight:700;font-size:13px}
input[type=month]{padding:6px 8px;border:1px solid var(--line);border-radius:8px;font-size:14px}
.nav a{margin-right:8px;text-decoration:none;color:var(--pri);font-weight:700;font-size:13px}
.wdrow{display:flex;gap:6px;flex-wrap:wrap}
.wd{user-select:none;cursor:pointer;position:relative}
.wd input{position:absolute;opacity:0;width:0;height:0}
.wd span{display:inline-block;padding:6px 11px;border-radius:8px;border:1px solid var(--line);
  background:#fff;font-size:13px;font-weight:600}
.wd input:checked+span{background:var(--pri);border-color:var(--pri);color:#fff}
.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:10px;margin-bottom:14px}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:12px 14px}
.card .t{font-size:12px;color:var(--sub);font-weight:700;margin-bottom:6px}
.card .v{font-size:26px;font-weight:800;line-height:1.1}
.card .u{font-size:11px;color:var(--sub)}
.card .d{font-size:11px;color:var(--sub);margin-top:6px;border-top:1px dashed var(--line);padding-top:6px}
.card.accent{border-left:4px solid var(--pri)}
.card.warn{border-left:4px solid var(--today)}
.months{display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:14px}
.month{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:12px}
.mtitle{font-size:15px;font-weight:800;margin-bottom:8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.badge{font-size:10.5px;padding:2px 7px;border-radius:999px;font-weight:700}
.badge.calc{background:#e0edff;color:#1d4ed8}
table{width:100%;border-collapse:collapse;table-layout:fixed}
th{font-size:11px;color:var(--sub);padding:4px 0;font-weight:700}
th.sun{color:#b91c1c} th.sat{color:#1d4ed8}
td{border:1px solid var(--line);height:52px;vertical-align:top;padding:2px 3px;position:relative}
td.blank{border:none}
td.sun .d{color:#b91c1c} td.sat .d{color:#1d4ed8}
td.out{background:repeating-linear-gradient(45deg,#f8fafc,#f8fafc 6px,#eef1f6 6px,#eef1f6 12px)}
td.out .d{color:#b6bec9}
td.today{outline:2px solid var(--today);outline-offset:-2px}
td.st1{background:var(--st1bg)} td.st2{background:var(--st2bg)} td.st3{background:var(--st3bg)}
a.mark,div.mark{display:block;height:100%;text-decoration:none;color:inherit;cursor:pointer}
div.mark{cursor:not-allowed}
.d{font-weight:700;font-size:13px}
.chip{display:inline-block;font-size:9.5px;line-height:1.3;padding:0 4px;border-radius:4px;
  color:#fff;margin-top:2px;margin-right:2px;font-weight:700}
.chip.hol{background:var(--hol)}
.chip.comp{background:#059669}
.chip.jet{background:#4f46e5}
.chip.exc{background:#d97706}
details.settings{flex-basis:100%}
details.settings summary{cursor:pointer;font-weight:700;font-size:13px}
.settings-body{display:flex;flex-wrap:wrap;gap:14px;align-items:center;margin-top:10px}
.modal-tabs{display:flex;gap:8px;margin-bottom:10px}
.modal-tabs button.active{background:var(--pri);border-color:var(--pri);color:#fff}
.mini td.seljh{background:#4f46e5;color:#fff;font-weight:800}
.mini td.seljh .hn{color:#c7d2fe}
.mini td.selwk{background:#d97706;color:#fff;font-weight:800}
.mini td.selwk .hn{color:#fde68a}
.mini td.ng{background:#f1f5f9;color:#b6bec9;cursor:not-allowed}
.chip.now{background:var(--today)}
.chip.stbg0{background:var(--st0)} .chip.stbg1{background:var(--st1)}
.chip.stbg2{background:var(--st2)} .chip.stbg3{background:var(--st3)}
.legend{margin:14px 0;font-size:11.5px;color:var(--sub);display:flex;gap:14px;flex-wrap:wrap;align-items:center}
.legend .sw{display:inline-block;width:12px;height:12px;border-radius:3px;vertical-align:-2px;margin-right:4px}
table.wdtbl{margin:0 0 14px;background:#fff;border-collapse:collapse;font-size:12px;width:auto;min-width:480px}
.wdtbl th,.wdtbl td{border:1px solid var(--line);padding:5px 10px;text-align:center}
.wdtbl th{background:#f1f5f9}
.wdtbl tfoot td{background:#eef2f7;font-weight:700}
.warnbox{background:#fff7ed;border:1px solid #fdba74;color:#9a3412;border-radius:8px;
  padding:8px 12px;font-size:12px;margin-bottom:12px}
.hint{font-size:11.5px;color:var(--sub);margin:8px 0 0}
.chbtn{padding:6px 10px;border:1px solid var(--line);border-radius:8px;background:#fff;font-size:13px;font-weight:600;cursor:pointer}
.modal{position:fixed;inset:0;z-index:60;display:flex;align-items:flex-start;justify-content:center}
.modal[hidden]{display:none}
.modal-backdrop{position:absolute;inset:0;background:rgba(15,23,42,.45)}
.modal-panel{position:relative;background:#fff;border-radius:12px;margin:24px 12px;padding:14px;max-width:780px;width:100%;max-height:calc(100vh - 48px);overflow:auto;box-shadow:0 12px 32px rgba(15,23,42,.25)}
.modal-head{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:8px}
.modal-head b{font-size:15px}
.modal button{padding:6px 10px;border:1px solid var(--line);border-radius:8px;background:#fff;font-size:12.5px;font-weight:600;cursor:pointer}
.modal button.primary{background:var(--pri);border-color:var(--pri);color:#fff}
.modal-presets{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px}
.modal-months{display:grid;grid-template-columns:repeat(auto-fit,minmax(215px,1fr));gap:12px}
.mtitle2{font-weight:800;font-size:13.5px;margin-bottom:4px}
table.mini{width:100%;border-collapse:collapse;table-layout:fixed}
.mini th{font-size:10.5px;padding:2px 0}
.mini td{border:1px solid var(--line);height:36px;text-align:center;vertical-align:middle;padding:1px;font-size:12.5px;cursor:pointer}
.mini td:empty{border:none;cursor:default}
.mini td.sun{color:#b91c1c}.mini td.sat{color:#1d4ed8}
.mini td.sel{background:#059669;color:#fff;font-weight:800}
.mini .hn{font-size:8.5px;line-height:1.15;color:var(--hol);font-weight:700}
.mini td.sel .hn{color:#d1fae5}
.modal-foot{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:12px;flex-wrap:wrap}
.modal-btns{display:flex;gap:8px}
.flow{font-size:11.5px;color:var(--sub);margin-top:4px}
.flow b{color:var(--txt)}
.wrap{transition:opacity .15s ease}
body.is-loading .wrap{opacity:.55}
body.is-loading{cursor:progress}
</style>
</head>
<body>
<div class="wrap">
  <h1>出勤集計カレンダー</h1>
  <div class="sub">計算期間：<?= h($periodStart->format('Y年n月j日')) ?>〜<?= h($periodEnd->format('n月j日')) ?>（<?= $periodTotalDays ?>日間）｜
    表示は前月・当月全体（斜線部は計算対象外）｜祝日は日本の祝日のみ（Nager.Date API）</div>

  <?php if ($appWarnings !== []): ?>
    <div class="warnbox"><?php foreach ($appWarnings as $wv) echo h($wv) . '<br>'; ?></div>
  <?php endif; ?>

  <!-- ===== ツールバー ===== -->
  <form method="get" action="" class="toolbar" id="mainform">
    <label class="grp">年月
      <input type="month" name="ym" value="<?= h($ym) ?>" min="1970-01" max="2100-12">
    </label>
    <span class="nav">
      <a href="<?= h(buildUrl(array_merge($_GET, ['ym' => $prevYm]))) ?>">« 前月</a>
      <a href="<?= h(buildUrl(array_merge($_GET, ['ym' => $todayYm]))) ?>">今日</a>
      <a href="<?= h(buildUrl(array_merge($_GET, ['ym' => $nextYm]))) ?>">次月 »</a>
    </span>
    <label class="grp">休日指定曜日（複数可・未指定時は全日出勤が初期値）</label>
    <div class="wdrow">
      <?php foreach (WEEKDAY_LABELS as $w => $label): ?>
        <label class="wd">
          <input type="checkbox" name="wd[]" value="<?= $w ?>" <?php echo isset($wdSet[$w]) ? 'checked' : ''; ?>>
          <span><?= h($label) ?></span>
        </label>
      <?php endforeach; ?>
    </div>
    <details class="settings">
      <summary>会社休業日・ジェット休業日・例外出勤日の設定（会社休業 <?= count($companyMap) ?>日／ジェット休業 <?= count($jetMap) ?>日／例外出勤 <?= count($wkMap) ?>日）</summary>
      <div class="settings-body">
        <label class="grp">会社休業日
          <input type="text" name="ch" value="<?= h($chRaw) ?>" size="36" placeholder="例: 2026-12-29〜2027-01-03, 2026-08-13">
        </label>
        <label class="grp">ジェット休業日
          <input type="text" name="jh" value="<?= h($jhRaw) ?>" size="30" placeholder="例: 2026-12-30〜2027-01-02, 2027-01-07">
        </label>
        <label class="grp">例外出勤日（土日）
          <input type="text" name="wk" value="<?= h($wkRaw) ?>" size="30" placeholder="例: 2026-12-26, 2027-01-09">
        </label>
        <button type="button" id="ch-open" class="chbtn">カレンダーから選ぶ</button>
      </div>
    </details>
    <?php foreach ($overrideState as $date => $v): ?>
      <input type="hidden" name="st[<?= h($date) ?>]" value="<?= (int)$v ?>">
    <?php endforeach; ?>
  </form>

  <!-- ===== 集計サマリー（常に自動計算） ===== -->
  <div class="cards">
    <div class="card">
      <div class="t">対象期間</div>
      <div class="v"><?= $periodTotalDays ?><span class="u"> 日</span></div>
      <div class="d"><?= h($periodStart->format('n/j')) ?>〜<?= h($periodEnd->format('n/j')) ?><br>本日以降の残り: <b><?= $remainDays ?></b> 日</div>
    </div>
    <div class="card">
      <div class="t">営業日数（平日−祝日−休業＋例外出勤）</div>
      <div class="v"><?= $stats['scheduled'] ?><span class="u"> 日</span></div>
      <div class="d">本日からの残り: <b><?= $remainSched ?></b> 日<br>※参考値（差分計算には使用しません）</div>
    </div>
    <div class="card">
      <div class="t">休み数（土日祝）</div>
      <div class="v"><?= $stats['rest_total'] ?><span class="u"> 日</span></div>
      <div class="d">土:<?= $stats['rest_detail']['sat'] ?> / 日:<?= $stats['rest_detail']['sun'] ?> / 平日の祝日:<?= $stats['rest_detail']['weekday_hol'] ?></div>
    </div>
    <div class="card">
      <div class="t">指定曜日の出現数（土日祝含む）</div>
      <div class="v"><?= $stats['wd_occ_selected'] ?><span class="u"> 日</span></div>
      <div class="d"><?php
        if ($wdSet === []) {
            echo '曜日未指定';
        } else {
            $parts = [];
            foreach (array_keys($wdSet) as $w) {
                $parts[] = WEEKDAY_LABELS[$w] . ':' . $stats['wd_occ'][$w]['total'];
            }
            echo h(implode(' / ', $parts));
        }
      ?></div>
    </div>
    <div class="card accent">
      <div class="t">差分（休み数−指定曜日−振替休日）</div>
      <div class="v"><?= signedInt($stats['diff']) ?><span class="u"> 日</span></div>
      <div class="d">計算式: <?= $stats['rest_total'] ?> − <?= $stats['wd_occ_selected'] ?>
        <?php if ($stats['attend_comp'] > 0): ?>
          − <?= $stats['attend_comp'] ?>（振替休日）
        <?php endif; ?>
        <?php if (!empty($stats['overlap'])): ?>
          − <?= $stats['overlap'] ?>（指定曜日の祝日・会社休業）
        <?php endif; ?>
        <?= $wdSet === [] ? '（曜日未指定）' : '' ?><br>振替休日がある場合のみ差分から減算</div>
    </div>
    <div class="card warn">
      <div class="t">出勤集計（出勤+振替休日）</div>
      <div class="v"><?= $stats['attend_total'] ?><span class="u"> 日</span></div>
      <div class="d">出勤:<?= $stats['attend_plain'] ?> / 振替休日:<?= $stats['attend_comp'] ?> / 有給(別建て):<?= $stats['paid_leave'] ?><br>
        平日:<?= $stats['attend_by']['week'] ?> / 土:<?= $stats['attend_by']['sat'] ?> / 日:<?= $stats['attend_by']['sun'] ?> / 祝:<?= $stats['attend_by']['hol'] ?>
        <?php if ($stats['attend_comp'] > 0): ?><br><b>振替休日 <?= $stats['attend_comp'] ?>日分は差分から減算済み</b><?php endif; ?></div>
    </div>
  </div>

  <?php if ($wdSet !== []): ?>
  <table class="wdtbl">
    <thead>
      <tr><th>指定曜日</th><th>出現数<br>（土日祝含む）</th><th>うち平日<br>（祝日でない）</th><th>うち土日祝</th></tr>
    </thead>
    <tbody>
      <?php foreach (array_keys($wdSet) as $w): ?>
      <tr>
        <td><?= h(WEEKDAY_LABELS[$w]) ?></td>
        <td><?= $stats['wd_occ'][$w]['total'] ?></td>
        <td><?= $stats['wd_occ'][$w]['weekday'] ?></td>
        <td><?= $stats['wd_occ'][$w]['rest'] ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr>
        <td>合計</td>
        <td><?= $stats['wd_occ_selected'] ?></td>
        <td><?= $wdSumWeekday ?></td>
        <td><?= $wdSumRest ?></td>
      </tr>
      <tr>
        <td colspan="3">休み数（<?= $stats['rest_total'] ?>）− 指定曜日合計（<?= $stats['wd_occ_selected'] ?>）
          <?php if ($stats['attend_comp'] > 0): ?>− 振替休日（<?= $stats['attend_comp'] ?>）<?php endif; ?> = 差分</td>
        <td><?= signedInt($stats['diff']) ?> 日</td>
      </tr>
    </tfoot>
  </table>
  <?php endif; ?>

  <!-- ===== カレンダー ===== -->
  <div class="months">
    <?php
    echo renderMonth($dispStart, $periodStart, $periodEnd, $records, $holidayMap, $ym, $wdSet, $overrideState, $todayStr, $companySet, $chRaw, $workExceptionSet, $wkRaw, $jetSet, $jhRaw),
         renderMonth($monthStart, $periodStart, $periodEnd, $records, $holidayMap, $ym, $wdSet, $overrideState, $todayStr, $companySet, $chRaw, $workExceptionSet, $wkRaw, $jetSet, $jhRaw);
    ?>
  </div>

  <div class="legend">
    <span><span class="sw" style="background:var(--st1bg);border:1px solid var(--st1)"></span>出勤</span>
    <span><span class="sw" style="background:var(--st2bg);border:1px solid var(--st2)"></span>振替休日</span>
    <span><span class="sw" style="background:var(--st3bg);border:1px solid var(--st3)"></span>有給</span>
    <span><span class="sw" style="background:#fff;border:1px solid var(--line)"></span>休（初期状態）</span>
    <span><span class="sw" style="background:repeating-linear-gradient(45deg,#f8fafc,#f8fafc 3px,#eef1f6 3px,#eef1f6 6px);border:1px solid var(--line)"></span>計算対象外</span>
    <span><span class="chip hol">祝日名</span>日本の祝日</span>
    <span><span class="chip comp">会社休業日</span>会社休業日</span>
    <span><span class="chip jet">ジェット休業日</span>萬栄ジェット休業日</span>
    <span><span class="chip exc">例外出勤</span>例外出勤日（土日だが所定労働日に算入）</span>
    <span><span class="chip now">本日</span>今日</span>
  </div>
  <div class="flow">クリック循環: <b>休（初期状態）→ 出勤（初期状態2）→ 振替休日 → 有給 → 休</b>（期間内の日のみクリック可。初期表示は「指定曜日=休 / その他=出勤」。日クリック・年月・曜日変更・前月／次月はページ全体を再読み込みせず、その場で切り替わります）</div>
  <p class="hint">
    差分は「<b>休み数（土日祝） − 指定曜日の出現数（土日祝含む）</b>」で計算します。
    出勤集計のうち<b>振替休日を指定した場合のみ</b>、その日数分を差分から減算します（出勤分は減算しません）。
    出勤として計上されるのは「出勤」と「振替休日」で、有給は別建て表示です。
    祝日は Nager.Date API（JP）で取得し cache/ に年単位キャッシュしています。API不通時は内蔵の概算祝日表にフォールバックします。
    ツールバーの設定（通常は折りたたみ）で「会社休業日」に日付（または「開始〜終了」の範囲）を入れると、その日も祝日と同様に休み数へ算入し、所定労働日数からも差し引きます（緑のチップで表示）。
    逆に「例外出勤日」に土日の日付を入れると、その日は休み数から外れて所定労働日に算入され、初期状態も「出勤」になります（オレンジのチップで表示。祝日・会社休業日と重なる日には効きません）。
    「カレンダーから選ぶ」ボタンでポップアップからクリック選択もできます（タブで休業日／例外出勤日を切り替え）。
  </p>

  <!-- ===== 会社休業日ピッカー（ポップアップ） ===== -->
  <div class="modal" id="ch-modal" hidden data-holidays='<?= h(json_encode($holidayMap, JSON_UNESCAPED_UNICODE)) ?>'>
    <div class="modal-backdrop" data-ch-close></div>
    <div class="modal-panel">
      <div class="modal-head">
        <b>会社休業日・ジェット休業日・例外出勤日を選ぶ</b>
        <span class="modal-nav">
          <button type="button" id="ch-prev">« 前の月</button>
          <button type="button" id="ch-next">次の月 »</button>
        </span>
      </div>
      <div class="modal-tabs">
        <button type="button" id="ch-tab-ch" class="active">会社休業日</button>
        <button type="button" id="ch-tab-jh">ジェット休業日</button>
        <button type="button" id="ch-tab-wk">例外出勤日（土日）</button>
      </div>
      <div class="modal-presets" id="ch-presets">
        <button type="button" id="ch-add-nenmatsu">年末年始（12/29〜1/3）を追加</button>
        <button type="button" id="ch-add-obon">お盆（8/13〜8/15）を追加</button>
        <button type="button" id="ch-clear">全て解除</button>
      </div>
      <div class="modal-months" id="ch-months"></div>
      <div class="modal-foot">
        <span id="ch-count"></span>
        <span class="modal-btns">
          <button type="button" id="ch-cancel">キャンセル</button>
          <button type="button" id="ch-apply" class="primary">決定</button>
        </span>
      </div>
      <p class="hint">日をクリックするとON/OFFが切り替わります。会社休業日・ジェット休業日タブでは祝日名が出ている日も選べますが、元々休み数に算入されるため二重にはなりません。例外出勤日タブでは、土日で祝日・休業日でない日だけが選べます（平日と祝日はグレー表示で選択不可）。同じ日を複数には指定できません（後から選んだ側が優先されます）。</p>
    </div>
  </div>
</div>
<script>
(function () {
  "use strict";

  // ボタン・リンク・フォームを、ページ全体を再読み込みせず本体（.wrap）だけ差し替えて切り替える。
  // 状態はすべてURLパラメータ（ym / wd / st）にあるため、差し替え後もURLと内容は一致する。
  // 失敗した場合は通常の画面遷移にフォールバックする。
  var loading = false;

  function swapWrap(htmlText) {
    var doc = new DOMParser().parseFromString(htmlText, "text/html");
    var next = doc.querySelector(".wrap");
    var cur = document.querySelector(".wrap");
    if (!next || !cur) return false;
    var y = window.scrollY || window.pageYOffset || 0;
    cur.innerHTML = next.innerHTML;
    if (doc.title) document.title = doc.title;
    window.scrollTo(0, y);
    return true;
  }

  function loadInPlace(url, push) {
    if (loading) return Promise.resolve(false);
    loading = true;
    document.body.classList.add("is-loading");
    return fetch(url, { credentials: "same-origin" })
      .then(function (res) {
        if (!res.ok) throw new Error("HTTP " + res.status);
        return res.text().then(function (text) {
          return { text: text, finalUrl: res.url || url };
        });
      })
      .then(function (r) {
        if (!swapWrap(r.text)) throw new Error("swap failed");
        if (push) {
          try { history.pushState(null, "", r.finalUrl); } catch (e) { /* そのまま続行 */ }
        }
        return true;
      })
      .catch(function () { return false; })
      .then(function (ok) {
        loading = false;
        document.body.classList.remove("is-loading");
        return ok;
      });
  }

  function formUrl(form) {
    var qs = new URLSearchParams(new FormData(form)).toString();
    var base = form.getAttribute("action") || window.location.pathname;
    return base + (qs ? "?" + qs : "");
  }

  // 年月ピッカー・休日指定曜日の変更（従来は変更のたびにフォーム送信していた）
  document.addEventListener("change", function (ev) {
    var form = document.getElementById("mainform");
    if (!form || !ev.target || !form.contains(ev.target)) return;
    if (ev.target.name !== "ym" && ev.target.name !== "wd[]" && ev.target.name !== "ch" && ev.target.name !== "wk") return;
    var url = formUrl(form);
    loadInPlace(url, true).then(function (ok) {
      if (!ok) window.location.href = url;
    });
  });

  // フォーム送信（Enter等）もその場で切り替える
  document.addEventListener("submit", function (ev) {
    if (!ev.target || ev.target.id !== "mainform") return;
    ev.preventDefault();
    var url = formUrl(ev.target);
    loadInPlace(url, true).then(function (ok) {
      if (!ok) window.location.href = url;
    });
  });

  // 日セルのクリック（状態の循環）と 前月／今日／次月 リンク
  document.addEventListener("click", function (ev) {
    if (!ev.target || !ev.target.closest) return;
    var a = ev.target.closest("a.mark, .nav a");
    if (!a) return;
    if (ev.button !== 0 || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey) return;
    ev.preventDefault();
    var url = a.href;
    loadInPlace(url, true).then(function (ok) {
      if (!ok) window.location.href = url;
    });
  });

  // ブラウザの戻る／進むでもその場で切り替える
  window.addEventListener("popstate", function () {
    loadInPlace(window.location.href, false).then(function (ok) {
      if (!ok) window.location.reload();
    });
  });

  /* ===== 会社休業日ピッカー =====
     選択状態はポップアップ内のJSだけで持ち、「決定」で ch 入力欄へ
     書き戻して change を発火させる（サーバー側の処理は従来どおり）。 */
  var chSel = null;   // 会社休業日の選択集合
  var jhSel = null;   // ジェット休業日の選択集合
  var wkSel = null;   // 例外出勤日の選択集合
  var chMode = "ch";  // 編集中のタブ（"ch" | "jh" | "wk"）
  var chCursor = null;

  function chPad(n) { return (n < 10 ? "0" : "") + n; }
  function chFmt(y, m, d) { return y + "-" + chPad(m + 1) + "-" + chPad(d); }
  function chEsc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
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
  function chActiveSet() { return chMode === "wk" ? wkSel : (chMode === "jh" ? jhSel : chSel); }
  function chBlocked(ds, dow, hol) {
    // 例外出勤日にできるのは「土日 かつ 祝日・会社休業日でない日」だけ
    if (chMode !== "wk") return false;
    var weekend = (dow === 0 || dow === 6);
    return !weekend || !!hol[ds];
  }
  function chRender() {
    var box = document.getElementById("ch-months");
    if (!box || !chCursor || !chSel || !jhSel || !wkSel) return;
    var hol = {};
    var modal = document.getElementById("ch-modal");
    try { hol = JSON.parse(modal.getAttribute("data-holidays") || "{}"); } catch (e) { hol = {}; }
    var tabCh = document.getElementById("ch-tab-ch");
    var tabJh = document.getElementById("ch-tab-jh");
    var tabWk = document.getElementById("ch-tab-wk");
    if (tabCh) tabCh.className = chMode === "ch" ? "active" : "";
    if (tabJh) tabJh.className = chMode === "jh" ? "active" : "";
    if (tabWk) tabWk.className = chMode === "wk" ? "active" : "";
    var presets = document.getElementById("ch-presets");
    if (presets) presets.style.display = chMode === "ch" ? "" : "none";
    var sel = chActiveSet();
    var html = "";
    for (var k = 0; k < 3; k++) {
      var base = new Date(chCursor.getFullYear(), chCursor.getMonth() + k, 1);
      var y = base.getFullYear(), mo = base.getMonth();
      var firstDow = new Date(y, mo, 1).getDay();
      var lastDay = new Date(y, mo + 1, 0).getDate();
      html += '<div><div class="mtitle2">' + y + "年" + (mo + 1) + '月</div><table class="mini"><tr><th class="sun">日</th><th>月</th><th>火</th><th>水</th><th>木</th><th>金</th><th class="sat">土</th></tr><tr>';
      var col = 0, i, d;
      for (i = 0; i < firstDow; i++) { html += "<td></td>"; col++; }
      for (d = 1; d <= lastDay; d++) {
        var ds = chFmt(y, mo, d);
        var dow = new Date(y, mo, d).getDay();
        var cls = [];
        if (sel[ds]) cls.push(chMode === "wk" ? "selwk" : (chMode === "jh" ? "seljh" : "sel"));
        if (chBlocked(ds, dow, hol)) cls.push("ng");
        if (dow === 0) cls.push("sun");
        if (dow === 6) cls.push("sat");
        var hideName = chMode === "ch" ? "会社休業日" : (chMode === "jh" ? "ジェット休業日" : null);
        var name = (hol[ds] && hol[ds] !== hideName) ? '<div class="hn">' + chEsc(hol[ds]) + "</div>" : "";
        html += '<td class="' + cls.join(" ") + '" data-chday="' + ds + '"><div>' + d + "</div>" + name + "</td>";
        col++;
        if (col === 7 && d < lastDay) { html += "</tr><tr>"; col = 0; }
      }
      while (col > 0 && col < 7) { html += "<td></td>"; col++; }
      html += "</tr></table></div>";
    }
    box.innerHTML = html;
    var modeLabel = chMode === "wk" ? "例外出勤日 " : (chMode === "jh" ? "ジェット休業日 " : "会社休業日 ");
    document.getElementById("ch-count").textContent =
      "選択中: " + modeLabel + Object.keys(sel).length + "日";
  }
  function chOpenPicker() {
    var modal = document.getElementById("ch-modal");
    if (!modal) return;
    try {
      var input = document.querySelector('input[name="ch"]');
      var jhInput0 = document.querySelector('input[name="jh"]');
      var wkInput = document.querySelector('input[name="wk"]');
      chSel = chParse(input ? input.value : "");
      jhSel = chParse(jhInput0 ? jhInput0.value : "");
      wkSel = chParse(wkInput ? wkInput.value : "");
      chMode = "ch";
      var ymInput = document.querySelector('input[name="ym"]');
      var ym = (ymInput && /^\d{4}-\d{2}$/.test(ymInput.value)) ? ymInput.value : null;
      var now = new Date();
      chCursor = ym
        ? new Date(+ym.slice(0, 4), +ym.slice(5, 7) - 2, 1)
        : new Date(now.getFullYear(), now.getMonth() - 1, 1);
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
    if (!chSel || !jhSel || !wkSel) return;
    if (t.closest("#ch-tab-ch")) { chMode = "ch"; chRender(); return; }
    if (t.closest("#ch-tab-jh")) { chMode = "jh"; chRender(); return; }
    if (t.closest("#ch-tab-wk")) { chMode = "wk"; chRender(); return; }
    if (t.closest("#ch-prev")) { chCursor = new Date(chCursor.getFullYear(), chCursor.getMonth() - 1, 1); chRender(); return; }
    if (t.closest("#ch-next")) { chCursor = new Date(chCursor.getFullYear(), chCursor.getMonth() + 1, 1); chRender(); return; }
    if (t.closest("#ch-clear")) {
      if (chMode === "wk") { wkSel = {}; } else if (chMode === "jh") { jhSel = {}; } else { chSel = {}; }
      chRender(); return;
    }
    if (t.closest("#ch-add-nenmatsu")) {
      if (chMode !== "ch") return;
      var y = chCursor.getFullYear();
      ["12-29", "12-30", "12-31"].forEach(function (md) { chSel[y + "-" + md] = true; delete wkSel[y + "-" + md]; delete jhSel[y + "-" + md]; });
      ["01-01", "01-02", "01-03"].forEach(function (md) { chSel[(y + 1) + "-" + md] = true; delete wkSel[(y + 1) + "-" + md]; delete jhSel[(y + 1) + "-" + md]; });
      chRender(); return;
    }
    if (t.closest("#ch-add-obon")) {
      if (chMode !== "ch") return;
      var y2 = chCursor.getFullYear();
      ["08-13", "08-14", "08-15"].forEach(function (md) { chSel[y2 + "-" + md] = true; delete wkSel[y2 + "-" + md]; delete jhSel[y2 + "-" + md]; });
      chRender(); return;
    }
    if (t.closest("#ch-apply")) {
      var input = document.querySelector('input[name="ch"]');
      var jhInput = document.querySelector('input[name="jh"]');
      var wkInput = document.querySelector('input[name="wk"]');
      if (jhInput) jhInput.value = chSerialize(jhSel);
      if (wkInput) wkInput.value = chSerialize(wkSel);
      if (input) {
        input.value = chSerialize(chSel);
        input.dispatchEvent(new Event("change", { bubbles: true }));
      }
      chClosePicker(); return;
    }
    var cell = t.closest("[data-chday]");
    if (cell) {
      var ds = cell.getAttribute("data-chday");
      var hol = {};
      var modal = document.getElementById("ch-modal");
      try { hol = JSON.parse(modal.getAttribute("data-holidays") || "{}"); } catch (e) { hol = {}; }
      var dow = new Date(+ds.slice(0, 4), +ds.slice(5, 7) - 1, +ds.slice(8, 10)).getDay();
      if (chBlocked(ds, dow, hol)) return;
      var sel = chActiveSet();
      if (sel[ds]) { delete sel[ds]; } else {
        sel[ds] = true;
        if (sel !== chSel) delete chSel[ds];
        if (sel !== jhSel) delete jhSel[ds];
        if (sel !== wkSel) delete wkSel[ds];
      }
      if (chMode === "wk") { wkSel = sel; } else if (chMode === "jh") { jhSel = sel; } else { chSel = sel; }
      chRender();
    }
  });
  var chOpenBtn = document.getElementById("ch-open");
  if (chOpenBtn) {
    chOpenBtn.addEventListener("click", function (ev) {
      ev.preventDefault();
      chOpenPicker();
    });
  }
  document.addEventListener("keydown", function (ev) {
    if (ev.key === "Escape") chClosePicker();
  });
})();
</script>
</body>
</html>