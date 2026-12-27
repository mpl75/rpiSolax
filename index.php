<?php
// rpiSolax – vizualizace FVE. Jediný vstupní bod (po vzoru rpiGallery).
// Řeší: přihlášení (session + CSRF + rate-limit + "zapamatuj si mě" cookie),
// JSON API nad CSV logy a vykreslení dashboardu.

declare(strict_types=1);
require_once __DIR__ . '/lib.php';   // tailRows, lastRow (sdílené s CLI skripty)

$secure = !empty($_SERVER['HTTPS']); // lokálně po HTTP funguje taky

// Bezpečnostní hlavičky (dashboard nesmí jít vložit do cizí stránky – clickjacking)
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');

// Vlastní session – rpiGallery běží na stejném hostu (gallery_sess); se
// sdíleným PHPSESSID by přihlášení do jedné aplikace platilo i v druhé.
// Cookie jen pro HTTP (ne JS), Secure při HTTPS, strict mode proti podvržené session.
session_name('solax_sess');
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_secure', $secure ? '1' : '0');
session_start();

// ---------- Konfigurace ----------
$config = json_decode(@file_get_contents(__DIR__ . '/config.json'), true);
if (!is_array($config)) {
    $config = ['users' => []];
}
// Kde leží CSV logy (zapisuje je solax.sh). Lze přepsat v config.json.
$LOG_DIR = $config['logDir'] ?? '/var/www/html/rpiSolax/logs';

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

// Pořadí sloupců v CSV (musí sedět se solax.sh a solax-aggregate.sh).
// Definováno nahoře, protože top-level `const` se v PHP nehoistuje.
const FIELDS = [
    'timestamp', 'pv1Power', 'pv2Power', 'totalPower', 'totalProduction',
    'totalProductionInclBatt', 'feedInPower', 'totalGridIn', 'totalGridOut',
    'load', 'batteryPower', 'totalChargedIn', 'totalChargedOut', 'batterySoC',
    'batteryCap', 'batteryTemp', 'inverterTemp', 'inverterPower', 'totalConsumption',
    'selfSufficiencyRate', 'inverterMode', 'batteryMode',
];

// Denní čítače střídače (kWh od půlnoci) – sčítají se do souhrnů Týden/Měsíc/Rok.
const DAY_COUNTERS = [
    'totalProduction', 'totalProductionInclBatt', 'totalConsumption',
    'totalGridIn', 'totalGridOut', 'totalChargedIn', 'totalChargedOut',
];

// Sloupce CSV wallboxu (logs/evse/raw/) – musí sedět s EVSE_HEADER v evse.php.
const EVSE_FIELDS = [
    'timestamp', 'power', 'powerL1', 'powerL2', 'powerL3', 'currentL1', 'currentL2',
    'currentL3', 'voltageL1', 'voltageL2', 'voltageL3', 'state', 'sessionEnergy',
    'sessionStart', 'sessionDuration', 'totalEnergy', 'temp', 'maxCurrent',
];

// Sloupce CSV bojleru (logs/boiler/raw/) – musí sedět s BOILER_HEADER v boiler.php.
const BOILER_FIELDS = [
    'timestamp', 'power', 'current', 'voltage', 'switch', 'addEle', 'totalEnergy',
];

// Zařízení s vlastním logem v logs/<klíč>/: oba mají příkon [W] ve 2. sloupci
// a rostoucí čítač totalEnergy [kWh], ze kterého se počítá spotřeba za den.
const DEVICE_FIELDS = ['evse' => EVSE_FIELDS, 'boiler' => BOILER_FIELDS];

// ---------- Auth tokeny (HMAC, podepsaná "zapamatuj si mě" cookie) ----------
const TOKEN_TTL = 90 * 86400; // platnost tokenu (90 dní)

