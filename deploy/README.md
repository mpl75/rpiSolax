# Nasazení rpiSolax na Raspberry

Vše leží v jednom adresáři `/var/www/html/rpiSolax`. Aplikace má na Pi vlastního
systémového uživatele `solax` (bez přihlášení a domova): web běží v PHP-FPM poolu
`solax` (`/run/php/solax.sock`, Apache ho volá přes `proxy_fcgi`), služby
v systemd jako `User=solax` se sandboxem (zapisovat smí jen do `logs/`, záloha
i na `/mnt/md1/rpiSolax-backup`). Ostatní aplikace na Pi mají své uživatele a ke
Solaxu se nedostanou.

- kód: `root:solax`, adresáře 750, soubory 640, skripty 750, kořen 751 (Apache
  jím jen projde k `index.php`) – aplikace ho jen čte;
- `config.json`, `solax.conf`: `root:solax` 640;
- `logs/`: `solax:solax`, ostatní do něj nevidí – jediné místo, kam se zapisuje.

`sync-rpi.sh` práva po každém nasazení srovná.

## Struktura (plochá – repo je 1:1 se serverem)

Struktura repa je **identická** s tím, co běží na Pi – žádné přesouvání ani
zplošťování při nasazení. `index.php` hledá `config.json`, `solax.conf`
i `assets/` ve své vlastní složce, takže vše leží vedle sebe:

```
index.php             # PHP aplikace (jediný vstupní bod, servíruje i assety)
assets/               # app.js, style.css, uPlot, ikony, manifest.json
config.sample.json    # VZOR configu webu (v gitu); reálný config.json je gitignored
solax.conf.sample     # VZOR configu skriptu (v gitu); reálný solax.conf je gitignored
solax.sh              # logger (5s smyčka, TUI + volitelně log do CSV)
solax-aggregate.sh    # denní agregace raw 5s -> 10min
evse.php              # logger a řízení wallboxu Solax HAC (Modbus TCP, 5s -> logs/evse/raw/, HDO + ntfy tlačítka)
boiler.php            # logger bojleru přes Tuya zásuvku (lokálně, 10s -> logs/boiler/raw/)
coop.php              # osvětlení kurníku žárovkou Tuya (lokálně, protokol 3.5, pevný plán s náběhem)
alerts.php            # kontrola provozu každých 5 min -> upozornění přes ntfy
lib.php               # sdílené pomocné funkce PHP skriptů
systemd/              # unit soubory služeb a časovačů
deploy/               # tento návod + Apache snippet
.htaccess             # zákaz přímého přístupu k .json/.csv/.conf/.sh
```

Reálné (tajné) `config.json` a `solax.conf` **nejsou v gitu** – vzniknou
z `*.sample` souborů (viz níže). Lokálně je edituješ ty, na Pi je dostane sync.

## 1. Nahrání souborů

**Průběžný deploy (doporučeno):** ze svého repa spusť zrcadlící skript –
udělá z Pi přesnou kopii lokálu (kromě `logs/`, viz `sync-rpi.sh`):

```bash
./sync-rpi.sh -n     # dry-run: ukáže, co by se změnilo
./sync-rpi.sh        # ostrý sync
```

**První instalace na čistém Pi** (než existují reálné configy) – ruční varianta:

```bash
rsync -a --rsync-path="sudo rsync" \
  --exclude='.git/' --exclude='logs/' --exclude='*.csv*' \
  ./ michal@raspberrypi.local:/var/www/html/rpiSolax/
sudo chown -R root:solax /var/www/html/rpiSolax
sudo chmod -R u+rw,g=rX,o= /var/www/html/rpiSolax
sudo chmod 750 /var/www/html/rpiSolax/*.sh
sudo chmod 751 /var/www/html/rpiSolax
sudo install -d -o solax -g solax -m 750 /var/www/html/rpiSolax/logs
```

## 2. Konfigurace (z *.sample vzorů)

```bash
cd /var/www/html/rpiSolax
# solax.conf: reálné url/sn, na Pi zapni logování (log=1)
sudo cp solax.conf.sample solax.conf && sudo chmod 640 solax.conf
sudo nano solax.conf                             # url=..., sn=..., log=1

# config.json: ntfy, bojler, wallbox, kurník, náhodný authSecret (tlačítka v ntfy)
sudo cp config.sample.json config.json && sudo chmod 640 config.json
sudo nano config.json
```

