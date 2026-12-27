<?php
// rpiSolax – osvětlení kurníku chytrou žárovkou Tuya (lokální protokol 3.5).
// Běží jako služba (systemd/solax-coop.service). Pevný denní plán z config.json →
// coop.schedule (viz coopScheduleAt v lib.php): ráno se žárovka postupně rozsvítí
// (on[0] → on[1]), večer postupně zhasne (off[0] → off[1]). Svítí teplou bílou.
//
// Žárovka sama plynulý náběh neumí – během náběhu jí služba každých `rampStepS`
// sekund pošle nový jas. Mimo náběhy každých `checkS` sekund stav přečte a
// případně opraví (po výpadku proudu se žárovka rozsvítí naplno, ruční zásah
// z appky Tuya vydrží nejvýš do další kontroly).
//
// Stav pro web zapisuje do logs/coop/state.json (bez historie).
// S log=0 (Mac) nic nepřepíná ani nezapisuje, jen vypisuje plán a stav žárovky.
//
// Adresa a klíč v config.json → "coop": { ip, deviceId, localKey, version, ... }.
// Musí běžet i na PHP 7.4 (Raspberry).

declare(strict_types=1);

// Jen z příkazové řádky – přes web by nekonečná smyčka držela Apache proces
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/lib.php';   // readShellConf, coopScheduleAt

// DP žárovky (Tuya, kategorie dj)
const DP_SWITCH = '20';
const DP_MODE   = '21';   // white / colour / scene
const DP_BRIGHT = '22';   // 10–1000
const DP_TEMP   = '23';   // 0 (teplá) – 1000 (studená)
const BRIGHT_MIN = 10;
const BRIGHT_MAX = 1000;
// Jas podle plánu jde po křivce level^GAMMA – oko vnímá změnu dole mnohem víc
// než nahoře, lineární náběh by vypadal jako rychlé rozsvícení a dlouhé nic.
const GAMMA = 2.0;

$conf   = readShellConf(__DIR__ . '/solax.conf');
$config = json_decode((string)@file_get_contents(__DIR__ . '/config.json'), true);
$cfg    = is_array($config) ? ($config['coop'] ?? []) : [];
$log    = (int)($conf['log'] ?? 0) === 1;
$logDir = ($conf['logdir'] ?? '') !== '' ? $conf['logdir'] : __DIR__ . '/logs';
$sched  = is_array($cfg['schedule'] ?? null) ? $cfg['schedule'] : [];
$temp   = max(0, min(1000, (int)($cfg['temp'] ?? 0)));
$rampS  = max(5, (int)($cfg['rampStepS'] ?? 10));
$checkS = max(15, (int)($cfg['checkS'] ?? 60));

if (($cfg['ip'] ?? '') === '' || strlen($cfg['localKey'] ?? '') !== 16) {
    fwrite(STDERR, "coop.php: v config.json chybí coop.ip nebo 16znakový coop.localKey\n");
    exit(1);
}
if (($cfg['version'] ?? '3.5') !== '3.5') {
    fwrite(STDERR, "coop.php: podporovaný je jen protokol Tuya 3.5\n");
    exit(1);
}
if (coopScheduleAt($sched, time()) === null) {
    fwrite(STDERR, "coop.php: v config.json chybí platný coop.schedule (on/off)\n");
    exit(1);
}

$failed    = false;   // ať se výpadek do journalu hlásí jednou, ne každou minutu
$lastPhase = null;
$lastSeen  = 0;
$lastDps   = [];

