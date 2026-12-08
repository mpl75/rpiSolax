<?php
// rpiSolax – logger a časovač bojleru přes chytrou zásuvku Tuya (lokální protokol 3.4).
// Běží jako služba (systemd/solax-boiler.service): drží se zásuvkou spojení v LAN,
// každých `delay` sekund si vyžádá čerstvé měření a připíše řádek do
// logs/boiler/raw/RRRR-MM-DD.csv.
//
// Spíná zásuvku: zapnuto = plán HDO (config.json → boiler.schedule, viz
// boilerScheduleAt v lib.php) NEBO přebytek ze slunce (boiler.solar, hystereze
// onW/offW, průměr avgS, mezi změnami aspoň minHoldS). Baterie se nepočítá.
// Přepíná jen při změně výsledku – ruční zásah z appky Tuya vydrží do příští
// změny. Po startu loggeru (a po výpadku, během něhož změna proběhla) stav srovná
// hned. Po validUntil jede dál podle starého plánu (alerts.php upozorňuje).
// S log=0 (Mac) zapisovat nebude ani přepínat, jen vypíše hodnoty na terminál.
//
// Spotřebu (totalEnergy) integruje logger sám z příkonu: zásuvka žádné souvislé
// počítadlo kWh nemá (DP17 je jen přírůstek od posledního hlášení do cloudu).
// Čítač pokračuje po restartu z posledního zapsaného řádku.
//
// Adresa a klíč v config.json → "boiler": { ip, deviceId, localKey, version, delay }.
// Musí běžet i na PHP 7.4 (Raspberry).

declare(strict_types=1);

// Jen z příkazové řádky – přes web by nekonečná smyčka držela Apache proces
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/lib.php';   // readShellConf, lastRow, tailRows, boilerScheduleAt

// Pořadí sloupců – MUSÍ sedět s BOILER_FIELDS v index.php a solax-aggregate.sh
const BOILER_HEADER = 'timestamp,power,current,voltage,switch,addEle,totalEnergy';

// Delší mezera mezi vzorky (výpadek zásuvky/loggeru) se do energie nezapočítá –
// nevíme, jestli bojler mezitím topil.
const MAX_GAP_S = 60;

// Ohřev z přebytku slunce (config.json → boiler.solar) – výchozí hodnoty
const SOLAR_DEFAULTS = ['onW' => 3000, 'offW' => 2500, 'avgS' => 180, 'minHoldS' => 600];
const INVERTER_STALE_S = 60;   // starší data střídače = přebytek neznámý

$conf   = readShellConf(__DIR__ . '/solax.conf');
$config = json_decode((string)@file_get_contents(__DIR__ . '/config.json'), true);
$cfg    = is_array($config) ? ($config['boiler'] ?? []) : [];
$log    = (int)($conf['log'] ?? 0) === 1;
$logDir = ($conf['logdir'] ?? '') !== '' ? $conf['logdir'] : __DIR__ . '/logs';
$delay  = max(5, (int)($cfg['delay'] ?? 10));

if (($cfg['ip'] ?? '') === '' || strlen($cfg['localKey'] ?? '') !== 16) {
    fwrite(STDERR, "boiler.php: v config.json chybí boiler.ip nebo 16znakový boiler.localKey\n");
    exit(1);
}
if (($cfg['version'] ?? '3.4') !== '3.4') {
    fwrite(STDERR, "boiler.php: podporovaný je jen protokol Tuya 3.4\n");
    exit(1);
}

$total  = lastTotalEnergy($logDir . '/boiler');   // kWh, pokračuje po restartu
$prev   = null;                                    // [timestamp, příkon W]
$plug   = null;
$failed = false;   // ať se výpadek do journalu hlásí jednou, ne každých 10 s
$sched  = is_array($cfg['schedule'] ?? null) ? $cfg['schedule'] : [];
$solar  = is_array($cfg['solar'] ?? null) ? $cfg['solar'] + SOLAR_DEFAULTS : [];
$appliedKey = null;      // úsek plánu + sluneční stav, který už je na zásuvce nastavený
$schedNote  = '';        // poslední hláška o plánu do journalu (ať se neopakuje)
$solarOn    = false;     // přebytek ze slunce stačí na bojler (s hysterezí)
$solarAt    = 0;         // kdy se sluneční stav naposledy změnil
if ($log) writeState($logDir, ['solar' => false, 'since' => time()]);

