// MHM Temzilo Lite browser tour (dev tool, never shipped: docker/ is outside the ZIP whitelist).
//
// Full tour of every Lite screen plus the customer and admin lenses, in one language per run.
//   1. Stack up:   docker compose -f docker/docker-compose.yml up -d     (WP_DEBUG/WP_DEBUG_LOG are on in this stack)
//   2. Seed:       bash docker/demo-seed.sh --rebuild --lang=en           (or --lang=tr; same data shape in both languages)
//   3. Run:        node docker/wporg-shoot/tour.js en [phase,phase,...]
//      Phases (default all, in this order): screens, customer, admin, negative.
//   Output: <dev repo>/docs/qa/lite-1.1.0/tarayici-turu/<lang>/*.jpg + results-<lang>.json (override with QA_OUT).
//   The admin password is read from docker/.env at runtime and never printed. The customer account password is random per run.
//
// No plugin code is touched. Data changes made by the tour (hold time, tour customer, wizard product) are restored or removed.
const puppeteer = require('../../node_modules/puppeteer-core');
const fs = require('fs'), path = require('path'), cp = require('child_process');

const LANG = (process.argv[2] || 'en').toLowerCase();
if (!['en', 'tr'].includes(LANG)) { console.error('usage: node tour.js <en|tr> [phases]'); process.exit(1); }
const PHASES = (process.argv[3] || 'screens,customer,admin,negative').split(',');
const env = fs.readFileSync(path.join(__dirname, '..', '.env'), 'utf8');
const ADMIN_PASS = /^WP_ADMIN_PASS=(.*)$/m.exec(env)[1].trim();
const MAILPIT = 'http://localhost:' + ((/^MAILPIT_PORT=(.*)$/m.exec(env) || [0, '8044'])[1].trim());
const BASE = 'http://temzilo-dev.localhost';
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const OUTROOT = process.env.QA_OUT || path.join(__dirname, '..', '..', '..', 'mhm-temzilo-dev', 'docs', 'qa', 'lite-1.1.0', 'tarayici-turu');
const OUT = path.join(OUTROOT, LANG);
fs.mkdirSync(OUT, { recursive: true });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const TOUR_USER = 'mhmtemzilo-tour', TOUR_MAIL = 'tour.customer@example.test';
const TOUR_PASS = 'T' + Math.random().toString(36).slice(2) + 'Q9!' + Date.now().toString(36);

const wp = (args, input) => cp.execFileSync('docker', ['compose', '-f', path.join(__dirname, '..', 'docker-compose.yml'), 'exec', '-T', 'wpcli', 'wp', ...args], { encoding: 'utf8', input, env: { ...process.env, MSYS_NO_PATHCONV: '1' } }).trim();
const sql = (q) => wp(['db', 'query', q, '--skip-column-names']);
const opt = (n) => wp(['option', 'get', n, '--format=json']);
const P = {};
const dockerWeb = (cmd) => cp.execFileSync('docker', ['compose', '-f', path.join(__dirname, '..', 'docker-compose.yml'), 'exec', '-T', 'wordpress', 'sh', '-c', cmd], { encoding: 'utf8', env: { ...process.env, MSYS_NO_PATHCONV: '1' } });

// ---------------------------------------------------------------- results
const R = { lang: LANG, started: new Date().toISOString(), rows: [], findings: [], console: [], network: [], mails: [], purity: [], leaks: [], notes: [] };
const RES = path.join(OUTROOT, 'results-' + LANG + '.json');
if (fs.existsSync(RES) && process.env.RESUME) Object.assign(R, JSON.parse(fs.readFileSync(RES, 'utf8')));
const save = () => fs.writeFileSync(RES, JSON.stringify(R, null, 1));
let cur = 'init', shotN = 0, findingsBefore = 0;
const note = (t) => { R.notes.push(t); console.log('  note:', t); };
function F(sev, screen, title, steps, expected, actual, shot) {
  R.findings.push({ id: 'B' + (R.findings.length + 1) + '-' + LANG, sev, screen, title, steps, expected, actual, shot: shot || null });
  console.log('  FINDING [' + sev + '] ' + screen + ': ' + title);
}
async function step(name, fn) {
  cur = name; findingsBefore = R.findings.length;
  console.log('> ' + name);
  try { await fn(); } catch (e) { F('S2', name, 'Tour script step failed: ' + String(e.message).slice(0, 160), '(automation)', 'step completes', String(e.stack || e).slice(0, 400)); }
  const n = R.findings.length - findingsBefore;
  R.rows.push({ screen: name, lang: LANG, result: n ? 'BULGU x' + n : 'TAMAM' });
  save();
}

// ---------------------------------------------------------------- browser helpers
const IGNORE_NET = /favicon|\/wp-admin\/admin-ajax\.php\?action=heartbeat/;
function inst(p, label) {
  p.on('console', (m) => { if (['error', 'warning'].includes(m.type())) R.console.push({ screen: cur, page: label, type: m.type(), text: m.text().slice(0, 300), url: (m.location() || {}).url || '' }); });
  p.on('pageerror', (e) => R.console.push({ screen: cur, page: label, type: 'pageerror', text: String(e.message).slice(0, 300) }));
  p.on('response', (r) => { if (r.status() >= 400 && !IGNORE_NET.test(r.url())) R.network.push({ screen: cur, page: label, status: r.status(), url: r.url().replace(BASE, '').slice(0, 200) }); });
  p.on('requestfailed', (r) => { const f = (r.failure() || {}).errorText || ''; if (!/ERR_ABORTED/.test(f)) R.network.push({ screen: cur, page: label, status: 'FAILED ' + f, url: r.url().replace(BASE, '').slice(0, 200) }); });
}
async function launch() {
  return puppeteer.launch({ executablePath: CHROME, headless: 'new', args: ['--no-sandbox', '--host-resolver-rules=MAP temzilo-dev.localhost 127.0.0.1'] });
}
async function newPage(b, label, w, h) {
  const c = await b.createBrowserContext(); const p = await c.newPage();
  await p.setViewport({ width: w || 1280, height: h || 900 }); inst(p, label); p._ctx = c; return p;
}
async function adminLogin(p) {
  await p.goto(BASE + '/wp-login.php', { waitUntil: 'networkidle2' });
  await p.type('#user_login', 'admin'); await p.type('#user_pass', ADMIN_PASS);
  await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), p.click('#wp-submit')]);
}
async function go(p, url, wait) { await p.goto(url.startsWith('http') ? url : BASE + url, { waitUntil: 'networkidle2' }); await sleep(wait || 1500); }
async function shot(p, name, full) {
  const f = path.join(OUT, String(++shotN).padStart(2, '0') + '-' + name + '.jpg');
  try { await p.screenshot({ path: f, type: 'jpeg', quality: 80, fullPage: !!full }); } catch (e) { return null; }
  return path.relative(OUTROOT, f).replace(/\\/g, '/');
}
async function confirmAction(p, re) { // opens the inline confirm of the button matching re, then confirms it
  const okT = await p.evaluate((re) => { const e = [...document.querySelectorAll('.mhmui-confirm__trigger')].find((e) => new RegExp(re, 'i').test(e.textContent) && e.offsetParent); if (!e) return false; e.click(); return true; }, re);
  if (!okT) return false; await sleep(600);
  return p.evaluate(() => { const c = [...document.querySelectorAll('.mhmui-confirm__confirm')].find((e) => e.offsetParent); if (!c) return false; c.click(); return true; });
}
const clickText = (p, sel, re) => p.evaluate((sel, re) => { const e = [...document.querySelectorAll(sel)].find((e) => new RegExp(re, 'i').test(e.textContent) && e.offsetParent); if (!e) return false; e.click(); return true; }, sel, re);
const textOf = (p, sel) => p.evaluate((sel) => { const m = document.querySelector(sel) || document.body; return m.innerText; }, sel);

// ---------------------------------------------------------------- lens checks (purity, language leaks)
const PURITY = /licen[sc]|\bpro\b|premium|upgrade|upsell|unlock|lisans|yükselt|pro sürüm|şimdi satın al|buy now|activate key/i;
const TR_CHARS = /[çğışöüÇĞİŞÖÜ]/;
const EN_WORDS = /\b(the|and|your|you|with|for|of|to|is|are|appointment|booking|customer|save|cancel|time|times|hours?|email|order|please|settings|working|closed|open|free|choose|select|pay|payment|confirmed|paid|held|day|week)\b/i;
async function lens(p, screenName, sel, opts = {}) {
  const t = await textOf(p, sel || '#wpbody-content');
  const html = await p.evaluate((sel) => (document.querySelector(sel) || document.body).innerHTML, sel || '#wpbody-content');
  const hits = [...new Set((t.match(new RegExp(PURITY.source, 'gi')) || []))];
  const htmlHits = [...new Set((html.replace(/<script[\s\S]*?<\/script>/gi, '').replace(/id="footer-upgrade"/g, '').match(/(?:class|id|href|name)="[^"]*(?:licen[sc]e|upgrade|premium)[^"]*"/gi) || []))];
  if (hits.length || htmlHits.length) { const s = await shot(p, 'purity-' + screenName); R.purity.push({ screen: screenName, text: hits, markup: htmlHits.slice(0, 5) }); F('S1', screenName, 'Lite purity: licence/Pro/upgrade text or markup on screen', 'Open ' + screenName, 'no licence/Pro/upgrade text or link', 'text hits: ' + hits.join(', ') + ' markup: ' + htmlHits.slice(0, 3).join(' '), s); }
  const lines = [...new Set(t.split('\n').map((s) => s.trim()).filter((s) => s.length > 3))];
  const cand = LANG === 'tr' ? lines.filter((l) => EN_WORDS.test(l) && !opts.skipLeak) : lines.filter((l) => TR_CHARS.test(l) && !opts.skipLeak);
  if (cand.length) R.leaks.push({ screen: screenName, kind: LANG === 'tr' ? 'english-on-tr' : 'turkish-on-en', lines: cand.slice(0, 12) });
  return t;
}