while (true) {
    $plan = coopScheduleAt($sched, time());
    if ($plan['phase'] !== $lastPhase) {
        fwrite(STDERR, 'coop.php: ' . ['up' => 'rozsvěcím', 'on' => 'svítí naplno', 'down' => 'zhasínám',
            'off' => 'zhasnuto'][$plan['phase']] . ', další změna ' . date('j.n. H:i', $plan['next']) . "\n");
        $lastPhase = $plan['phase'];
    }
    $want = wantedDps($plan['level'], $temp);
    try {
        $bulb = new TuyaBulb($cfg['ip'], $cfg['localKey']);
        try {
            $dps  = $bulb->query();
            $diff = dpsDiff($dps, $want);
            if ($diff && $log) {
                // v náběhu se jas mění každý krok – do journalu jen opravy mimo náběh
                if ($plan['phase'] === 'on' || $plan['phase'] === 'off') {
                    fwrite(STDERR, 'coop.php: opravuji stav žárovky ' . json_encode($diff) . "\n");
                }
                $bulb->control($diff);
                $dps = array_replace($dps, $diff);
            }
        } finally {
            $bulb->close();
        }
        if ($failed) { fwrite(STDERR, "coop.php: spojení se žárovkou obnoveno\n"); $failed = false; }
        $lastSeen = time();
        $lastDps  = $dps;
        if (!$log) echo date('H:i:s'), ' ', $plan['phase'], ' level ', round($plan['level'], 3),
            ' chci ', json_encode($want), ' má ', json_encode($dps), "\n";
    } catch (RuntimeException $e) {
        if (!$failed) { fwrite(STDERR, 'coop.php: ' . $e->getMessage() . "\n"); $failed = true; }
    }
    if ($log) {
        writeState($logDir, [
            'ts'       => time(),
            'online'   => !$failed,
            'lastSeen' => $lastSeen,
            'switch'   => !empty($lastDps[DP_SWITCH]),
            'bright'   => (int)($lastDps[DP_BRIGHT] ?? 0),
            'mode'     => (string)($lastDps[DP_MODE] ?? ''),
            'temp'     => (int)($lastDps[DP_TEMP] ?? 0),
        ]);
    }
    // v náběhu krok po rampStepS, jinak kontrola po checkS – ale začátek fáze nepropásnout
    $sleep = ($plan['phase'] === 'up' || $plan['phase'] === 'down') ? $rampS : $checkS;
    sleep(max(1, min($sleep, $plan['next'] - time())));
}

// ---------------------------------------------------------------------

/** Požadované DP pro podíl jasu 0..1: 0 = vypnuto, jinak teplá bílá s jasem po křivce. */
function wantedDps(float $level, int $temp): array {
    if ($level <= 0) return [DP_SWITCH => false];
    $bright = (int)round(BRIGHT_MIN + (BRIGHT_MAX - BRIGHT_MIN) * pow(min(1.0, $level), GAMMA));
    return [DP_SWITCH => true, DP_MODE => 'white', DP_BRIGHT => $bright, DP_TEMP => $temp];
}

/** DP, které je potřeba poslat, aby žárovka odpovídala $want. U vypnuté žárovky na
 *  režimu a jasu nezáleží. */
function dpsDiff(array $dps, array $want): array {
    $diff = [];
    foreach ($want as $id => $v) {
        if (($dps[$id] ?? null) !== $v) $diff[$id] = $v;
    }
    return $diff;
}

/** Stav pro web (logs/coop/state.json). */
function writeState(string $logDir, array $state): void {
    $file = "$logDir/coop/state.json";
    if (!is_dir(dirname($file))) @mkdir(dirname($file), 0775, true);
    @file_put_contents("$file.tmp", json_encode($state) . "\n");
    @rename("$file.tmp", $file);
}

/**
 * Minimální klient lokálního protokolu Tuya 3.5: vyjednání session klíče
 * (HMAC-SHA256), dotaz na stav a nastavení DP. Vše šifrované AES-128-GCM.
 * Rámec: 00006699 | 0000 | seq | cmd | délka | IV(12) | šifrovaná data | tag(16) | 00009966,
 * délka = IV + data + tag, hlavička bez prefixu (14 B) je AAD.
 * Odpovědi žárovky mají v šifrovaných datech na začátku 4bajtový návratový kód.
 */
final class TuyaBulb {
    private const PREFIX = 0x00006699;
    private const SUFFIX = 0x00009966;
    private const SESS_KEY_NEG_START  = 0x03;
    private const SESS_KEY_NEG_RESP   = 0x04;
    private const SESS_KEY_NEG_FINISH = 0x05;
    private const STATUS              = 0x08;   // push změněných DP od žárovky
    private const CONTROL_NEW         = 0x0D;
    private const DP_QUERY_NEW        = 0x10;

    /** @var resource */
    private $sock;
    private string $localKey;
    private string $sessionKey = '';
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

    /** Aktuální DP žárovky (pole 'id' => hodnota). */
    public function query(): array {
        $this->send(self::DP_QUERY_NEW, '{}', $this->sessionKey);
        for ($i = 0; $i < 10; $i++) {   // mezi tím můžou přijít pushe
            $f = $this->receive($this->sessionKey);
            $json = self::json($f['plain']);
            if ($f['cmd'] === self::DP_QUERY_NEW && isset($json['dps'])) return $json['dps'];
        }
        throw new RuntimeException('žárovka neposlala stav');
    }

