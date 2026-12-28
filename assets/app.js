'use strict';

// Pořadí sloupců odpovídá FIELDS v index.php
const F = {
  timestamp: 0, pv1Power: 1, pv2Power: 2, totalPower: 3, totalProduction: 4,
  totalProductionInclBatt: 5, feedInPower: 6, totalGridIn: 7, totalGridOut: 8,
  load: 9, batteryPower: 10, totalChargedIn: 11, totalChargedOut: 12,
  batterySoC: 13, batteryCap: 14, batteryTemp: 15, inverterTemp: 16,
  inverterPower: 17, totalConsumption: 18, selfSufficiencyRate: 19,
  inverterMode: 20, batteryMode: 21,
};

// Režimy měniče (z reverzního inženýrství Solax JSONu)
// Zkrácené, ať se badge vejde do hlavičky i v úzké kartě. Plné názvy ze
// Solaxu: Waiting, Checking, Normal, Off, Permanent Fault, Updating,
// EPS Check, EPS Mode, Self Test, Idle, Standby.
const INVERTER_MODE = [
  'Wait', 'Check', 'Norm', 'Off', 'Fault!', 'Update',
  'EPS chk', 'EPS', 'Test', 'Idle', 'Stdby',
];

// Meze pro ukazatele (bary) – ze solax.conf, předané PHP do window.LIMITS
const L = window.LIMITS;

// Soběstačnost = podíl dnešní spotřeby pokrytý vlastními zdroji. Dokud je denní
// spotřeba maličká (těsně po půlnoci), je to jen šum – pod tímhle prahem se skryje.
const SSR_MIN_KWH = 0.5;

// Hodnoty vrací { n: číslo, u: jednotka } – číslo a jednotka mají vlastní
// zarovnaný sloupec v mřížce (čísla vpravo, jednotky vlevo) jako v TUI.
const W = (v) => (v == null ? { n: '–', u: '' } : { n: String(Math.round(v)), u: 'W' });
const kWh = (v, d = 1) => (v == null ? { n: '–', u: '' } : { n: v.toFixed(d).replace('.', ','), u: 'kWh' });
const pct = (v) => (v == null ? { n: '–', u: '' } : { n: String(Math.round(v)), u: '%' });
const tempTxt = (v) => (v == null ? '–' : Math.round(v) + ' °C');
const mode = (v) => (v == null || INVERTER_MODE[v] == null ? '–' : INVERTER_MODE[v]);

// Ikony do hlaviček panelů. Inline SVG (viewBox 24×24, stroke: currentColor),
// takže převezmou barvu textu hlavičky a fungují v obou tématech. Na širokém
// displeji doprovází název, pod 640px (viz .htitle v CSS) zůstane jen ikona.
// <title> dělá nájezdový tooltip; aria-hidden, ať čtečka nečte název dvakrát.
const ICONS = {
  // solární panel na stojanu
  panely: '<rect x="3" y="4" width="18" height="12" rx="1"/><line x1="3" y1="8" x2="21" y2="8"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="9" y1="4" x2="9" y2="16"/><line x1="15" y1="4" x2="15" y2="16"/><line x1="12" y1="16" x2="12" y2="20"/><line x1="8" y1="20" x2="16" y2="20"/>',
  // baterie s pólem
  baterie: '<rect x="2" y="7" width="17" height="10" rx="2"/><line x1="22" y1="10.5" x2="22" y2="13.5"/><line x1="6" y1="12" x2="10" y2="12"/><line x1="8" y1="10" x2="8" y2="14"/><line x1="14" y1="12" x2="16" y2="12"/>',
  // sinusovka v rámečku – převod DC→AC
  stridac: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M6 13 q2 -5 4 0 t4 0 t4 0"/>',
  // stožár vysokého vedení
  sit: '<path d="M7 21 L12 3 L17 21"/><line x1="5" y1="21" x2="19" y2="21"/><line x1="8.5" y1="9" x2="15.5" y2="9"/><line x1="7.5" y1="13" x2="16.5" y2="13"/><line x1="9.5" y1="7" x2="12" y2="9"/><line x1="14.5" y1="7" x2="12" y2="9"/>',
  // domeček s dveřmi
  dum: '<path d="M4 11 L12 4 L20 11"/><path d="M6 10 V20 H18 V10"/><path d="M10 20 V15 H14 V20"/>',
  // auto z boku s koly
  auto: '<path d="M5 16 H3 V12 L6 7 H15 L19 11 H21 V16 H19"/><line x1="9" y1="16" x2="15" y2="16"/><circle cx="7" cy="16" r="2"/><circle cx="17" cy="16" r="2"/><line x1="11" y1="7" x2="11" y2="11"/><line x1="4" y1="11" x2="19" y2="11"/>',
  // nádrž bojleru s plamínkem
  // kurník: domek se stříškou, kulatá dvířka a lávka
  kurnik: '<path d="M3 11 L12 4 L21 11"/><path d="M5 9.5 V19 H19 V9.5"/><path d="M10 19 V14.5 A2 2 0 0 1 14 14.5 V19"/><path d="M14 19 L20 22"/>',
  bojler: '<rect x="6" y="2" width="12" height="17" rx="3"/><line x1="9" y1="19" x2="9" y2="22"/><line x1="15" y1="19" x2="15" y2="22"/><path d="M12 7 C10 9.5 9.5 11 10.3 12.6 A2 2 0 0 0 13.7 12.6 C14.5 11 14 9.5 12 7 Z"/>',
};
// Barva ikony = barva téhož toku v grafech; Střídač nemá vlastní křivku, zůstává neutrální
const ICON_COLORS = {
  panely: '--accent', baterie: '--green', stridac: '--text', sit: '--red',
  dum: '--blue', auto: '--purple', bojler: '--brick', kurnik: '--warm',
};
const icon = (name, label) =>
  `<svg class="hicon" style="color:var(${ICON_COLORS[name]})" viewBox="0 0 24 24" aria-hidden="true"><title>${label}</title>${ICONS[name]}</svg>`;

