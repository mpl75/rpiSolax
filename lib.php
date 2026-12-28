<?php
// rpiSolax – sdílené pomocné funkce pro index.php, evse.php a alerts.php
// (čtení CSV logů od konce, načtení solax.conf, plán HDO, ntfy). Musí běžet i na PHP 7.4.

declare(strict_types=1);

/** Buňka CSV jako číslo; prázdná nebo nečíselná = null (v grafu mezera, ne nula). */
function csvNumber($value) {
    return is_numeric($value) ? $value + 0 : null;
}

/** Přečte ze syrového CSV jen řádky s timestampem >= $fromTs (chronologicky).
 *  Čte soubor od konce po blocích, takže cena nezávisí na velikosti celého
 *  dne – toho využívá živý graf a dlaždice, které se dotazují v smyčce. */
function tailRows(string $file, int $fromTs): array {
    $fh = @fopen($file, 'rb');
    if (!$fh) return [];
    $pos = fstat($fh)['size'];
    $buf = '';
    while ($pos > 0) {
        $chunk = min(8192, $pos);
        $pos  -= $chunk;
        fseek($fh, $pos);
        $buf = fread($fh, $chunk) . $buf;
        // Jakmile je nejstarší kompletní řádek v bufferu starší než $fromTs,
        // zbytek souboru už není potřeba (řádky jsou chronologické).
        $nl = strpos($buf, "\n");
        if ($nl !== false && (int)substr($buf, $nl + 1, 12) < $fromTs) break;
    }
    fclose($fh);
    $rows = [];
    foreach (explode("\n", $buf) as $line) {
        $line = trim($line);
        // (int) vezme číslo do první čárky; hlavičku ("timestamp,...") i případný
        // neúplný první řádek to vyhodnotí < $fromTs a zahodí
        if ($line === '' || (int)$line < $fromTs) continue;
        $rows[] = explode(',', $line);
    }
    return $rows;
}

/** Poslední řádek syrového CSV (bez čtení celého souboru), null když není. */
function lastRow(string $file): ?array {
    $fh = @fopen($file, 'rb');
    if (!$fh) return null;
    $size = fstat($fh)['size'];
    fseek($fh, max(0, $size - 8192));
    $lines = explode("\n", fread($fh, 8192));
    fclose($fh);
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $line = trim($lines[$i]);
        if ($line !== '' && (int)$line > 0) return explode(',', $line);
    }
    return null;
}

/** Načte klíč=hodnota ze solax.conf (bashová syntaxe, komentáře #). */
function readShellConf(string $file): array {
    $out = [];
    if (!is_file($file)) return $out;
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $out[trim($k)] = trim(trim($v), "\"'");
    }
    return $out;
}

/** "HH:MM" → minuty od půlnoci; "24:00" i "23:59" znamenají konec dne. */
function hmToMinutes(string $hm): int {
    [$h, $m] = array_map('intval', explode(':', $hm) + [1 => '0']);
    $min = $h * 60 + $m;
    return $min >= 1439 ? 1440 : $min;
}

/** Plán bojleru (config.json → boiler.schedule) v čase $ts: zapnuto je v průniku
 *  okna ohřevu (window) s intervaly nízkého tarifu (lowTariff), každý den stejně,
 *  v místním čase. Vrací ['on' => bool, 'since' => ts poslední změny, 'next' => ts
 *  příští změny, 'expired' => po validUntil (plán se pak používá dál jako pojistka)],
 *  null bez (platného) plánu. */
function boilerScheduleAt(array $sched, int $ts): ?array {
    if (empty($sched['window']) || empty($sched['lowTariff'])) return null;
    $expired = !empty($sched['validUntil']) && $ts > strtotime($sched['validUntil'] . ' 23:59:59');
    [$w0, $w1] = [hmToMinutes($sched['window'][0]), hmToMinutes($sched['window'][1])];
    $day = [];   // průnik okna s nízkým tarifem, v minutách dne
    foreach ($sched['lowTariff'] as $iv) {
        $s = max($w0, hmToMinutes($iv[0]));
        $e = min($w1, hmToMinutes($iv[1]));
        if ($s < $e) $day[] = [$s, $e];
    }
    if (!$day) return null;
    sort($day);
    // včera až pozítří v absolutních časech (mktime řeší i letní čas), sloučit navazující
    $abs = [];
    $base = strtotime(date('Y-m-d', $ts) . ' 00:00:00');
    for ($d = -1; $d <= 2; $d++) {
        [$y, $mo, $dd] = array_map('intval', explode('-', date('Y-m-d', strtotime("$d day", $base))));
        foreach ($day as [$s, $e]) {
            $iv = [mktime(0, $s, 0, $mo, $dd, $y), mktime(0, $e, 0, $mo, $dd, $y)];
            if ($abs && $abs[count($abs) - 1][1] >= $iv[0]) $abs[count($abs) - 1][1] = $iv[1];
            else $abs[] = $iv;
        }
    }
    $since = null;
    foreach ($abs as [$s, $e]) {
        if ($ts < $s) return ['on' => false, 'since' => $since, 'next' => $s, 'expired' => $expired];
        if ($ts < $e) return ['on' => true, 'since' => $s, 'next' => $e, 'expired' => $expired];
        $since = $e;
    }
    return null;   // nenastane – pozítří je vždy v budoucnu
}

/** Nízký tarif HDO (config.json → boiler.schedule.lowTariff) v čase $ts – celý den,
 *  bez okna ohřevu bojleru. Stejný tvar výsledku jako boilerScheduleAt:
 *  'on' = teď je nízký tarif, 'next' = příští přepnutí tarifu. */
