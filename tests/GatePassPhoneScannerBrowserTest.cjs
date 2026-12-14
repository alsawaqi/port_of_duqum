/*
 * Camera + image QR integration against the actual PHP scan view and local
 * qr-scanner decoder. The HTTP API/table adapter is a disposable test double;
 * this does not boot CodeIgniter, connect to a DB, save a real pass or send mail.
 *
 * Requires PHP CLI, Playwright and its Chromium/Chrome runtime. No install step.
 * Optional: PHP_BINARY, PLAYWRIGHT_MODULE, PLAYWRIGHT_BROWSER_CHANNEL.
 */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const cp = require('node:child_process');
const http = require('node:http');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '..');
const out = fs.mkdtempSync(path.join(os.tmpdir(), 'pod-phone-qr-browser-'));
const php = process.env.PHP_BINARY || (fs.existsSync('C:/xampp/php/php.exe') ? 'C:/xampp/php/php.exe' : 'php');
const token = 'a1'.repeat(32);
const checks = [];
const requests = [];
const browserErrors = [];
let browser;
let server;
let lookupCount = 0;
let saveCount = 0;
let delayLookup = 0;
let failNextLookup = false;
let delaySave = 0;
const channel = process.env.PLAYWRIGHT_BROWSER_CHANNEL || (process.platform === 'win32' ? 'chrome' : undefined);
const phpRoot = root.replaceAll('\\', '/');

const renderFile = path.join(out, 'render.php');
fs.writeFileSync(renderFile, `<?php
$root = ${JSON.stringify(phpRoot)};
$language = $argv[1] ?? 'english';
$lang=[]; require $root . '/app/Language/' . $language . '/custom_lang.php';
function app_lang($key) {global $lang; return $lang[$key] ?? $key;}
function esc($value, $context='html') {return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');}
function base_url($path='') {return '/' . ltrim($path,'/');}
function get_uri($path='') {return '/index.php/' . ltrim($path,'/');}
function echo_uri($path='') {echo get_uri($path);}
function csrf_token() {return 'test_csrf';}
function csrf_hash() {return 'fixture-csrf';}
function modal_anchor($url,$label,$options=[]) {return '<a href="#">'.$label.'</a>';}
function view($name,$data=[]) {global $root; extract($data); ob_start();
 if ($name==='includes/gate_pass_page_header') {echo '<header><h1>'.esc($title).'</h1><p>'.esc($subtitle).'</p></header>';}
 else {include $root.'/app/Views/'.$name.'.php';} return ob_get_clean();}
if (($argv[2] ?? '') === 'landing') { echo view('guest_gate_pass/verify'); exit; }
?><!doctype html><html lang="<?php echo $language==='arabic'?'ar':'en'; ?>" dir="<?php echo $language==='arabic'?'rtl':'ltr'; ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Gate Pass Scan QR Test</title>
<link rel="stylesheet" href="/assets/bootstrap/css/bootstrap.min.css"><link rel="stylesheet" href="/assets/css/app.all.css">
<style>body{margin:0;background:#f4f7fb;color:#102b40}.page-wrapper{margin:0!important}header{padding:18px}#test-alert{position:fixed;bottom:0;right:0;z-index:1000;background:#fff;padding:8px}.p15{padding:15px}.mb15{margin-bottom:15px}.mt15{margin-top:15px}.mt10{margin-top:10px}.mt5{margin-top:5px}</style>
<script src="/assets/js/jquery-3.5.1.min.js"></script><script>
window.testAlerts=[];window.feather={replace:function(){}};
window.appLoader={show:function(){},hide:function(){}};
window.appAlert={success:function(m){testAlerts.push({type:'success',message:m});document.getElementById('test-alert').textContent=m;},error:function(m){testAlerts.push({type:'error',message:m});document.getElementById('test-alert').textContent=m;}};
$.fn.appTable=function(o){if(o.onDrawCallback)o.onDrawCallback();return this;};$.fn.DataTable={isDataTable:function(){return false;}};
</script></head><body><div id="test-alert" role="status"></div><?php include $root.'/app/Views/gate_pass_security_inbox/scan.php'; ?></body></html>`, 'utf8');
const pages = Object.fromEntries(['english', 'arabic'].map(lang => [lang,
    cp.execFileSync(php, [renderFile, lang], { encoding: 'utf8' })]));