while (true) {
    try {
        if ($plug === null) $plug = new TuyaPlug($cfg['ip'], $cfg['localKey']);

        $plan = $sched ? boilerScheduleAt($sched, time()) : null;
        $note = $plan === null ? ($sched ? 'plán HDO je neplatný, zásuvku nepřepínám' : '')
              : (!empty($plan['expired']) ? 'plán HDO vypršel (validUntil), spínám podle starého' : '');
        if ($note !== $schedNote) { if ($note !== '') fwrite(STDERR, "boiler.php: $note\n"); $schedNote = $note; }

        // Přebytek ze slunce: zapnout nad onW, vypnout pod offW, mezi změnami aspoň
        // minHoldS. Bez čerstvých dat ze střídače se slunce hned vypne (bez čekání).
        if ($solar && $plan !== null) {
            $now     = time();
            $surplus = solarSurplus($logDir, $now, (int)$solar['avgS']);
            $want    = $surplus !== null && ($solarOn ? $surplus >= $solar['offW'] : $surplus > $solar['onW']);
            if ($want !== $solarOn && ($surplus === null || $now - $solarAt >= $solar['minHoldS'])) {
                $solarOn = $want;
                $solarAt = $now;
                fwrite(STDERR, 'boiler.php: přebytek ze slunce '
                    . ($surplus === null ? 'neznámý (chybí data střídače)' : round($surplus) . ' W')
                    . ' – slunce ' . ($solarOn ? 'stačí' : 'nestačí') . "\n");
                if ($log) writeState($logDir, ['solar' => $solarOn, 'since' => $now]);
            }
        }

        // Zapnuto = plán HDO NEBO slunce. Přepíná se jen při změně úseku plánu nebo
        // slunečního stavu – ruční zásah mezi tím vydrží.
        $key = $plan !== null ? $plan['since'] . '|' . (int)$solarOn : null;
        if ($log && $plan !== null && $key !== $appliedKey) {
            $on = $plan['on'] || $solarOn;
            $plug->setSwitch($on);
            fwrite(STDERR, 'boiler.php: ' . ($on ? 'zapínám' : 'vypínám')
                . ($solarOn ? ' (slunce)' : ' (plán HDO)')
                . ', další změna plánu ' . date('j.n. H:i', $plan['next']) . "\n");
            $appliedKey = $key;
        }

        $dps = $plug->readMeasurement();
        if ($failed) { fwrite(STDERR, "boiler.php: spojení se zásuvkou obnoveno\n"); $failed = false; }

        $ts    = time();
        $power = isset($dps['19']) ? $dps['19'] / 10 : 0.0;
        // lichoběžník mezi vzorky; přes delší mezeru se nepočítá
        if ($prev !== null && $ts - $prev[0] <= MAX_GAP_S) {
            $total += ($prev[1] + $power) / 2 * ($ts - $prev[0]) / 3600000;
        }
        $prev = [$ts, $power];

        $line = implode(',', [
            $ts,
            (int)round($power),                                  // příkon [W]
            sprintf('%.3f', ($dps['18'] ?? 0) / 1000),           // proud [A]
            sprintf('%.1f', ($dps['20'] ?? 0) / 10),             // napětí [V]
            !empty($dps['1']) ? 1 : 0,                           // relé sepnuté
            (int)($dps['17'] ?? 0),                              // přírůstek ze zásuvky (surově)
            sprintf('%.4f', $total),                             // integrovaná energie [kWh]
        ]);
        if ($log) {
            appendCsv($logDir . '/boiler/raw', $line);
        } else {
            echo BOILER_HEADER, "\n", $line, "\n\n";
        }
    } catch (RuntimeException $e) {
        if (!$failed) { fwrite(STDERR, 'boiler.php: ' . $e->getMessage() . "\n"); $failed = true; }
        if ($plug !== null) { $plug->close(); $plug = null; }
        $prev = null;   // po výpadku navážeme bez dopočtu mezery
    }
    sleep($delay);
}

// ---------------------------------------------------------------------

/** Přebytek ze slunce [W] průměrně za posledních $avgS s: výroba panelů minus odběr
 *  domu bez bojleru. Baterie se nepočítá – co by šlo do baterie nebo do sítě, je
 *  přebytek (bojler má přednost). null, když data střídače chybí nebo jsou stará. */