// Odhad času do plna / do vybití (k rezervě L.batteryMinSoC). Vrací {label,n} nebo null.
function batteryEta(s) {
  const soc = s.batterySoC, cap = s.batteryCap, p = s.batteryPower;
  if (soc == null || cap == null || p == null || soc <= 0) return null;
  const total = cap / (soc / 100);   // celková kapacita [kWh]
  const IDLE = 25;                   // práh klidu [W]
  let label, energy;
  if (p > IDLE)       { label = 'do plna';   energy = total * (100 - soc) / 100; }
  else if (p < -IDLE) { label = 'do vybití'; energy = total * (soc - L.batteryMinSoC) / 100; }
  else return { label: 'baterie', n: 'klid' };
  if (energy <= 0) return { label, n: '–' };
  return { label, n: fmtDur(energy / (Math.abs(p) / 1000)) };
}
// kompaktní formát h:mm (např. 2:34), ať se vejde do sloupce s čísly
function fmtDur(h) {
  const m = Math.round(h * 60);
  return `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')}`;
}

// ---------- dotaz na API (přihlášení hlídá rpiAuth) ----------
// 401 = přihlášení vypršelo nebo zařízení někdo odhlásil → na přihlašovací stránku;
// 503 = přihlašování je chvíli nedostupné → chyba, příští obnova to zkusí znovu.
async function apiGet(url) {
  const r = await fetch(url, { cache: 'no-store' });
  if (r.status === 401) {
    let login = '/login?return=%2Fsolax';
    try { const j = await r.json(); if (typeof j.login === 'string' && j.login.startsWith('/login')) login = j.login; } catch (e) { /* výchozí adresa */ }
    location.href = login;
    throw new Error('unauthorized');
  }
  if (r.status === 503) throw new Error('auth-unavailable');
  return r.json();
}

// ---------- živé dlaždice ----------
async function refreshCurrent() {
  let s, ev, bo, tariff, coop;
  try {
    const j = await apiGet('?api=current');
    s = j.sample;
    ev = j.evse;
    bo = j.boiler;
    tariff = j.tariff;
    coop = j.coop;
  } catch (e) {
    setStatus(e.message === 'auth-unavailable' ? 'přihlašování nedostupné' : 'chyba spojení', 'stale');
    return;
  }

  if (!s) { setStatus('zatím žádná data', 'stale'); return; }
  setStatus(s.age <= 30 ? 'živě' : `naposledy před ${s.age}s`, s.age <= 30 ? 'live' : 'stale');

  const eta = batteryEta(s);
  const ssr = s.totalConsumption >= SSR_MIN_KWH ? s.selfSufficiencyRate : null;
  // odběr domu už obsahuje i wallbox – při nabíjení ukážeme zvlášť „bez auta"
  const evCharging = ev && ev.age <= EVSE_STALE_S && ev.power > 0;
  document.getElementById('tiles').innerHTML = `
    <div class="group">
      <h3>${icon('panely', 'Panely')}<span class="htitle">Panely</span></h3>
      ${gauge(s.totalPower, L.peak1 + L.peak2)}
      <div class="pfoot">
        <span></span>
        <span>výroba DC <b>${kWh(s.totalProduction).n}</b> kWh</span>
      </div>
    </div>
    <div class="group">
      <h3>${icon('baterie', 'Baterie')}<span class="htitle">Baterie</span><span class="hmeta"><span class="htemp">${tempTxt(s.batteryTemp)}</span></span></h3>
      ${gauge(s.batterySoC, 100, { val: pct(s.batterySoC), lim: ['0', '100 %'], cls: 'green', label: 'stav baterie' })}
      <div class="pfoot">
        <span class="pcol">
          <span>${s.batteryPower >= 0 ? 'nabíjení' : 'vybíjení'} <b class="${s.batteryPower >= 0 ? 'pos' : 'neg'}">${W(s.batteryPower).n}</b> W</span>
          <span>${!eta ? '' : eta.label === 'baterie' ? 'klid' : `${eta.label} <b>${eta.n}</b>`}</span>
        </span>
        <span class="pcol right">
          <span><span class="up" title="nabito">↑</span> <b>${kWh(s.totalChargedIn).n}</b> kWh</span>
          <span><span class="dn" title="vybito">↓</span> <b>${kWh(s.totalChargedOut).n}</b> kWh</span>
        </span>
      </div>
    </div>
    ${evseTile(ev, tariff)}
    ${boilerTile(bo)}
    ${coopTile(coop)}
    <div class="group">
      <h3>${icon('stridac', 'Střídač')}<span class="htitle">Střídač</span><span class="badge">${mode(s.inverterMode)}</span><span class="hmeta"><span class="htemp">${tempTxt(s.inverterTemp)}</span></span></h3>
      <div class="metrics">
        ${row('výkon', W(s.inverterPower), { bar: bar(s.inverterPower, L.maxPower), hl: true })}
      </div>
      <div class="pfoot">
        <span></span>
        <span>výroba AC <b>${kWh(s.totalProductionInclBatt).n}</b> kWh</span>
      </div>
    </div>
    <div class="group">
      <h3>${icon('sit', 'Distribuční síť')}<span class="htitle">Distribuční síť</span>${tariff && !tariff.on ? `<span class="badge hightariff">Vysoký tarif do ${planTime(tariff.next)}</span>` : ''}</h3>
      <div class="metrics">
        ${row(s.feedInPower >= 0 ? 'dodávka' : 'odběr', W(s.feedInPower), { cls: s.feedInPower >= 0 ? 'pos' : 'neg', barEl: barCenter(s.feedInPower, L.maxPower) })}
      </div>
      <div class="pfoot">
        <span class="pcol"></span>
        <span class="pcol right">
          <span><span class="dn" title="odebráno">↓</span> <b>${kWh(s.totalGridIn, 2).n}</b> kWh</span>
          <span><span class="up" title="dodáno">↑</span> <b>${kWh(s.totalGridOut, 2).n}</b> kWh</span>
        </span>
      </div>
    </div>
    <div class="group">
      <h3>${icon('dum', 'Dům')}<span class="htitle">Dům</span></h3>
      <div class="metrics">
        ${row('odběr', W(s.load), { bar: bar(s.load, L.maxLoad), hl: true })}
      </div>
      <div class="pfoot">
        <span class="pcol">${evCharging ? `<span>bez auta <b>${W(Math.max(0, s.load - ev.power)).n}</b> W</span>` : ''}</span>
        <span class="pcol right">
          <span>spotř. <b>${kWh(s.totalConsumption, 2).n}</b> kWh</span>
          <span>soběst. <b>${pct(ssr).n}</b>${ssr == null ? '' : ' %'}</span>
        </span>
      </div>
    </div>`;
}

