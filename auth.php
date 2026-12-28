<?php
// rpiSolax – přihlášení e-mailem a trvale přihlášená zařízení (bez hesel).
//
// Přihlášení: uživatel zadá e-mail ze seznamu config.json → users a dostane mail
// s jednorázovým odkazem a 6místným kódem (platí AUTH_REQUEST_TTL). Odkaz otevře
// stránku s tlačítkem „Přihlásit toto zařízení“ (přihlásí až klik – skenery
// odkazů v poště ho tak nespotřebují). Kód se zadává v prohlížeči, který o mail
// požádal (je vázaný na jeho session), pro případ „mail čtu jinde“.
//
// Zařízení: každé přihlášení = záznam v logs/auth/devices.json (uživatel, popis
// z User-Agentu, kdy vzniklo a kdy bylo naposledy použité). Cookie nese ID a
// tajemství, na serveru je jen jeho hash. Cookie se při používání prodlužuje,
// nepoužité zařízení se po AUTH_DEVICE_IDLE smaže. Odhlásit jde každé zvlášť.
//
// Odesílatel a veřejná adresa pro odkaz: config.json → auth.mailFrom, auth.publicUrl.
//
// Nouzová cesta, kdyby mail nešel (spouštět jako www-data kvůli právům k logs/auth):
//   sudo -u www-data php auth.php login-link <e-mail>    vypíše přihlašovací odkaz
//   sudo -u www-data php auth.php devices                seznam zařízení
//
// Musí běžet i na PHP 7.4 (Raspberry).

declare(strict_types=1);

require_once __DIR__ . '/lib.php';   // base64UrlEncode, readShellConf

const AUTH_COOKIE        = 'solax_auth';
const AUTH_REQUEST_TTL   = 15 * 60;        // platnost odkazu a kódu z mailu
const AUTH_CODE_ATTEMPTS = 5;              // špatných kódů, než žádost propadne
const AUTH_CODE_FAILS_DAY = 10;            // špatných kódů uživatele za 24 h, pak platí jen odkaz
const AUTH_COOKIE_TTL    = 400 * 86400;    // strop prohlížečů pro platnost cookie
const AUTH_DEVICE_IDLE   = 365 * 86400;    // nepoužívané zařízení se pak smaže
const AUTH_TOUCH_S       = 3600;           // „naposledy použito“ se zapisuje nejvýš po hodině
const AUTH_LIMIT_WINDOW  = 15 * 60;        // okno pro limit IP a adresa + IP
const AUTH_LIMIT_IP      = 5;              // žádostí z jedné IP za okno (všechny adresy)
const AUTH_LIMIT_USER_IP = 3;              // mailů na adresu z jedné IP za okno
const AUTH_LIMIT_USER_WINDOW = 3600;       // okno pro celkový strop na adresu
const AUTH_LIMIT_USER    = 10;             // mailů na adresu celkem za hodinu
const AUTH_MSMTP         = '/usr/bin/msmtp';

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    authCli(array_slice($argv, 1));
    exit;
}

// ---------------------------------------------------------------------
//  Úložiště (JSON pod zámkem)
// ---------------------------------------------------------------------

/** Načte JSON, předá ho $fn ke změně a zapíše zpět – pod výhradním zámkem v souboru
 *  .lock. Zápis je atomický (dočasný soubor + rename), takže čtenář nikdy neuvidí
 *  rozepsaný nebo prázdný soubor. Nečitelné úložiště ani selhání json_encode
 *  soubor nepřepíšou (výjimka). Vrací, co vrátí $fn. */