// Generate test data using the application's own QR encoder, not a stub decoder.
const landingPage = cp.execFileSync(php, [renderFile, "english", "landing"], {encoding: "utf8"});
const png = cp.execFileSync(php, ['-r', `define('APPPATH',${JSON.stringify(phpRoot + '/app/')});require APPPATH.'Libraries/Gate_pass_qr.php';echo \\App\\Libraries\\Gate_pass_qr::png('${token}',8);`]);
const qrPath = path.join(out, 'gate-pass-qr.png');
fs.writeFileSync(qrPath, png);
const matrix = JSON.parse(cp.execFileSync(php, ['-r', `define('APPPATH',${JSON.stringify(phpRoot + '/app/')});require APPPATH.'ThirdParty/tcpdf/tcpdf_barcodes_2d.php';echo json_encode((new TCPDF2DBarcode('${token}','QRCODE,H'))->getBarcodeArray());`], { encoding: 'utf8' }));
const width = 640, height = 480, scale = 5;
const y = Buffer.alloc(width * height, 235);
const offsetX = Math.floor((width - matrix.num_cols * scale) / 2);
const offsetY = Math.floor((height - matrix.num_rows * scale) / 2);
for (let row = 0; row < matrix.num_rows; row++) {
    for (let col = 0; col < matrix.num_cols; col++) if (matrix.bcode[row][col]) {
        for (let dy = 0; dy < scale; dy++) y.fill(16, (offsetY + row * scale + dy) * width + offsetX + col * scale,
            (offsetY + row * scale + dy) * width + offsetX + (col + 1) * scale);
    }
}
const uv = Buffer.alloc(width * height / 2, 128);
const frame = Buffer.concat([Buffer.from('FRAME\n'), y, uv]);
const videoPath = path.join(out, 'camera.y4m');
fs.writeFileSync(videoPath, Buffer.concat([Buffer.from(`YUV4MPEG2 W${width} H${height} F10:1 Ip A1:1 C420jpeg\n`), ...Array(5).fill(frame)]));
fs.writeFileSync(path.join(out, 'not-a-qr.txt'), 'Not an image or a gate pass.');

function json(response, value) {
    response.writeHead(200, { 'Content-Type': 'application/json' });
    response.end(JSON.stringify(value));
}

async function makePage(options = {}) {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, ...options });
    const page = await ctx.newPage();
    page.on('pageerror', error => browserErrors.push(error.message));
    // Exercise the same-origin worker decoder even on browsers providing a
    // native BarcodeDetector; this is the path needed on many phones.
    await page.addInitScript(() => { delete window.BarcodeDetector; });
    return { ctx, page };
}

async function expectState(page, predicate) {
    await page.waitForFunction(predicate, null, { timeout: 15000 });
}

async function startError(page, kind) {
    await page.addInitScript(mode => {
        if (mode === 'unsupported') Object.defineProperty(navigator, 'mediaDevices', { value: undefined, configurable: true });
        else if (mode === 'https') Object.defineProperty(window, 'isSecureContext', { value: false, configurable: true });
        else {
            navigator.mediaDevices.getUserMedia = () => Promise.reject(new DOMException('Denied for the isolated test', 'NotAllowedError'));
        }
    }, kind);
    await page.goto(base);
    await page.locator('#btn_scan_phone').click();
    await page.locator('#gp-phone-error').waitFor({ state: 'visible' });
    assert.equal(await page.locator('#gp-phone-file').isEnabled(), true, `${kind}: image fallback remains available`);
    assert.equal(await page.locator('#gp-phone-start').isEnabled(), true, `${kind}: retry remains available`);
    assert.equal(await page.locator('#btn_save_action').isDisabled(), true, `${kind}: no pass authorized`);
}