function solarSurplus(string $logDir, int $now, int $avgS): ?float {
    $day = date('Y-m-d', $now);
    $inv = tailRows("$logDir/raw/$day.csv", $now - $avgS);
    if (!$inv || $now - (int)$inv[count($inv) - 1][0] > INVERTER_STALE_S) return null;
    $pv = $load = 0.0;
    foreach ($inv as $r) { $pv += (float)($r[3] ?? 0); $load += (float)($r[9] ?? 0); }   // totalPower, load
    $bo = tailRows("$logDir/boiler/raw/$day.csv", $now - $avgS);
    $bw = 0.0;
    foreach ($bo as $r) $bw += (float)($r[1] ?? 0);                                       // power
    $bw = $bo ? $bw / count($bo) : 0.0;
    return $pv / count($inv) - ($load / count($inv) - $bw);
}

/** Stav pro web (logs/boiler/state.json) – zapisuje se jen při změně. */
function writeState(string $logDir, array $state): void {
    $file = "$logDir/boiler/state.json";
    if (!is_dir(dirname($file))) @mkdir(dirname($file), 0775, true);
    @file_put_contents("$file.tmp", json_encode($state) . "\n");
    @rename("$file.tmp", $file);
}

function appendCsv(string $dir, string $line): void {
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $file = $dir . '/' . date('Y-m-d') . '.csv';
    if (!is_file($file)) file_put_contents($file, BOILER_HEADER . "\n");
    file_put_contents($file, $line . "\n", FILE_APPEND);
}

/** Poslední zapsaný stav integrovaného čítače (nejnovější den v raw/ nebo agg/), jinak 0. */
function lastTotalEnergy(string $dir): float {
    $files = array_merge(glob("$dir/raw/*.csv") ?: [], glob("$dir/agg/*.csv") ?: []);
    usort($files, function ($a, $b) { return strcmp(basename($b), basename($a)); });
    foreach ($files as $f) {
        $row = lastRow($f);
        if ($row !== null && isset($row[6])) return (float)$row[6];
    }
    return 0.0;
}

/**
 * Minimální klient lokálního protokolu Tuya 3.4: vyjednání session klíče
 * (HMAC-SHA256 + AES-128-ECB), dotaz na stav a přepočet měřených DP.
 * Rámec: 000055AA | seq | cmd | délka | [retcode] | data | HMAC-SHA256 | 0000AA55.
 */
final class TuyaPlug {
    private const PREFIX = 0x000055AA;
    private const SUFFIX = 0x0000AA55;
    private const SESS_KEY_NEG_START  = 0x03;
    private const SESS_KEY_NEG_RESP   = 0x04;
    private const SESS_KEY_NEG_FINISH = 0x05;
    private const STATUS              = 0x08;   // push změněných DP od zásuvky
    private const CONTROL_NEW         = 0x0D;
    private const DP_QUERY_NEW        = 0x10;
    private const UPDATEDPS           = 0x12;
    private const PROTOCOL_HEADER_LEN = 15;     // "3.4" + 12 bajtů v některých odpovědích

    /** @var resource */
    private $sock;
    private string $localKey;
    private string $sessionKey;
    private int $seq = 0;

    public function __construct(string $ip, string $localKey) {
        $this->localKey = $localKey;
        $sock = @stream_socket_client("tcp://$ip:6668", $errno, $errstr, 5);
        if (!$sock) throw new RuntimeException("nelze se připojit k $ip:6668 ($errstr)");
        stream_set_timeout($sock, 5);
        $this->sock = $sock;
        $this->negotiate();
    }

    public function close(): void {
        @fclose($this->sock);
    }

    /** Vyžádá přepočet měření a vrátí aktuální DP (pole 'id' => hodnota). */
    public function readMeasurement(): array {
        // Bez UPDATEDPS vrací DP_QUERY u této zásuvky hodnoty z mezipaměti
        $this->send(self::UPDATEDPS, '{"dpId":[17,18,19,20]}');
        $this->send(self::DP_QUERY_NEW, '{}');
        $dps = [];
        for ($i = 0; $i < 20; $i++) {   // mezi tím můžou přijít pushe a potvrzení
            $f = $this->receive($this->sessionKey);
            $json = $this->decodePayload($f['data']);
            if ($f['cmd'] === self::STATUS && isset($json['data']['dps'])) {
                $dps = array_replace($dps, $json['data']['dps']);
            } elseif ($f['cmd'] === self::DP_QUERY_NEW && isset($json['dps'])) {
                return array_replace($dps, $json['dps']);
            }
        }
        throw new RuntimeException('zásuvka neposlala stav');
    }