// Vyhrazený náhodný klíč z config.json; fallback na hash prvního uživatele
// (kompatibilita, aby chybějící authSecret nikoho nevyhodil).
function authSecret(array $config): string {
    $s = $config['authSecret'] ?? '';
    return $s !== '' ? $s : ($config['users'][0]['password'] ?? 'x');
}
function makeAuthToken(string $user, array $config): string {
    $exp     = time() + TOKEN_TTL;
    $payload = $user . '|' . $exp;
    $sig     = hash_hmac('sha256', $payload, authSecret($config));
    return base64_encode($payload . '|' . $sig);
}
// Vrátí ['user','admin'] jen pro platný, neexpirovaný token EXISTUJÍCÍHO uživatele.
// Práva (admin) se čtou z aktuálního configu, ne z tokenu.
function verifyAuthToken(string $token, array $config): ?array {
    $decoded = base64_decode($token, true);
    if (!$decoded) return null;
    $parts = explode('|', $decoded);
    if (count($parts) !== 3) return null;
    [$user, $exp, $sig] = $parts;
    $expected = hash_hmac('sha256', $user . '|' . $exp, authSecret($config));
    if (!hash_equals($expected, $sig)) return null;   // špatný podpis
    if ((int)$exp < time()) return null;              // expirovaný token
    foreach ($config['users'] as $u) {                // uživatel musí stále existovat
        if (($u['user'] ?? null) === $user) {
            return ['user' => $user, 'admin' => !empty($u['admin'])];
        }
    }
    return null;
}

