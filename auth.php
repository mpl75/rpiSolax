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
const AUTH_COOKIE_TTL    = 400 * 86400;    // strop prohlížečů pro platnost cookie
const AUTH_DEVICE_IDLE   = 365 * 86400;    // nepoužívané zařízení se pak smaže
const AUTH_TOUCH_S       = 3600;           // „naposledy použito“ se zapisuje nejvýš po hodině
const AUTH_LIMIT_WINDOW  = 15 * 60;        // okno pro omezení počtu mailů
const AUTH_LIMIT_IP      = 5;              // žádostí z jedné IP za okno
const AUTH_LIMIT_USER    = 3;              // mailů na jednu adresu za okno
const AUTH_MSMTP         = '/usr/bin/msmtp';

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    authCli(array_slice($argv, 1));
    exit;
}

// ---------------------------------------------------------------------
//  Úložiště (JSON pod zámkem)
// ---------------------------------------------------------------------

/** Načte JSON, předá ho $fn ke změně a zapíše zpět – celé pod výhradním zámkem.
 *  Vrací, co vrátí $fn. */
function authUpdate(string $file, callable $fn) {
    if (!is_dir(dirname($file))) @mkdir(dirname($file), 0770, true);
    $fh = @fopen($file, 'c+');
    if (!$fh) throw new RuntimeException("nelze otevřít $file");
    try {
        flock($fh, LOCK_EX);
        $data = json_decode((string)stream_get_contents($fh), true);
        if (!is_array($data)) $data = [];
        $result = $fn($data);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        fflush($fh);
        return $result;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** Jen čtení JSON (sdílený zámek); chybějící soubor = prázdné pole. */
function authRead(string $file): array {
    $fh = @fopen($file, 'r');
    if (!$fh) return [];
    flock($fh, LOCK_SH);
    $data = json_decode((string)stream_get_contents($fh), true);
    flock($fh, LOCK_UN);
    fclose($fh);
    return is_array($data) ? $data : [];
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

/** Založí žádost o přihlášení. Vrací ['id', 'link' (token do URL), 'code'], nebo
 *  null, když je překročený limit pro tuto adresu (mail pak neodejde, ale uživateli
 *  se to neprozradí). Výjimka 'limit-ip' = příliš mnoho žádostí z jedné IP. */
function authCreateRequest(string $logDir, string $user, string $ip): ?array {
    $now    = time();
    $id     = bin2hex(random_bytes(8));
    $secret = base64UrlEncode(random_bytes(24));
    $code   = sprintf('%06d', random_int(0, 999999));
    $ipHash = hash('sha256', $ip);
    return authUpdate(authRequestsFile($logDir), function (array &$d) use ($now, $id, $secret, $code, $ipHash, $user) {
        $d['requests'] = array_filter($d['requests'] ?? [], function ($r) use ($now) { return $r['exp'] > $now; });
        $d['sent'] = array_values(array_filter($d['sent'] ?? [], function ($s) use ($now) {
            return $s['ts'] > $now - AUTH_LIMIT_WINDOW;
        }));
        $byIp   = count(array_filter($d['sent'], function ($s) use ($ipHash) { return $s['ip'] === $ipHash; }));
        $byUser = count(array_filter($d['sent'], function ($s) use ($user) { return $s['user'] === $user; }));
        if ($byIp >= AUTH_LIMIT_IP) throw new RuntimeException('limit-ip');
        $d['sent'][] = ['ts' => $now, 'ip' => $ipHash, 'user' => $user];
        if ($byUser >= AUTH_LIMIT_USER) return null;
        $d['requests'][$id] = [
            'user'     => $user,
            'link'     => hash('sha256', $secret),
            'code'     => hash_hmac('sha256', $code, $id),
            'exp'      => $now + AUTH_REQUEST_TTL,
            'attempts' => 0,
        ];
        return ['id' => $id, 'link' => "$id.$secret", 'code' => $code];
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

/** Ověří kód k žádosti $id (té, kterou založila tato session). Vrací ['user' => …]
 *  při úspěchu, ['left' => zbývající pokusy] při špatném kódu, null když žádost
 *  propadla. */
function authCheckCode(string $logDir, string $id, string $code): ?array {
    $code = (string)preg_replace('/\D/', '', $code);
    return authUpdate(authRequestsFile($logDir), function (array &$d) use ($id, $code) {
        $r = $d['requests'][$id] ?? null;
        if (!$r || $r['exp'] <= time()) return null;
        if (hash_equals($r['code'], hash_hmac('sha256', $code, $id))) {
            unset($d['requests'][$id]);
            return ['user' => $r['user']];
        }
        $d['requests'][$id]['attempts']++;
        $left = AUTH_CODE_ATTEMPTS - $d['requests'][$id]['attempts'];
        if ($left <= 0) { unset($d['requests'][$id]); return null; }
        return ['left' => $left];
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
    if ($from === '' || !is_executable(AUTH_MSMTP) || preg_match('/[\r\n]/', $to)) return false;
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
    $proc = proc_open([AUTH_MSMTP, '-t'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) return false;
    fwrite($pipes[0], $mail);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);   // msmtp hlásí i nepodstatné „cannot log to…“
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
        $req = authCreateRequest($logDir, $u['user'], 'cli');
        if (!$req) { fwrite(STDERR, "Pro tuto adresu je teď moc žádostí, zkus to za 15 minut.\n"); exit(1); }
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