Přihlášení do webu obstarává společná služba **rpiAuth** (`/login`, vlastní
projekt a uživatelé, role `solax:user|admin`). Solax jen načte její knihovnu
(`config.json → rpiAuthLib`, na Pi `/var/www/html/rpiAuth/lib/client.php`)
a pustí dál, koho rpiAuth pozná. Pool `solax` k tomu potřebuje v `open_basedir`
`/var/www/html/rpiAuth/` a `/var/lib/rpiAuth/` a uživatel `solax` skupinu
`rpiauth-read` – to nastavuje rpiAuth. Bez knihovny vrací Solax 503.
Veřejné bez přihlášení zůstávají jen `?asset=` a tlačítko z ntfy `?evse=`.

> Pozn.: reálné `config.json` a `solax.conf` jsou gitignored. Když je jednou
> vytvoříš (tady i lokálně), `./sync-rpi.sh` je pak udržuje sladěné.

## 3. Systemd (logger + denní agregace 03:30)

```bash
sudo cp /var/www/html/rpiSolax/systemd/solax-logger.service /etc/systemd/system/
sudo cp /var/www/html/rpiSolax/systemd/solax-aggregate.{service,timer} /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now solax-logger.service
sudo systemctl enable --now solax-aggregate.timer
journalctl -u solax-logger -n 20 --no-pager
ls /var/www/html/rpiSolax/logs/raw/   # měl by přibýt dnešní .csv
```

Volitelně logger wallboxu (potřebuje `evseHost` v `solax.conf` a `php-cli`):
```bash
sudo cp /var/www/html/rpiSolax/systemd/solax-evse.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now solax-evse.service
journalctl -u solax-evse -n 20 --no-pager
ls /var/www/html/rpiSolax/logs/evse/raw/   # dnešní .csv wallboxu
```

Volitelně logger bojleru přes chytrou zásuvku Tuya s měřením (protokol 3.4).
V `config.json` potřebuje sekci `boiler`: `ip` (pevná adresa v LAN), `deviceId`
a `localKey` (jednorázově z iot.tuya.com → Cloud → API Explorer → Query Device
Details; po novém spárování zásuvky se klíč změní). Volitelná `schedule` (okno ohřevu,
intervaly nízkého tarifu HDO, `validUntil`) zapne spínání zásuvky podle plánu – vzor
v `config.sample.json`; časovač v appce Tuya pak smazat. Sekce `solar` k tomu přidá
ohřev z přebytku slunce (výroba − odběr domu bez bojleru, baterie se nepočítá).
Měsíc před `validUntil` a v den vypršení pošle `alerts.php` upozornění, logger pak
spíná dál podle starého plánu. Po změně configu restartovat `solax-boiler`.
```bash
sudo cp /var/www/html/rpiSolax/systemd/solax-boiler.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now solax-boiler.service
journalctl -u solax-boiler -n 20 --no-pager
ls /var/www/html/rpiSolax/logs/boiler/raw/   # dnešní .csv bojleru
```

Volitelně osvětlení kurníku chytrou žárovkou Tuya (protokol 3.5). V `config.json`
sekce `coop`: `ip`, `deviceId`, `localKey` (stejně jako u bojleru z iot.tuya.com),
`schedule` (`on` = začátek a konec rozsvěcení, `off` = začátek a konec zhasínání),
`temp` (0 = nejteplejší bílá), `rampStepS` (krok jasu při náběhu) a `checkS`
(kontrola stavu mimo náběh). Žárovku srovnává podle plánu i po ručním zásahu
z appky Tuya nebo po výpadku proudu. Po změně configu restartovat `solax-coop`.
```bash
sudo cp /var/www/html/rpiSolax/systemd/solax-coop.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now solax-coop.service
journalctl -u solax-coop -n 20 --no-pager
cat /var/www/html/rpiSolax/logs/coop/state.json
```

Upozornění do mobilu (ntfy). V `config.json` je `notify.ntfy` s náhodným
tématem (název funguje jako heslo). V appce ntfy: **+** → Subscribe to topic →
stejný název, server ntfy.sh. Zpráva přijde jen při změně stavu (problém
začal / skončil); stav se drží v `logs/alerts-state.json`.
```bash
sudo cp /var/www/html/rpiSolax/systemd/solax-alerts.{service,timer} /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now solax-alerts.timer
cd /var/www/html/rpiSolax
sudo -u solax php alerts.php --dry    # stav kontrol, nic nepošle
sudo -u solax php alerts.php --test   # zkušební zpráva do appky
```

## 4. Apache

Viz `apache-rpiSolax.snippet.conf` – přidat do `<VirtualHost *:443>`
v `rpi-gallery.conf`. **Nejdřív kontrola, pak reload:**

```bash
sudo apache2ctl configtest
sudo systemctl reload apache2
```

Hotovo: `https://rpi.politzer.cz/solax`
