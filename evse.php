<?php
// rpiSolax – logger a řízení wallboxu Solax X3-HAC (Modbus TCP).
// Běží jako služba (systemd/solax-evse.service) vedle solax.sh: každých `delay`
// sekund vyčte stav nabíjení a připíše řádek do logs/evse/raw/RRRR-MM-DD.csv.
// S log=0 (Mac) zapisovat ani řídit nebude, jen vypíše hodnoty na terminál.
//
// Řízení podle HDO (config.json → evse.control, plán z boiler.schedule.lowTariff):
// ve vysokém tarifu je wallbox v režimu Stop, v nízkém v původním režimu (Fast…).
// Stop ale nově připojené auto nezablokuje, proto pojistka: nabíjení bez povolení
// ve vysokém tarifu se hned zastaví příkazem (nejvýš 1× za minutu).
// 10 min před vysokým tarifem (když se nabíjí), při zastavení nabíjení a při
// připojení auta ve vysokém tarifu přijde notifikace s tlačítky [Nabíjet teď]
// (do konce vysokého tarifu) a [Nabíjet celý den] (do půlnoci). Tlačítko jde
// přes index.php?evse=<token> → logs/evse/control-request.json → tady se povolí
// a notifikace se na všech telefonech nahradí potvrzením. Přepíná se jen při
// změně tarifu nebo povolení – ruční zásah mezi tím vydrží.
//
// Mapa registrů podle integrace solax_modbus pro Home Assistant
// (plugin_solax_ev_charger.py, GEN2 = HAC), ověřeno proti živému wallboxu:
// příkaz 0x627 = 3 nabíjení zastaví a přepne režim 0x60D na Stop, 0x627 = 4
// ho rozjede a vrátí režim na Fast (auto se po zastavení samo probudí).
// Musí běžet i na PHP 7.4 (Raspberry).

declare(strict_types=1);

// Jen z příkazové řádky – přes web by nekonečná smyčka držela Apache proces
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/lib.php';   // readShellConf, lowTariffAt, ntfySend, evseActionToken

// Pořadí sloupců – MUSÍ sedět s EVSE_FIELDS v index.php
const EVSE_HEADER = 'timestamp,power,powerL1,powerL2,powerL3,currentL1,currentL2,currentL3,'
    . 'voltageL1,voltageL2,voltageL3,state,sessionEnergy,sessionStart,sessionDuration,'
    . 'totalEnergy,temp,maxCurrent';

$conf    = readShellConf(__DIR__ . '/solax.conf');
$host    = $conf['evseHost'] ?? '';
$unit    = (int)($conf['evseUnit'] ?? 1);
$delay   = max(1, (int)($conf['delay'] ?? 4));
$log     = (int)($conf['log'] ?? 0) === 1;
$logDir  = ($conf['logdir'] ?? '') !== '' ? $conf['logdir'] : __DIR__ . '/logs';

if ($host === '') {
    fwrite(STDERR, "evse.php: v solax.conf chybí evseHost\n");
    exit(1);
}

// Řízení podle HDO – jen na Pi (log=1) a se zapnutým evse.control.enabled
$config  = json_decode((string)@file_get_contents(__DIR__ . '/config.json'), true);
$config  = is_array($config) ? $config : [];
$control = null;
if ($log && !empty($config['evse']['control']['enabled'])) {
    $control = new EvseControl($config, $logDir);
    fwrite(STDERR, "evse.php: řízení podle HDO zapnuto\n");
}

$sock   = null;
$tid    = 0;
$failed = false;   // ať se výpadek do journalu hlásí jednou, ne každých 5 s

