// WordPress.org screenshots for MHM Temzilo Lite (dev tool, never shipped: docker/ is outside the ZIP whitelist).
//
// Retake sequence (run from the repo root, stack up: docker compose -f docker/docker-compose.yml up -d):
//   1. Draft the non-demo bookable products and note their IDs/statuses (restore them exactly afterwards):
//        docker compose -f docker/docker-compose.yml exec -T wpcli wp post list --post_type=product --post_status=any \
//          --fields=ID,post_title,post_status --format=csv      # anything without the demo mark, e.g. 11 and 12
//        docker compose -f docker/docker-compose.yml exec -T wpcli wp post update <ID> <ID> --post_status=draft
//   2. English demo, USD, Europe/London, fresh dates:   bash docker/demo-seed.sh --rebuild --lang=en
//   3. Capture (needs puppeteer-core from node_modules and Chrome):   node docker/wporg-shoot/shoot.js [01..06]
//      Output: docker/wporg-shoot/out/ (git-ignored). Admin password is read from docker/.env at runtime, never printed.
//   4. Copy: out/01-checkout-picker.png -> .wordpress-org/screenshot-1.png, 02-appointments -> -2, 03-appointment-detail -> -3,
//      04-working-hours -> -4, 05-setup-wizard -> -5, 06-settings -> -6.
//   5. Restore:  bash docker/demo-seed.sh --reset     (tr_TR/TRY, previous timezone and cancellation policy)
//                wp post update <ID> <ID> --post_status=publish   (the products drafted in step 1)
//
// Presentation-only touches (no plugin code changes): admin bar, notices and the plugin-update badge are hidden; on Settings the
// non-demo products are hidden (on Appointments, their rows); on Working hours the "[demo]" markers are dropped and a pre-existing Turkish exception note is
// shown as "Day off".
const puppeteer = require('../../node_modules/puppeteer-core');
const fs = require('fs'), path = require('path'), cp = require('child_process');
const env = fs.readFileSync(path.join(__dirname, '..', '.env'), 'utf8');
const pass = /^WP_ADMIN_PASS=(.*)$/m.exec(env)[1].trim();
const BASE = 'http://temzilo-dev.localhost', OUT = path.join(__dirname, 'out');
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
fs.mkdirSync(OUT, { recursive: true });
const only = process.argv[2];
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const wp = (args) => cp.execFileSync('docker', ['compose', '-f', path.join(__dirname, '..', 'docker-compose.yml'), 'exec', '-T', 'wpcli', 'wp', ...args], { encoding: 'utf8', env: { ...process.env, MSYS_NO_PATHCONV: '1' } }).trim();