function lowTariffAt(array $sched, int $ts): ?array {
    return boilerScheduleAt(['window' => ['00:00', '24:00']] + $sched, $ts);
}

/** Plán osvětlení kurníku (config.json → coop.schedule) v čase $ts. Každý den stejně,
 *  v místním čase: od on[0] se rozsvěcí, v on[1] svítí naplno, od off[0] zhasíná,
 *  v off[1] je zhasnuto. Vrací ['phase' => 'up'|'on'|'down'|'off', 'level' => 0..1
 *  (podíl plného jasu podle plánu), 'since' => začátek fáze, 'next' => ts příští
 *  změny], null bez (platného) plánu. */
function coopScheduleAt(array $sched, int $ts): ?array {
    if (count($sched['on'] ?? []) !== 2 || count($sched['off'] ?? []) !== 2) return null;
    $min = [hmToMinutes($sched['on'][0]), hmToMinutes($sched['on'][1]),
            hmToMinutes($sched['off'][0]), hmToMinutes($sched['off'][1])];
    if (!($min[0] <= $min[1] && $min[1] < $min[2] && $min[2] <= $min[3])) return null;
    $phases = ['up', 'on', 'down', 'off'];   // fáze začínající v daném bodě plánu
    $points = [];
    $base = strtotime(date('Y-m-d', $ts) . ' 00:00:00');
    for ($d = -1; $d <= 1; $d++) {
        [$y, $mo, $dd] = array_map('intval', explode('-', date('Y-m-d', strtotime("$d day", $base))));
        foreach ($min as $i => $m) $points[] = [mktime(0, $m, 0, $mo, $dd, $y), $phases[$i]];
    }
    $cur = null;
    foreach ($points as $p) {
        if ($p[0] <= $ts) { $cur = $p; continue; }   // u stejných časů vyhraje pozdější bod
        if ($cur === null) continue;
        $frac = ($ts - $cur[0]) / ($p[0] - $cur[0]);
        $level = ['up' => $frac, 'on' => 1.0, 'down' => 1.0 - $frac, 'off' => 0.0][$cur[1]];
        return ['phase' => $cur[1], 'level' => $level, 'since' => $cur[0], 'next' => $p[0]];
    }
    return null;   // nenastane – zítřek je vždy v budoucnu
}

/** Odeslání do ntfy (JSON na kořen serveru – titulek s diakritikou nejde přes hlavičku).
 *  $extra se přidá do zprávy (např. actions = tlačítka, sequence_id = zpráva, která
 *  nahradí dřívější se stejným ID na všech telefonech). */
function ntfySend(array $cfg, string $title, string $body, int $priority, array $tags, array $extra = []): void {
    if (empty($cfg['enabled'])) throw new RuntimeException('ntfy je vypnuté (notify.ntfy.enabled)');
    $topic = (string)($cfg['topic'] ?? '');
    if ($topic === '' || strpos($topic, 'REPLACE') !== false) throw new RuntimeException('ntfy: v configu chybí topic');
    $server  = rtrim((string)($cfg['server'] ?? 'https://ntfy.sh'), '/');
    $headers = "Content-Type: application/json\r\n";
    if (($cfg['token'] ?? '') !== '') $headers .= 'Authorization: Bearer ' . $cfg['token'] . "\r\n";
    $payload = json_encode(['topic' => $topic, 'title' => $title, 'message' => $body,
                            'priority' => $priority, 'tags' => $tags] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => $headers, 'content' => $payload,
        'timeout' => 15, 'ignore_errors' => true,
    ]]);
    $resp   = @file_get_contents($server, false, $ctx);
    $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\b/', $http_response_header[0], $m) ? (int)$m[1] : 0;
    if ($status !== 200) throw new RuntimeException("ntfy: HTTP $status " . substr(trim((string)$resp), 0, 200));
}

// ---------- Tlačítka v notifikaci wallboxu („Nabíjet teď") ----------
// Tlačítko v ntfy pošle z telefonu POST na /solax?evse=<token>. Token je podepsaný
// (HMAC klíčem odvozeným z authSecret), nese jen čas, do kdy se smí nabíjet, a ID
// notifikace; platí jen do toho času. Téma ntfy je čitelné každému, kdo zná jeho
// název – kdo by token odchytil, může nanejvýš povolit nabíjení do konce tarifu.

function evseActionKey(string $authSecret): string {
    return hash_hmac('sha256', 'rpiSolax evse action', $authSecret);
}

function base64UrlEncode(string $s): string {
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/** Token pro tlačítko: povolit nabíjení do $until, potvrzení nahradí notifikaci $seq. */
function evseActionToken(string $authSecret, int $until, string $seq): string {
    $payload = base64UrlEncode(json_encode(['u' => $until, 's' => $seq]));
    return $payload . '.' . base64UrlEncode(hash_hmac('sha256', $payload, evseActionKey($authSecret), true));
}

/** Ověří token tlačítka; vrací ['until' => ts, 'seq' => id] nebo null (podpis, platnost). */
function evseActionVerify(string $authSecret, string $token, int $now): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 2 || $authSecret === '') return null;
    $sig = base64UrlEncode(hash_hmac('sha256', $parts[0], evseActionKey($authSecret), true));
    if (!hash_equals($sig, $parts[1])) return null;
    $d = json_decode((string)base64_decode(strtr($parts[0], '-_', '+/')), true);
    if (!is_array($d) || !is_int($d['u'] ?? null) || !is_string($d['s'] ?? null)) return null;
    if ($d['u'] <= $now || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $d['s'])) return null;
    return ['until' => $d['u'], 'seq' => $d['s']];
}