while (true) {
    try {
        if ($sock === null) $sock = mbConnect($host);
        // input 0x00–0x36: měření, stav, energie, začátek a délka nabíjení
        $in  = mbRead($sock, $tid, $unit, 4, 0x00, 0x37);
        // holding 0x61D: časový posun hodin wallboxu [min] (pro převod začátku nabíjení)
        $tz  = mbRead($sock, $tid, $unit, 3, 0x61D, 1);
        // holding 0x668: nastavený max. nabíjecí proud (pro škálování baru)
        $max = mbRead($sock, $tid, $unit, 3, 0x668, 1);
        if ($failed) { fwrite(STDERR, "evse.php: spojení s wallboxem obnoveno\n"); $failed = false; }

        $line = formatSample(time(), $in, $tz[0], $max[0]);
        if ($log) {
            appendCsv($logDir . '/evse/raw', $line);
        } else {
            echo EVSE_HEADER, "\n", $line, "\n\n";
        }

        if ($control !== null) {
            // holding 0x60D: režim nabíjení (0 Stop, 1 Fast, 2 ECO, 3 Green)
            $mode  = mbRead($sock, $tid, $unit, 3, 0x60D, 1);
            $write = function (int $addr, int $value) use ($sock, &$tid, $unit): void {
                mbWrite($sock, $tid, $unit, $addr, $value);
            };
            $control->step($in[0x1D], $mode[0], time(), $write);
        }
    } catch (RuntimeException $e) {
        if (!$failed) { fwrite(STDERR, 'evse.php: ' . $e->getMessage() . "\n"); $failed = true; }
        if ($sock !== null) { @fclose($sock); $sock = null; }
    }
    sleep($delay);
}

// ---------------------------------------------------------------------

/** Jeden řádek CSV ze surových registrů (desetinná tečka, bez locale). */
function formatSample(int $ts, array $r, int $tzRaw, int $maxRaw): string {
    $s16 = function (int $v): int { return $v > 32767 ? $v - 65536 : $v; };
    $u32 = function (int $lo, int $hi): int { return $hi * 65536 + $lo; };   // nižší slovo první

    // začátek nabíjení: sec, min, hod, den, měsíc, rok (2 číslice) v místním čase
    // wallboxu; na epoch převede posun jeho hodin (nezávisle na časové zóně PHP)
    $start = 0;
    if ($r[0x34] > 0 && $r[0x35] > 0) {
        $start = gmmktime($r[0x33], $r[0x32], $r[0x31], $r[0x35], $r[0x34], 2000 + $r[0x36]) - $s16($tzRaw) * 60;
    }

    $v = [
        $ts,
        $s16($r[0x0B]),                                   // výkon celkem [W]
        $s16($r[0x08]), $s16($r[0x09]), $s16($r[0x0A]),   // výkon L1–L3 [W]
        sprintf('%.2f', $s16($r[0x04]) / 100),            // proud L1–L3 [A]
        sprintf('%.2f', $s16($r[0x05]) / 100),
        sprintf('%.2f', $s16($r[0x06]) / 100),
        sprintf('%.1f', $r[0x00] / 100),                  // napětí L1–L3 [V]
        sprintf('%.1f', $r[0x01] / 100),
        sprintf('%.1f', $r[0x02] / 100),
        $r[0x1D],                                         // stav (0 volno, 2 nabíjí, 3 dokončeno…)
        sprintf('%.1f', $r[0x0F] / 10),                   // energie aktuálního/posledního nabití [kWh]
        $start,                                           // začátek nabití (epoch, 0 = žádné)
        $u32($r[0x2B], $r[0x2C]),                         // délka nabíjení [s]
        sprintf('%.1f', $u32($r[0x10], $r[0x11]) / 10),   // celkem nabito [kWh]
        $s16($r[0x1C]),                                   // teplota wallboxu [°C]
        sprintf('%.2f', $maxRaw / 100),                   // nastavený max. proud [A]
    ];
    return implode(',', $v);
}

function appendCsv(string $dir, string $line): void {
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $file = $dir . '/' . date('Y-m-d') . '.csv';
    if (!is_file($file)) file_put_contents($file, EVSE_HEADER . "\n");
    file_put_contents($file, $line . "\n", FILE_APPEND);
}

/** @return resource */
function mbConnect(string $host) {
    $sock = @fsockopen($host, 502, $errno, $errstr, 3.0);
    if (!$sock) throw new RuntimeException("nelze se připojit k $host:502 ($errstr)");
    stream_set_timeout($sock, 3);
    return $sock;
}

