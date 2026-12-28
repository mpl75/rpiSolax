<?php
// rpiSolax – vizualizace FVE. Jediný vstupní bod (po vzoru rpiGallery).
// Řeší: přihlášení (session + CSRF + rate-limit + "zapamatuj si mě" cookie),
// JSON API nad CSV logy a vykreslení dashboardu.

declare(strict_types=1);
require_once __DIR__ . '/lib.php';   // tailRows, lastRow (sdílené s CLI skripty)
require_once __DIR__ . '/auth.php';  // přihlášení e-mailem a zařízení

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

// ---------- Přihlášení e-mailem a zařízení (viz auth.php) ----------
// Hesla nejsou: přihlásí odkaz nebo kód z mailu, trvale pak cookie zařízení.
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$csrfOk = $isPost && hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''));
$authMsg = null;   // hláška na přihlašovací stránce: ['err'|'info', text]

if ($isPost && !$csrfOk && (isset($_POST['auth_email']) || isset($_POST['auth_code'])
        || isset($_POST['login_confirm']) || isset($_POST['logout']) || isset($_POST['device_revoke']))) {
    $authMsg = ['err', 'Formulář vypršel, zkus to prosím znovu.'];
}

// Odhlášení tohoto zařízení
if ($csrfOk && isset($_POST['logout'])) {
    if (!empty($_SESSION['device'])) {
        authRevokeDevice($LOG_DIR, (string)$_SESSION['device'], (string)($_SESSION['user'] ?? ''), false);
    }
    endSession($secure);
    header('Location: /solax');
    exit;
}