// ---------- Odhlášení ----------
if (isset($_GET['logout'])) {
    session_destroy();
    setcookie('solax_auth', '', ['expires' => time() - 3600, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    header('Location: /solax');
    exit;
}

// ---------- Přihlášení ----------
$loginError = false;
if (isset($_POST['login_user'], $_POST['login_pass'])) {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $loginError = true;
    } else {
        $ipHash   = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '');
        $failFile = sys_get_temp_dir() . '/solax_login_fails_' . $ipHash . '.json';
        $fails    = is_file($failFile) ? (json_decode(file_get_contents($failFile), true) ?: []) : [];
        $fails    = array_filter($fails, fn($t) => $t > time() - 900);
        if (count($fails) >= 5) {
            http_response_code(429);
            echo 'Příliš mnoho pokusů. Zkuste to za 15 minut.';
            exit;
        }
        $user = null;
        foreach ($config['users'] as $u) {
            if ($_POST['login_user'] === $u['user'] && password_verify($_POST['login_pass'], $u['password'])) {
                $user = $u;
                break;
            }
        }
        if ($user) {
            session_regenerate_id(true);
            $_SESSION['csrf']          = bin2hex(random_bytes(32));
            $_SESSION['authenticated'] = true;
            $_SESSION['user']          = $user['user'];
            $_SESSION['admin'] = !empty($user['admin']);
            $token = makeAuthToken($user['user'], $config);
            setcookie('solax_auth', $token, ['expires' => time() + TOKEN_TTL, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
            header('Location: /solax');
            exit;
        }
        $fails[] = time();
        file_put_contents($failFile, json_encode($fails));
        $loginError = true;
    }
}

// ---------- Obnova přihlášení z cookie ----------
if (empty($_SESSION['authenticated']) && isset($_COOKIE['solax_auth'])) {
    $authData = verifyAuthToken($_COOKIE['solax_auth'], $config);
    if ($authData) {
        $_SESSION['authenticated'] = true;
        $_SESSION['user']          = $authData['user'];
        $_SESSION['admin']         = $authData['admin'];
    }
}

// ---------- Router statických assetů (VEŘEJNÉ – manifest, ikony, css/js;
//            musí být PŘED bránou, aby šly načíst i pro PWA / přihlašovací stránku) ----------
if (isset($_GET['asset'])) {
    serveAsset($_GET['asset']);
    exit;
}

// ---------- Tlačítko „Nabíjet teď" z notifikace wallboxu (VEŘEJNÉ – telefon
//            nemá session; oprávnění nese podepsaný token, viz evseActionToken) ----------
if (isset($_GET['evse'])) {
    handleEvseAction((string)$_GET['evse'], $config, $LOG_DIR);
    exit;
}

// ---------- Brána: bez přihlášení dál nepustíme ----------
if (empty($_SESSION['authenticated'])) {
    showLoginForm($loginError);
    exit;
}

// =====================================================================
//  Od tohoto místa je uživatel přihlášený
// =====================================================================

// ---------- JSON API ----------
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(handleApi($_GET, $LOG_DIR), JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------- Jinak: dashboard ----------
renderDashboard();
exit;


// =====================================================================
//  Funkce
// =====================================================================

/** Načte řádky jednoho dne. Preferuje agregát (10min), pak syrový (5s), pak .gz. */
function dayRows(string $logDir, string $date): array {
    foreach (["$logDir/agg/$date.csv", "$logDir/raw/$date.csv"] as $f) {
        if (is_file($f)) return readCsv($f);
    }
    $gz = "$logDir/raw/$date.csv.gz";
    if (is_file($gz)) return readCsv($gz, true);
    return [];
}

/** První datový řádek CSV (za hlavičkou), null když není. */
function firstRow(string $file): ?array {
    $fh = @fopen($file, 'rb');
    if (!$fh) return null;
    fgets($fh);                      // hlavička
    $line = fgets($fh);
    fclose($fh);
    return ($line !== false && (int)$line > 0) ? explode(',', trim($line)) : null;
}

/** Řádek CSV -> asociativní pole čísel + stáří vzorku v sekundách. */
function rowToObj(array $fields, array $row): array {
    $obj = [];
    foreach ($fields as $i => $name) {
        $obj[$name] = isset($row[$i]) ? $row[$i] + 0 : null;
    }
    $obj['age'] = time() - (int)$obj['timestamp'];
    return $obj;
}

/** Poslední vzorek zařízení (wallbox/bojler) + kolik kWh spotřebovalo dnes.
 *  null, když zařízení nic nezalogovalo. */
function deviceCurrent(string $logDir, string $dev): ?array {
    $today = date('Y-m-d');
    foreach ([$today, date('Y-m-d', time() - 86400)] as $d) {
        $file = "$logDir/$dev/raw/$d.csv";
        $last = lastRow($file);
        if ($last === null) continue;
        $obj = rowToObj(DEVICE_FIELDS[$dev], $last);
        $obj['todayEnergy'] = $d === $today ? (deviceDayEnergy($logDir, $dev, $d) ?? 0.0) : 0.0;
        return $obj;
    }
    return null;
}

/** Osvětlení kurníku (coop.php): poslední stav žárovky + plán kvůli „další změna v…".
 *  null, když modul není nastavený. */
function coopCurrent(string $logDir): ?array {
    $cfg = $GLOBALS['config']['coop'] ?? null;
    if (!is_array($cfg) || ($cfg['ip'] ?? '') === '') return null;
    $st = json_decode((string)@file_get_contents("$logDir/coop/state.json"), true);
    $st = is_array($st) ? $st : [];
    return [
        'age'      => isset($st['ts']) ? time() - (int)$st['ts'] : null,   // stáří záznamu služby
        'online'   => !empty($st['online']),
        'lastSeen' => (int)($st['lastSeen'] ?? 0),
        'switch'   => !empty($st['switch']),
        'bright'   => (int)($st['bright'] ?? 0),
        'mode'     => (string)($st['mode'] ?? ''),
        'plan'     => coopScheduleAt(is_array($cfg['schedule'] ?? null) ? $cfg['schedule'] : [], time()),
    ];
}

/** CSV zařízení pro den: 10min agregát, když už existuje, jinak syrový log. */
function deviceDayFile(string $logDir, string $dev, string $date): string {
    $agg = "$logDir/$dev/agg/$date.csv";
    return is_file($agg) ? $agg : "$logDir/$dev/raw/$date.csv";
}

/** Kolik kWh zařízení spotřebovalo za den: rozdíl čítače totalEnergy mezi
 *  posledním vzorkem dne a posledním vzorkem předchozího dne (přesná hranice
 *  půlnoci i u agregátu, jehož první řádek je až konec prvního 10min okna).
 *  Bez předchozího dne se vezme první vzorek dne. null, když den nemá data. */
function deviceDayEnergy(string $logDir, string $dev, string $date): ?float {
    $last = lastRow(deviceDayFile($logDir, $dev, $date));
    if ($last === null) return null;
    $base = lastRow(deviceDayFile($logDir, $dev, date('Y-m-d', strtotime($date . ' -1 day'))))
        ?? firstRow(deviceDayFile($logDir, $dev, $date));
    $i = array_search('totalEnergy', DEVICE_FIELDS[$dev], true);
    if ($base === null || !isset($base[$i], $last[$i])) return null;
    return round(max(0, $last[$i] - $base[$i]), 2);
}

/** Příkon zařízení přiřazený k časům vzorků střídače (sdílená osa grafu).
 *  Ke každému času vezme nejbližší předchozí vzorek zařízení, nejvýš 30 s
 *  vzdálený; jinak null (mezera v křivce). null, když zařízení nic nemá. */
function devicePowerSeries(string $logDir, string $dev, array $ts, int $from, int $to, bool $tail): ?array {
    $ev = [];
    for ($d = strtotime(date('Y-m-d', $from)); $d <= $to; $d += 86400) {
        // Živě čte syrový log od konce; historie preferuje 10min agregát
        $f = $tail ? "$logDir/$dev/raw/" . date('Y-m-d', $d) . '.csv' : deviceDayFile($logDir, $dev, date('Y-m-d', $d));
        if (!is_file($f)) continue;
        foreach ($tail ? tailRows($f, $from - 30) : readCsv($f) as $r) {
            if (isset($r[1])) $ev[] = [(int)$r[0], (int)$r[1]];
        }
    }
    if (!$ev) return null;
    $out = [];
    $j = 0;
    $n = count($ev);
    foreach ($ts as $t) {
        while ($j + 1 < $n && $ev[$j + 1][0] <= $t) $j++;
        $out[] = abs($t - $ev[$j][0]) <= 30 ? $ev[$j][1] : null;
    }
    return $out;
}

function readCsv(string $file, bool $gz = false): array {
    $rows = [];
    $fh   = $gz ? gzopen($file, 'rb') : fopen($file, 'rb');
    if (!$fh) return $rows;
    $first = true;
    while (($line = $gz ? gzgets($fh) : fgets($fh)) !== false) {
        if ($first) { $first = false; continue; } // přeskoč hlavičku
        $line = trim($line);
        if ($line === '') continue;
        $rows[] = explode(',', $line);
    }
    $gz ? gzclose($fh) : fclose($fh);
    return $rows;
}

// Validace kotev období (striktní formát = zároveň ochrana path-traversal,
// protože z hodnot se skládají cesty k souborům). Vrací null, když parametr
// chybí nebo je vadný – volající pak použije klouzavé okno posledních 7/30 dní.
function weekParam(array $q): ?string {
    if (isset($q['start']) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $q['start'], $m)
        && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return $q['start'];
    }
    return null;
}
function monthParam(array $q): ?string {
    return (isset($q['month']) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $q['month']))
        ? $q['month'] : null;
}

function handleApi(array $q, string $logDir): array {
    $api = $q['api'];

    if ($api === 'current') {
        // poslední vzorek z dnešního (popř. včerejšího) syrového logu;
        // čte se jen konec souboru, ne celý den
        $sample = null;
        foreach ([date('Y-m-d'), date('Y-m-d', time() - 86400)] as $d) {
            $last = lastRow("$logDir/raw/$d.csv");
            if ($last !== null) {
                $sample = rowToObj(FIELDS, $last);
                break;
            }
        }
        $boiler = deviceCurrent($logDir, 'boiler');
        // plán HDO bojleru (spíná ho boiler.php) – kvůli „zapne/vypne v…" v dlaždici
        $sched = $GLOBALS['config']['boiler']['schedule'] ?? null;
        if ($boiler !== null && is_array($sched)) $boiler['plan'] = boilerScheduleAt($sched, time());
        // ohřev z přebytku slunce – stav drží logger (zapisuje jen při změně)
        if ($boiler !== null) {
            $st = json_decode((string)@file_get_contents("$logDir/boiler/state.json"), true);
            $boiler['solar'] = !empty($st['solar']);
        }
        // řízení wallboxu podle HDO (evse.php) – povolení z notifikace drží v control.json
        $evse = deviceCurrent($logDir, 'evse');
        if ($evse !== null) {
            $ctl = json_decode((string)@file_get_contents("$logDir/evse/control.json"), true);
            $evse['control'] = [
                'enabled'       => !empty($GLOBALS['config']['evse']['control']['enabled']),
                'overrideUntil' => (int)($ctl['overrideUntil'] ?? 0),
            ];
        }
        // tarif HDO (nízký/vysoký) celý den – kvůli odznaku v kartě Distribuční síť a řízení auta
        $tariff = is_array($sched) ? lowTariffAt($sched, time()) : null;
        return ['ok' => true, 'sample' => $sample, 'evse' => $evse,
                'boiler' => $boiler, 'tariff' => $tariff, 'coop' => coopCurrent($logDir)];
    }

    if ($api === 'series') {
        $range = $q['range'] ?? 'day';
        $now   = time();

        // Volitelné konkrétní datum pro režim "day" (navigace po dnech).
        // Striktní validace formátu + checkdate = zároveň ochrana proti
        // path-traversal, protože dayRows() skládá cestu z $date.
        $date = null;
        if (isset($q['date']) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $q['date'], $m)
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            $date = $q['date'];
        }

        if ($range === 'day' && $date !== null) {
            $from = strtotime($date . ' 00:00:00');
            $to   = min($now, $from + 86400 - 1);   // budoucí dny se ořežou na teď
        } elseif ($range === 'week') {
            // kalendářní týden od pondělí (?start=YYYY-MM-DD); bez kotvy posledních 7 dní
            $start = weekParam($q);
            $from  = $start !== null ? strtotime($start . ' 00:00:00') : $now - 7 * 86400;
            $to    = $start !== null ? min($now, strtotime($start . ' +7 days') - 1) : $now;
        } elseif ($range === 'month') {
            // kalendářní měsíc (?month=YYYY-MM); bez kotvy posledních 30 dní
            $month = monthParam($q);
            $from  = $month !== null ? strtotime($month . '-01 00:00:00') : $now - 30 * 86400;
            $to    = $month !== null ? min($now, strtotime($month . '-01 +1 month') - 1) : $now;
        } else {
            $from = $range === 'live' ? $now - 1800 : strtotime('today');
            $to   = $now;
        }

        // Týden/Měsíc: dnešek a včerejšek jsou ještě v 5s syrových logách,
        // takže je prořeď na 10min krok jako agregáty (jinak by odpověď
        // za 30 dní měla desítky tisíc řádků).
        $step = ($range === 'week' || $range === 'month') ? 600 : 0;
        $lastTs = null;

        // posbírej dny v rozsahu
        $cols = array_fill(0, count(FIELDS), []);
        $startDay = strtotime(date('Y-m-d', $from));
        for ($d = $startDay; $d <= $to; $d += 86400) {
            $dd = date('Y-m-d', $d);
            // Živě (30min okno, dotazované v smyčce): syrový soubor čti od konce,
            // ať se kvůli pár stovkám řádků neparsuje celý den za každého klienta.
            $rawF = "$logDir/raw/$dd.csv";
            $rows = ($range === 'live' && is_file($rawF)) ? tailRows($rawF, $from) : dayRows($logDir, $dd);
            foreach ($rows as $r) {
                $ts = (int)($r[0] ?? 0);
                if ($ts < $from || $ts > $to) continue;
                if ($step && $lastTs !== null && $ts - $lastTs < $step) continue;
                $lastTs = $ts;
                foreach (array_keys(FIELDS) as $i) {
                    $cols[$i][] = isset($r[$i]) ? $r[$i] + 0 : null;
                }
            }
        }
        $out = ['ok' => true, 'fields' => FIELDS, 'data' => $cols, 'count' => count($cols[0])];
        // Wallbox a bojler: křivka příkonu jen pro Živě/Den (Týden/Měsíc výkonový
        // graf nemá), spotřeba za den pro denní bilanci
        foreach (array_keys(DEVICE_FIELDS) as $dev) {
            if (!$step) {
                $out[$dev . 'Power'] = devicePowerSeries($logDir, $dev, $cols[0], $from, $to, $range === 'live');
            }
            if ($range === 'day') {
                $out[$dev . 'Energy'] = deviceDayEnergy($logDir, $dev, date('Y-m-d', $from));
            }
        }
        // Úseky vysokého tarifu (pruhy ve výkonovém grafu Živě/Den) – podle dnešního
        // plánu HDO, i pro starší dny
        $sched = $GLOBALS['config']['boiler']['schedule'] ?? null;
        if (!$step && is_array($sched)) $out['highTariff'] = highTariffSpans($sched, $from, $to);
        return $out;
    }

    if ($api === 'daily') {
        // Denní souhrny pro sloupcový přehled: jedna hodnota na den za kalendářní
        // týden (?start=YYYY-MM-DD, pondělí) nebo měsíc (?month=YYYY-MM);
        // bez kotvy posledních 7/30 dní. Kumulativní čítače = poslední řádek dne.
        $range = $q['range'] ?? 'week';
        $fi    = array_flip(FIELDS);
        $today = date('Y-m-d');

        if ($range === 'month') {
            $month  = monthParam($q);
            $startD = $month !== null ? $month . '-01' : date('Y-m-d', strtotime('today -29 days'));
            $endD   = $month !== null ? date('Y-m-d', strtotime($startD . ' +1 month -1 day')) : $today;
        } else {
            $startD = weekParam($q) ?? date('Y-m-d', strtotime('today -6 days'));
            $endD   = date('Y-m-d', strtotime($startD . ' +6 days'));
        }
        if ($endD > $today) $endD = $today;   // budoucí dny období se ořežou

        // denní čítače střídače (kWh od půlnoci) – konečná hodnota dne; sloupce
        // kreslí výrobu a spotřebu, souhrnné dlaždice období sčítají všechny
        $counters = DAY_COUNTERS;
        $ts = [];
        $dev = array_fill_keys(array_keys(DEVICE_FIELDS), []);
        $days = array_fill_keys($counters, []);
        for ($dd = $startD; $dd <= $endD; $dd = date('Y-m-d', strtotime($dd . ' +1 day'))) {
            $last = dayLastRow($logDir, $dd);
            $ts[] = strtotime($dd);
            foreach ($counters as $c) {
                $days[$c][] = $last !== null && isset($last[$fi[$c]]) ? $last[$fi[$c]] + 0 : null;
            }
            foreach (array_keys($dev) as $k) {
                $dev[$k][] = deviceDayEnergy($logDir, $k, $dd);   // čte jen první a poslední řádek
            }
        }
        return ['ok' => true, 'ts' => $ts, 'production' => $days['totalProduction'],
                'consumption' => $days['totalConsumption'], 'days' => $days,
                'evse' => $dev['evse'], 'boiler' => $dev['boiler'], 'count' => count($ts)];
    }

    if ($api === 'monthly') {
        // Měsíční souhrny pro pohled Rok: kalendářní rok (?year=YYYY) nebo bez
        // kotvy posledních 12 měsíců včetně rozpracovaného. Součty denních čítačů
        // a energie do auta; ze dne se čte jen poslední řádek, takže je to rychlé
        // i za celý rok. Budoucí měsíce se vynechají.
        $year  = (isset($q['year']) && preg_match('/^\d{4}$/', $q['year'])) ? $q['year'] : null;
        $first = $year !== null ? "$year-01-01" : date('Y-m-01', strtotime(date('Y-m-01') . ' -11 months'));
        $today = date('Y-m-d');
        $fi    = array_flip(FIELDS);

        $ts = [];
        $dev = array_fill_keys(array_keys(DEVICE_FIELDS), []);
        $months = array_fill_keys(DAY_COUNTERS, []);
        for ($i = 0; $i < 12; $i++) {
            $start = date('Y-m-01', strtotime("$first +$i months"));
            if ($start > $today) break;
            $end = min($today, date('Y-m-t', strtotime($start)));
            $sum = array_fill_keys(DAY_COUNTERS, null);
            $devSum = array_fill_keys(array_keys(DEVICE_FIELDS), null);
            for ($dd = $start; $dd <= $end; $dd = date('Y-m-d', strtotime($dd . ' +1 day'))) {
                $last = dayLastRow($logDir, $dd);
                if ($last !== null) {
                    foreach (DAY_COUNTERS as $c) {
                        if (isset($last[$fi[$c]])) $sum[$c] = ($sum[$c] ?? 0) + $last[$fi[$c]];
                    }
                }
                foreach (array_keys($devSum) as $k) {
                    $e = deviceDayEnergy($logDir, $k, $dd);
                    if ($e !== null) $devSum[$k] = ($devSum[$k] ?? 0) + $e;
                }
            }
            $ts[] = strtotime($start);
            foreach (DAY_COUNTERS as $c) {
                $months[$c][] = $sum[$c] === null ? null : round($sum[$c], 2);
            }
            foreach ($devSum as $k => $v) {
                $dev[$k][] = $v === null ? null : round($v, 1);
            }
        }
        // stejný tvar jako 'daily' (sloupce + souhrnné dlaždice), jednotka = měsíc
        return ['ok' => true, 'unit' => 'month', 'ts' => $ts,
                'production' => $months['totalProduction'], 'consumption' => $months['totalConsumption'],
                'days' => $months, 'evse' => $dev['evse'], 'boiler' => $dev['boiler'], 'count' => count($ts)];
    }

    return ['ok' => false, 'error' => 'unknown api'];
}