/** Modbus TCP čtení (FC3 holding / FC4 input), vrací pole 16bit hodnot. */
function mbRead($sock, int &$tid, int $unit, int $fc, int $addr, int $count): array {
    $tid = ($tid + 1) & 0xFFFF;
    fwrite($sock, pack('nnnCCnn', $tid, 0, 6, $unit, $fc, $addr, $count));
    $hdr = readExact($sock, 9);
    $h   = unpack('ntid/nproto/nlen/Cunit/Cfc/Cbytes', $hdr);
    if ($h['fc'] & 0x80) {
        throw new RuntimeException(sprintf('Modbus výjimka %d (FC%d, 0x%04X)', $h['bytes'], $fc, $addr));
    }
    if ($h['tid'] !== $tid || $h['bytes'] !== 2 * $count) {
        throw new RuntimeException('neočekávaná odpověď Modbus');
    }
    return array_values(unpack('n*', readExact($sock, $h['bytes'])));
}

/** Modbus TCP zápis jednoho holding registru (FC6); wallbox odpoví ozvěnou. */
function mbWrite($sock, int &$tid, int $unit, int $addr, int $value): void {
    $tid = ($tid + 1) & 0xFFFF;
    fwrite($sock, pack('nnnCCnn', $tid, 0, 6, $unit, 6, $addr, $value));
    $h = unpack('ntid/nproto/nlen/Cunit/Cfc', readExact($sock, 8));
    if ($h['fc'] & 0x80) {
        $code = unpack('C', readExact($sock, 1))[1];
        throw new RuntimeException(sprintf('Modbus výjimka %d (zápis 0x%04X = %d)', $code, $addr, $value));
    }
    $echo = unpack('naddr/nvalue', readExact($sock, 4));
    if ($h['tid'] !== $tid || $echo['addr'] !== $addr || $echo['value'] !== $value) {
        throw new RuntimeException(sprintf('wallbox nepotvrdil zápis 0x%04X = %d', $addr, $value));
    }
}

function readExact($sock, int $n): string {
    $buf = '';
    while (strlen($buf) < $n) {
        $chunk = fread($sock, $n - strlen($buf));
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($sock);
            throw new RuntimeException(!empty($meta['timed_out']) ? 'wallbox neodpovídá (timeout)' : 'spojení přerušeno');
        }
        $buf .= $chunk;
    }
    return $buf;
}

/**
 * Řízení wallboxu podle HDO s ručním povolením z notifikace.
 * Stav (povolení, režim k obnovení, odeslaná varování) drží v logs/evse/control.json,
 * aby přežil restart služby.
 */
final class EvseControl {
    private const STATE_CHARGING = 2;
    private const STATES_IDLE    = [0, 4, 5];   // Available, Faulted, Unavailable = auto nepřipojené / nejde nabíjet
    private const MODE_STOP      = 0;
    private const REG_MODE       = 0x60D;        // režim nabíjení
    private const REG_COMMAND    = 0x627;        // příkaz: 3 = zastavit, 4 = spustit
    private const VERIFY_AFTER_S = 20;           // kontrola, že wallbox zásah opravdu provedl
    private const GUARD_EVERY_S  = 60;           // pojistka zastavuje nabíjení bez povolení nejvýš 1× za minutu

    private array $sched;
    private array $ntfy;
    private string $secret;
    private string $actionUrl;
    private int $warnS;
    private string $stateFile;
    private string $requestFile;
    private array $st;
    private ?string $appliedKey = null;   // tarif + povolení, které už jsou na wallboxu nastavené
    private int $verifyAt = 0;
    private ?bool $prevConnected = null;
    private int $guardAt = 0;             // kdy pojistka naposledy zastavila nabíjení
    private string $askedSeq = '';        // poslední notifikace s tlačítky (ať pojistka neposílá další)
    private string $note = '';            // poslední hláška o plánu do journalu

    public function __construct(array $config, string $logDir) {
        $cfg               = $config['evse']['control'];
        $this->sched       = $config['boiler']['schedule'] ?? [];
        $this->ntfy        = $config['notify']['ntfy'] ?? [];
        $this->secret      = (string)($config['authSecret'] ?? '');
        $this->actionUrl   = rtrim((string)($cfg['actionUrl'] ?? ''), '/');
        $this->warnS       = 60 * max(1, (int)($cfg['warnMinutes'] ?? 10));
        $this->stateFile   = "$logDir/evse/control.json";
        $this->requestFile = "$logDir/evse/control-request.json";
        $st = json_decode((string)@file_get_contents($this->stateFile), true);
        $this->st = (is_array($st) ? $st : []) + ['overrideUntil' => 0, 'restoreMode' => 1, 'warned' => 0];
        if ($this->secret === '' || $this->actionUrl === '') {
            fwrite(STDERR, "evse.php: chybí authSecret nebo evse.control.actionUrl – notifikace budou bez tlačítek\n");
        }
    }