let base, printedUrl;
(async () => {
    server = http.createServer(async (req, res) => {
        const url = new URL(req.url, 'http://127.0.0.1');
        if (url.pathname === '/favicon.ico') { res.writeHead(204); res.end(); return; }
        if (req.method === 'POST') {
            const chunks = []; for await (const chunk of req) chunks.push(chunk);
            const data = new URLSearchParams(Buffer.concat(chunks).toString());
            requests.push({ route: url.pathname, data: Object.fromEntries(data) });
            if (url.pathname.endsWith('/lookup_by_qr')) {
                lookupCount++;
                const current = lookupCount;
                if (failNextLookup) { failNextLookup = false; res.writeHead(500, { 'Content-Type': 'application/json' }); res.end(JSON.stringify({ message: 'Test server failure.' })); return; }
                const finish = () => [token, printedUrl].includes(data.get('qr_text'))
                    ? json(res, { success: true, data: { request_id: 46, gate_pass_id: 21, gate_pass_no: 'GP-PHONE-TEST', reference: 'PHONE-QR-TEST',
                        scan_nonce: `test-nonce-${current}`, valid_from: '2026-11-01', valid_to: '2026-11-30', company: 'Test Port Company', department: 'Test Security',
                        pass_holder: 'Sample Visitor', status: 'active', validity_label: 'Valid', visitors: [{ id: 50, name: 'Sample Visitor', id_number: 'TEST-ID', is_blocked: 0 }], assigned_visitor_id: 50 } })
                    : json(res, { success: false, message: 'Invalid QR data.' });
                if (delayLookup) setTimeout(finish, delayLookup); else finish();
                return;
            }
            if (url.pathname.endsWith('/save_scan_action')) { saveCount++; const finish = () => json(res, { success: true, message: 'Test action saved.' }); if (delaySave) setTimeout(finish, delaySave); else finish(); return; }
            json(res, { data: [] }); return;
        }
        if (url.pathname.startsWith('/assets/')) {
            const relative = decodeURIComponent(url.pathname).slice(1);
            const target = path.resolve(root, relative);
            if (!target.startsWith(path.join(root, 'assets') + path.sep) || !fs.existsSync(target) || !fs.statSync(target).isFile()) {
                res.writeHead(404); res.end(); return;
            }
            const ext = path.extname(target);
            res.writeHead(200, { 'Content-Type': ({ '.js': 'text/javascript', '.css': 'text/css', '.png': 'image/png', '.svg': 'image/svg+xml', '.woff2': 'font/woff2', '.woff': 'font/woff' })[ext] || 'application/octet-stream' });
            res.end(fs.readFileSync(target)); return;
        }
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8',
            'Permissions-Policy': 'camera=(self), microphone=()',
            'Content-Security-Policy': "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; media-src 'self' blob:; child-src 'self' blob:; connect-src 'self'; font-src 'self' data:; object-src 'none'" });
        if (url.pathname === '/index.php/signin') { res.end('<main>Fixture sign-in</main>'); return; }
        if (url.pathname.endsWith('/guest_gate_pass/verify')) { res.end(landingPage); return; }
        res.end(pages[url.searchParams.get('lang') === 'ar' ? 'arabic' : 'english']);
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    base = `http://127.0.0.1:${server.address().port}/index.php/gate_pass_security_inbox/scan`;
    const printConfig = "define('APPPATH', " + JSON.stringify(phpRoot + '/app/') + "); define('ENVIRONMENT','development'); "
        + "function config($name) {return (object)['baseURL' => $GLOBALS['argv'][1], 'indexPage' => 'index.php', 'baseURLFromRequest' => false];} "
        + "require APPPATH.'Libraries/Gate_pass_qr.php'; $value = \\App\\Libraries\\Gate_pass_qr::passPayload($argv[2]); ";
    const printArgs = [new URL(base).origin, token];
    printedUrl = cp.execFileSync(php, ['-r', printConfig + 'echo $value;', ...printArgs], {encoding: 'utf8'});
    const printedFile = path.join(out, 'issued-qr.png');
    fs.writeFileSync(printedFile, cp.execFileSync(php, ['-r', printConfig + 'echo \\App\\Libraries\\Gate_pass_qr::png($value, 8);', ...printArgs]));
    browser = await chromium.launch({ channel, headless: true, args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream', `--use-file-for-fake-video-capture=${videoPath}`] });

    const first = await makePage(); const p = first.page;
    await p.goto(base);
    assert.match(await p.title(), /Gate Pass Scan QR/);
    assert.equal(await p.locator('#gp-phone-scanner').isHidden(), true);
    assert.equal(await p.locator('#btn_save_action').isDisabled(), true);
    const startLookups = lookupCount;
    await p.locator('#btn_scan_phone').click();
    await p.locator('#scan_info').waitFor({ state: 'visible', timeout: 20000 });
    assert.equal(await p.locator('#qr_text').inputValue(), token);
    assert.equal(await p.locator('#gp_no').innerText(), 'GP-PHONE-TEST');
    assert.equal(await p.locator('#gp-phone-scanner').isHidden(), true);
    await expectState(p, () => document.getElementById('gp-phone-video').srcObject === null);
    await p.waitForTimeout(600);
    assert.equal(lookupCount, startLookups + 1, 'Continuous camera decodes trigger one lookup');
    assert.equal(saveCount, 0, 'Scanning never records an entry automatically');
    const lastLookup = requests.at(-1);
    assert.equal(lastLookup.data.test_csrf, 'fixture-csrf');
    assert.equal(await p.locator('#btn_save_action').isEnabled(), true);
    await p.locator('#scan_action').selectOption('entry');
    await p.locator('#scan_note').fill('Phone scan test');
    await p.locator('#btn_save_action').click();
    await expectState(p, () => document.getElementById('btn_save_action').disabled);
    assert.notEqual(await p.evaluate(() => document.activeElement.id), 'qr_text', 'Phone save does not open the token keyboard');
    assert.equal(saveCount, 1);
    const saved = requests.at(-1).data;
    assert.equal(saved.gate_pass_id, '21');
    assert.equal(saved.scan_nonce, `test-nonce-${startLookups + 1}`);
    assert.equal(saved.action, 'entry');
    assert.equal(saved['visitor_ids[]'], '50');
    assert.equal(saved.test_csrf, 'fixture-csrf');
    await p.locator('#btn_save_action').evaluate(el => el.click());
    assert.equal(saveCount, 1, 'Consumed nonce is not reused');
    checks.push('Real fake-camera QR -> one authenticated lookup -> explicit action with original nonce');

    await p.locator('#qr_text').fill(token); await p.locator('#btn_lookup').click();
    await p.locator('#scan_info').waitFor({ state: 'visible' });
    assert.equal(await p.locator('#btn_save_action').isEnabled(), true);
    const savedBeforeManual = await p.evaluate(() => window.testAlerts.filter(x => x.message === 'Test action saved.').length);
    await p.locator('#btn_save_action').click();
    await p.waitForFunction(before => window.testAlerts.filter(x => x.message === 'Test action saved.').length > before, savedBeforeManual);
    assert.equal(await p.evaluate(() => document.activeElement.id), 'qr_text', 'Manual save restores handheld-scanner input focus');
    await p.locator('#qr_text').fill(token); await p.locator('#btn_lookup').click();
    await p.locator('#scan_info').waitFor({ state: 'visible' });
    await p.locator('#qr_text').fill('bad-token');
    assert.equal(await p.locator('#btn_save_action').isDisabled(), true, 'Editing a token invalidates the loaded pass');
    await p.locator('#qr_text').press('Enter');
    await expectState(p, () => document.getElementById('gp-scan-result').textContent === 'Invalid QR data.');
    assert.equal(await p.locator('#scan_info').isHidden(), true);
    checks.push('Manual lookup and Enter remain usable; changing/invalid QR clears old authorization');

    delayLookup = 500;
    await p.locator('#qr_text').fill(token); await p.locator('#btn_lookup').click();
    await p.locator('#qr_text').fill('different-token');
    await p.waitForTimeout(700);
    assert.equal(await p.locator('#scan_info').isHidden(), true, 'Late response cannot restore an obsolete pass');
    assert.equal(await p.locator('#btn_save_action').isDisabled(), true);
    delayLookup = 0;
    checks.push('Late lookup response is discarded after token editing');
    await p.locator('#qr_text').fill(token); await p.locator('#btn_lookup').click();
    await p.locator('#scan_info').waitFor({ state: 'visible' });
    failNextLookup = true;
    await p.locator('#btn_lookup').click();
    await expectState(p, () => document.getElementById('gp-scan-result').textContent.includes('Could not check validity'));
    assert.equal(await p.locator('#btn_save_action').isDisabled(), true, 'HTTP500 does not retain old authorization');
    assert.equal(await p.locator('#scan_info').isHidden(), true);
    checks.push('Backend lookup HTTP500 clears old pass/proof and leaves Save Action disabled');
    await p.locator('#qr_text').fill(token); await p.locator('#btn_lookup').click();
    await p.locator('#scan_info').waitFor({ state: 'visible' });
    delaySave = 500;
    await p.locator('#btn_save_action').click();
    assert.equal(await p.locator('#btn_save_action').isDisabled(), true, 'Save consumes proof immediately');
    await p.locator('#qr_text').fill(token); await p.locator('#btn_lookup').click();
    await p.locator('#scan_info').waitFor({ state: 'visible' });
    await p.waitForTimeout(700);
    assert.equal(await p.locator('#qr_text').inputValue(), token, 'Slow save cannot clear newer QR');
    assert.equal(await p.locator('#btn_save_action').isEnabled(), true, 'Slow save cannot clear newer authorization');
    delaySave = 0;
    checks.push('Save disables immediately; late save response preserves a newer lookup');
    await first.ctx.close();

    for (const mode of ['denied', 'unsupported', 'https']) {
        const item = await makePage();
        await startError(item.page, mode);
        const message = await item.page.locator('#gp-phone-error').innerText();
        assert.ok(message.length > 20, `${mode}: readable guidance`);
        if (mode === 'https') assert.match(message, /HTTPS/i);
        if (mode === 'denied') assert.match(message, /permission|blocked|camera/i);
        const before = lookupCount;
        await item.page.locator('#gp-phone-file').setInputFiles(qrPath);
        await item.page.locator('#scan_info').waitFor({ state: 'visible' });
        assert.equal(lookupCount, before + 1);
        checks.push(`${mode}: clear message, retry/image controls usable, real image fallback decodes`);
        await item.ctx.close();
    }

    const tablet = await makePage({ viewport: { width: 820, height: 1180 }, hasTouch: true });
    await tablet.page.addInitScript(() => { navigator.mediaDevices.getUserMedia = () => Promise.reject(new DOMException('fixture', 'NotAllowedError')); });
    const beforeTablet = lookupCount, beforeTabletSaves = saveCount;
    let signedIn = false;
    await tablet.page.route('**/gate_pass_security_inbox/scan', async route => {
        if (signedIn) return route.continue();
        await route.fulfill({status:302, headers:{location:'/index.php/signin'}});
    });
    await tablet.page.goto(printedUrl);
    await tablet.page.waitForURL('**/index.php/signin');
    assert.equal(lookupCount, beforeTablet);
    assert.ok(!tablet.page.url().includes(token), 'Sign-in URL excludes the pass token');
    signedIn = true;
    await tablet.page.goto(base);
    await tablet.page.locator('#scan_info').waitFor({state:'visible'});
    assert.equal(lookupCount, beforeTablet + 1);
    await tablet.page.reload();
    await tablet.page.waitForFunction(() => document.readyState === 'complete');
    assert.equal(await tablet.page.evaluate(() => sessionStorage.getItem('gatePassPendingScan')), null);
    assert.equal(lookupCount, beforeTablet + 1, 'A consumed handoff is not repeated');
    await tablet.page.locator('#btn_scan_phone').click();
    await tablet.page.locator('#gp-phone-file').setInputFiles(printedFile);
    await tablet.page.locator('#scan_info').waitFor({state:'visible'});
    assert.equal(await tablet.page.locator('#qr_text').inputValue(), printedUrl, 'Local decoder reads the full newly issued QR');
    assert.equal(saveCount, beforeTabletSaves);
    await tablet.page.evaluate(token => sessionStorage.setItem('gatePassPendingScan', JSON.stringify({token,expires:Date.now()-1000})), token);
    const beforeExpired = lookupCount;
    await tablet.page.goto(base);
    await tablet.page.locator('#gp-scan-result').waitFor({state:'visible'});
    assert.equal(lookupCount, beforeExpired);
    await tablet.ctx.close();
    const noStorage = await makePage();
    await noStorage.page.addInitScript(() => Object.defineProperty(window, 'sessionStorage', {get(){throw new Error('disabled')}}));
    await noStorage.page.goto(printedUrl);
    await noStorage.page.locator('#gp-open-scanner').click();
    await noStorage.page.waitForURL(base);
    assert.ok(await noStorage.page.locator('#btn_scan_phone').isVisible());
    assert.equal(lookupCount, beforeExpired);
    await noStorage.ctx.close();
    checks.push('Tablet link survives a same-tab sign-in, runs one lookup and no movement; expired and storage-disabled handoffs recover');
    checks.push('New printable QR PNG decodes in-page; legacy raw-token QR decodes via camera and photo');

    const photo = await makePage({ viewport: { width: 390, height: 844 } });
    await startError(photo.page, 'denied');
    await photo.page.locator('#gp-phone-file').setInputFiles(path.join(out, 'not-a-qr.txt'));
    await photo.page.locator('#gp-phone-error').waitFor({ state: 'visible' });
    assert.equal(await photo.page.locator('#gp-phone-file').isEnabled(), true);
    assert.equal(await photo.page.locator('#gp-phone-start').isEnabled(), true);
    assert.equal(await photo.page.locator('#btn_save_action').isDisabled(), true);
    await photo.page.screenshot({ path: path.join(out, 'phone-camera-guidance.png'), fullPage: false });
    assert.equal(await photo.page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 2), false, 'No phone horizontal overflow');
    await photo.page.locator('#gp-phone-close').click();
    assert.equal(await photo.page.locator('#btn_scan_phone').getAttribute('aria-expanded'), 'false');
    await photo.page.locator('#btn_scan_phone').click();
    assert.equal(await photo.page.locator('#gp-phone-scanner').isVisible(), true);
    await photo.page.keyboard.press('Escape');
    assert.equal(await photo.page.locator('#gp-phone-scanner').isHidden(), true);
    checks.push('Invalid image failure recovers, phone layout fits, Close/reopen/Escape work');
    await photo.ctx.close();

    const lifetime = await makePage();
    await lifetime.page.addInitScript(() => {
        window.cameraTracks = [];
        window.cameraConstraints = [];
        navigator.mediaDevices.enumerateDevices = async () => [
            { kind: 'videoinput', deviceId: 'rear-test', label: 'Rear test camera' },
            { kind: 'videoinput', deviceId: 'front-test', label: 'Front test camera' }
        ];
        navigator.mediaDevices.getUserMedia = async constraints => {
            window.cameraConstraints.push(constraints);
            const canvas = document.createElement('canvas'); canvas.width = 640; canvas.height = 480;
            const ctx = canvas.getContext('2d'); ctx.fillStyle = 'white'; ctx.fillRect(0, 0, 640, 480);
            const stream = canvas.captureStream(10);
            for (const track of stream.getTracks()) {
                const settings = track.getSettings.bind(track);
                track.getSettings = () => ({ ...settings(), deviceId: constraints.video.deviceId?.exact || 'rear-test' });
            }
            window.cameraTracks.push(...stream.getTracks());
            return stream;
        };
    });
    await lifetime.page.goto(base);
    await lifetime.page.locator('#btn_scan_phone').click();
    await expectState(lifetime.page, () => document.getElementById('gp-phone-video').srcObject !== null);
    await lifetime.page.screenshot({ path: path.join(out, 'desktop-camera-panel.png'), fullPage: false });
    await lifetime.page.locator('#gp-phone-close').click();
    assert.equal(await lifetime.page.evaluate(() => window.cameraTracks[0].readyState), 'ended', 'Close releases camera immediately');
    assert.equal(await lifetime.page.locator('#gp-phone-preview .scan-region-highlight').count(), 0, 'Close removes the QR overlay');
    await lifetime.page.locator('#btn_scan_phone').click();
    await expectState(lifetime.page, () => window.cameraTracks.length >= 2 && document.getElementById('gp-phone-video').srcObject !== null);
    await lifetime.page.waitForTimeout(450);
    assert.equal(await lifetime.page.evaluate(() => window.cameraTracks.at(-1).readyState), 'live', 'Old delayed cleanup does not kill reopened camera');
    assert.equal(await lifetime.page.locator('#gp-phone-preview .scan-region-highlight').count(), 1, 'Only the current camera overlay remains');
    await lifetime.page.locator('#gp-phone-camera-field').waitFor({ state: 'visible' });
    await lifetime.page.locator('#gp-phone-camera').selectOption('front-test');
    await expectState(lifetime.page, () => window.cameraTracks.length >= 3 && document.getElementById('gp-phone-video').srcObject !== null);
    assert.equal(await lifetime.page.evaluate(() => window.cameraConstraints.at(-1).video.deviceId.exact), 'front-test', 'Switching uses the selected camera');
    assert.equal(await lifetime.page.locator('#gp-phone-camera').inputValue(), 'front-test');
    checks.push('Camera selector appears for multiple cameras and switches the active stream/device');
    await lifetime.page.evaluate(() => { Object.defineProperty(document, 'hidden', { value: true, configurable: true }); document.dispatchEvent(new Event('visibilitychange')); });
    assert.equal(await lifetime.page.evaluate(() => window.cameraTracks.at(-1).readyState), 'ended', 'Backgrounding releases the camera');
    await lifetime.page.evaluate(() => Object.defineProperty(document, 'hidden', { value: false, configurable: true }));
    await lifetime.page.locator('#gp-phone-start').click();
    await expectState(lifetime.page, () => window.cameraTracks.length >= 4 && document.getElementById('gp-phone-video').srcObject !== null);
    await lifetime.page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
    assert.equal(await lifetime.page.evaluate(() => window.cameraTracks.at(-1).readyState), 'ended', 'Leaving page releases the camera');
    assert.equal(await lifetime.page.locator('#gp-phone-scanner').isHidden(), true);
    assert.equal(await lifetime.page.locator('#gp-phone-preview .scan-region-highlight').count(), 0, 'Repeated open/close does not accumulate overlays');
    checks.push('Camera closes immediately; reopen under300ms survives old cleanup; background/pagehide release tracks');
    await lifetime.ctx.close();

    const pending = await makePage();
    await pending.page.addInitScript(() => {
        window.cameraTracks = [];
        navigator.mediaDevices.getUserMedia = () => {
            const canvas = document.createElement('canvas'); canvas.width = 640; canvas.height = 480;
            const ctx = canvas.getContext('2d'); ctx.fillStyle = 'white'; ctx.fillRect(0, 0, 640, 480);
            const stream = canvas.captureStream(10); window.cameraTracks.push(...stream.getTracks());
            if (window.cameraTracks.length === 1) return new Promise(resolve => { window.resolveFirstCamera = () => resolve(stream); });
            return Promise.resolve(stream);
        };
    });
    await pending.page.goto(base); await pending.page.locator('#btn_scan_phone').click();
    await expectState(pending.page, () => typeof window.resolveFirstCamera === 'function');
    await pending.page.locator('#gp-phone-close').click();
    await pending.page.locator('#btn_scan_phone').click();
    await expectState(pending.page, () => window.cameraTracks.length === 2 && document.getElementById('gp-phone-video').srcObject !== null);
    await pending.page.evaluate(() => window.resolveFirstCamera());
    await pending.page.waitForTimeout(450);
    assert.equal(await pending.page.evaluate(() => window.cameraTracks[0].readyState), 'ended', 'Abandoned permission result releases its own stream');
    assert.equal(await pending.page.evaluate(() => window.cameraTracks[1].readyState), 'live', 'Abandoned permission result cannot stop replacement stream');
    await pending.page.locator('#gp-phone-close').click();
    checks.push('Close during pending permission then reopen: late old stream stops without harming new camera');
    await pending.ctx.close();

    const missing = await makePage();
    const moduleRoute = '**/assets/js/qr-scanner/qr-scanner.min.js';
    await missing.page.route(moduleRoute, route => route.abort('failed'));
    await missing.page.goto(base); await missing.page.locator('#btn_scan_phone').click();
    await missing.page.locator('#gp-phone-error').waitFor({ state: 'visible' });
    assert.match(await missing.page.locator('#gp-phone-error').innerText(), /could not load/i);
    assert.equal(await missing.page.locator('#btn_save_action').isDisabled(), true);
    await missing.page.unroute(moduleRoute);
    await missing.page.locator('#gp-phone-start').click();
    await missing.page.locator('#scan_info').waitFor({ state: 'visible' });
    checks.push('Missing scanner asset shows load guidance; retry after recovery loads and decodes');
    await missing.ctx.close();

    const arabic = await makePage({ viewport: { width: 390, height: 844 } });
    await arabic.page.addInitScript(() => Object.defineProperty(navigator, 'mediaDevices', { value: undefined, configurable: true }));
    await arabic.page.goto(base + '?lang=ar');
    assert.equal(await arabic.page.locator('html').getAttribute('dir'), 'rtl');
    assert.match(await arabic.page.locator('#btn_scan_phone').innerText(), /[\u0600-\u06ff]/);
    await arabic.page.locator('#btn_scan_phone').click();
    await arabic.page.locator('#gp-phone-error').waitFor({ state: 'visible' });
    assert.match(await arabic.page.locator('#gp-phone-error').innerText(), /[\u0600-\u06ff]/);
    assert.equal(await arabic.page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 2), false, 'Arabic phone layout has no horizontal overflow');
    await arabic.page.screenshot({ path: path.join(out, 'phone-camera-arabic.png'), fullPage: false });
    checks.push('Arabic RTL button and camera guidance render at phone width without overflow');
    await arabic.ctx.close();

    assert.deepEqual(browserErrors, [], 'No browser runtime errors');
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify({ passed: checks.length, checks, lookupCount, saveCount, browserErrors }, null, 2));
    console.log(JSON.stringify({ passed: checks.length, checks, lookupCount, saveCount, artifact_dir: out }));
})().catch(async error => {
    console.error(error); console.error('Test artifacts: ' + out);
    if (browser) for (const context of browser.contexts()) for (const page of context.pages()) {
        try { console.error(await page.locator('#gp-phone-error').innerText()); await page.screenshot({ path: path.join(out, 'failure.png'), fullPage: true }); } catch (_) {}
    }
    console.error('Browser errors: ' + JSON.stringify(browserErrors)); process.exitCode = 1;
}).finally(async () => {
    if (browser) await browser.close();
    if (server) await new Promise(resolve => server.close(resolve));
});