(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, headless: 'new', args: ['--no-sandbox', '--host-resolver-rules=MAP temzilo-dev.localhost 127.0.0.1'] });
  const p = await b.newPage();
  const hide = '#wpadminbar{display:none!important} html.wp-toolbar{padding-top:0!important} .notice,.updated,.error,#wpfooter,.update-plugins,.update-nag{display:none!important}';
  const view = (h) => p.setViewport({ width: 1280, height: h, deviceScaleFactor: 1 });
  async function shot(name, url, fn, h) {
    if (only && !name.startsWith(only)) return;
    await view(h || 800);
    await p.goto(BASE + url, { waitUntil: 'networkidle2' });
    await p.addStyleTag({ content: hide });
    await sleep(1800);
    if (fn) await fn();
    await sleep(600);
    await p.screenshot({ path: path.join(OUT, name + '.png') });
    console.log('shot', name);
  }

  // 01: customer time picker (guest, next week so most visible days are bookable). Counselling session = 24h policy text.
  if (!only || only === '01') {
    const pid = wp(['post', 'list', '--post_type=product', '--post_status=publish', '--meta_key=_mhmappt_demo', '--meta_value=1', '--name=counselling-session-45-min', '--field=ID']).split('\n')[0];
    const c = await b.createBrowserContext(); const g = await c.newPage();
    await g.setViewport({ width: 1280, height: 1500 });
    await g.goto(BASE + '/?add-to-cart=' + pid, { waitUntil: 'networkidle2' });
    await g.goto(BASE + '/checkout/', { waitUntil: 'networkidle2' });
    await g.waitForSelector('.mhmtemzilo-picker__day');
    await g.addStyleTag({ content: '.components-snackbar-list,.wc-block-components-notices,.wc-block-store-notices{display:none!important}' });
    const navs = await g.$$('.mhmtemzilo-picker__nav');
    await navs[navs.length - 1].click(); await sleep(1200);
    const days = await g.$$('.mhmtemzilo-picker__day:not(.is-closed):not(.is-full)');
    await days[2].click(); await sleep(1500);
    const slots = await g.$$('.mhmtemzilo-picker__time');
    await slots[2].click(); await sleep(1500);
    const el = await g.$('.mhmtemzilo-picker'); await el.scrollIntoView(); await sleep(500);
    const bb = await el.boundingBox(); bb.y += await g.evaluate(() => window.scrollY);
    await g.screenshot({ path: path.join(OUT, '01-checkout-picker.png'), clip: { x: Math.max(0, bb.x - 24), y: bb.y - 24, width: bb.width + 48, height: bb.height + 48 } });
    console.log('shot 01'); await c.close();
  }

  await p.goto(BASE + '/wp-login.php', { waitUntil: 'networkidle2' });
  await p.type('#user_login', 'admin'); await p.type('#user_pass', pass);
  await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), p.click('#wp-submit')]);

  // Rows of non-demo services (local QA leftovers) are hidden, like the non-demo products on Settings.
  const hideNonDemoRows = () => p.evaluate(() => { document.querySelectorAll('tbody tr').forEach((r) => { if (/Debug Probe Service|Birebir ders|Danışmanlık/.test(r.textContent)) r.style.display = 'none'; }); });
  await shot('02-appointments', '/wp-admin/admin.php?page=mhm-temzilo', hideNonDemoRows, 830); // ends on a row boundary (10 rows)

  if (!only || only === '03') {
    await view(800);
    await p.goto(BASE + '/wp-admin/admin.php?page=mhm-temzilo', { waitUntil: 'networkidle2' });
    const href = await p.evaluate(() => { const r = [...document.querySelectorAll('tr')].find((r) => /Confirmed/.test(r.textContent) && /Paid/.test(r.textContent)); const a = r && [...r.querySelectorAll('a')].find((a) => a.textContent.trim() === 'Open'); return a ? a.href : ''; });
    await shot('03-appointment-detail', href.replace(BASE, ''), null, 548);
  }

  await shot('04-working-hours', '/wp-admin/admin.php?page=mhmtemzilo-schedule', async () => {
    await p.evaluate(() => { const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT); let n; while ((n = w.nextNode())) { n.nodeValue = n.nodeValue.replace(/\(E[^)]{1,4}itmen[^)]*\)/g, '(Day off)').replace(/\(\[demo\]\)\s*/g, '').replace(/\[demo\]\s*/g, ''); } });
  }, 1180);

  await shot('06-settings', '/wp-admin/admin.php?page=mhmtemzilo-settings', async () => {
    await p.evaluate(() => { document.querySelectorAll('tr,li,div').forEach((e) => { const t = e.textContent.trim(); if (/^(Birebir ders|Danışmanlık|Debug Probe Service)/.test(t) && t.length < 120) e.style.display = 'none'; }); });
  }, 1160);

  if (!only || only === '05') {
    await view(1060);
    await p.goto(BASE + '/wp-admin/admin.php?page=mhmtemzilo-setup', { waitUntil: 'networkidle2' });
    await p.addStyleTag({ content: hide });
    const click = async (re) => { const h = await p.evaluateHandle((re) => [...document.querySelectorAll('button,a')].find((e) => new RegExp(re).test(e.textContent)), re); const el = h.asElement(); if (el) { await el.click(); await sleep(1200); } };
    await click("Let.s start"); await click('^(Continue|Next)'); await sleep(800);
    await p.screenshot({ path: path.join(OUT, '05-setup-wizard.png') });
    console.log('shot 05-setup-wizard');
  }
  await b.close();
})();