/** Poslední řádek dne (konečné hodnoty denních čítačů) bez čtení celého souboru.
 *  Pořadí jako dayRows(): agregát, syrový log, zazipovaný syrový log. */
function dayLastRow(string $logDir, string $date): ?array {
    foreach (["$logDir/agg/$date.csv", "$logDir/raw/$date.csv"] as $f) {
        if (is_file($f)) return lastRow($f);
    }
    $gz = "$logDir/raw/$date.csv.gz";
    if (is_file($gz)) {
        $rows = readCsv($gz, true);
        return $rows ? end($rows) : null;
    }
    return null;
}

/** Úseky vysokého tarifu [[od, do], …] v intervalu $from–$to (oříznuté na něj). */
function highTariffSpans(array $sched, int $from, int $to): array {
    $out = [];
    for ($t = $from, $i = 0; $t < $to && $i < 100; $i++) {
        $p = lowTariffAt($sched, $t);
        if ($p === null) break;
        if (!$p['on']) $out[] = [$t, min($to, $p['next'])];
        $t = $p['next'];
    }
    return $out;
}

/** Povolení nabíjení z tlačítka v ntfy: ověří token a předá ho službě evse.php
 *  souborem logs/evse/control-request.json (ta ho do pár sekund provede a pošle
 *  potvrzení). Když kliknou dva lidé naráz, platí delší povolení. */
