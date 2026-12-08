<?php
// rpiSolax – sdílené pomocné funkce pro index.php, evse.php a alerts.php
// (čtení CSV logů od konce, načtení solax.conf). Musí běžet i na PHP 7.4.

declare(strict_types=1);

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