// Stavy wallboxu (input 0x1D, Solax HAC), zkrácené do badge v hlavičce
const EVSE_STATE = [
  'Volno', 'Připojeno', 'Nabíjí', 'Dokončeno', 'Chyba!', 'Nedostupné', 'Rezervace',
  'Pauza auto', 'Pauza EVSE', 'Aktualizace', 'Karta', 'Odklad', 'Pauza', 'Zastavuje',
  'Obsazeno', 'Čeká', 'Vybíjí', 'Přepíná fáze',
];
const EVSE_CHARGING = 2;
const EVSE_STALE_S = 60;   // starší vzorek = wallbox/logger neodpovídá

// čas začátku nabíjení: dnes jen „HH:MM", jinak „D. M. HH:MM"
function whenTxt(ts) {
  const d = new Date(ts * 1000);
  const hm = `${d.getHours()}:${pad2(d.getMinutes())}`;
  return dayStr(d) === todayStr() ? hm : `${d.getDate()}. ${d.getMonth() + 1}. ${hm}`;
}

// Dlaždice „Auto" (wallbox). Bar = proud nejvíc zatížené fáze proti nastavenému
// limitu – auto může nabíjet jen jednou fází, škála výkonu by pak lhala.
function evseTile(e, tariff) {
  if (!e) return '';
  const stale = e.age > EVSE_STALE_S;
  const charging = !stale && e.state === EVSE_CHARGING;
  const cur = [e.currentL1, e.currentL2, e.currentL3];
  const maxA = Math.max(...cur);
  const phases = cur.filter((a) => a > 0.5).length;
  const badge = stale ? 'Offline'
    : (EVSE_STATE[e.state] ?? '?') + (charging && phases ? ` · ${phases}f` : '');
  const amps = charging ? `<span class="htemp">${maxA.toFixed(1).replace('.', ',')} / ${Math.round(e.maxCurrent)} A</span>` : '';
  // s řízením podle HDO je první řádek „zastaví / pozastaveno do / povoleno do" a z nabíjení
  // zůstane jen energie; bez řízení jako dřív energie + čas nabíjení / začátek posledního
  const ctl = stale ? '' : evseControlTxt(e.control, tariff);
  const energy = charging ? `<span>nabito <b>${kWh(e.sessionEnergy).n}</b> kWh</span>`
    : e.sessionStart > 0 ? `<span>posl. <b>${kWh(e.sessionEnergy).n}</b> kWh</span>` : '';
  const session = ctl ? ctl + energy
    : charging
      ? `${energy}<span>čas <b>${fmtDur(e.sessionDuration / 3600)}</b></span>`
      : e.sessionStart > 0 ? `${energy}<span><b>${whenTxt(e.sessionStart)}</b></span>` : '';
  return `
    <div class="group evse${stale ? ' stale' : ''}">
      <h3>${icon('auto', 'Auto')}<span class="htitle">Auto</span><span class="badge">${badge}</span><span class="hmeta">${amps}<span class="htemp">${tempTxt(e.temp)}</span></span></h3>
      <div class="metrics">
        ${row('nabíjení', W(stale ? null : e.power), { bar: bar(stale ? 0 : maxA, e.maxCurrent || 16), hl: true })}
      </div>
      <div class="pfoot">
        <span class="pcol">
          <span>dnes <b>${kWh(e.todayEnergy).n}</b> kWh</span>
          <span>celk. <b>${kWh(e.totalEnergy).n}</b> kWh</span>
        </span>
        <span class="pcol right">${session}</span>
      </div>
    </div>`;
}

const BOILER_STALE_S = 60;   // logger bojleru vzorkuje po 10 s
const BOILER_HEATING_W = 50; // nad tímhle příkonem bojler topí (pod ním jen klidový odběr)

// Dlaždice „Bojler" (Tuya zásuvka). Badge: vypnuto = relé rozepnuté (časování),
// nahřáto = relé sepnuté, ale termostat bojleru netopí.
function boilerTile(b) {
  if (!b) return '';
  const stale = b.age > BOILER_STALE_S;
  const heating = !stale && b.power > BOILER_HEATING_W;
  const badge = stale ? 'Offline' : !b.switch ? 'Vypnuto' : heating ? 'Topí' : 'Nahřáto';
  const meta = stale ? '' : `${heating ? `<span class="htemp">${b.current.toFixed(1).replace('.', ',')} A</span>` : ''}<span class="htemp">${Math.round(b.voltage)} V</span>`;
  return `
    <div class="group boiler${stale ? ' stale' : ''}">
      <h3>${icon('bojler', 'Bojler')}<span class="htitle">Bojler</span><span class="badge">${badge}</span><span class="hmeta">${meta}</span></h3>
      <div class="metrics">
        ${row('příkon', W(stale ? null : b.power), { bar: bar(stale ? 0 : b.power, L.boilerMax), hl: true })}
      </div>
      <div class="pfoot">
        <span class="pcol">
          <span>dnes <b>${kWh(b.todayEnergy, 2).n}</b> kWh</span>
          <span>celk. <b>${kWh(b.totalEnergy).n}</b> kWh</span>
        </span>
        <span class="pcol right">${stale ? '' : b.solar ? '<span><b>ze slunce</b></span>' : boilerPlan(b.plan)}</span>
      </div>
    </div>`;
}

const COOP_STALE_S = 180;   // služba kurníku zapisuje stav aspoň každou minutu
const COOP_PHASE = { up: 'Rozsvěcí', on: 'Svítí', down: 'Zhasíná', off: 'Zhasnuto' };
// co nastane v příští změně plánu (fáze → text): „rozsvítí 6:00", „naplno 6:15"…
const COOP_NEXT = { off: 'rozsvítí', up: 'naplno', on: 'zhasíná od', down: 'zhasne' };