function handleEvseAction(string $token, array $config, string $logDir): void {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo "Jen POST\n";
        return;
    }
    $req = evseActionVerify((string)($config['authSecret'] ?? ''), $token, time());
    if ($req === null) {
        http_response_code(403);
        echo "Neplatné nebo prošlé tlačítko\n";
        return;
    }
    $file = "$logDir/evse/control-request.json";
    $prev = json_decode((string)@file_get_contents($file), true);
    if (is_array($prev) && (int)($prev['until'] ?? 0) > $req['until']) { echo "OK\n"; return; }   // delší povolení už čeká
    if (@file_put_contents("$file.tmp", json_encode($req + ['at' => time()])) === false || !@rename("$file.tmp", $file)) {
        http_response_code(500);
        echo "Povolení nejde uložit\n";
        return;
    }
    echo "OK\n";
}

function serveAsset(string $name): void {
    $map = [
        'app.js'        => 'application/javascript; charset=utf-8',
        'style.css'     => 'text/css; charset=utf-8',
        'uplot.js'      => 'application/javascript; charset=utf-8',
        'uplot.css'     => 'text/css; charset=utf-8',
        'manifest.json' => 'application/manifest+json; charset=utf-8',
        'icon.svg'      => 'image/svg+xml',
        'icon-192.png'  => 'image/png',
        'icon-512.png'  => 'image/png',
        'icon-180.png'  => 'image/png',
    ];
    if (!isset($map[$name])) { http_response_code(404); exit; }
    $path = __DIR__ . '/assets/' . $name;
    if (!is_file($path)) { http_response_code(404); exit; }
    header('Content-Type: ' . $map[$name]);
    header('Cache-Control: public, max-age=3600');
    readfile($path);
}