// Žádost o přihlašovací mail. Odpověď je vždy stejná, ať se nedá zjistit, kdo je uživatel.
if ($csrfOk && isset($_POST['auth_email'])) {
    $email = trim((string)$_POST['auth_email']);
    $u = authFindUser($config, $email);
    try {
        $req = authCreateRequest($LOG_DIR, $u ? $u['user'] : null, (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        // chyba odeslání se uživateli neukazuje (prozradila by, že adresa existuje) – jen do logu
        if ($req['send']) authSendLoginMail($config, $u['user'], authPublicUrl($config) . '?login=' . $req['link'], $req['code']);
        $_SESSION['auth_request'] = $req['id'];
        $_SESSION['auth_email']   = substr($email, 0, 100);
        header('Location: /solax');
        exit;
    } catch (RuntimeException $e) {
        $authMsg = ['err', $e->getMessage() === 'limit-ip' ? 'Příliš mnoho žádostí. Zkus to za 15 minut.'
            : 'Přihlášení teď nefunguje, zkus to později.'];
    }
}

// Jiný e-mail – zpět na zadání adresy
if ($isPost && isset($_POST['auth_reset'])) {
    unset($_SESSION['auth_request'], $_SESSION['auth_email']);
    header('Location: /solax');
    exit;
}

// Kód z mailu – platí jen v prohlížeči, který o mail požádal
if ($csrfOk && isset($_POST['auth_code']) && !empty($_SESSION['auth_request'])) {
    $user = authCheckCode($LOG_DIR, (string)$_SESSION['auth_request'], (string)$_POST['auth_code']);
    if ($user !== null) loginDevice($LOG_DIR, $config, $user, $secure);
    $authMsg = ['err', 'Kód nesouhlasí nebo už neplatí. Zkontroluj ho, případně požádej o nový e-mail.'];
}

// Odkaz z mailu: přihlásí až tlačítko na stránce (skener pošty ho tak nespotřebuje)
if ($csrfOk && isset($_POST['login_confirm'])) {
    $user = authConsumeLink($LOG_DIR, (string)$_POST['login_confirm']);
    if ($user !== null) loginDevice($LOG_DIR, $config, $user, $secure);
    $authMsg = ['err', 'Odkaz už neplatí nebo byl použitý. Požádej o nový e-mail.'];
}
if (!$isPost && isset($_GET['login'])) {
    showLinkConfirm((string)$_GET['login'], authPeekLink($LOG_DIR, (string)$_GET['login']));
    exit;
}

// Obnova přihlášení z cookie zařízení (nová session)
// Nečitelné úložiště je dočasná chyba: cookie se nemaže, nikoho neodhlašujeme.
if (empty($_SESSION['authenticated']) && isset($_COOKIE[AUTH_COOKIE])) {
    try {
        $dev = authVerifyCookie($LOG_DIR, $config, (string)$_COOKIE[AUTH_COOKIE]);
    } catch (RuntimeException $e) {
        authUnavailable($e);
    }
    if ($dev) {
        session_regenerate_id(true);
        $_SESSION['authenticated'] = true;
        $_SESSION['user']          = $dev['user'];
        $_SESSION['admin']         = $dev['admin'];
        $_SESSION['device']        = $dev['id'];
        $_SESSION['cookie']        = (string)$_COOKIE[AUTH_COOKIE];
    } else {
        setAuthCookie('', $secure, -3600);   // neplatná nebo stará cookie (i z doby hesel)
    }
}

// Přihlášená session musí mít živé zařízení – odhlášení odjinud (i adminem) platí hned.
// Jednou za hodinu se zapíše „naposledy použito“ a prodlouží cookie.
if (!empty($_SESSION['authenticated'])) {
    try {
        $dev = authDeviceAlive($LOG_DIR, (string)($_SESSION['device'] ?? ''));
    } catch (RuntimeException $e) {
        authUnavailable($e);   // nejde ověřit: 503, ale session i cookie zůstávají
    }
    $u = $dev ? authFindUser($config, $dev['user']) : null;
    if (!$u) {
        endSession($secure);
        session_start();
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    } else {
        $_SESSION['admin'] = !empty($u['admin']);
        if ($dev['lastSeen'] < time() - AUTH_TOUCH_S) {
            try {
                authTouchDevice($LOG_DIR, (string)$_SESSION['device']);
                if (!empty($_SESSION['cookie'])) setAuthCookie((string)$_SESSION['cookie'], $secure);
            } catch (RuntimeException $e) {
                error_log('rpiSolax auth: ' . $e->getMessage());
            }
        }
    }
}

// Odhlášení zařízení ze stránky Zařízení (vlastní; admin i cizí)
if ($csrfOk && isset($_POST['device_revoke']) && !empty($_SESSION['authenticated'])) {
    $id = (string)$_POST['device_revoke'];
    authRevokeDevice($LOG_DIR, $id, (string)$_SESSION['user'], !empty($_SESSION['admin']));
    if ($id === ($_SESSION['device'] ?? '')) {
        endSession($secure);
        header('Location: /solax');
        exit;
    }
    header('Location: /solax?devices');
    exit;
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
    showLoginPage($authMsg);
    exit;
}

// =====================================================================
//  Od tohoto místa je uživatel přihlášený
// =====================================================================

// ---------- Stránka Zařízení ----------
if (isset($_GET['devices'])) {
    renderDevices($LOG_DIR);
    exit;
}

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
        $obj[$name] = isset($row[$i]) ? csvNumber($row[$i]) : null;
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
                    $cols[$i][] = isset($r[$i]) ? csvNumber($r[$i]) : null;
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
                $days[$c][] = $last !== null && isset($last[$fi[$c]]) ? csvNumber($last[$fi[$c]]) : null;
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
    $csrf   = htmlspecialchars($_SESSION['csrf']);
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
    <a href="?devices" class="logout">Zařízení</a>
    <form method="post" class="logout-form"><input type="hidden" name="csrf" value="$csrf"><button type="submit" name="logout" value="1" class="logout">Odhlásit</button></form>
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

// =====================================================================
//  Přihlášení – pomocné funkce a stránky
// =====================================================================

/** Nastaví (prázdná hodnota = smaže) cookie zařízení. */
function setAuthCookie(string $value, bool $secure, int $ttl = AUTH_COOKIE_TTL): void {
    setcookie(AUTH_COOKIE, $value, ['expires' => time() + $ttl, 'path' => '/', 'secure' => $secure,
        'httponly' => true, 'samesite' => 'Lax']);
}

/** Ukončí session a smaže cookie zařízení (záznam zařízení řeší volající). */
/** Úložiště přihlášení teď nejde přečíst: dočasná chyba, cookie zůstává. */
function authUnavailable(RuntimeException $e): void {
    error_log('rpiSolax auth: ' . $e->getMessage());
    http_response_code(503);
    header('Retry-After: 30');
    if (isset($_GET['api'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'auth-unavailable']);
    } else {
        authPage('Dočasná chyba', '<p>Přihlášení je chvíli nedostupné. Zkus stránku za chvíli obnovit.</p>', 503);
    }
    exit;
}

function endSession(bool $secure): void {
    $_SESSION = [];
    session_destroy();
    setAuthCookie('', $secure, -3600);
}

/** Přihlásí toto zařízení za uživatele $user a přesměruje na dashboard. */
function loginDevice(string $logDir, array $config, string $user, bool $secure): void {
    $u = authFindUser($config, $user);
    if (!$u) { header('Location: /solax'); exit; }
    if (!empty($_SESSION['device'])) {   // přihlášení přes jiné – staré zařízení nahradí
        authRevokeDevice($logDir, (string)$_SESSION['device'], (string)($_SESSION['user'] ?? ''), false);
    }
    $dev = authCreateDevice($logDir, $u['user'], (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    session_regenerate_id(true);
    $_SESSION = [
        'csrf'          => bin2hex(random_bytes(32)),
        'authenticated' => true,
        'user'          => $u['user'],
        'admin'         => !empty($u['admin']),
        'device'        => $dev['id'],
        'cookie'        => $dev['cookie'],
    ];
    setAuthCookie($dev['cookie'], $secure);
    header('Location: /solax');
    exit;
}

/** Kostra přihlašovacích stránek (bez dashboardových stylů – musí jít i bez přihlášení). */
function authPage(string $title, string $inner, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = htmlspecialchars($title);
    echo <<<HTML
<!DOCTYPE html><html lang="cs"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>$title</title>
<meta name="theme-color" content="#0e1116">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="Solax">
<meta name="referrer" content="no-referrer">
<link rel="manifest" href="?asset=manifest.json">
<link rel="apple-touch-icon" href="?asset=icon-180.png">
<link rel="icon" type="image/png" href="?asset=icon-192.png">
<style>
  :root { color-scheme: dark; }
  body { margin:0; min-height:100vh; display:grid; place-items:center;
         font-family:system-ui,sans-serif; background:#0e1116; color:#e6edf3; }
  .card { background:#161b22; padding:2rem; border-radius:14px; width:300px;
          box-shadow:0 10px 40px rgba(0,0,0,.5); }
  h1 { font-size:1.1rem; margin:0 0 1rem; text-align:center; }
  p { font-size:.9rem; color:#8b949e; line-height:1.4; margin:.4rem 0 .8rem; }
  p b { color:#e6edf3; font-weight:600; word-break:break-all; }
  input { width:100%; box-sizing:border-box; margin:.4rem 0; padding:.7rem;
          border:1px solid #30363d; border-radius:8px; background:#0e1116; color:#e6edf3; font-size:1rem; }
  input.code { text-align:center; letter-spacing:.3em; font-size:1.4rem; font-variant-numeric:tabular-nums; }
  button { width:100%; margin-top:.6rem; padding:.7rem; border:0; border-radius:8px;
           background:#f5b301; color:#1a1a1a; font-weight:600; cursor:pointer; font-size:.95rem; }
  button.link { background:none; color:#8b949e; font-weight:400; padding:.4rem; text-decoration:underline; }
  .err { color:#ff6b6b; font-size:.85rem; text-align:center; margin-bottom:.5rem; }
  .info { color:#3fb950; font-size:.85rem; text-align:center; margin-bottom:.5rem; }
</style></head><body>
<div class="card">
  <h1>☀️ Solax FVE</h1>
  $inner
</div>
</body></html>
HTML;
}

function authMsgHtml(?array $msg): string {
    return $msg ? '<div class="' . $msg[0] . '">' . htmlspecialchars($msg[1]) . '</div>' : '';
}

/** Přihlašovací stránka: zadání e-mailu, po odeslání zadání kódu. */
function showLoginPage(?array $msg): void {
    $csrf = htmlspecialchars($_SESSION['csrf']);
    $m    = authMsgHtml($msg);
    if (!empty($_SESSION['auth_request'])) {
        $email = htmlspecialchars((string)($_SESSION['auth_email'] ?? ''));
        authPage('Solax – přihlášení', <<<HTML
  $m
  <p>Pokud je <b>$email</b> mezi uživateli, je na cestě e-mail s odkazem a kódem.
     Klikni na odkaz, nebo sem opiš kód.</p>
  <form method="post">
    <input type="hidden" name="csrf" value="$csrf">
    <input class="code" type="text" name="auth_code" inputmode="numeric" autocomplete="one-time-code"
           pattern="[0-9 ]*" maxlength="7" placeholder="000 000" required autofocus>
    <button type="submit">Přihlásit</button>
  </form>
  <form method="post">
    <button class="link" type="submit" name="auth_reset" value="1">Zadat jiný e-mail</button>
  </form>
HTML);
        return;
    }
    authPage('Solax – přihlášení', <<<HTML
  $m
  <form method="post">
    <input type="hidden" name="csrf" value="$csrf">
    <input type="email" name="auth_email" placeholder="E-mail" autocomplete="email" required autofocus>
    <button type="submit">Poslat přihlašovací e-mail</button>
  </form>
HTML);
}

/** Stránka z odkazu v mailu: přihlásí až tlačítko. */
function showLinkConfirm(string $token, ?string $user): void {
    if ($user === null) {
        authPage('Solax – přihlášení', '<div class="err">Odkaz už neplatí nebo byl použitý.</div>'
            . '<p>Odkaz platí ' . intdiv(AUTH_REQUEST_TTL, 60) . ' minut a jen jednou.</p>'
            . '<form method="get" action="/solax"><button type="submit">Požádat o nový e-mail</button></form>', 410);
        return;
    }
    $csrf  = htmlspecialchars($_SESSION['csrf']);
    $token = htmlspecialchars($token);
    $user  = htmlspecialchars($user);
    authPage('Solax – přihlášení', <<<HTML
  <p>Přihlásit toto zařízení jako <b>$user</b>?</p>
  <form method="post" action="/solax">
    <input type="hidden" name="csrf" value="$csrf">
    <input type="hidden" name="login_confirm" value="$token">
    <button type="submit">Přihlásit toto zařízení</button>
  </form>
HTML);
}

/** Stránka Zařízení: seznam přihlášených zařízení s odhlášením (admin vidí všechny). */
function renderDevices(string $logDir): void {
    $admin = !empty($_SESSION['admin']);
    $me    = (string)($_SESSION['device'] ?? '');
    $csrf  = htmlspecialchars($_SESSION['csrf']);
    $rows  = '';
    foreach (authListDevices($logDir, (string)$_SESSION['user'], $admin) as $d) {
        $label = htmlspecialchars($d['label']) . ($d['id'] === $me ? ' <span class="me">toto zařízení</span>' : '');
        $who   = $admin ? '<div class="who">' . htmlspecialchars($d['user']) . '</div>' : '';
        $rows .= '<li><div class="dev"><div class="lbl">' . $label . '</div>' . $who
            . '<div class="when">přihlášeno ' . date('j. n. Y', $d['created'])
            . ' · naposledy ' . date('j. n. Y H:i', $d['lastSeen']) . '</div></div>'
            . '<form method="post"><input type="hidden" name="csrf" value="' . $csrf . '">'
            . '<button name="device_revoke" value="' . htmlspecialchars($d['id']) . '">Odhlásit</button></form></li>';
    }
    if ($rows === '') $rows = '<li class="empty">Žádná přihlášená zařízení.</li>';
    $title = $admin ? 'Přihlášená zařízení (všichni uživatelé)' : 'Moje přihlášená zařízení';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo <<<HTML
<!DOCTYPE html><html lang="cs"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Solax – zařízení</title>
<meta name="theme-color" content="#0e1116">
<link rel="icon" type="image/png" href="?asset=icon-192.png">
<link rel="stylesheet" href="?asset=style.css">
</head><body>
<header>
  <h1><a href="/solax" class="back">☀️ Solax FVE</a></h1>
  <div class="head-right"><a href="/solax" class="logout">← Zpět na přehled</a></div>
</header>
<main class="devices">
  <h2>$title</h2>
  <ul class="devlist">$rows</ul>
  <p class="devnote">Nové zařízení se přihlásí e-mailem. Odhlášené zařízení se musí přihlásit znovu.</p>
</main>
</body></html>
HTML;
}