    /** Jeden krok řízení po každém vzorku. Chyby Modbusu propadnou ven (spojení se obnoví
     *  a krok se zopakuje), chyby ntfy se jen zapíšou do journalu. */
    public function step(int $state, int $mode, int $now, callable $write): void {
        $this->pickRequest($now);

        $plan = $this->sched ? lowTariffAt($this->sched, $now) : null;
        $note = $plan === null ? 'chybí platný plán HDO (boiler.schedule), wallbox neřídím' : '';
        if ($note !== $this->note) { if ($note !== '') fwrite(STDERR, "evse.php: $note\n"); $this->note = $note; }
        if ($plan === null) return;

        $charging  = $state === self::STATE_CHARGING;
        $connected = !in_array($state, self::STATES_IDLE, true);
        $allowed   = $plan['on'] || $this->st['overrideUntil'] > $now;

        // Začátek a konec vysokého tarifu, který právě běží nebo přijde jako další
        $highStart = $plan['on'] ? $plan['next'] : $plan['since'];
        $highEnd   = $plan['on'] ? lowTariffAt($this->sched, $plan['next'])['next'] : $plan['next'];
        $seq       = 'evse-' . $highStart;   // jedna notifikace na úsek vysokého tarifu

        $key = (int)$allowed . '|' . $plan['since'];
        if ($key !== $this->appliedKey) {
            $this->apply($allowed, $state, $mode, $write, false);
            $this->appliedKey = $key;
            $this->verifyAt   = $now + self::VERIFY_AFTER_S;
            if (!$allowed) $this->guardAt = $now;
            if (!$allowed && $charging) {
                $this->ask($seq, $highEnd, $now, 'Nabíjení zastaveno',
                    'Je vysoký tarif, auto se začne nabíjet v ' . $this->fmt($highEnd, $now) . '.');
            }
        } elseif ($this->verifyAt && $now >= $this->verifyAt) {
            $this->verifyAt = 0;
            $this->apply($allowed, $state, $mode, $write, true);
        } elseif (!$allowed && $charging && $now - $this->guardAt >= self::GUARD_EVERY_S) {
            // Pojistka: režim Stop nově připojené auto nezablokuje (ověřeno 2026-12-17 –
            // připojené ve vysokém tarifu se rozjelo), takže nabíjení bez povolení zastavit
            $this->guardAt = $now;
            $write(self::REG_COMMAND, 3);
            fwrite(STDERR, "evse.php: nabíjení bez povolení ve vysokém tarifu – zastavuji\n");
            if ($this->askedSeq !== $seq) {
                $this->ask($seq, $highEnd, $now, 'Nabíjení zastaveno',
                    'Je vysoký tarif, auto se začne nabíjet v ' . $this->fmt($highEnd, $now) . '.');
            }
        }

        // Varování před vysokým tarifem, když se nabíjí a nabíjení není povolené dál
        if ($plan['on'] && $charging && $plan['next'] - $now <= $this->warnS
            && $this->st['overrideUntil'] < $highEnd && $this->st['warned'] !== $highStart) {
            $this->st['warned'] = $highStart;
            $this->save();
            $this->ask($seq, $highEnd, $now, 'Blíží se vysoký tarif',
                'V ' . $this->fmt($highStart, $now) . ' se nabíjení auta zastaví a pokračuje v '
                . $this->fmt($highEnd, $now) . '.');
        }

        // Auto připojené ve vysokém tarifu – nenabíjí se, zeptat se
        if (!$allowed && $connected && $this->prevConnected === false) {
            $this->ask($seq, $highEnd, $now, 'Auto připojeno, nenabíjí se',
                'Je vysoký tarif, auto se začne nabíjet v ' . $this->fmt($highEnd, $now) . '.');
        }
        $this->prevConnected = $connected;
    }