function authUpdate(string $file, callable $fn) {
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $old  = umask(0077);
    $lock = @fopen("$file.lock", 'c');
    umask($old);
    if (!$lock) throw new RuntimeException("nelze otevřít $file.lock");
    try {
        flock($lock, LOCK_EX);
        $data   = authRead($file);
        $result = $fn($data);
        $json   = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) throw new RuntimeException("nelze zakódovat $file: " . json_last_error_msg());
        $tmp = "$file.tmp" . bin2hex(random_bytes(4));
        $old = umask(0077);
        $ok  = @file_put_contents($tmp, $json . "\n") !== false;
        umask($old);
        if (!$ok || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException("nelze zapsat $file");
        }
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Jen čtení JSON. Chybějící soubor = prázdné pole; nečitelný nebo poškozený soubor
 *  = výjimka (dočasná chyba – volající nesmí kvůli ní nikoho odhlásit). */
function authRead(string $file): array {
    if (!file_exists($file)) return [];
    $raw = @file_get_contents($file);
    if ($raw === false) throw new RuntimeException("nelze číst $file");
    $data = json_decode($raw, true);
    if (!is_array($data)) throw new RuntimeException("poškozený $file");
    return $data;
}

function authRequestsFile(string $logDir): string { return "$logDir/auth/requests.json"; }
function authDevicesFile(string $logDir): string  { return "$logDir/auth/devices.json"; }

/** Uživatel z config.json → users podle e-mailu (bez ohledu na velikost písmen), jinak null. */
function authFindUser(array $config, string $email): ?array {
    $email = strtolower(trim($email));
    if ($email === '') return null;
    foreach ($config['users'] ?? [] as $u) {
        if (strtolower((string)($u['user'] ?? '')) === $email) return $u;
    }
    return null;
}

// ---------------------------------------------------------------------
//  Žádost o přihlášení (odkaz + kód)
// ---------------------------------------------------------------------

/** Založí žádost o přihlášení – pro známou i neznámou adresu stejně, ať se z chování
 *  nedá poznat, kdo je uživatel ($user = null: návnada s kódem, který nikdy neprojde).
 *  Vrací ['id', 'link' (token do URL), 'code', 'send' => poslat mail?]. Mail se
 *  nepošle neznámé adrese ani nad limit (adresa + IP, celkový strop na adresu).
 *  Odmítnuté žádosti se do limitu adresy nepočítají, takže cizí pokusy nemůžou
 *  uživateli mail zablokovat. Výjimka 'limit-ip' = moc žádostí z jedné IP (u všech
 *  adres). $cli = nouzový příkaz na Pi, bez limitů. */
function authCreateRequest(string $logDir, ?string $user, string $ip, bool $cli = false): array {
    $now    = time();
    $id     = bin2hex(random_bytes(8));
    $secret = base64UrlEncode(random_bytes(24));
    $code   = sprintf('%06d', random_int(0, 999999));
    $ipHash = hash('sha256', $ip);
    return authUpdate(authRequestsFile($logDir), function (array &$d) use ($now, $id, $secret, $code, $ipHash, $user, $cli) {
        $d['requests'] = array_filter($d['requests'] ?? [], function ($r) use ($now) { return $r['exp'] > $now; });
        $d['sent'] = array_values(array_filter($d['sent'] ?? [], function ($s) use ($now) {
            return $s['ts'] > $now - AUTH_LIMIT_USER_WINDOW;
        }));
        $count = function (callable $match) use ($d) { return count(array_filter($d['sent'], $match)); };
        $send = $user !== null;
        if (!$cli) {
            $byIp = $count(function ($s) use ($ipHash, $now) {
                return $s['ip'] === $ipHash && $s['ts'] > $now - AUTH_LIMIT_WINDOW;
            });
            if ($byIp >= AUTH_LIMIT_IP) throw new RuntimeException('limit-ip');
            if ($send) {
                $byUserIp = $count(function ($s) use ($ipHash, $user, $now) {
                    return !empty($s['sent']) && $s['user'] === $user && $s['ip'] === $ipHash
                        && $s['ts'] > $now - AUTH_LIMIT_WINDOW;
                });
                $byUser = $count(function ($s) use ($user) { return !empty($s['sent']) && $s['user'] === $user; });
                $send = $byUserIp < AUTH_LIMIT_USER_IP && $byUser < AUTH_LIMIT_USER;
            }
            $d['sent'][] = ['ts' => $now, 'ip' => $ipHash, 'user' => $user, 'sent' => $send];
        }
        $d['requests'][$id] = [
            'user'     => $send ? $user : null,
            'link'     => hash('sha256', $send ? $secret : random_bytes(16)),
            'code'     => $send ? hash_hmac('sha256', $code, $id) : '',
            'exp'      => $now + AUTH_REQUEST_TTL,
            'attempts' => 0,
        ];
        return ['id' => $id, 'link' => "$id.$secret", 'code' => $code, 'send' => $send];
    });
}

/** Ověří token z odkazu, aniž by ho spotřeboval (stránka s tlačítkem). Vrací uživatele, nebo null. */
function authPeekLink(string $logDir, string $token): ?string {
    [$id, $secret] = explode('.', $token, 2) + [1 => ''];
    $r = authRead(authRequestsFile($logDir))['requests'][$id] ?? null;
    if (!$r || $r['exp'] <= time() || !hash_equals($r['link'], hash('sha256', $secret))) return null;
    return $r['user'];
}

/** Spotřebuje token z odkazu (jednorázový). Vrací uživatele, nebo null. */
function authConsumeLink(string $logDir, string $token): ?string {
    [$id, $secret] = explode('.', $token, 2) + [1 => ''];
    return authUpdate(authRequestsFile($logDir), function (array &$d) use ($id, $secret) {
        $r = $d['requests'][$id] ?? null;
        if (!$r || $r['exp'] <= time() || !hash_equals($r['link'], hash('sha256', $secret))) return null;
        unset($d['requests'][$id]);
        return $r['user'];
    });
}

/** Ověří kód k žádosti $id (té, kterou založila tato session). Vrací uživatele, nebo
 *  null – špatný kód, propadlá žádost i návnada vypadají stejně. Po AUTH_CODE_ATTEMPTS
 *  špatných kódech žádost propadne; po AUTH_CODE_FAILS_DAY špatných kódech za den
 *  přestanou kódy uživatele platit úplně (zbude odkaz z mailu, ten uhodnout nejde). */
function authCheckCode(string $logDir, string $id, string $code): ?string {
    $code = (string)preg_replace('/\D/', '', $code);
    return authUpdate(authRequestsFile($logDir), function (array &$d) use ($id, $code) {
        $now = time();
        $d['fails'] = array_values(array_filter($d['fails'] ?? [], function ($f) use ($now) {
            return $f['ts'] > $now - 86400;
        }));
        $r = $d['requests'][$id] ?? null;
        if (!$r || $r['exp'] <= $now) return null;
        $user  = $r['user'];
        $fails = count(array_filter($d['fails'], function ($f) use ($user) { return $f['user'] === $user; }));
        if ($user !== null && $fails < AUTH_CODE_FAILS_DAY && hash_equals($r['code'], hash_hmac('sha256', $code, $id))) {
            unset($d['requests'][$id]);
            return $user;
        }
        if ($user !== null) $d['fails'][] = ['ts' => $now, 'user' => $user];
        if (++$d['requests'][$id]['attempts'] >= AUTH_CODE_ATTEMPTS) unset($d['requests'][$id]);
        return null;
    });
}

// ---------------------------------------------------------------------
//  Zařízení
// ---------------------------------------------------------------------

/** Zaregistruje přihlášené zařízení. Vrací ['id', 'cookie' (hodnota cookie)]. */
function authCreateDevice(string $logDir, string $user, string $userAgent): array {
    $id     = bin2hex(random_bytes(8));
    $secret = base64UrlEncode(random_bytes(32));
    $now    = time();
    authUpdate(authDevicesFile($logDir), function (array &$d) use ($id, $secret, $now, $user, $userAgent) {
        $d = array_filter($d, function ($dev) use ($now) { return $dev['lastSeen'] > $now - AUTH_DEVICE_IDLE; });
        $d[$id] = [
            'user'     => $user,
            'secret'   => hash('sha256', $secret),
            'label'    => authDeviceLabel($userAgent),
            'created'  => $now,
            'lastSeen' => $now,
        ];
    });
    return ['id' => $id, 'cookie' => "$id.$secret"];
}

/** Zařízení podle hodnoty cookie, jen když platí a jeho uživatel pořád existuje.
 *  Vrací ['id', 'user', 'admin', 'lastSeen'], jinak null. */
function authVerifyCookie(string $logDir, array $config, string $cookie): ?array {
    [$id, $secret] = explode('.', $cookie, 2) + [1 => ''];
    $dev = authRead(authDevicesFile($logDir))[$id] ?? null;
    if (!$dev || !hash_equals($dev['secret'], hash('sha256', $secret))) return null;
    if ($dev['lastSeen'] <= time() - AUTH_DEVICE_IDLE) return null;
    $u = authFindUser($config, $dev['user']);
    if (!$u) return null;
    return ['id' => (string)$id, 'user' => $u['user'], 'admin' => !empty($u['admin']), 'lastSeen' => $dev['lastSeen']];
}

/** Záznam zařízení, pokud ho mezitím nikdo neodhlásil; jinak null. */
function authDeviceAlive(string $logDir, string $id): ?array {
    return authRead(authDevicesFile($logDir))[$id] ?? null;
}

/** Zapíše „naposledy použito“. */
function authTouchDevice(string $logDir, string $id): void {
    authUpdate(authDevicesFile($logDir), function (array &$d) use ($id) {
        if (isset($d[$id])) $d[$id]['lastSeen'] = time();
    });
}

/** Odhlásí zařízení. $byUser smí odhlásit jen svá, admin všechna. */
function authRevokeDevice(string $logDir, string $id, string $byUser, bool $admin): bool {
    return authUpdate(authDevicesFile($logDir), function (array &$d) use ($id, $byUser, $admin) {
        if (!isset($d[$id]) || (!$admin && $d[$id]['user'] !== $byUser)) return false;
        unset($d[$id]);
        return true;
    });
}

/** Seznam zařízení (všech pro admina, jinak jen vlastních), nejdřív naposledy použitá. */
function authListDevices(string $logDir, string $user, bool $admin): array {
    $list = [];
    foreach (authRead(authDevicesFile($logDir)) as $id => $dev) {
        if (!$admin && $dev['user'] !== $user) continue;
        $list[] = ['id' => (string)$id] + $dev;
    }
    usort($list, function ($a, $b) { return $b['lastSeen'] <=> $a['lastSeen']; });
    return $list;
}

/** Popis zařízení z User-Agentu: „Chrome · Android“, „Safari · iPhone“… */
function authDeviceLabel(string $ua): string {
    $os = 'neznámé zařízení';
    foreach ([
        '/SMART-TV|SmartTV|Tizen|Web0S|webOS|BRAVIA|Android TV|GoogleTV/i' => 'televize',
        '/iPhone/'    => 'iPhone',
        '/iPad/'      => 'iPad',
        '/Android/'   => 'Android',
        '/Macintosh/' => 'Mac',
        '/Windows/'   => 'Windows',
        '/CrOS/'      => 'Chromebook',
        '/Linux/'     => 'Linux',
    ] as $re => $name) {
        if (preg_match($re, $ua)) { $os = $name; break; }
    }
    $browser = '';
    foreach ([
        '/Edg\//'           => 'Edge',
        '/SamsungBrowser/'  => 'Samsung Internet',
        '/OPR\/|Opera/'     => 'Opera',
        '/Firefox\/|FxiOS/' => 'Firefox',
        '/Chrome\/|CriOS/'  => 'Chrome',
        '/Safari\//'        => 'Safari',
    ] as $re => $name) {
        if (preg_match($re, $ua)) { $browser = $name; break; }
    }
    return $browser !== '' ? "$browser · $os" : $os;
}

// ---------------------------------------------------------------------
//  Mail
// ---------------------------------------------------------------------

/** Pošle přihlašovací mail přes msmtp. Vrací true, když ho SMTP server přijal. */
function authSendLoginMail(array $config, string $to, string $link, string $code): bool {
    $from = (string)($config['auth']['mailFrom'] ?? '');
    // is_executable() tu nejde – open_basedir poolu /usr/bin nepouští; selhání pozná proc_open
    if ($from === '' || preg_match('/[\r\n]/', $to)) return false;
    $min  = intdiv(AUTH_REQUEST_TTL, 60);
    $body = "Přihlášení do Solax FVE\n\n"
          . "Přihlásit zařízení, na kterém mail čteš:\n$link\n"
          . "(odkaz otevře stránku s tlačítkem „Přihlásit toto zařízení“)\n\n"
          . "Nebo zadej kód v okně, kde přihlášení začalo:\n\n    "
          . substr($code, 0, 3) . ' ' . substr($code, 3) . "\n\n"
          . "Odkaz i kód platí $min minut a jen jednou.\n"
          . "Pokud o přihlášení nevíš, mail ignoruj.\n";
    $mail = "To: $to\n"
          . "From: Solax FVE <$from>\n"
          . 'Subject: =?UTF-8?B?' . base64_encode("Přihlášení do Solax FVE – kód $code") . "?=\n"
          . "MIME-Version: 1.0\n"
          . "Content-Type: text/plain; charset=UTF-8\n"
          . "Content-Transfer-Encoding: 8bit\n\n"
          . $body;
    // logfile z /etc/msmtprc (~/.msmtp.log) by uživatel bez domova nezapsal → log do syslogu
    $proc = proc_open([AUTH_MSMTP, '--logfile=', '--syslog=on', '-t'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) return false;
    fwrite($pipes[0], $mail);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    if ($exit !== 0) error_log("rpiSolax auth: msmtp skončil s kódem $exit: " . trim($err));
    return $exit === 0;
}

/** Veřejná adresa dashboardu pro odkaz v mailu (config.json → auth.publicUrl). */
function authPublicUrl(array $config): string {
    return rtrim((string)($config['auth']['publicUrl'] ?? ''), '/');
}

// ---------------------------------------------------------------------
//  CLI
// ---------------------------------------------------------------------

function authCli(array $args): void {
    $config = json_decode((string)@file_get_contents(__DIR__ . '/config.json'), true) ?: [];
    $logDir = $config['logDir'] ?? __DIR__ . '/logs';
    $cmd    = $args[0] ?? '';
    if ($cmd === 'login-link' && isset($args[1])) {
        $u = authFindUser($config, $args[1]);
        if (!$u) { fwrite(STDERR, "Uživatel {$args[1]} není v config.json → users.\n"); exit(1); }
        $req = authCreateRequest($logDir, $u['user'], 'cli', true);
        echo authPublicUrl($config), '?login=', $req['link'], "\n";
        echo 'Platí ', intdiv(AUTH_REQUEST_TTL, 60), " minut, jednou.\n";
        return;
    }
    if ($cmd === 'devices') {
        foreach (authListDevices($logDir, '', true) as $d) {
            printf("%s  %-28s %-28s naposledy %s\n", $d['id'], $d['user'], $d['label'], date('j.n.Y H:i', $d['lastSeen']));
        }
        return;
    }
    fwrite(STDERR, "Použití:\n  php auth.php login-link <e-mail>   vypíše přihlašovací odkaz\n"
        . "  php auth.php devices               seznam přihlášených zařízení\n");
    exit(1);
}