    /** Sepne/rozepne relé (DP 1) a počká na potvrzení stavu od zásuvky. */
    public function setSwitch(bool $on): void {
        $json = json_encode(['protocol' => 5, 't' => time(), 'data' => ['dps' => ['1' => $on]]]);
        // CONTROL_NEW nese na rozdíl od dotazů hlavičku verze uvnitř šifrovaných dat
        $this->send(self::CONTROL_NEW, '3.4' . str_repeat("\0", 12) . $json);
        for ($i = 0; $i < 10; $i++) {
            $f = $this->receive($this->sessionKey);
            $json = $this->decodePayload($f['data']);
            if ($f['cmd'] === self::STATUS && isset($json['data']['dps']['1'])) {
                if ($json['data']['dps']['1'] === $on) return;
                break;
            }
        }
        throw new RuntimeException('zásuvka nepotvrdila přepnutí');
    }

    private function negotiate(): void {
        $localNonce = random_bytes(16);
        $this->sendRaw(self::SESS_KEY_NEG_START, $this->encrypt($this->localKey, $localNonce), $this->localKey);
        $f = $this->receive($this->localKey);
        $plain = $this->decrypt($this->localKey, $f['data']);
        if ($f['cmd'] !== self::SESS_KEY_NEG_RESP || $plain === null || strlen($plain) < 48) {
            throw new RuntimeException('vyjednání klíče selhalo (špatný localKey?)');
        }
        $remoteNonce = substr($plain, 0, 16);
        if (!hash_equals(hash_hmac('sha256', $localNonce, $this->localKey, true), substr($plain, 16, 32))) {
            throw new RuntimeException('zásuvka neověřila klíč');
        }
        $this->sendRaw(self::SESS_KEY_NEG_FINISH,
            $this->encrypt($this->localKey, hash_hmac('sha256', $remoteNonce, $this->localKey, true)), $this->localKey);
        $this->sessionKey = openssl_encrypt($localNonce ^ $remoteNonce, 'aes-128-ecb', $this->localKey,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
    }

    private function send(int $cmd, string $json): void {
        $this->sendRaw($cmd, $this->encrypt($this->sessionKey, $json), $this->sessionKey);
    }

    private function sendRaw(int $cmd, string $payload, string $hmacKey): void {
        $this->seq++;
        $body = pack('NNNN', self::PREFIX, $this->seq, $cmd, strlen($payload) + 36) . $payload;
        $frame = $body . hash_hmac('sha256', $body, $hmacKey, true) . pack('N', self::SUFFIX);
        if (@fwrite($this->sock, $frame) !== strlen($frame)) throw new RuntimeException('zápis do zásuvky selhal');
    }

    /** @return array{cmd:int, data:string} */
    private function receive(string $hmacKey): array {
        $head = $this->readExact(16);
        $h = unpack('Nprefix/Nseq/Ncmd/Nlen', $head);
        if ($h['prefix'] !== self::PREFIX || $h['len'] < 36 || $h['len'] > 4096) {
            throw new RuntimeException('neočekávaný rámec ze zásuvky');
        }
        $rest = $this->readExact($h['len']);
        $dataLen = $h['len'] - 36;
        $mac = hash_hmac('sha256', $head . substr($rest, 0, $dataLen), $hmacKey, true);
        if (!hash_equals($mac, substr($rest, $dataLen, 32))) throw new RuntimeException('neplatný podpis rámce');
        $data = substr($rest, 0, $dataLen);
        if ($dataLen % 16 === 4) $data = substr($data, 4);   // návratový kód před šifrovanými daty
        return ['cmd' => $h['cmd'], 'data' => $data];
    }

    private function decodePayload(string $data): ?array {
        if ($data === '') return null;
        $plain = $this->decrypt($this->sessionKey, $data);
        if ($plain === null) return null;
        if (strncmp($plain, '3.4', 3) === 0) $plain = substr($plain, self::PROTOCOL_HEADER_LEN);
        $json = json_decode($plain, true);
        return is_array($json) ? $json : null;
    }

    private function encrypt(string $key, string $data): string {
        return openssl_encrypt($data, 'aes-128-ecb', $key, OPENSSL_RAW_DATA);
    }

    private function decrypt(string $key, string $data): ?string {
        $plain = openssl_decrypt($data, 'aes-128-ecb', $key, OPENSSL_RAW_DATA);
        return $plain === false ? null : $plain;
    }

    private function readExact(int $n): string {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($this->sock, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->sock);
                throw new RuntimeException(!empty($meta['timed_out']) ? 'zásuvka neodpovídá (timeout)' : 'spojení přerušeno');
            }
            $buf .= $chunk;
        }
        return $buf;
    }
}