function showLoginForm(bool $error): void {
    header('Content-Type: text/html; charset=utf-8');
    $csrf = htmlspecialchars($_SESSION['csrf']);
    $err  = $error ? '<div class="err">Nesprávné přihlašovací údaje</div>' : '';
    echo <<<HTML
<!DOCTYPE html><html lang="cs"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Solax – přihlášení</title>
<meta name="theme-color" content="#0e1116">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="Solax">
<link rel="manifest" href="?asset=manifest.json">
<link rel="apple-touch-icon" href="?asset=icon-180.png">
<link rel="icon" type="image/png" href="?asset=icon-192.png">
<style>
  :root { color-scheme: dark; }
  body { margin:0; min-height:100vh; display:grid; place-items:center;
         font-family:system-ui,sans-serif; background:#0e1116; color:#e6edf3; }
  form { background:#161b22; padding:2rem; border-radius:14px; width:280px;
         box-shadow:0 10px 40px rgba(0,0,0,.5); }
  h1 { font-size:1.1rem; margin:0 0 1rem; text-align:center; }
  input { width:100%; box-sizing:border-box; margin:.4rem 0; padding:.7rem;
          border:1px solid #30363d; border-radius:8px; background:#0e1116; color:#e6edf3; }
  button { width:100%; margin-top:.6rem; padding:.7rem; border:0; border-radius:8px;
           background:#f5b301; color:#1a1a1a; font-weight:600; cursor:pointer; }
  .err { color:#ff6b6b; font-size:.85rem; text-align:center; margin-bottom:.5rem; }
</style></head><body>
<form method="post">
  <h1>☀️ Solax FVE</h1>
  $err
  <input type="hidden" name="csrf" value="$csrf">
  <input type="text" name="login_user" placeholder="Uživatel" autocomplete="username" required autofocus>
  <input type="password" name="login_pass" placeholder="Heslo" autocomplete="current-password" required>
  <button type="submit">Přihlásit</button>
</form>
</body></html>
HTML;
}

// Načte meze pro ukazatele (bary) ze solax.conf vedle index.php.
function readConf(): array {
    $limits = ['peak1' => 5000, 'peak2' => 5000, 'maxPower' => 10000, 'maxLoad' => 16000, 'batteryMinSoC' => 15,
               'boilerMax' => 3000];
    $f = __DIR__ . '/solax.conf';
    if (is_file($f)) {
        foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k); $v = trim($v);
            if (isset($limits[$k]) && is_numeric($v)) $limits[$k] = (int)$v;
        }
    }
    return $limits;
}

function renderDashboard(): void {
    $user   = htmlspecialchars($_SESSION['user'] ?? '');
    $limits = json_encode(readConf());
    echo <<<HTML
<!DOCTYPE html><html lang="cs"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Solax FVE</title>
<meta name="theme-color" content="#0e1116">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="Solax">
<link rel="manifest" href="?asset=manifest.json">
<link rel="apple-touch-icon" href="?asset=icon-180.png">
<link rel="icon" type="image/png" href="?asset=icon-192.png">
<link rel="stylesheet" href="?asset=uplot.css">
<link rel="stylesheet" href="?asset=style.css">
</head><body>
<header>
  <h1>☀️ Solax FVE</h1>
  <div class="head-right">
    <span id="status" class="status">–</span>
    <span class="user">$user</span>
    <a href="?logout" class="logout">Odhlásit</a>
  </div>
</header>

<main>
  <section class="tiles" id="tiles"><!-- živé hodnoty doplní JS --></section>

  <section class="charts">
    <div class="range">
      <button data-range="live" class="active">Živě</button>
      <button data-range="day">Den</button>
      <button data-range="week">Týden</button>
      <button data-range="month">Měsíc</button>
      <button data-range="year">Rok</button>
    </div>
    <div class="daynav" id="daynav" hidden>
      <button id="dayPrev" type="button" aria-label="Předchozí období">‹</button>
      <input type="date" id="dayPick" aria-label="Vybrat datum">
      <span class="plabel" id="periodLabel" hidden></span>
      <button id="dayNext" type="button" aria-label="Další období">›</button>
    </div>
    <div class="balance" id="balance" hidden><!-- denní bilance doplní JS --></div>
    <div class="chart-card" id="cardPower"><h2>Výkon (W)</h2><div id="chartPower"></div></div>
    <div class="chart-card" id="cardDaily" hidden><h2 id="dailyTitle">Denní přehled – výroba vs spotřeba (kWh)</h2><div id="chartDaily"></div></div>
    <div class="chart-card" id="cardSoc"><h2>Baterie a soběstačnost (%)</h2><div id="chartSoc"></div></div>
  </section>
</main>

<script>window.LIMITS = $limits;</script>
<script src="?asset=uplot.js"></script>
<script src="?asset=app.js"></script>
</body></html>
HTML;
}