    /** Nastaví wallbox: zakázáno = zastavit nabíjení a režim Stop, povoleno = vrátit
     *  původní režim (a s připojeným autem rozjet nabíjení). Při kontrole ($verify)
     *  zapisuje režim přímo, kdyby příkaz sám nestačil. */
    private function apply(bool $allowed, int $state, int $mode, callable $write, bool $verify): void {
        if (!$allowed) {
            if ($mode !== self::MODE_STOP && $mode !== $this->st['restoreMode']) {
                $this->st['restoreMode'] = $mode;
                $this->save();
            }
            if ($state === self::STATE_CHARGING) {
                $write(self::REG_COMMAND, 3);
                fwrite(STDERR, 'evse.php: vysoký tarif – zastavuji nabíjení' . ($verify ? ' (opakovaně)' : '') . "\n");
            } elseif ($mode !== self::MODE_STOP) {
                $write(self::REG_MODE, self::MODE_STOP);
                fwrite(STDERR, "evse.php: vysoký tarif – režim Stop\n");
            }
        } elseif ($mode === self::MODE_STOP) {
            if (!$verify && !in_array($state, self::STATES_IDLE, true)) {
                $write(self::REG_COMMAND, 4);
                fwrite(STDERR, "evse.php: nabíjení povoleno – spouštím\n");
            } else {
                $write(self::REG_MODE, (int)$this->st['restoreMode']);
                fwrite(STDERR, 'evse.php: nabíjení povoleno – režim ' . $this->st['restoreMode'] . "\n");
            }
        }
    }

    /** Převezme povolení z tlačítka v notifikaci (zapisuje ho index.php) a potvrdí ho. */
    private function pickRequest(int $now): void {
        if (!is_file($this->requestFile)) return;
        $req = json_decode((string)@file_get_contents($this->requestFile), true);
        @unlink($this->requestFile);
        if (!is_array($req) || (int)($req['until'] ?? 0) <= $now) return;
        $until = (int)$req['until'];
        $this->st['overrideUntil'] = max((int)$this->st['overrideUntil'], $until);
        $this->save();
        fwrite(STDERR, 'evse.php: nabíjení povoleno z notifikace do ' . date('j.n. H:i', $until) . "\n");
        $this->notify('Nabíjení povoleno', 'Auto se nabíjí bez ohledu na tarif do '
            . $this->fmt($until, $now) . '.', 3, ['white_check_mark'], ['sequence_id' => (string)($req['seq'] ?? '')]);
    }

    /** Notifikace s tlačítky. Stejné $seq nahradí předchozí notifikaci téhož úseku. */
    private function ask(string $seq, int $highEnd, int $now, string $title, string $body): void {
        $this->askedSeq = $seq;
        $actions = [];
        if ($this->secret !== '' && $this->actionUrl !== '') {
            $midnight = strtotime('tomorrow', $now);
            $actions[] = $this->action('Nabíjet teď', $highEnd, $seq);
            if ($midnight > $highEnd) $actions[] = $this->action('Nabíjet celý den', $midnight, $seq);
        }
        $this->notify($title, $body, 4, ['electric_plug'], ['sequence_id' => $seq, 'actions' => $actions]);
    }

    private function action(string $label, int $until, string $seq): array {
        return ['action' => 'http', 'label' => $label, 'method' => 'POST', 'clear' => true,
                'url' => $this->actionUrl . '?evse=' . evseActionToken($this->secret, $until, $seq)];
    }

    private function notify(string $title, string $body, int $priority, array $tags, array $extra): void {
        if (($extra['sequence_id'] ?? '') === '') unset($extra['sequence_id']);
        try {
            ntfySend($this->ntfy, $title, $body, $priority, $tags, $extra);
        } catch (RuntimeException $e) {
            fwrite(STDERR, 'evse.php: ' . $e->getMessage() . "\n");
        }
    }

    /** Čas česky: „16:00", „půlnoci", jiný den „18. 12. 9:00". */
    private function fmt(int $ts, int $now): string {
        if ($ts === strtotime('tomorrow', $now)) return 'půlnoci';
        return date('Y-m-d', $ts) === date('Y-m-d', $now) ? date('G:i', $ts) : date('j. n. G:i', $ts);
    }

    private function save(): void {
        @file_put_contents($this->stateFile . '.tmp', json_encode($this->st) . "\n");
        @rename($this->stateFile . '.tmp', $this->stateFile);
    }
}