// Dlaždice „Kurník" (žárovka Tuya, spíná coop.php podle pevného plánu). Žárovka
// v dlaždici svítí podle skutečného jasu, badge ukazuje fázi plánu.
function coopTile(c) {
  if (!c) return '';
  const stale = !c.online || c.age == null || c.age > COOP_STALE_S;
  const lit = !stale && c.switch;
  const level = lit ? c.bright / 1000 : 0;                // 0..1 pro vizualizaci
  const jas = lit ? Math.max(1, Math.round(c.bright / 10)) : 0;
  const phase = c.plan ? c.plan.phase : null;
  const badge = stale ? 'Offline' : !lit ? 'Zhasnuto'
    : phase === 'up' || phase === 'down' ? COOP_PHASE[phase] : 'Svítí';
  const next = c.plan ? `<span>${COOP_NEXT[c.plan.phase]} <b>${planTime(c.plan.next)}</b></span>` : '';
  const seen = stale && c.lastSeen ? `<span>naposledy <b>${whenTxt(c.lastSeen)}</b></span>` : '';
  return `
    <div class="group coop${stale ? ' stale' : ''}">
      <h3>${icon('kurnik', 'Kurník')}<span class="htitle">Kurník</span><span class="badge">${badge}</span></h3>
      <div class="coopviz">
        <svg class="bulb${lit ? ' lit' : ''}" style="--b:${level.toFixed(3)}" viewBox="0 0 24 24" role="img" aria-label="žárovka ${jas} %">
          <path class="glass" d="M12 2.5 A6.8 6.8 0 0 0 8.2 15 C8.8 15.5 9.2 16.2 9.2 17 V17.5 H14.8 V17 C14.8 16.2 15.2 15.5 15.8 15 A6.8 6.8 0 0 0 12 2.5 Z"/>
          <path class="base" d="M9.5 19.5 H14.5 M10.3 21.5 H13.7"/>
        </svg>
        <span class="coopnum">${stale ? '–' : jas}<small>${stale ? '' : ' %'}</small></span>
      </div>
      <div class="pfoot">
        <span class="pcol">${seen}</span>
        <span class="pcol right">${next}</span>
      </div>
    </div>`;
}

// Čas přepnutí: „12:00", „zítra 10:00", „18.12. 9:00"; půlnoc dnešního dne jako „půlnoci".
function planTime(ts) {
  const t = new Date(ts * 1000);
  const today = new Date();
  const tomorrow = new Date(today.getFullYear(), today.getMonth(), today.getDate() + 1);
  if (t.getTime() === tomorrow.getTime()) return 'půlnoci';
  const day = t.toDateString() === today.toDateString() ? ''
    : t.toDateString() === tomorrow.toDateString() ? 'zítra ' : `${t.getDate()}.${t.getMonth() + 1}. `;
  return `${day}${t.getHours()}:${pad2(t.getMinutes())}`;
}

// Příští přepnutí podle plánu HDO (spíná boiler.php): „vypne 12:00", „zapne zítra 10:00".
// Po vypršení plánu spíná logger dál podle starého – jen to připomeneme.
function boilerPlan(p) {
  if (!p) return '';
  return `<span>${p.on ? 'vypne' : 'zapne'} <b>${planTime(p.next)}</b>${p.expired ? ' (starý plán HDO)' : ''}</span>`;
}

// Řízení auta podle HDO (evse.php): povolení z notifikace má přednost před tarifem.
function evseControlTxt(c, tariff) {
  if (!c || !c.enabled || !tariff) return '';
  if (c.overrideUntil > Date.now() / 1000) return `<span>povoleno do <b>${planTime(c.overrideUntil)}</b></span>`;
  return tariff.on ? `<span>zastaví <b>${planTime(tariff.next)}</b></span>`
    : `<span>pozastaveno do <b>${planTime(tariff.next)}</b></span>`;
}

const bar = (v, max) => Math.max(0, Math.min(100, ((v || 0) / max) * 100)).toFixed(0);

// Bipolární bar s nulou uprostřed (Distribuční síť): kladná hodnota (dodávka) se
// plní od středu doprava modře, záporná (odběr) od středu doleva červeně.
// Max výchylka na každou stranu = půl šířky (|v|/max klampnuto na 50 %).
function barCenter(v, max) {
  const w = Math.min(50, Math.abs((v || 0) / max) * 100 / 2);
  const s = (v || 0) >= 0
    ? `left:50%;width:${w.toFixed(1)}%;background:var(--blue)`
    : `left:${(50 - w).toFixed(1)}%;width:${w.toFixed(1)}%;background:var(--red)`;
  return `<span class="ibar center"><i style="${s}"></i></span>`;
}

// „Budík": plněný oblouk 240° (otevřený dole, 150°→390° po směru ručiček),
// uprostřed velká hodnota. Naplnění řeší pathLength=100 + stroke-dasharray,
// takže dráha i výplň sdílejí stejnou cestu. Souřadnice: střed (60,58); viewBox
// ořezaný na obsah (y 2–95), ať budík nemá prázdný pruh nahoře a dole.
// o.val = formátovaná hodnota {n,u} (výchozí W), o.lim = [levý, pravý] popisek stupnice,
// o.cls = barevná varianta (např. 'green'), o.label = popisek pro aria-label.
function gauge(v, max, o = {}) {
  const val = o.val || W(v);
  const frac = Math.max(0, Math.min(1, (v || 0) / max));
  const pt = (deg, r) => {
    const a = (deg * Math.PI) / 180;
    return { x: (60 + r * Math.cos(a)).toFixed(1), y: (58 + r * Math.sin(a)).toFixed(1) };
  };
  const s0 = pt(150, 44), s1 = pt(30, 44);
  const arc = `M ${s0.x} ${s0.y} A 44 44 0 1 1 ${s1.x} ${s1.y}`;
  const ticks = [150, 210, 270, 330, 390].map((d) => {
    const p = pt(d, 51), q = pt(d, 55);
    return `<line x1="${p.x}" y1="${p.y}" x2="${q.x}" y2="${q.y}"/>`;
  }).join('');
  const lim = o.lim || ['0', String(Math.round(max / 100) / 10).replace('.', ',') + ' kW'];
  return `<svg class="gauge${o.cls ? ' ' + o.cls : ''}" viewBox="0 2 120 93" role="img" aria-label="${o.label || 'celkem'} ${val.n} ${val.u}">
    <path class="gtrack" d="${arc}"/>
    ${frac > 0 ? `<path class="gfill" d="${arc}" pathLength="100" stroke-dasharray="${(frac * 100).toFixed(1)} 100"/>` : ''}
    <g class="gticks">${ticks}</g>
    <text class="gnum" x="60" y="62">${val.n}</text>
    <text class="gunit" x="60" y="77">${val.u}</text>
    <text class="glim" x="${s0.x}" y="93">${lim[0]}</text>
    <text class="glim" x="${s1.x}" y="93">${lim[1]}</text>
  </svg>`;
}