// ---------------------------------------------------------------- mail
async function mailApi(pathname, init) { const r = await fetch(MAILPIT + pathname, init); return r.status === 200 && r.headers.get('content-type').includes('json') ? r.json() : null; }
async function mailClear() { await fetch(MAILPIT + '/api/v1/messages', { method: 'DELETE' }); }
async function mailWait(match, ms) {
  const end = Date.now() + (ms || 15000);
  while (Date.now() < end) {
    const l = await mailApi('/api/v1/messages?limit=100');
    const m = ((l && l.messages) || []).find((m) => match(m));
    if (m) return mailApi('/api/v1/message/' + m.ID);
    await sleep(1000);
  }
  return null;
}
const RAW_PH = /\{[a-z_]{3,}\}|\{\{|\}\}|%[0-9]*\$?[sd]|\[\[|<\?php|\bmhmtemzilo_[a-z_]+\b|\bNaN\b|undefined|\[object/i;
function mailCheck(label, m) {
  const entry = { label, ok: !!m };
  if (!m) { R.mails.push(entry); F('S1', 'Mail ' + label, 'Expected email did not arrive in Mailpit within 15 s', label, 'email in Mailpit', 'no matching message'); return; }
  const body = (m.HTML || '').replace(/<style[\s\S]*?<\/style>/gi, '') + '\n' + (m.Text || '');
  const ph = body.match(RAW_PH);
  Object.assign(entry, { subject: m.Subject, to: (m.To || []).map((t) => t.Address).join(','), htmlLen: (m.HTML || '').length, textLen: (m.Text || '').length, placeholder: ph ? ph[0] : null, excerpt: (m.Text || '').split(/\s+/).join(' ').slice(0, 420) });
  R.mails.push(entry);
  if (ph) F('S2', 'Mail ' + label, 'Raw placeholder or code in email body: ' + ph[0], label, 'no raw placeholders', 'found "' + ph[0] + '" in subject "' + m.Subject + '"');
  if (!(m.HTML || '').length) F('S2', 'Mail ' + label, 'Email has no HTML body', label, 'HTML + text parts', 'HTML empty');
  if (PURITY.test(m.Subject + body.replace(/<[^>]+>/g, ' '))) F('S2', 'Mail ' + label, 'Lite purity: licence/Pro/upgrade text in email', label, 'none', 'match: ' + (body.replace(/<[^>]+>/g, ' ').match(PURITY) || [''])[0]);
  const tr = TR_CHARS.test(m.Subject + (m.Text || ''));
  if (LANG === 'en' && tr) note('Mail ' + label + ' (EN) contains Turkish characters (could be customer/product data): ' + m.Subject);
}

// ---------------------------------------------------------------- front helpers
async function pickTimes(g, wanted) { // wanted: [{dayIdx,timeIdx}] over non-closed, non-full days; returns chosen labels
  const out = [];
  for (const w of wanted) {
    const days = await g.$$('.mhmtemzilo-picker__day:not(.is-closed):not(.is-full)');
    if (!days[w.dayIdx]) { out.push(null); continue; }
    let ok = false;
    for (let attempt = 0; attempt < 3 && !ok; attempt++) {
      await days[w.dayIdx].click(); await sleep(1300);
      try { await g.waitForSelector('.mhmtemzilo-picker__time:not([disabled])', { timeout: 8000 }); } catch (e) { continue; }
      const ts = await g.$$('.mhmtemzilo-picker__time:not([disabled])');
      if (!ts[w.timeIdx]) break;
      await ts[w.timeIdx].click(); await sleep(1500);
      ok = await g.evaluate(() => /\d\d:\d\d[–-]\d\d:\d\d/.test((document.querySelector('.mhmtemzilo-picker') || {}).innerText || ''));
    }
    out.push(ok ? true : null);
  }
  return out;
}
async function fillCheckout(g, who) {
  const set = async (sels, val) => {
    for (const s of sels) { const h = await g.$(s); if (h) { await h.click({ clickCount: 3 }); await h.type(val, { delay: 5 }); return true; } }
    return false;
  };
  await set(['#email', '#contact_email', 'input[name=email]'], who.email);
  await sleep(300);
  await set(['#billing-first_name', 'input[name=billing_first_name]', '#shipping-first_name'], who.first);
  await set(['#billing-last_name', 'input[name=billing_last_name]'], who.last);
  await set(['#billing-address_1', 'input[name=billing_address_1]'], '1 Example Street');
  await set(['#billing-postcode', 'input[name=billing_postcode]'], '34000');
  await set(['#billing-city', 'input[name=billing_city]'], 'Istanbul');
  await set(['#billing-phone', 'input[name=billing_phone]'], who.phone);
  const st = await g.$('#billing-state'); if (st) { const v = await g.evaluate(() => { const o = [...document.querySelectorAll('#billing-state option')].find((o) => o.value && o.value !== ''); return o ? o.value : ''; }); try { await g.select('#billing-state', v); } catch (e) {} }
  await sleep(600);
}
async function payWith(g, method) {
  await g.evaluate((m) => { const i = document.querySelector('input[name="radio-control-wc-payment-method-options"][value="' + m + '"]'); if (i) i.click(); }, method);
  await sleep(800);
}
async function placeOrder(g) {
  const sel = '.wc-block-components-checkout-place-order-button';
  await g.addStyleTag({ content: '.wc-block-components-notice-snackbar-list,.components-snackbar-list{display:none!important}' }); // the WC "quantity was changed" snackbar covers the button for a few seconds (noted as observation)
  await g.waitForSelector(sel); await sleep(400);
  await g.evaluate((s) => document.querySelector(s).scrollIntoView(), sel);
  await g.click(sel);
  try { await g.waitForFunction(() => /order-received/.test(location.href) || document.querySelector('.wc-block-components-notice-banner.is-error, .wc-block-components-validation-error'), { timeout: 30000 }); } catch (e) {}
  await sleep(1200);
  const m = /order-received\/(\d+)/.exec(g.url());
  return m ? +m[1] : null;
}
async function bookOnce(b, { product, who, method, picks, label, account }) {
  const g = account || await newPage(b, label, 1280, 1700);
  await go(g, '/?add-to-cart=' + product, 600);
  await go(g, '/checkout/', 900);
  await g.waitForSelector('.mhmtemzilo-picker__day', { timeout: 20000 });
  const chosen = await pickTimes(g, picks);
  await fillCheckout(g, who);
  await payWith(g, method);
  return { g, chosen };
}

// ================================================================ phases
async function phaseScreens(b) {
  const p = await newPage(b, 'admin', 1280, 900);
  await step('Giris (admin)', async () => { await adminLogin(p); if (!/wp-admin/.test(p.url())) F('S1', 'login', 'Admin login failed', 'login', 'dashboard', p.url()); });
  let detailHref = '';

  await step('Appointments - Upcoming (varsayilan)', async () => {
    await go(p, '/wp-admin/admin.php?page=mhm-temzilo', 2000); await lens(p, 'appointments'); await shot(p, 'appointments-upcoming', true);
    const t = await textOf(p, '#wpbody-content');
    if (/PHP (Notice|Warning|Deprecated|Fatal)|Notice:|Warning:|Deprecated:/.test(t)) F('S1', 'appointments', 'PHP notice text visible on screen', 'open', 'clean', t.match(/.{0,60}(Notice|Warning|Deprecated).{0,80}/)[0], await shot(p, 'appointments-phpnotice'));
    detailHref = await p.evaluate(() => { const a = [...document.querySelectorAll('tr')].find((r) => /#\d+/.test(r.textContent)); const l = a && [...a.querySelectorAll('a')].find((x) => /view=detail/.test(x.href)); return l ? l.href : ''; });
    if (!detailHref) F('S1', 'appointments', 'No detail link found in list', 'open', 'Open link per row', 'none');
  });
  for (const tab of ['today', 'past', 'cancelled']) {
    await step('Appointments - sekme ' + tab, async () => {
      await go(p, '/wp-admin/admin.php?page=mhm-temzilo&tab=' + tab, 1800); await lens(p, 'appointments-' + tab); await shot(p, 'appointments-' + tab);
      const cur_ = await p.evaluate(() => (document.querySelector('.mhmui-tabs__tab--current') || {}).textContent || '');
      if (!cur_) F('S2', 'appointments-' + tab, 'Tab ' + tab + ' not marked current when opened by ?tab=', 'open ?tab=' + tab, 'tab highlighted', 'no current tab');
    });
  }
  await step('Appointments - tab tiklama + siralama', async () => {
    await go(p, '/wp-admin/admin.php?page=mhm-temzilo', 1500);
    await p.evaluate(() => { const a = [...document.querySelectorAll('.mhmui-tabs__tab')]; a[2] && a[2].click(); }); await sleep(1500);
    const urlPast = p.url();
    if (!/tab=past/.test(urlPast)) { const a = await p.evaluate(() => [...document.querySelectorAll('.mhmui-tabs__tab')].map((x) => x.getAttribute('href'))); note('tab click href/url: ' + urlPast + ' ' + a.join(',')); }
    const first = await textOf(p, 'tbody tr');
    await p.click('.mhmui-table__sort'); await sleep(1500);
    const first2 = await textOf(p, 'tbody tr');
    if (first === first2) note('sort toggle did not change first row (could be single day) ' + first.slice(0, 40).replace(/\s+/g, ' '));
    await shot(p, 'appointments-sorted');
  });
  await step('Appointments - CSV disa aktarim', async () => {
    await go(p, '/wp-admin/admin.php?page=mhm-temzilo', 1500);
    const href = await p.evaluate(() => { const a = [...document.querySelectorAll('a')].find((x) => /export\.csv/.test(x.href)); return a ? a.href : ''; });
    if (!href) return F('S1', 'csv', 'Export CSV link not found', 'open list', 'link to export.csv', 'none');
    const r = await p.evaluate(async (h) => { const x = await fetch(h, { credentials: 'same-origin' }); const b = new Uint8Array(await x.arrayBuffer()); return { status: x.status, type: x.headers.get('content-type'), disp: x.headers.get('content-disposition'), len: b.length, head: Array.from(b.slice(0, 3)), text: new TextDecoder('utf-8').decode(b) }; }, href);
    const lines = r.text.replace(/^\uFEFF/, '').split(/\r?\n/).filter(Boolean);
    fs.writeFileSync(path.join(OUT, 'export-' + LANG + '.csv'), r.text);
    const header = lines[0] || '';
    R.csv = { status: r.status, type: r.type, disp: r.disp, bom: r.head.join(',') === '239,187,191', rows: lines.length - 1, header };
    if (r.status !== 200) F('S1', 'csv', 'CSV export did not return 200', 'GET export.csv', '200', String(r.status));
    if (/<\?php|<br\s*\/?>|Notice:|Warning:|Deprecated:|Fatal error/i.test(r.text)) F('S1', 'csv', 'PHP/HTML text inside CSV output', 'GET export.csv', 'pure CSV', (r.text.match(/<\?php|<br|Notice:|Warning:|Deprecated:|Fatal error/i) || [''])[0]);
    if (!/csv/i.test(r.type || '')) F('S2', 'csv', 'CSV content-type not csv', 'GET export.csv', 'text/csv', String(r.type));
    if (header.split(/[;,]/).length < 6) F('S2', 'csv', 'CSV header has fewer than 6 columns', 'GET export.csv', 'columns present', header);
    if (lines.length - 1 < 10) F('S2', 'csv', 'CSV has fewer rows than seeded appointments (18)', 'GET export.csv', '18 rows', String(lines.length - 1));
    const hasTr = TR_CHARS.test(r.text);
    R.csv.trChars = hasTr;
    if (LANG === 'tr' && !hasTr) note('CSV (TR) has no Turkish characters at all (check data)');
    if (/Ã§|Ã¶|Ã¼|Ä±|ÅŸ|Ä°|Ã‡|Ãœ|Ã–/.test(r.text)) F('S1', 'csv', 'Turkish characters mojibake in CSV', 'GET export.csv', 'UTF-8 intact', (r.text.match(/.{0,20}(Ã§|Ã¶|Ã¼|Ä±|ÅŸ|Ä°).{0,20}/) || [''])[0]);
    note('CSV: ' + r.status + ' ' + r.type + ' bom=' + R.csv.bom + ' rows=' + R.csv.rows + ' header=' + header.slice(0, 160));
  });
  await step('Randevu ayrintisi', async () => {
    if (!detailHref) return;
    await go(p, detailHref, 2200); await lens(p, 'detail'); await shot(p, 'detail', true);
  });
  await step('Randevu ekle (manuel) - dialog', async () => {
    await go(p, '/wp-admin/admin.php?page=mhm-temzilo', 1500);
    await p.click('.mhmui-button--primary'); await sleep(1500);
    await lens(p, 'add-dialog', '.components-modal__frame'); await shot(p, 'add-dialog');
  });
  await step('Calisma saatleri', async () => {
    await go(p, '/wp-admin/admin.php?page=mhmtemzilo-schedule', 2000); await lens(p, 'working-hours'); await shot(p, 'working-hours', true);
  });
  await step('Ayarlar', async () => {
    await go(p, '/wp-admin/admin.php?page=mhmtemzilo-settings', 2000); await lens(p, 'settings'); await shot(p, 'settings', true);
  });
  await step('Urun duzenleme - Temzilo sekmesi', async () => {
    await go(p, '/wp-admin/post.php?post=' + P.consult + '&action=edit', 2000);
    const ok = await p.evaluate(() => { const a = [...document.querySelectorAll('.wc-tabs li a')].find((x) => /temzilo/i.test(x.textContent)); if (!a) return false; a.click(); return true; });
    if (!ok) return F('S1', 'product-tab', 'Temzilo tab missing on product edit', 'open product 601', 'tab present', 'absent');
    await sleep(700);
    await lens(p, 'product-tab', '.panel[id*=temzilo], #mhmtemzilo_product_data, .mhmtemzilo_options_panel');
    await p.evaluate(() => document.querySelector('#woocommerce-product-data').scrollIntoView()); await shot(p, 'product-tab');
  });
  await step('Kurulum sihirbazi: 5 adim (hosgeldin + 5)', async () => {
    // D1: page load without PHP notice is checked by debug.log slice; D3: duration meta untouched; D7: step 3 price cards, step 5 heading.
    wp(['post', 'meta', 'update', String(P.dental), '_mhmappt_duration', 'abc']); // D3 probe: invalid duration meta must be left as is
    await go(p, '/wp-admin/admin.php?page=mhmtemzilo-settings', 1500);
    const entry = await p.evaluate(() => { const a = document.querySelector('.mhmtemzilo-products__wizard'); return a ? a.href : ''; });
    if (!entry) F('S1', 'wizard', 'Wizard re-run entry missing on Settings', 'Settings', 'Open the setup wizard link', 'absent');
    await p.click('.mhmtemzilo-products__wizard'); await sleep(2500);
    await lens(p, 'wizard-0', '#wpbody-content'); await shot(p, 'wizard-0-welcome');
    await p.click('.mhmtemzilo-setup__next'); await sleep(1500);
    for (let i = 1; i <= 4; i++) {
      if (i === 3) { // choose the existing product with the invalid-duration probe
        const opt = await p.evaluate(() => { const s = document.querySelector('#mhmtemzilo-product-existing'); if (!s) return null; const o = [...s.options].find((o) => /Dental|Di[sş]/i.test(o.textContent)); if (o) { s.value = o.value; s.dispatchEvent(new Event('change', { bubbles: true })); } return o ? o.textContent : null; });
        if (opt) { const ex = await p.$('input[name="mhmtemzilo-seg-1"][value="existing"]'); if (ex) await ex.click(); await sleep(400); await p.evaluate((v) => { const s = document.querySelector('#mhmtemzilo-product-existing'); const o = [...s.options].find((o) => /Dental|Di[sş]/i.test(o.textContent)); const set = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value').set; set.call(s, o.value); s.dispatchEvent(new Event('change', { bubbles: true })); }); await sleep(800); }
      }
      await lens(p, 'wizard-' + i, '#wpbody-content'); await shot(p, 'wizard-' + i, true);
      await p.click('.mhmtemzilo-setup__next'); await sleep(2200);
    }
    await lens(p, 'wizard-5', '#wpbody-content'); await shot(p, 'wizard-5-done', true);
    const t5 = await textOf(p, '#wpbody-content');
    R.wizard5 = t5.split('\n').filter((l) => /\d/.test(l)).slice(0, 3);
    const dur = wp(['post', 'meta', 'get', String(P.dental), '_mhmappt_duration']);
    if (dur !== 'abc') F('S2', 'wizard (D3)', 'Wizard overwrote an invalid duration meta with a store default', 'set _mhmappt_duration=abc on product 603; run wizard step 3 with that product; save', 'meta left as is (D3)', 'meta is now "' + dur + '"');
    else note('D3 ok: invalid _mhmappt_duration meta left untouched by wizard step 3');
  });
  await p._ctx.close();
}

function cleanupTourData() { // removes what earlier tour runs created (orders by tour e-mail addresses, manual tour appointments); demo data is untouched
  wp(['eval', 'foreach (wc_get_orders(array("limit"=>-1,"return"=>"ids","status"=>array_keys(wc_get_order_statuses()))) as $i) { $o = wc_get_order($i); if ($o && !$o->get_meta("_mhmappt_demo") && preg_match("/(guest|stale|race|hold)\\.(tour|two)|tour\\.customer|^a\\.b@|manual\\.tour/", $o->get_billing_email())) { $o->delete(true); } }']);
  sql("DELETE o FROM wp_mhmappt_occupancy o JOIN wp_mhmappt_reservations r ON r.id=o.reservation_id WHERE r.customer_name LIKE 'Tour %' OR r.customer_name IN ('Race Winner','Guest Tour','Guest Tour','Hold Tour','Stale Tour','A B')");
  sql("DELETE FROM wp_mhmappt_reservations WHERE customer_name LIKE 'Tour %' OR customer_name IN ('Race Winner','Guest Tour','Hold Tour','Stale Tour','A B')");
}
async function phaseCustomer(b) {
  cleanupTourData();
  // Tour customer account
  try { wp(['user', 'get', TOUR_USER, '--field=ID']); wp(['user', 'update', TOUR_USER, '--user_pass=' + TOUR_PASS, '--skip-email']); } catch (e) { wp(['user', 'create', TOUR_USER, TOUR_MAIL, '--role=customer', '--user_pass=' + TOUR_PASS, '--first_name=Tour', '--last_name=Customer']); }
  await mailClear();
  const guest = { email: 'guest.tour@example.test', first: 'Guest', last: 'Tour', phone: '5550100201' };
  let orderGuest1 = null, orderGuest2 = null, orderAcct = null, orderCod = null;
  const b1 = await launch(); // separate browser so cookies are clean
  const bb = b1;

  await step('Musteri(misafir) - urun sayfasi + sepet', async () => {
    const g = await newPage(bb, 'guest-product', 1280, 1400);
    await go(g, wp(['eval', 'echo get_permalink(' + P.consult + ');']), 1500); await lens(g, 'product-page', 'main'); await shot(g, 'front-product');
    await go(g, '/?add-to-cart=' + P.consult + '', 800); await go(g, '/cart/', 2000); await lens(g, 'cart', 'main'); await shot(g, 'front-cart');
    await go(g, '/checkout/', 2500); await g.waitForSelector('.mhmtemzilo-picker__day');
    await lens(g, 'checkout-picker', '.mhmtemzilo-picker'); await shot(g, 'front-checkout-picker');
    await g._ctx.close();
  });

  await step('Musteri(misafir) - 1 saat + havale (sonra ode)', async () => {
    const { g, chosen } = await bookOnce(bb, { product: P.consult, who: guest, method: 'bacs', picks: [{ dayIdx: 3, timeIdx: 1 }], label: 'guest-bacs' });
    await shot(g, 'front-checkout-before-place', true);
    orderGuest1 = await placeOrder(g);
    if (!orderGuest1) { const err = await textOf(g, 'main'); return F('S1', 'guest-bacs', 'Order not placed', 'pick 1 time, BACS, place order', 'order-received page', 'stayed on checkout: ' + err.replace(/\s+/g, ' ').slice(0, 200), await shot(g, 'front-checkout-fail', true)); }
    await sleep(800); await lens(g, 'order-received-bacs', 'main'); await shot(g, 'front-order-received-bacs', true);
    const card = await g.evaluate(() => { const c = document.querySelector('.mhmtemzilo-appointment'); return c ? { txt: c.innerText, links: [...c.querySelectorAll('a')].map((a) => a.textContent.trim() + '|' + a.href.slice(0, 120)) } : null; });
    R.cardBacs = card;
    if (!card) F('S1', 'order-received', 'No appointment card on order-received (BACS)', 'place BACS order', 'appointment card', 'no .mhmtemzilo-appointment');
    else {
      if (/confirmed|onay/i.test(card.txt) && !card.links.some((l) => /mhmappt_ics|\.ics/i.test(l))) F('S2', 'order-received', 'No .ics link on appointment card', 'view card', '.ics link', card.links.join(' ; '));
      if (/confirmed|onay/i.test(card.txt) && !card.links.some((l) => /google\.com\/calendar/i.test(l))) F('S2', 'order-received', 'No Google Calendar link on appointment card', 'view card', 'Google Calendar link', card.links.join(' ; '));
      if (!/held|awaiting|bekle|tutul|rezerve/i.test(card.txt)) note('card status text (BACS): ' + card.txt.replace(/\s+/g, ' ').slice(0, 160));
      const ics = card.links.find((l) => /mhmappt_ics/.test(l)); if (ics) { const url = ics.split('|')[1]; const r = await g.evaluate(async (u) => { const x = await fetch(u); return { s: x.status, t: (await x.text()).slice(0, 80), ct: x.headers.get('content-type') }; }, url); if (r.s !== 200 || !/BEGIN:VCALENDAR/.test(r.t)) F('S2', 'order-received', '.ics link did not return a calendar file', 'GET ics', '200 BEGIN:VCALENDAR', JSON.stringify(r)); }
    }
    await g._ctx.close();
    const m = await mailWait((m) => /guest\.tour/.test(JSON.stringify(m.To)) , 15000);
    mailCheck('misafir havale musteri e-postasi', m);
    const am = await mailWait((m) => /admin|temzilo@|wordpress@|@localhost|@example/.test(JSON.stringify(m.To)) && !/guest\.tour/.test(JSON.stringify(m.To)), 6000);
    mailCheck('yonetici yeni siparis/randevu e-postasi', am);
  });

  await step('Yonetici: havale tutmasi siparis + admin listesinde', async () => {
    if (!orderGuest1) return;
    const p = await newPage(bb, 'admin-hold', 1280, 900); await adminLogin(p);
    await go(p, '/wp-admin/admin.php?page=mhm-temzilo', 2000);
    const row = await p.evaluate((id) => { const r = [...document.querySelectorAll('tbody tr')].find((r) => r.textContent.includes('#' + id)); return r ? r.innerText.replace(/\s+/g, ' ') : ''; }, orderGuest1);
    if (!/Held|Bekl|Tutul/i.test(row)) F('S1', 'admin-hold', 'Held BACS booking missing/not "Held" in admin list', 'open Appointments', 'row with order #' + orderGuest1 + ' Held', row || 'row not found', await shot(p, 'admin-hold-missing'));
    note('admin row for BACS order: ' + row.slice(0, 120));
    await go(p, '/wp-admin/post.php?post=' + orderGuest1 + '&action=edit', 2000);
    let hasBox = await p.evaluate(() => !!document.querySelector('#mhmtemzilo_appointment'));
    if (!hasBox) { await go(p, '/wp-admin/admin.php?page=wc-orders&action=edit&id=' + orderGuest1, 2000); hasBox = await p.evaluate(() => !!document.querySelector('#mhmtemzilo_appointment')); }
    if (!hasBox) F('S2', 'order-edit', 'Appointment box missing on admin order screen', 'open order #' + orderGuest1, '#mhmtemzilo_appointment box', 'absent', await shot(p, 'admin-order-nobox'));
    else { await lens(p, 'order-edit-box', '#mhmtemzilo_appointment'); await shot(p, 'admin-order-box'); }
    await p._ctx.close();
  });

  await step('Musteri(misafir) - ayni gun degil 2 saat (2 farkli gun)', async () => {
    const { g } = await bookOnce(bb, { product: P.counsel, who: { ...guest, email: 'guest.two@example.test' }, method: 'bacs', picks: [{ dayIdx: 1, timeIdx: 1 }, { dayIdx: 3, timeIdx: 0 }], label: 'guest-two' });
    const sum = await textOf(g, '.mhmtemzilo-picker'); R.twoSummary = sum.replace(/\n+/g, ' | ').slice(-260);
    if (!/2 ×/.test(sum)) F('S1', 'guest-two', 'Summary does not show 2 x price for 2 chosen times', 'choose 2 times on different days', '2 × price', sum.replace(/\n+/g, ' | ').slice(-200), await shot(g, 'front-two-summary', true));
    await shot(g, 'front-two-times', true);
    orderGuest2 = await placeOrder(g);
    if (!orderGuest2) return F('S1', 'guest-two', 'Order with 2 times not placed', 'place order', 'order-received', 'stayed', await shot(g, 'front-two-fail', true));
    const n = await g.evaluate(() => document.querySelectorAll('.mhmtemzilo-appointment__card').length);
    await shot(g, 'front-order-received-two', true);
    if (n !== 2) F('S1', 'order-received', 'Order with 2 times shows ' + n + ' appointment cards', 'view order-received', '2 cards', String(n), await shot(g, 'front-order-received-two-bad'));
    const rows = sql("SELECT status, DATE_FORMAT(starts_at,'%Y-%m-%d %H:%i') FROM wp_mhmappt_reservations WHERE order_id=" + orderGuest2);
    note('2-time order #' + orderGuest2 + ' rows: ' + rows.replace(/\s+/g, ' '));
    await g._ctx.close();
  });

  await step('Musteri(hesap) - giris, 1 saat + kapida ode (COD)', async () => {
    const g = await newPage(bb, 'acct', 1280, 1700);
    await go(g, '/my-account/', 1500);
    await g.type('#username', TOUR_USER); await g.type('#password', TOUR_PASS);
    await Promise.all([g.waitForNavigation({ waitUntil: 'networkidle2' }), g.click('button[name=login]')]);
    await shot(g, 'front-account-dashboard'); await lens(g, 'my-account', 'main');
    await go(g, '/?add-to-cart=' + P.dental + '', 600); await go(g, '/checkout/', 900); await g.waitForSelector('.mhmtemzilo-picker__day', { timeout: 20000 });
    await pickTimes(g, [{ dayIdx: 4, timeIdx: 2 }]); await sleep(800);
    await fillCheckout(g, { email: TOUR_MAIL, first: 'Tour', last: 'Customer', phone: '5550100202' });
    await payWith(g, 'cod'); await shot(g, 'front-checkout-cod', true);
    orderCod = await placeOrder(g);
    if (!orderCod) return F('S1', 'account-cod', 'COD order not placed', 'logged-in, pick 1, COD, place', 'order-received', 'stayed: ' + (await textOf(g, 'main')).replace(/\s+/g, ' ').slice(0, 160), await shot(g, 'front-cod-fail', true));
    await lens(g, 'order-received-cod', 'main'); await shot(g, 'front-order-received-cod', true);
    const status = wp(['post', 'get', String(orderCod), '--field=post_status']) || '';
    const rs = sql('SELECT status, payment_state FROM wp_mhmappt_reservations WHERE order_id=' + orderCod);
    R.cod = { order: orderCod, rs: rs.replace(/\s+/g, ' ') }; note('COD order #' + orderCod + ' reservation: ' + R.cod.rs);
    // My account: view order
    await go(g, '/my-account/view-order/' + orderCod + '/', 2000); await lens(g, 'my-account-view-order', 'main'); await shot(g, 'front-account-view-order', true);
    const card = await g.evaluate(() => { const c = document.querySelector('.mhmtemzilo-appointment'); return c ? { txt: c.innerText, links: [...c.querySelectorAll('a,button')].map((a) => a.textContent.trim() + '|' + (a.href || '').slice(0, 100)) } : null; });
    R.cardAccount = card;
    if (!card) F('S1', 'my-account', 'No appointment card on My Account -> view order', 'open view-order', 'appointment card', 'none', await shot(g, 'front-account-nocard'));
    else {
      if (!card.links.some((l) => /google\.com\/calendar/i.test(l))) F('S2', 'my-account', 'No Google Calendar link in My Account card', 'view', 'link', card.links.join(' ; '));
      if (!card.links.some((l) => /mhmappt_ics/i.test(l))) F('S2', 'my-account', 'No .ics link in My Account card', 'view', 'link', card.links.join(' ; '));
      if (card.links.some((l) => /cancel|reschedul|iptal|ertele|de[gğ]i[sş]tir/i.test(l.split('|')[0]))) note('Lite offers a customer cancel/reschedule control on the card: ' + card.links.join(' ; '));
    }
    await go(g, '/my-account/orders/', 1500); await shot(g, 'front-account-orders');
    const cancelLinks = await g.evaluate(() => [...document.querySelectorAll('a')].filter((a) => /cancel|iptal/i.test(a.textContent + a.className)).map((a) => a.textContent.trim()));
    R.customerCancelUI = cancelLinks;
    note('Customer-side cancel/reschedule UI in Lite (My Account): ' + (cancelLinks.length ? cancelLinks.join(',') : 'none (by design: cancel and reschedule are admin-only in Lite)'));
    orderAcct = orderCod;
    await g._ctx.close();
    const m = await mailWait((m) => /tour\.customer/.test(JSON.stringify(m.To)), 15000); mailCheck('hesap COD musteri e-postasi', m);
  });
  await bb.close();
  R.orders = { orderGuest1, orderGuest2, orderCod };
  return { orderGuest1, orderGuest2, orderCod };
}

async function phaseProduct(b) {
  await step('Urun sayfasi (misafir)', async () => { const g = await newPage(b, 'guest-product', 1280, 1400); await go(g, wp(['eval', 'echo get_permalink(' + P.consult + ');']), 1500); await lens(g, 'product-page', 'main'); await shot(g, 'front-product'); await g._ctx.close(); });
}

async function phaseAdmin(b, ctx) {
  const p = await newPage(b, 'admin', 1280, 900); await adminLogin(p);
  const nonce = async () => { await go(p, '/wp-admin/admin.php?page=mhm-temzilo', 1500); return p.evaluate(() => { const a = [...document.querySelectorAll('a')].find((x) => /export\.csv/.test(x.href)); const m = a && /_wpnonce=([^&]+)/.exec(a.href); return m ? decodeURIComponent(m[1]) : ''; }); };
  let addedId = null;

  await step('Yonetici: manuel randevu ekleme (e-posta kutusu isaretli)', async () => {
    await mailClear();
    await go(p, '/wp-admin/admin.php?page=mhm-temzilo', 1500);
    await p.click('.mhmui-button--primary'); await sleep(1500);
    await p.select('#mhmtemzilo-add-product', await p.evaluate(() => { const o = [...document.querySelector('#mhmtemzilo-add-product').options].find((o) => /Dental|Di[sş]/i.test(o.textContent)); return o.value; })); await sleep(1500);
    // next week day with free time
    await p.evaluate(() => { const n = [...document.querySelectorAll('[role=dialog] button, .mhmui-modal button')].find((b) => /Next week|Gelecek|Sonraki/i.test(b.textContent)); if (n) n.click(); }); await sleep(1500);
    const days = await p.$$('[role=dialog] .mhmtemzilo-picker__day:not(.is-closed):not(.is-full):not([disabled]), .mhmui-modal .mhmtemzilo-picker__day:not(.is-closed):not(.is-full):not([disabled])');
    if (!days.length) return F('S1', 'admin-add', 'No free day in manual add picker', 'open add, pick service, next week', 'free days', 'none', await shot(p, 'admin-add-nodays'));
    await days[1].click(); await sleep(1200);
    const times = await p.$$('.mhmtemzilo-picker__time:not([disabled])'); await times[2].click(); await sleep(600);
    await p.type('#mhmtemzilo-add-name', 'Tour Manual Müşteri'); await p.type('#mhmtemzilo-add-phone', '5550100300'); await p.type('#mhmtemzilo-add-email', 'manual.tour@example.test');
    const chk = await p.$eval('#mhmtemzilo-add-notify', (e) => e.checked); if (!chk) await p.click('#mhmtemzilo-add-notify');
    await shot(p, 'admin-add-filled');
    await p.click('.mhmtemzilo-modal button[type=submit], [role=dialog] button[type=submit], .mhmui-modal button[type=submit]'); await sleep(2500);
    const body = await textOf(p, '#wpbody-content');
    await shot(p, 'admin-add-after', true);
    if (!/Manual Müşteri/.test(body)) F('S1', 'admin-add', 'Manually added appointment not shown in the list', 'fill + submit', 'row visible', 'not found', await shot(p, 'admin-add-missing'));
    const id = sql("SELECT id FROM wp_mhmappt_reservations WHERE customer_name='Tour Manual Müşteri' ORDER BY id DESC LIMIT 1");
    addedId = id; if (!id) return F('S1', 'admin-add', 'No DB row for manual appointment', 'submit', 'row', 'none');
    const tr = sql("SELECT customer_name FROM wp_mhmappt_reservations WHERE id=" + id); if (tr !== 'Tour Manual Müşteri') F('S2', 'admin-add', 'Turkish characters in customer name changed on save', 'name "Tour Manual Müşteri"', 'same', tr);
    const m = await mailWait((m) => /manual\.tour/.test(JSON.stringify(m.To)), 15000); mailCheck('manuel randevu musteri e-postasi', m);
  });

  await step('Yonetici: ayrinti + saat degistir (e-posta isaretli)', async () => {
    if (!addedId) return;
    await mailClear();
    await go(p, '/wp-admin/admin.php?page=mhm-temzilo&view=detail&id=' + addedId, 2500); await shot(p, 'admin-detail-before', true);
    const before = sql("SELECT starts_at FROM wp_mhmappt_reservations WHERE id=" + addedId);
    const days = await p.$$('.mhmtemzilo-picker__day:not(.is-closed):not(.is-full):not([disabled])');
    if (days.length < 2) return F('S1', 'admin-reschedule', 'No alternative days on detail picker', 'open detail', 'free days', String(days.length));
    await days[days.length > 2 ? 2 : 1].click(); await sleep(1200);
    const ts = await p.$$('.mhmtemzilo-picker__time:not([disabled])'); await ts[ts.length - 1].click(); await sleep(600);
    const n = await p.$eval('input[name="mhmtemzilo-move-notify"], #mhmtemzilo-move-notify', (e) => e.checked).catch(() => null);
    if (n === false) await p.click('#mhmtemzilo-move-notify');
    await shot(p, 'admin-detail-picked', true);
    await p.evaluate(() => { const b = [...document.querySelectorAll('button.button-primary')].find((b) => b.offsetParent && b.type === 'button'); b.click(); }); await sleep(2500);
    const after = sql("SELECT starts_at FROM wp_mhmappt_reservations WHERE id=" + addedId);
    if (before === after) F('S1', 'admin-reschedule', 'Change time did not change starts_at', 'pick new slot, Change time', 'time changed', before + ' = ' + after, await shot(p, 'admin-reschedule-nochange', true));
    const rc = sql("SELECT reschedule_count FROM wp_mhmappt_reservations WHERE id=" + addedId); note('reschedule_count after admin change with "count" box default: ' + rc);
    await shot(p, 'admin-detail-after', true);
    const m = await mailWait((m) => /manual\.tour/.test(JSON.stringify(m.To)), 15000); mailCheck('saat degisti musteri e-postasi', m);
  });

  await step('Yonetici: tamamlandi / gelmedi / iptal (REST + UI)', async () => {
    if (!addedId) return;
    const nn = await nonce();
    const call = (m, u, body) => p.evaluate(async (m, u, body, nn) => { const r = await fetch('/wp-json/mhmtemzilo/v1/admin' + u, { method: m, headers: { 'X-WP-Nonce': nn, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' }); let j = null; try { j = await r.json(); } catch (e) {} return { s: r.status, j }; }, m, u, body, nn);
    const ids = sql("SELECT id FROM wp_mhmappt_reservations WHERE status='confirmed' AND customer_name NOT LIKE 'Tour%' AND product_name IN (SELECT post_title FROM wp_posts WHERE ID IN (" + [P.counsel, P.consult, P.lesson, P.dental].join(',') + ")) AND starts_at > UTC_TIMESTAMP() ORDER BY starts_at LIMIT 2").split(/\s+/);
    const detail = await call('GET', '/appointments/' + ids[0]); R.detailApi = { s: detail.s, keys: Object.keys(detail.j || {}).slice(0, 20) };
    // Mark completed is allowed for past/started only? try both via UI buttons on detail page for a confirmed future row
    await go(p, '/wp-admin/admin.php?page=mhm-temzilo&view=detail&id=' + ids[0], 2200);
    const btns = await p.evaluate(() => [...document.querySelectorAll('#wpbody-content button, #wpbody-content a.button')].filter((b) => b.offsetParent).map((b) => b.textContent.trim()).filter(Boolean));
    R.detailButtons = btns; note('detail buttons for a confirmed future appointment: ' + btns.join(' | '));
    await shot(p, 'admin-detail-confirmed', true);
    // no-show / completed via REST status endpoint
    const st = async (id, s) => call('POST', '/appointments/' + id + '/status', { status: s });
    await confirmAction(p, 'completed|tamam'); await sleep(2200); const c1 = sql('SELECT status FROM wp_mhmappt_reservations WHERE id=' + ids[0]); await shot(p, 'admin-mark-completed', true);
    if (c1 !== 'completed') F('S2', 'admin-status', 'Mark completed did not set completed', 'detail > Mark completed > confirm', 'completed', c1);
    await go(p, '/wp-admin/admin.php?page=mhm-temzilo&view=detail&id=' + ids[1], 2200); await confirmAction(p, 'no-show|gelmedi|gelmed'); await sleep(2200); const c2 = sql('SELECT status FROM wp_mhmappt_reservations WHERE id=' + ids[1]); await shot(p, 'admin-mark-noshow', true);
    if (c2 !== 'no_show') F('S2', 'admin-status', 'Mark no-show did not set no_show', 'detail > Mark no-show > confirm', 'no_show', c2);
    note('UI status marks on FUTURE appointments: completed=' + c1 + ', no_show=' + c2 + ' (an admin can mark an appointment completed/no-show before it started)');
    // the past tab holds the demo data with completed/no_show rows - already toured; check detail of a no_show and a completed past row
    for (const stt of ['completed', 'no_show']) { const pid = sql("SELECT id FROM wp_mhmappt_reservations WHERE status='" + stt + "' LIMIT 1"); if (pid) { await go(p, '/wp-admin/admin.php?page=mhm-temzilo&view=detail&id=' + pid, 2000); await shot(p, 'admin-detail-' + stt, true); await lens(p, 'detail-' + stt); } }
    // UI mark of a past confirmed booking: use a fresh past-confirmed row if the demo has one
    const past = sql("SELECT id FROM wp_mhmappt_reservations WHERE status='confirmed' AND starts_at < UTC_TIMESTAMP() LIMIT 1");
    if (past) { await go(p, '/wp-admin/admin.php?page=mhm-temzilo&view=detail&id=' + past, 2000); const b2 = await p.evaluate(() => [...document.querySelectorAll('#wpbody-content button')].filter((b) => b.offsetParent).map((b) => b.textContent.trim())); note('detail buttons for a past confirmed appointment: ' + b2.join(' | ')); await shot(p, 'admin-detail-past-confirmed', true); }
  });

  await step('Yonetici: iptal (slot yeniden acilir) - politika icinde ve disinda', async () => {
    if (!addedId) return;
    // far booking: addedId (next week); near booking: add directly within 24 h via REST (admin may book inside the lead window)
    const nn = await nonce();
    const call = (m, u, body) => p.evaluate(async (m, u, body, nn) => { const r = await fetch('/wp-json/mhmtemzilo/v1/admin' + u, { method: m, headers: { 'X-WP-Nonce': nn, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' }); let j = null; try { j = await r.json(); } catch (e) {} return { s: r.status, j }; }, m, u, body, nn);
    // cancel far one through UI list
    const when = sql("SELECT DATE_FORMAT(starts_at,'%Y-%m-%d'), TIME_FORMAT(starts_at,'%H:%i') FROM wp_mhmappt_reservations WHERE id=" + addedId).split(/\s+/);
    await go(p, '/wp-admin/admin.php?page=mhm-temzilo&view=detail&id=' + addedId, 2200);
    await p.evaluate(() => { const e = [...document.querySelectorAll('.mhmui-confirm__trigger')].find((e) => /cancel|iptal/i.test(e.textContent)); e.click(); }); await sleep(600); await shot(p, 'admin-cancel-confirm');
    await p.evaluate(() => { const c = [...document.querySelectorAll('.mhmui-confirm__confirm')].find((e) => e.offsetParent); c.click(); }); await sleep(2500);
    const st = sql('SELECT status FROM wp_mhmappt_reservations WHERE id=' + addedId);
    if (st !== 'cancelled') F('S1', 'admin-cancel', 'Cancel from detail did not set cancelled', 'detail > Cancel appointment > confirm', 'cancelled', st, await shot(p, 'admin-cancel-fail', true));
    else await shot(p, 'admin-cancel-done', true);
    const occ = sql('SELECT COUNT(*) FROM wp_mhmappt_occupancy WHERE reservation_id=' + addedId);
    if (occ !== '0') F('S1', 'admin-cancel', 'Cancelled appointment still holds occupancy rows (slot not reopened)', 'cancel', '0 occupancy rows', occ);
    { const reopened = await p.evaluate(async (pid, d, t) => { const j = await (await fetch('/wp-json/mhmtemzilo/v1/availability?product=' + pid + '&day=' + d)).json(); return (j.slots || []).some((x) => x.start.startsWith(d + 'T' + t)); }, P.dental, when[0], when[1]); R.cancelReopen = reopened; if (!reopened) F('S1', 'admin-cancel', 'Cancelled slot did not reopen in the availability list', 'cancel appointment, GET availability for that day', 'slot listed again', 'slot ' + when.join(' ') + ' not listed'); }
    note('far cancel (outside 24h policy window) ok=' + (st === 'cancelled') + ', occupancy left=' + occ + ', mail check below');
    const m = await mailWait((m) => /manual\.tour/.test(JSON.stringify(m.To)) && /cancel|iptal/i.test(m.Subject), 12000); mailCheck('iptal musteri e-postasi (politika disi)', m);
    // slot reopens on the customer picker: availability response contains the slot again
    const tr = await (async () => { const g = await newPage(b, 'guest-reopen', 1280, 1500); await go(g, '/?add-to-cart=' + P.dental + '', 600); await go(g, '/checkout/', 1500); await g.waitForSelector('.mhmtemzilo-picker__day'); const ok = await g.evaluate(() => true); await g._ctx.close(); return ok; })();
    // near booking inside the policy window (within 24h, admin may do it)
    const ym = await p.evaluate(() => new Date().toISOString());
    const soon = sql("SELECT DATE_FORMAT(DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 HOUR),'%Y-%m-%dT%H:%i:00Z')");
    const wd = new Date(soon); const hh = wd.getUTCHours();
    note('policy-window test uses slot ' + soon + ' (inside lead window; business hours may reject)');
    let r = await call('POST', '/appointments', { product_id: P.dental, slot: soon, customer: { name: 'Tour Near Cancel' }, notify: false });
    if (r.s >= 400) { note('near-window manual add rejected (' + r.s + ' ' + (r.j && r.j.code) + '): admin cannot book outside working hours; trying inside hours today is not possible at ' + hh + ':xx UTC'); }
    else { const nid = r.j && (r.j.id || (r.j.appointment && r.j.appointment.id)); await go(p, '/wp-admin/admin.php?page=mhm-temzilo&view=detail&id=' + nid, 2000); await confirmAction(p, 'cancel|iptal'); await sleep(2000); const s2 = sql('SELECT status FROM wp_mhmappt_reservations WHERE id=' + nid); if (s2 !== 'cancelled') F('S1', 'admin-cancel', 'Cancel inside the policy window failed', 'cancel near booking', 'cancelled', s2); else note('near cancel (inside 24h policy window) ok'); }
  });

  await step('Yonetici: havale siparisini WooCommerce\'te "isleniyor" yap -> rezervasyon confirmed', async () => {
    const oid = ctx && ctx.orderGuest1; if (!oid) return F('S2', 'bacs-processing', 'No BACS order from the customer lens to test', '-', '-', 'skipped');
    const before = sql("SELECT status, payment_state FROM wp_mhmappt_reservations WHERE order_id=" + oid).replace(/\s+/g, ' ');
    let ok = false;
    await go(p, '/wp-admin/admin.php?page=wc-orders&action=edit&id=' + oid, 2500);
    if (await p.$('#order_status')) {
      await p.evaluate(() => { const s = document.querySelector('#order_status'); s.value = 'wc-processing'; s.dispatchEvent(new Event('change', { bubbles: true })); if (window.jQuery) window.jQuery(s).trigger('change'); });
      await shot(p, 'admin-order-processing-select');
      await p.evaluate(() => { const b = document.querySelector('button.save_order, .save_order'); b.click(); }); await sleep(3500); ok = true;
    } else { await go(p, '/wp-admin/post.php?post=' + oid + '&action=edit', 2500); if (await p.$('#order_status')) { await p.evaluate(() => { const s = document.querySelector('#order_status'); s.value = 'wc-processing'; if (window.jQuery) window.jQuery(s).trigger('change'); }); await p.click('.save_order'); await sleep(3500); ok = true; } }
    const after = sql("SELECT status, payment_state FROM wp_mhmappt_reservations WHERE order_id=" + oid).replace(/\s+/g, ' ');
    const ostatus = wp(['eval', 'echo wc_get_order(' + oid + ')->get_status();']);
    R.bacsProcessing = { before, after, orderStatus: ostatus };
    if (!ok) F('S2', 'bacs-processing', 'Could not open WC order edit screen to change status', 'orders', 'select', 'missing');
    else if (!/confirmed/.test(after)) F('S1', 'bacs-processing', 'BACS order set to processing but booking not confirmed', 'WC order -> Processing -> Update', 'reservation confirmed', 'before: ' + before + ' / after: ' + after + ' / order status ' + ostatus, await shot(p, 'admin-bacs-processing-fail', true));
    else note('BACS -> processing: reservation ' + before + ' => ' + after);
    await go(p, '/wp-admin/admin.php?page=mhm-temzilo', 2000); await shot(p, 'admin-list-after-processing');
    const m = await mailWait((m) => /guest\.tour/.test(JSON.stringify(m.To)) && /confirm|onay|processing|işleniyor/i.test(m.Subject), 10000); mailCheck('havale isleniyor -> onay e-postasi', m);
  });

  await step('Yonetici: calisma saatleri duzenle + kaydet (kapali/ek acik istisna)', async () => {
    await go(p, '/wp-admin/admin.php?page=mhmtemzilo-schedule', 2200);
    const orig = await p.evaluate(() => ({ lead: document.querySelector('#mhmtemzilo-leadHours').value, hold: document.querySelector('#mhmtemzilo-bankHoldHours').value, sat: document.querySelector('#mhmtemzilo-day-5').checked }));
    R.origRules = orig;
    // weekly: open Saturday with a range

    await shot(p, 'schedule-saturday-opened', true);
    // add exception
    await p.evaluate(() => { const b = [...document.querySelectorAll('button')].find((b) => /Add closed|Kapal/i.test(b.textContent) && b.offsetParent); if (b) b.click(); }); await sleep(900);
    await shot(p, 'schedule-exception-form', true);
    const form = await p.evaluate(() => [...document.querySelectorAll('#wpbody-content form input, #wpbody-content form select, #wpbody-content [class*=exception] input, #wpbody-content [class*=exception] select')].filter((e) => e.offsetParent).map((e) => e.tagName + '|' + e.type + '|' + (e.name || e.id) + '|' + (e.value || '').slice(0, 20)));
    note('exception form fields: ' + form.join(' ; '));
    // Fill exception via REST-equivalent: the UI form is explored for visible fields; add one through the form if a date field exists
    const dateSel = await p.evaluate(() => { const d = [...document.querySelectorAll('input[type=date]')].find((e) => e.offsetParent); return d ? (d.id ? '#' + d.id : 'input[type=date]') : ''; });
    if (dateSel) {
      const setv = (sel, v) => p.$eval(sel, (e, v) => { const set = Object.getOwnPropertyDescriptor(e.tagName === 'SELECT' ? HTMLSelectElement.prototype : HTMLInputElement.prototype, 'value').set; set.call(e, v); e.dispatchEvent(new Event('input', { bubbles: true })); e.dispatchEvent(new Event('change', { bubbles: true })); }, v);
      const addBtn = () => p.evaluate(() => { const b = [...document.querySelectorAll('#wpbody-content button')].find((b) => b.offsetParent && /^(Add|Ekle)$/i.test(b.textContent.trim())); if (b) b.click(); });
      for (const x of [{ type: 'closed', days: 12, allday: true, from: '', to: '' }, { type: 'open', days: 13, allday: false, from: '08:00', to: '10:00' }]) {
        const tgt = sql("SELECT DATE_FORMAT(DATE_ADD(CURDATE(), INTERVAL " + x.days + " DAY),'%Y-%m-%d')");
        if (!(await p.$(dateSel))) { await p.evaluate(() => { const b = [...document.querySelectorAll('button')].find((b) => b.offsetParent && b.classList.contains('mhmui-button--secondary') && b.textContent.trim().startsWith('+')); if (b) b.click(); }); await sleep(900); }
        await setv('#mhmtemzilo-exc-type', x.type); await sleep(300); await setv(dateSel, tgt);
        if (x.allday) { const ck = await p.$eval('#mhmtemzilo-exc-allday', (e) => e.checked); if (!ck) await p.click('#mhmtemzilo-exc-allday'); } else { await setv('#mhmtemzilo-exc-from', x.from); await setv('#mhmtemzilo-exc-to', x.to); }
        await p.type('#mhmtemzilo-exc-note', 'tour ' + x.type); await sleep(300); await shot(p, 'schedule-exception-' + x.type + '-filled', true);
        await addBtn(); await sleep(2000);
        const n = sql("SELECT COUNT(*) FROM wp_mhmappt_exceptions WHERE date='" + tgt + "' AND type='" + x.type + "'"); note('exception ' + x.type + ' added for ' + tgt + ': rows=' + n);
        if (n === '0') F('S2', 'working-hours', 'Exception form (' + x.type + '): submit created no row', 'Add closed or extra open time -> fill -> Add', 'exception row', '0 rows', await shot(p, 'schedule-exception-fail-' + x.type, true));
        else { await shot(p, 'schedule-exception-' + x.type + '-added', true); sql("DELETE FROM wp_mhmappt_exceptions WHERE date='" + tgt + "'"); }
      }
    } else F('S2', 'working-hours', 'No date field visible in exception form', 'click Add closed or extra open time', 'date field', 'none', await shot(p, 'schedule-exception-nodate', true));
    // booking rules + save (restore Saturday toggle so data shape stays)
    await go(p, '/wp-admin/admin.php?page=mhmtemzilo-schedule', 2200);
    await p.evaluate(() => { const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set; const i = document.querySelector('#mhmtemzilo-bufferMin'); set.call(i, '15'); i.dispatchEvent(new Event('input', { bubbles: true })); const t = document.querySelectorAll('input[type=time]')[1]; set.call(t, '12:00'); t.dispatchEvent(new Event('input', { bubbles: true })); t.dispatchEvent(new Event('change', { bubbles: true })); }); await sleep(300);
    await p.evaluate(() => { const b = [...document.querySelectorAll('button')].find((b) => b.classList.contains('mhmui-button--primary')); b.click(); }); await sleep(2500);
    const saved = opt('mhmappt_rules'); const sch = opt('mhmappt_schedule');
    await shot(p, 'schedule-saved', true);
    if (!/"bufferMin":15/.test(saved)) F('S1', 'working-hours', 'Save changes did not persist bufferMin', 'set Break=15, Save', 'bufferMin 15', saved.slice(0, 160));
    if (!/^\[\[\{"from":"09:00","to":"12:00"\}/.test(sch)) F('S1', 'working-hours', 'Save changes did not persist the edited weekly range', 'Monday first range end 12:00, Save', 'schedule[0][0].to = 12:00', sch.slice(0, 120));
    if (!/"from":"[0-9:]+","to":"[0-9:]+"\}\],\[\{[^]*\}\],\[\{[^]*\}\],\[\{[^]*\}\],\[\{[^]*\}\],\[\{/.test(sch) && !/\[\{"from"[^]*\}\]\]$/.test(sch)) note('schedule JSON after save: ' + sch.slice(0, 220));
    // restore: buffer back, saturday closed again via UI (same page)
    await go(p, '/wp-admin/admin.php?page=mhmtemzilo-schedule', 2000);
    await p.evaluate(() => { const i = document.querySelector('#mhmtemzilo-bufferMin'); const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set; set.call(i, '0'); i.dispatchEvent(new Event('input', { bubbles: true })); const t = document.querySelectorAll('input[type=time]')[1]; set.call(t, '12:30'); t.dispatchEvent(new Event('input', { bubbles: true })); t.dispatchEvent(new Event('change', { bubbles: true })); });
    await p.evaluate(() => { const b = document.querySelector('.mhmui-button--primary'); b.click(); }); await sleep(2000);
    if (!/^\[\[\{"from":"09:00","to":"12:30"\}/.test(opt('mhmappt_schedule'))) F('S2', 'working-hours', 'Restoring Monday range to 12:30 did not persist', 'set 12:30, Save', '12:30', opt('mhmappt_schedule').slice(0, 100));
    const s2 = opt('mhmappt_rules'); if (!/"bufferMin":0/.test(s2)) F('S2', 'working-hours', 'Second save did not restore bufferMin 0', 'set 0, Save', 'bufferMin 0', s2.slice(0, 120));
  });

  await step('Yonetici: Ayarlar kaydet (politika + kisisel veri)', async () => {
    await go(p, '/wp-admin/admin.php?page=mhmtemzilo-settings', 2200);
    const pol = await p.evaluate(() => { const t = document.querySelector('textarea'); return t ? t.value : null; });
    R.origPolicy = pol;
    await p.evaluate(() => { const t = document.querySelector('textarea'); const set = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value').set; set.call(t, t.value + ' [tour]'); t.dispatchEvent(new Event('input', { bubbles: true })); }); await sleep(300);
    await p.evaluate(() => { const i = document.querySelector('#mhmtemzilo-retention'); const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set; set.call(i, '25'); i.dispatchEvent(new Event('input', { bubbles: true })); });
    await p.evaluate(() => document.querySelector('.mhmui-button--primary').click()); await sleep(2500); await shot(p, 'settings-saved', true);
    const saved = opt('mhmappt_rules');
    if (!/\[tour\]/.test(saved) || !/"retentionMonths":25/.test(saved)) F('S1', 'settings', 'Settings save did not persist policy/retention', 'edit policy + retention, Save settings', 'persisted', saved.slice(0, 200));
    // front-end shows it under the picker
    const origProdPolicy = wp(['post', 'meta', 'get', String(P.consult), '_mhmappt_policy']); wp(['post', 'meta', 'update', String(P.consult), '_mhmappt_policy', '']); // the demo products carry their own policy text; clear it so the global text shows
    const g = await newPage(b, 'guest-policy', 1280, 1500); await go(g, '/?add-to-cart=' + P.consult + '', 600); await go(g, '/checkout/', 2000); const ptxt = await textOf(g, '.mhmtemzilo-picker'); if (!/\[tour\]/.test(ptxt)) F('S2', 'settings', 'Edited policy text not shown under the picker', 'save, open checkout', 'policy text with [tour]', ptxt.slice(-160)); await g._ctx.close(); wp(['post', 'meta', 'update', String(P.consult), '_mhmappt_policy', origProdPolicy]);
    // restore
    await go(p, '/wp-admin/admin.php?page=mhmtemzilo-settings', 2000);
    await p.evaluate((pol) => { const t = document.querySelector('textarea'); const set = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value').set; set.call(t, pol); t.dispatchEvent(new Event('input', { bubbles: true })); const i = document.querySelector('#mhmtemzilo-retention'); const s2 = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set; s2.call(i, '24'); i.dispatchEvent(new Event('input', { bubbles: true })); }, pol);
    await p.evaluate(() => document.querySelector('.mhmui-button--primary').click()); await sleep(2000);
  });

  await step('Yonetici: kurulum sihirbazi - yeni urun yolu (temiz durum)', async () => {
    const w = await newPage(b, 'admin-wizard', 1280, 1100); await adminLogin(w);
    await go(w, '/wp-admin/admin.php?page=mhmtemzilo-settings', 1500);
    await w.click('.mhmtemzilo-products__wizard'); await sleep(2500);
    await w.click('.mhmtemzilo-setup__next'); await sleep(1500);
    await w.click('.mhmtemzilo-setup__next'); await sleep(1800); // step1 -> 2
    await w.click('.mhmtemzilo-setup__next'); await sleep(2000); // -> step 3
    const nw = await w.$('input[name="mhmtemzilo-seg-1"][value="new"]'); if (nw) { await nw.click(); await sleep(600); }
    const inputs = await w.evaluate(() => [...document.querySelectorAll('#wpbody-content input[type=text], #wpbody-content input:not([type])')].filter((e) => e.offsetParent).map((e) => e.id + '|' + e.value)); note('wizard new-product text inputs: ' + inputs.join(' ; '));
    const nameInput = inputs.find((s) => /name|title/.test(s)); if (nameInput) { const id = '#' + nameInput.split('|')[0]; await w.click(id, { clickCount: 3 }); await w.type(id, 'Tour Wizard Product'); }
    await shot(w, 'wizard-new-product', true);
    await w.click('.mhmtemzilo-setup__next'); await sleep(3000);
    const newId = wp(['post', 'list', '--post_type=product', '--post_status=any', '--s=Tour Wizard Product', '--field=ID']).split('\n')[0];
    R.wizardNew = newId; await shot(w, 'wizard-new-product-saved', true);
    if (!newId) F('S2', 'wizard', 'Wizard "Create a new product" did not create a product named as typed', 'step 3 new product, save', 'product created', 'none found', await shot(w, 'wizard-new-fail', true));
    else { await w.click('.mhmtemzilo-setup__next'); await sleep(2000); await shot(w, 'wizard-new-done', true); wp(['post', 'delete', newId, '--force']); }
    await w._ctx.close();
  });
  await p._ctx.close();
}

async function phaseNegative(b) {
  const A = await newPage(b, 'admin-neg', 1280, 900); await adminLogin(A);
  await go(A, '/wp-admin/admin.php?page=mhm-temzilo', 1500);
  const nn = await A.evaluate(() => { const a = [...document.querySelectorAll('a')].find((x) => /export\.csv/.test(x.href)); const m = a && /_wpnonce=([^&]+)/.exec(a.href); return m ? decodeURIComponent(m[1]) : ''; });
  const call = (m, u, body) => A.evaluate(async (m, u, body, nn) => { const r = await fetch('/wp-json/mhmtemzilo/v1' + u, { method: m, headers: { 'X-WP-Nonce': nn, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' }); let j = null; try { j = await r.json(); } catch (e) {} return { s: r.status, j }; }, m, u, body, nn);

  await step('Negatif: kapali gun secicisi (haftasonu, istisna, izin)', async () => {
    const g = await newPage(b, 'guest-closed', 1280, 1500); await go(g, '/?add-to-cart=' + P.consult + '', 600); await go(g, '/checkout/', 1800); await g.waitForSelector('.mhmtemzilo-picker__day');
    const closed = await g.$$eval('.mhmtemzilo-picker__day.is-closed', (e) => e.map((x) => ({ t: x.textContent.replace(/\s+/g, ' '), dis: x.disabled || x.getAttribute('aria-disabled') })));
    const sat = closed.length; note('closed day buttons: ' + closed.map((c) => c.t + (c.dis ? '(disabled)' : '(clickable)')).join(', '));
    const bad = closed.filter((c) => !c.dis); if (bad.length) F('S2', 'negative-closed', 'Closed day buttons are not disabled', 'open picker', 'closed days disabled', bad.map((c) => c.t).join(', '));
    await shot(g, 'neg-closed-day'); await g._ctx.close();
  });

  await step('Negatif: gecmis tarih engeli (yonetici REST + saat degistir)', async () => {
    const r = await call('POST', '/admin/appointments', { product_id: P.dental, slot: '2026-11-10T09:00:00Z', customer: { name: 'Past Tour' }, notify: false });
    if (r.s < 400) F('S1', 'negative-past', 'Admin REST accepted a booking in the past', 'POST /admin/appointments slot=2026-11-10', '4xx', r.s + ' ' + JSON.stringify(r.j).slice(0, 100)); else note('past booking rejected: ' + r.s + ' ' + (r.j && r.j.code));
    const r2 = await call('POST', '/admin/appointments', { product_id: P.dental, slot: '2026-11-22T10:00:00Z', customer: { name: 'Closed Sun Tour' }, notify: false });
    if (r2.s < 400) F('S1', 'negative-closed', 'Admin REST accepted a booking on a closed day (Sunday)', 'POST slot=2026-11-22 (Sunday)', '4xx', r2.s + ' ' + JSON.stringify(r2.j).slice(0, 100));
    else note('closed-day booking rejected: ' + r2.s + ' ' + (r2.j && r2.j.code));
    const pre = sql("SELECT COUNT(*) FROM wp_mhmappt_reservations WHERE customer_name IN ('Past Tour','Closed Sun Tour')"); if (pre !== '0') F('S1', 'negative-past', 'Rejected bookings left DB rows', 'see above', '0 rows', pre);
  });

  await step('Negatif: ayni saate iki alici (dolu slot reddi)', async () => {
    // admin books the slot, then a guest tries to book the very same slot via a stale picker: select slot, admin takes it, place order.
    const who = { email: 'race.tour@example.test', first: 'Race', last: 'Tour', phone: '5550100401' };
    const g = await newPage(b, 'guest-race', 1280, 1700);
    await go(g, '/?add-to-cart=' + P.dental + '', 600); await go(g, '/checkout/', 1800); await g.waitForSelector('.mhmtemzilo-picker__day');
    const days = await g.$$('.mhmtemzilo-picker__day:not(.is-closed):not(.is-full)'); await days[6].click(); await sleep(1300);
    const ts = await g.$$('.mhmtemzilo-picker__time'); await ts[1].click(); await sleep(1300);
    const av = await g.evaluate(async (pid) => (await fetch('/wp-json/mhmtemzilo/v1/availability?product=' + pid)).json(), P.dental);
    const dday = av.days.filter((d) => d.open && d.free > 0)[6].date;
    const sl = await g.evaluate(async (pid, d) => (await (await fetch('/wp-json/mhmtemzilo/v1/availability?product=' + pid + '&day=' + d)).json()).slots, P.dental, dday);
    let startIso = sl[1].start; const chosen = [sl[1].label];
    const lab = await g.evaluate(() => (document.querySelector('.mhmtemzilo-picker__time.is-selected, .mhmtemzilo-picker__time[aria-pressed=true]') || {}).textContent); if (!lab || !lab.includes(sl[1].label)) note('race: selected label "' + lab + '" vs expected ' + sl[1].label);
    const r = await call('POST', '/admin/appointments', { product_id: P.dental, slot: startIso, customer: { name: 'Race Winner' }, notify: false });
    note('race: admin takes the slot ' + startIso + ' -> ' + r.s);
    await fillCheckout(g, who); await payWith(g, 'cod'); await shot(g, 'neg-race-before', true);
    const oid = await placeOrder(g);
    const err = await textOf(g, 'main');
    const shotf = await shot(g, 'neg-race-after', true);
    if (oid) F('S1', 'negative-full-slot', 'Order accepted for a slot already taken by another booking', 'guest picks slot; admin books same slot; guest places order', 'order refused with a clear message', 'order #' + oid + ' created', shotf);
    else {
      const msg = (err.match(/[^\n]*(taken|unavailable|no longer|dolu|alındı|müsait değil|already)[^\n]*/i) || [''])[0];
      note('race: order refused; message: ' + (msg || err.replace(/\s+/g, ' ').slice(0, 160)));
      if (!msg) F('S2', 'negative-full-slot', 'Refusal message for a taken slot not recognisable', 'see above', 'clear taken-slot message', err.replace(/\s+/g, ' ').slice(0, 200), shotf);
    }
    const dup = sql("SELECT COUNT(*) FROM wp_mhmappt_reservations WHERE customer_name='Race Winner' AND status='confirmed'"); if (dup !== '1') F('S1', 'negative-full-slot', 'Race winner booking count is not 1', 'see above', '1', dup);
    await g._ctx.close();
  });

  await step('Negatif: "en cok N" asimi (tek saatlik urune 2. saat; 2 saatlik urune 3. saat)', async () => {
    const g = await newPage(b, 'guest-max', 1280, 1700); await go(g, '/?add-to-cart=' + P.counsel + '', 600); await go(g, '/checkout/', 1800); await g.waitForSelector('.mhmtemzilo-picker__day');
    for (let i = 0; i < 3; i++) { const days = await g.$$('.mhmtemzilo-picker__day:not(.is-closed):not(.is-full)'); await days[i + 1].click(); await sleep(1100); const ts = await g.$$('.mhmtemzilo-picker__time:not([disabled])'); if (ts[0]) await ts[0].click(); await sleep(1100); }
    const t = await textOf(g, '.mhmtemzilo-picker'); const sel = (t.match(/×/g) || []).length;
    const count = await g.$$eval('.mhmtemzilo-picker__remove', (e) => e.length);
    await shot(g, 'neg-max-times', true);
    if (count > 2) F('S1', 'negative-max', 'Picker let the customer choose more than "At most 2" times', 'choose 3 times on counselling (max 2)', '2 max, 3rd refused', count + ' chosen', await shot(g, 'neg-max-fail', true));
    else if (!/at most|en fazla|En çok/i.test(t)) F('S2', 'negative-max', 'No "at most N" message when limit reached', 'choose 3rd time', 'message', t.replace(/\n+/g, ' | ').slice(-200));
    else note('max: only ' + count + ' kept; message present');
    // server side: add 3 times via Store API extension is covered by SlotValidator; skip direct
    await g._ctx.close();
  });

  await step('Negatif: tutma suresi dolumu (Action Scheduler)', async () => {
    // set bank hold to the minimum (1 h) through the Working hours screen to prove the setting is editable
    await go(A, '/wp-admin/admin.php?page=mhmtemzilo-schedule', 2000);
    await A.evaluate(() => { const i = document.querySelector('#mhmtemzilo-bankHoldHours'); const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set; set.call(i, '1'); i.dispatchEvent(new Event('input', { bubbles: true })); });
    await A.evaluate(() => document.querySelector('.mhmui-button--primary').click()); await sleep(2200);
    const saved = opt('mhmappt_rules'); if (!/"bankHoldHours":1/.test(saved)) F('S2', 'hold-expiry', 'Payment time for bank transfers: 1 hour not saved', 'set 1, save', 'bankHoldHours 1', saved.slice(0, 160));
    const g = await newPage(b, 'guest-hold', 1280, 1700);
    const { g: gg } = await bookOnce(b, { product: P.dental, who: { email: 'hold.tour@example.test', first: 'Hold', last: 'Tour', phone: '5550100402' }, method: 'bacs', picks: [{ dayIdx: 7, timeIdx: 3 }], label: 'guest-hold-b', account: g });
    const oid = await placeOrder(gg); if (!oid) { F('S1', 'hold-expiry', 'Could not place the BACS hold order', 'book', 'order', 'none', await shot(gg, 'hold-fail', true)); await g._ctx.close(); return; }
    const row = sql("SELECT id, status, hold_expires_at FROM wp_mhmappt_reservations WHERE order_id=" + oid).replace(/\s+/g, ' '); note('hold row: ' + row);
    const rid = row.split(' ')[0];
    // Make the hold overdue: move hold_expires_at and the scheduled action into the past, then run the Action Scheduler group.
    const oldHold = sql('SELECT hold_expires_at FROM wp_mhmappt_reservations WHERE id=' + rid); const newHold = sql('SELECT DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)');
    sql("UPDATE wp_mhmappt_reservations SET hold_expires_at = '" + newHold + "' WHERE id=" + rid);
    sql("UPDATE wp_actionscheduler_actions SET args = REPLACE(args, '" + oldHold + "', '" + newHold + "') WHERE hook='mhmappt_hold_expire' AND status='pending' AND args LIKE '%" + rid + ",%'"); // same expiry value in the job arguments (the handler re-verifies it)
    sql("UPDATE wp_actionscheduler_actions SET scheduled_date_gmt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 11 MINUTE), scheduled_date_local = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 11 MINUTE) WHERE hook='mhmappt_hold_expire' AND status='pending' AND args LIKE '%" + rid + "%'");
    let run = ''; try { run = wp(['action-scheduler', 'run', '--group=mhmappt', '--force']); } catch (e) { run = String(e.stderr || e.message).slice(0, 200); } note('action-scheduler run: ' + run.replace(/\s+/g, ' ').slice(0, 200));
    const after = sql("SELECT status FROM wp_mhmappt_reservations WHERE id=" + rid); const ost = wp(['eval', 'echo wc_get_order(' + oid + ')->get_status();']);
    R.holdExpiry = { reservation: after, orderStatus: ost };
    if (after !== 'expired') F('S1', 'hold-expiry', 'Overdue bank-transfer hold not expired after Action Scheduler run', 'BACS order, hold in past, wp action-scheduler run --group=mhmappt', 'reservation expired, order cancelled', 'reservation ' + after + ', order ' + ost);
    if (ost !== 'cancelled') F('S2', 'hold-expiry', 'Bank-transfer order not cancelled after hold expiry', 'same', 'cancelled', ost);
    const ocnt = sql('SELECT COUNT(*) FROM wp_mhmappt_occupancy WHERE reservation_id=' + rid); if (ocnt !== '0') F('S1', 'hold-expiry', 'Expired hold still occupies the slot', 'same', '0 occupancy rows', ocnt);
    await g._ctx.close();
    // slot reopens on the picker: a new guest can book that same slot again
    const g2 = await newPage(b, 'guest-hold-reopen', 1280, 1700); await go(g2, '/?add-to-cart=' + P.dental + '', 600); await go(g2, '/checkout/', 1800); await g2.waitForSelector('.mhmtemzilo-picker__day');
    await shot(g2, 'neg-hold-reopened'); await g2._ctx.close();
    // restore the bank hold value
    await go(A, '/wp-admin/admin.php?page=mhmtemzilo-schedule', 2000);
    await A.evaluate(() => { const i = document.querySelector('#mhmtemzilo-bankHoldHours'); const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set; set.call(i, '24'); i.dispatchEvent(new Event('input', { bubbles: true })); });
    await A.evaluate(() => document.querySelector('.mhmui-button--primary').click()); await sleep(2000);
  });
  await A._ctx.close();
}

// ================================================================ main
(async () => {
  const dbgBefore = dockerWeb('wc -l < /var/www/html/wp-content/debug.log').trim();
  { const ids = wp(['post', 'list', '--post_type=product', '--post_status=publish', '--meta_key=_mhmappt_demo', '--meta_value=1', '--orderby=ID', '--order=ASC', '--field=ID']).split(String.fromCharCode(10)); [P.counsel, P.consult, P.lesson, P.dental] = ids; }
  console.log('Tour ' + LANG + '; debug.log lines before: ' + dbgBefore);
  const b = await launch();
  let ctx = {};
  try {
    if (PHASES.includes('screens')) await phaseScreens(b);
    if (PHASES.includes('customer')) ctx = await phaseCustomer(b);
    if (PHASES.includes('product')) await phaseProduct(b);
    if (PHASES.includes('admin')) await phaseAdmin(b, ctx || R.orders || {});
    if (PHASES.includes('negative')) await phaseNegative(b);
  } finally {
    await b.close();
    R.finished = new Date().toISOString();
    R.debugLogTail = dockerWeb('cat /var/www/html/wp-content/debug.log').split('\n').filter(Boolean);
    fs.writeFileSync(path.join(OUTROOT, 'debug-log-' + LANG + '.txt'), R.debugLogTail.join('\n'));
    save();
    console.log('Done. findings=' + R.findings.length + ' console=' + R.console.length + ' network=' + R.network.length + ' debug.log lines=' + R.debugLogTail.length);
  }
})();