    /** Nastaví DP a počká, až je žárovka potvrdí. */
    public function control(array $dps): void {
        $json = json_encode(['protocol' => 5, 't' => time(), 'data' => ['dps' => (object)$dps]]);
        // CONTROL_NEW nese na rozdíl od dotazů hlavičku verze uvnitř šifrovaných dat
        $this->send(self::CONTROL_NEW, '3.5' . str_repeat("\0", 12) . $json, $this->sessionKey);
        for ($i = 0; $i < 10; $i++) {
            $f = $this->receive($this->sessionKey);
            $json = self::json($f['plain']);
            if ($f['cmd'] === self::STATUS && isset($json['data']['dps'])) {
                if (array_intersect_key($dps, $json['data']['dps'])) return;
            }
        }
        throw new RuntimeException('žárovka nepotvrdila nastavení');
    }

    private function negotiate(): void {
        $localNonce = random_bytes(16);
        $this->send(self::SESS_KEY_NEG_START, $localNonce, $this->localKey);
        $f = $this->receive($this->localKey);
        $plain = substr($f['plain'], 4);   // bez návratového kódu
        if ($f['cmd'] !== self::SESS_KEY_NEG_RESP || strlen($plain) < 48) {
            throw new RuntimeException('vyjednání klíče selhalo');
        }
        $remoteNonce = substr($plain, 0, 16);
        if (!hash_equals(hash_hmac('sha256', $localNonce, $this->localKey, true), substr($plain, 16, 32))) {
            throw new RuntimeException('žárovka neověřila klíč');
        }
        $this->send(self::SESS_KEY_NEG_FINISH, hash_hmac('sha256', $remoteNonce, $this->localKey, true), $this->localKey);
        // session klíč = GCM šifra XORu obou nonce (IV = prvních 12 B lokálního nonce), bez tagu
        $this->sessionKey = (string)openssl_encrypt($localNonce ^ $remoteNonce, 'aes-128-gcm', $this->localKey,
            OPENSSL_RAW_DATA, substr($localNonce, 0, 12), $tag);
    }

    private function send(int $cmd, string $plain, string $key): void {
        $this->seq++;
        $iv = random_bytes(12);
        $header = pack('NnNNN', self::PREFIX, 0, $this->seq, $cmd, 12 + strlen($plain) + 16);
        $ct = openssl_encrypt($plain, 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, substr($header, 4));
        $frame = $header . $iv . $ct . $tag . pack('N', self::SUFFIX);
        if (@fwrite($this->sock, $frame) !== strlen($frame)) throw new RuntimeException('zápis do žárovky selhal');
    }

    /** @return array{cmd:int, plain:string} */
    private function receive(string $key): array {
        $header = $this->readExact(18);
        $h = unpack('Nprefix/nunk/Nseq/Ncmd/Nlen', $header);
        if ($h['prefix'] !== self::PREFIX || $h['len'] < 28 || $h['len'] > 4096) {
            throw new RuntimeException('neočekávaný rámec ze žárovky');
        }
        $body = $this->readExact($h['len'] + 4);
        $plain = openssl_decrypt(substr($body, 12, $h['len'] - 28), 'aes-128-gcm', $key, OPENSSL_RAW_DATA,
            substr($body, 0, 12), substr($body, $h['len'] - 16, 16), substr($header, 4));
        if ($plain === false) throw new RuntimeException('nelze dešifrovat odpověď (špatný localKey?)');
        return ['cmd' => $h['cmd'], 'plain' => $plain];
    }

    /** JSON z odpovědi – před ním může být návratový kód a hlavička verze. */
    private static function json(string $plain): ?array {
        $p = strpos($plain, '{');
        if ($p === false) return null;
        $json = json_decode(substr($plain, $p), true);
        return is_array($json) ? $json : null;
    }

    private function readExact(int $n): string {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($this->sock, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->sock);
                throw new RuntimeException(!empty($meta['timed_out']) ? 'žárovka neodpovídá (timeout)' : 'spojení přerušeno');
            }
            $buf .= $chunk;
        }
        return $buf;
    }
}