// Čtyři buňky mřížky .metrics: popisek | číslo (vpravo) | jednotka (vlevo) | bar.
// Sdílené sloupce v rámci panelu => čísla, jednotky i bary jsou přesně pod sebou.
// val = { n, u }. o.hl = zvýraznit, o.cls = 'pos'/'neg', o.bar = % naplnění baru,
// o.barEl = hotový HTML baru (např. bipolární z barCenter).
function row(label, val, o = {}) {
  const cls = o.cls ? ' ' + o.cls : (o.hl ? ' hl' : '');
  const b = o.barEl != null ? o.barEl
    : o.bar == null ? '<span></span>' : `<span class="ibar"><i style="width:${o.bar}%"></i></span>`;
  return `<span class="label">${label}</span><span class="num${cls}">${val.n}</span><span class="unit">${val.u}</span>${b}`;
}

function setStatus(text, cls) {
  const el = document.getElementById('status');
  el.textContent = text;
  el.className = 'status ' + (cls || '');
}

// ---------- grafy ----------
let currentRange = 'live';
const charts = {};

// ---------- navigace po obdobích (Den / kalendářní Týden / kalendářní Měsíc) ----------
const pad2 = (n) => String(n).padStart(2, '0');
const dayStr = (d) => `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
const todayStr = () => dayStr(new Date());
const ymStr = (d) => `${d.getFullYear()}-${pad2(d.getMonth() + 1)}`;

// 'YYYY-MM-DD' -> lokální Date v poledne (poledne kvůli DST, ať krok o den nepřeskočí)
function parseDay(s) {
  const [y, m, d] = s.split('-').map(Number);
  return new Date(y, m - 1, d, 12, 0, 0);
}
// pondělí týdne, do nějž spadá dnešek
function mondayStr() {
  const t = new Date();
  const d = new Date(t.getFullYear(), t.getMonth(), t.getDate(), 12);
  d.setDate(d.getDate() - (d.getDay() + 6) % 7);
  return dayStr(d);
}

let currentDay = todayStr();  // režim Den
let weekStart = null;         // režim Týden: pondělí kalendářního týdne, null = posledních 7 dní
let monthStr = null;          // režim Měsíc: 'YYYY-MM', null = posledních 30 dní
let yearStr = null;           // režim Rok: 'YYYY', null = posledních 12 měsíců

const isAggRange = (r) => r === 'week' || r === 'month' || r === 'year';

// kotva zobrazeného období pro API (bez kotvy = klouzavé okno)
function anchorParam(range) {
  if (range === 'day') return '&date=' + currentDay;
  if (range === 'week' && weekStart) return '&start=' + weekStart;
  if (range === 'month' && monthStr) return '&month=' + monthStr;
  if (range === 'year' && yearStr) return '&year=' + yearStr;
  return '';
}

// Posun o období vpřed/vzad podle aktivního režimu. Výchozí stav Týdne/Měsíce
// je klouzavé okno „posledních 7/30 dní"; krok zpět přepne na kalendářní
// období (minulý týden/měsíc) a krok vpřed z posledního celého období se
// vrátí na klouzavé okno. Aktuální (rozpracovaný) kalendářní týden/měsíc se
// nezobrazuje – je stejně obsažený v klouzavém okně.
function stepPeriod(delta) {
  if (currentRange === 'day') {
    const d = parseDay(currentDay);
    d.setDate(d.getDate() + delta);
    currentDay = dayStr(d);
    if (currentDay > todayStr()) currentDay = todayStr();
  } else if (currentRange === 'week') {
    const d = parseDay(weekStart || mondayStr());
    d.setDate(d.getDate() + 7 * delta);
    weekStart = dayStr(d) >= mondayStr() ? null : dayStr(d);
  } else if (currentRange === 'month') {
    const cur = ymStr(new Date());
    const [y, m] = (monthStr || cur).split('-').map(Number);
    const next = ymStr(new Date(y, m - 1 + delta, 1, 12));
    monthStr = next >= cur ? null : next;
  } else if (currentRange === 'year') {
    // Rok: na rozdíl od Týdne/Měsíce se ukazuje i rozpracovaný kalendářní rok
    // (data jsou teprve od léta 2026). Okno ‹ → letošek ‹ → loni…; › z letoška → okno.
    const cur = new Date().getFullYear();
    if (yearStr === null && delta > 0) return;
    const y = (yearStr === null ? cur + 1 : +yearStr) + delta;
    yearStr = y > cur ? null : String(y);
  } else return;
  syncNav();
  reloadRange();
}

function setDay(s) {
  if (s > todayStr()) s = todayStr();   // do budoucna nechodíme
  currentDay = s;
  syncNav();
  loadSeries('day');
}

function reloadRange() {
  if (isAggRange(currentRange)) loadDaily(currentRange);
  if (currentRange !== 'year') loadSeries(currentRange);   // Rok nemá graf baterie
}

// promítne stav navigace do UI: Den = datepicker, Týden/Měsíc = popisek období
function syncNav() {
  const pick = document.getElementById('dayPick');
  const lab = document.getElementById('periodLabel');
  const next = document.getElementById('dayNext');
  const isDay = currentRange === 'day';
  pick.hidden = !isDay;
  lab.hidden = isDay;
  if (isDay) {
    pick.value = currentDay;
    pick.max = todayStr();
    next.disabled = currentDay >= todayStr();
  } else if (currentRange === 'week') {
    if (weekStart) {
      const a = parseDay(weekStart);
      const b = parseDay(weekStart);
      b.setDate(b.getDate() + 6);
      lab.textContent = `${a.getDate()}. ${a.getMonth() + 1}. – ${b.getDate()}. ${b.getMonth() + 1}. ${b.getFullYear()}`;
    } else {
      lab.textContent = 'posledních 7 dní';
    }
    next.disabled = weekStart === null;
  } else if (currentRange === 'year') {
    lab.textContent = yearStr ? `rok ${yearStr}` : 'posledních 12 měsíců';
    next.disabled = yearStr === null;
  } else {
    lab.textContent = monthStr
      ? parseDay(monthStr + '-01').toLocaleDateString('cs-CZ', { month: 'long', year: 'numeric' })
      : 'posledních 30 dní';
    next.disabled = monthStr === null;
  }
}

function makeOpts(series, extra = {}) {
  return {
    width: document.querySelector('main').clientWidth - 32,
    height: 260,
    series,
    axes: [
      { stroke: '#8b949e', grid: { stroke: '#21262d' } },
      { stroke: '#8b949e', grid: { stroke: '#21262d' } },
    ],
    legend: { live: true },
    ...extra,
  };
}

async function loadSeries(range) {
  const url = '?api=series&range=' + range + anchorParam(range);
  let d;
  try {
    d = await apiGet(url);
  } catch (e) { return; }

  const balEl = document.getElementById('balance');
  if (!d.ok || !d.count) { drawEmpty(); if (range === 'day') balEl.hidden = true; return; }
  if (range === 'day') { balEl.innerHTML = dayBalanceHtml(d); balEl.hidden = false; }

  const col = (name) => d.data[F[name]].map((x) => (x === null ? null : +x));
  const ts = d.data[F.timestamp].map((x) => +x);

  // Výkonový graf jen v režimech Živě/Den (v Týden/Měsíc je karta skrytá)
  if (range !== 'week' && range !== 'month') {
    // Auto = výkon wallboxu na ose střídače (null = bez dat → mezera v křivce)
    // Bojler stejně (příkon Tuya zásuvky)
    const evse = d.evsePower || ts.map(() => null);
    const boiler = d.boilerPower || ts.map(() => null);
    const pData = [ts, col('totalPower'), col('load'), col('batteryPower'), col('feedInPower'), evse, boiler];
    const pSeries = [
      {},
      { label: 'Panely', stroke: '#f5b301', width: 1.5 },
      { label: 'Odběr', stroke: '#4a8fdb', width: 1.5 },
      { label: 'Baterie', stroke: '#3fb950', width: 1.5 },
      { label: 'Síť', stroke: '#ff6b6b', width: 1.5 },
      { label: 'Auto', stroke: '#a277e6', width: 1.5 },
      { label: 'Bojler', stroke: '#c94a36', width: 1.5 },
    ];
    rebuild('chartPower', 'power', pData, pSeries, d.highTariff?.length ? tariffBands(d.highTariff) : undefined);
  }

  // Soběstačnost je kumulativní od půlnoci – přes den konverguje ke konečné
  // denní hodnotě. V Živě/Den se kreslí průběh (bez šumu pod prahem spotřeby),
  // v Týden/Měsíc má granularitu jeden den: celý den = koncová hodnota dne.
  const isAgg = range === 'week' || range === 'month';
  const cons = col('totalConsumption');
  let ssr = col('selfSufficiencyRate').map((v, i) => (cons[i] >= SSR_MIN_KWH ? v : null));
  if (isAgg) ssr = dailySteps(ts, ssr);

  const sData = [ts, col('batterySoC'), ssr];
  const sSeries = [
    {},
    { label: 'SoC %', stroke: '#3fb950', width: 1.5, fill: 'rgba(63,185,80,.12)' },
    { label: isAgg ? 'Soběstačnost % (za den)' : 'Soběstačnost %', stroke: '#f5b301', width: 1.5 },
  ];
  rebuild('chartSoc', 'soc', sData, sSeries, { scales: { y: { range: [0, 100] } } });
}

// Denní granularita: každému vzorku přiřadí poslední ne-null hodnotu jeho
// (lokálního) dne, takže z průběžné křivky vzniknou vodorovné denní schody.
function dailySteps(ts, vals) {
  const out = new Array(ts.length).fill(null);
  const day = (t) => new Date(t * 1000).toDateString();
  let start = 0;
  for (let i = 1; i <= ts.length; i++) {
    if (i === ts.length || day(ts[i]) !== day(ts[start])) {
      let v = null;
      for (let j = i - 1; j >= start; j--) if (vals[j] != null) { v = vals[j]; break; }
      for (let j = start; j < i; j++) out[j] = v;
      start = i;
    }
  }
  return out;
}

// Pruhy vysokého tarifu HDO pod křivkami výkonového grafu (cihlová jako odznak v kartě
// Distribuční síť). Kreslí se v drawClear, takže mřížka i křivky jdou přes ně.
function tariffBands(spans) {
  return { hooks: { drawClear: [(u) => {
    const { ctx, bbox } = u;
    ctx.save();
    ctx.fillStyle = 'rgba(201, 74, 54, .16)';
    for (const [a, b] of spans) {
      const l = Math.max(bbox.left, u.valToPos(a, 'x', true));
      const r = Math.min(bbox.left + bbox.width, u.valToPos(b, 'x', true));
      if (r > l) ctx.fillRect(l, bbox.top, r - l, bbox.height);
    }
    ctx.restore();
  }] } };
}

function rebuild(elId, key, data, series, extra) {
  const el = document.getElementById(elId);
  const old = charts[key];
  if (old) {
    // přenes zapnuto/vypnuto z legendy, ať to obnova grafu neresetuje
    // (při jiné struktuře sérií – přepnutí režimu – se nechá výchozí stav)
    if (old.series.length === series.length) {
      series.forEach((s, i) => { if (i > 0) s.show = old.series[i].show; });
    }
    old.destroy();
  }
  charts[key] = new uPlot(makeOpts(series, extra), data, el);
}

function drawEmpty() {
  [['chartPower', 'power'], ['chartSoc', 'soc']].forEach(([id, key]) => {
    if (charts[key]) { charts[key].destroy(); charts[key] = null; }
    document.getElementById(id).innerHTML = '<p style="color:#8b949e">Žádná data pro toto období.</p>';
  });
}

// ---------- souhrnná bilance (Den = konečné hodnoty dne, Týden/Měsíc = součty dní) ----------
function lastVal(arr) { for (let i = arr.length - 1; i >= 0; i--) if (arr[i] != null) return arr[i]; return null; }
// součet dní; null, když období nemá ani jednu hodnotu
function sumVals(arr) { return arr.some((x) => x != null) ? arr.reduce((s, x) => s + (x || 0), 0) : null; }

// Den: denní čítače z posledního vzorku dne
function dayBalanceHtml(d) {
  const lv = (name) => lastVal(d.data[F[name]]);
  const v = {};
  BAL_COUNTERS.forEach((c) => { v[c] = lv(c); });
  v.ssr = lv('totalConsumption') >= SSR_MIN_KWH ? lv('selfSufficiencyRate') : null;
  v.evse = d.evseEnergy;
  v.boiler = d.boilerEnergy;
  return balanceHtml(v);
}

// Týden/Měsíc: součty denních čítačů; soběstačnost ze součtů stejným vzorcem
// jako solax.sh (výroba AC − do sítě) / spotřeba – průměr denních procent by
// dal stejnou váhu dnům s malou i velkou spotřebou
function periodBalanceHtml(d) {
  const v = {};
  BAL_COUNTERS.forEach((c) => { v[c] = sumVals(d.days[c] || []); });
  v.ssr = ssrOf(v.totalProductionInclBatt, v.totalGridOut, v.totalConsumption);
  v.evse = sumVals(d.evse || []);
  v.boiler = sumVals(d.boiler || []);
  return balanceHtml(v);
}

// soběstačnost ze součtů kWh: (výroba AC − do sítě) / spotřeba; null pro malou spotřebu
function ssrOf(prodAC, gridOut, cons) {
  return cons >= SSR_MIN_KWH && prodAC != null
    ? Math.max(0, Math.min(100, (prodAC - (gridOut || 0)) / cons * 100))
    : null;
}

const BAL_COUNTERS = ['totalProduction', 'totalProductionInclBatt', 'totalConsumption',
  'totalGridIn', 'totalGridOut', 'totalChargedIn', 'totalChargedOut'];

function balanceHtml(v) {
  const k = (x) => (x == null ? '–' : (+x).toFixed(1).replace('.', ','));
  const items = [
    ['Výroba DC', k(v.totalProduction), 'kWh'],
    ['Výroba AC', k(v.totalProductionInclBatt), 'kWh'],
    ['Spotřeba', k(v.totalConsumption), 'kWh'],
    ['Ze sítě', k(v.totalGridIn), 'kWh'],
    ['Do sítě', k(v.totalGridOut), 'kWh'],
    ['Nabito', k(v.totalChargedIn), 'kWh'],
    ['Vybito', k(v.totalChargedOut), 'kWh'],
    ['Soběstačnost', v.ssr == null ? '–' : Math.round(v.ssr), '%'],
  ];
  // období bez dat z wallboxu/bojleru (před instalací) položku nemají; obojí
  // je část spotřeby, proto hned za ní
  const parts = [];
  if (v.evse != null) parts.push(['Do auta', k(v.evse), 'kWh']);
  if (v.boiler != null) parts.push(['Bojler', k(v.boiler), 'kWh']);
  items.splice(3, 0, ...parts);
  return items.map(([l, x, u]) =>
    `<div class="bal-item"><span class="bal-label">${l}</span><span class="bal-val">${x}<small>${u}</small></span></div>`).join('');
}

// ---------- denní sloupcový přehled (Týden/Měsíc) ----------
async function loadDaily(range) {
  let d;
  try {
    // Rok = měsíční souhrny (stejný tvar odpovědi jako denní, jen d.unit = 'month')
    const api = range === 'year' ? '?api=monthly' : '?api=daily&range=' + range;
    d = await apiGet(api + anchorParam(range));
  } catch (e) { return; }
  const el = document.getElementById('chartDaily');
  const balEl = document.getElementById('balance');
  const empty = !d.ok || !d.count || d.production.every((v, i) => v == null && d.consumption[i] == null);
  if (empty) {
    lastDaily = null;
    el.innerHTML = '<p style="color:#8b949e">Žádná data pro toto období.</p>';
    if (range === currentRange) balEl.hidden = true;
    return;
  }
  // souhrnné dlaždice za období (jen když je uživatel pořád v tomhle režimu)
  if (range === currentRange) { balEl.innerHTML = periodBalanceHtml(d); balEl.hidden = false; }
  lastDaily = d;
  renderDaily(d);
}

// poslední data sloupcového přehledu – při změně šířky okna se překreslí
// (hustota popisků dnů závisí na šířce)
let lastDaily = null;
const DAY_LABEL_PX = 42;   // šířka popisku „28.10." i s mezerou
const MONTH_LABEL_PX = 28; // „čvc" / „97 %" i s mezerou
const MONTH_SHORT = ['led', 'úno', 'bře', 'dub', 'kvě', 'čvn', 'čvc', 'srp', 'zář', 'říj', 'lis', 'pro'];

function renderDaily(d) {
  const el = document.getElementById('chartDaily');
  const isMonth = d.unit === 'month';
  // každý n-tý popisek, ať se na úzkém displeji nesléva; tooltip má každý sloupec
  const slot = el.clientWidth / d.ts.length;
  const need = isMonth ? MONTH_LABEL_PX : DAY_LABEL_PX;
  const step = slot > 0 ? ([1, 2, 3, 5, 7].find((s) => slot * s >= need) || 7) : 1;

  // Bojler a auto jsou ČÁST spotřeby – vykreslí se jako cihlově červený spodek
  // modrého sloupce (bojler topí denně) a fialový díl nad ním (auto jen někdy);
  // výška celého sloupce = celá spotřeba.
  // Jen když je v období nějaký den má.
  const ev = (d.evse || []).some((v) => v != null) ? d.evse : null;
  const bo = (d.boiler || []).some((v) => v != null) ? d.boiler : null;
  const max = Math.max(1, ...d.production.map((v) => v || 0), ...d.consumption.map((v) => v || 0));
  const fmt = (v) => (v == null ? '–' : v.toFixed(1).replace('.', ','));
  const h = (v) => ((v || 0) / max * 100).toFixed(1);
  const bars = d.ts.map((t, i) => {
    const dt = new Date(t * 1000);
    const p = d.production[i], c = d.consumption[i];
    const b = bo && bo[i] > 0 && c > 0 ? Math.min(bo[i], c) : null;
    const e = ev && ev[i] > 0 && c > (b || 0) ? Math.min(ev[i], c - (b || 0)) : null;
    // Rok: zkratka měsíce + jeho soběstačnost pod ní; tooltip s celým názvem měsíce
    const ssr = isMonth ? ssrOf(d.days.totalProductionInclBatt[i], d.days.totalGridOut[i], c) : null;
    const lbl = isMonth ? MONTH_SHORT[dt.getMonth()] : `${dt.getDate()}.${dt.getMonth() + 1}.`;
    const tipLbl = isMonth ? dt.toLocaleDateString('cs-CZ', { month: 'long', year: 'numeric' }) : lbl;
    const pctOf = (x) => (x / c * 100).toFixed(1);
    const seg = (b != null ? `<b class="boiler" style="height:${pctOf(b)}%"></b>` : '')
      + (e != null ? `<b style="bottom:${pctOf(b || 0)}%;height:${pctOf(e)}%"></b>` : '');
    const tip = `${tipLbl} spotřeba ${fmt(c)} kWh` + (b != null ? `, z toho bojler ${fmt(b)} kWh` : '')
      + (e != null ? `, ${b != null ? '' : 'z toho '}auto ${fmt(e)} kWh` : '')
      + (ssr != null ? `, soběstačnost ${Math.round(ssr)} %` : '');
    const label = i % step !== 0 ? '&nbsp;'
      : lbl + (isMonth ? `<small>${ssr == null ? '&nbsp;' : Math.round(ssr) + ' %'}</small>` : '');
    return `<div class="day"><div class="bars">` +
      `<i class="prod" style="height:${h(p)}%" title="${tipLbl} výroba ${fmt(p)} kWh"></i>` +
      `<i class="cons" style="height:${h(c)}%" title="${tip}">${seg}</i>` +
      `</div><span class="dlabel">${label}</span></div>`;
  }).join('');
  el.innerHTML =
    // díly sloupce odspodu nahoru; modrá je zbytek spotřeby, jen když nějaký díl je
    `<div class="daily-legend"><span><i style="background:var(--accent)"></i>Výroba</span>` +
    (bo ? `<span><i style="background:var(--brick)"></i>Bojler</span>` : '') +
    (ev ? `<span><i style="background:var(--purple)"></i>Auto</span>` : '') +
    `<span><i style="background:var(--blue)"></i>${ev || bo ? 'Ostatní spotřeba' : 'Spotřeba'}</span></div>` +
    `<div class="daily">${bars}</div>`;
}

// ---------- ovládání ----------
function applyRange(range) {
  currentRange = range;
  const isDay = range === 'day';
  const isAgg = isAggRange(range);
  const isYear = range === 'year';
  document.getElementById('daynav').hidden = range === 'live';
  // souhrn: Den hned, Týden/Měsíc/Rok ho ukážou až po načtení dat (loadDaily)
  document.getElementById('balance').hidden = !isDay;
  document.getElementById('cardPower').hidden = isAgg;   // výkonový graf jen Živě/Den
  document.getElementById('cardDaily').hidden = !isAgg;  // sloupce jen Týden/Měsíc/Rok
  // graf baterie za rok by měl desítky tisíc bodů; soběstačnost je u měsíců přímo
  document.getElementById('cardSoc').hidden = isYear;
  document.getElementById('dailyTitle').textContent = isYear
    ? 'Měsíční přehled – výroba vs spotřeba (kWh)'
    : 'Denní přehled – výroba vs spotřeba (kWh)';
  // při přepnutí režimu vždy začni výchozím pohledem (dnešek / klouzavé okno)
  if (isDay) currentDay = todayStr();
  if (range === 'week') weekStart = null;
  if (range === 'month') monthStr = null;
  if (isYear) yearStr = null;
  if (range !== 'live') syncNav();
  if (isAgg) loadDaily(range);
  if (!isYear) loadSeries(range);   // graf baterie + soběstačnosti (kromě Roku)
}

document.querySelectorAll('.range button').forEach((b) => {
  b.addEventListener('click', () => {
    document.querySelector('.range button.active').classList.remove('active');
    b.classList.add('active');
    applyRange(b.dataset.range);
  });
});

document.getElementById('dayPrev').addEventListener('click', () => stepPeriod(-1));
document.getElementById('dayNext').addEventListener('click', () => stepPeriod(1));
document.getElementById('dayPick').addEventListener('change', (e) => {
  if (e.target.value) setDay(e.target.value);
});

window.addEventListener('resize', () => {
  const w = document.querySelector('main').clientWidth - 32;
  Object.values(charts).forEach((c) => c && c.setSize({ width: w, height: 260 }));
  if (lastDaily && !document.getElementById('cardDaily').hidden) renderDaily(lastDaily);
});

// ---------- smyčky ----------
refreshCurrent();
loadSeries(currentRange);
setInterval(refreshCurrent, 5000);
setInterval(() => { if (currentRange === 'live') loadSeries('live'); }, 15000);
