import { createServer } from 'node:http';
// Isolated browser fixture: no Laravel connection, accounts or database writes.
import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { mkdtemp, readFile, readdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import assert from 'node:assert/strict';


// Every Blade view, including dormant templates, must keep executable code in Vite.
let viewCount = 0;
async function inspect(directory) {
    for (const item of await readdir(directory, {withFileTypes: true})) {
        const file = `${directory}/${item.name}`;
        if (item.isDirectory()) await inspect(file);
        else if (file.endsWith('.blade.php')) {
            const source = await readFile(file, 'utf8');
            assert.ok(!/<script\b(?![^>]*\bsrc\s*=)[^>]*>[\s\S]*?<\/script>/i.test(source), `${file}: inline script`);
            assert.ok(!/\bon[a-z]+\s*=\s*["']/i.test(source), `${file}: inline event handler`);
            assert.ok(!/javascript\s*:/i.test(source), `${file}: executable URL`);
            viewCount++;
        }
    }
}
await inspect('resources/views');
const manifest = JSON.parse(await readFile('public/build/manifest.json', 'utf8'));
const entry = '/build/' + manifest['resources/js/app.js'].file;
const fixtures = new Map();
const server = createServer(async (request, response) => {
    const url = new URL(request.url, 'http://localhost');
    try {
        if (fixtures.has(url.pathname)) {
            response.setHeader('Content-Type', 'text/html');
            response.setHeader('Content-Security-Policy', "script-src 'self'; style-src 'self' 'unsafe-inline'; object-src 'none'");
            response.end(`<!doctype html><html><head><meta name="csrf-token" content="fixture-token"><script type="module" src="${entry}"></script></head><body>${fixtures.get(url.pathname)}</body></html>`);
        } else if (/^\/build\/assets\/[\w.-]+$/.test(url.pathname)) {
            response.setHeader('Content-Type', url.pathname.endsWith('.css') ? 'text/css' : 'application/javascript');
            response.end(await readFile('public' + url.pathname));
        } else { response.statusCode = 404; response.end(); }
    } catch { response.statusCode = 500; response.end(); }
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;

const binary = ['C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find(existsSync);
assert.ok(binary, 'Chrome or Edge required');
const profile = await mkdtemp(path.join(tmpdir(), 'lgl-date-ranges-'));
const browser = spawn(binary, ['--headless=new', '--disable-gpu', '--no-first-run',
    '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'], { windowsHide: true, stdio: 'ignore' });
let socket;
try {
    let port;
    for (let i = 0; i < 100; i++) {
        try { port = (await readFile(path.join(profile, 'DevToolsActivePort'), 'utf8')).split('\n')[0]; break; }
        catch { await new Promise(resolve => setTimeout(resolve, 100)); }
    }
    assert.ok(port, 'Browser started');
    const target = await (await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' })).json();
    socket = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
    let sequence = 0;
    const pending = new Map();
    socket.onmessage = event => {
        const message = JSON.parse(event.data);
        const entry = pending.get(message.id);
        if (entry) { pending.delete(message.id); clearTimeout(entry.timer); entry.resolve(message); }
    };
    const call = (method, params) => new Promise((resolve, reject) => {
        const id = ++sequence;
        const timer = setTimeout(() => reject(new Error('Browser timeout')), 10000);
        pending.set(id, { resolve, timer });
        socket.send(JSON.stringify({ id, method, params }));
    });
    const evaluate = async expression => {
        const result = await call('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
        assert.ok(!result.error && !result.result.exceptionDetails, JSON.stringify(result));
        return result.result.result.value;
    };


    const errors = [];
    socket.addEventListener('message', event => {
        const message = JSON.parse(event.data);
        if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails);
    });
    await call('Runtime.enable', {});
    await call('Page.enable', {});
    await call('Page.addScriptToEvaluateOnNewDocument', {source: `
        window.__requests = []; window.__prints = 0; window.__alerts = [];
        window.print = () => window.__prints++;
        window.alert = message => window.__alerts.push(message);
        window.confirm = () => false;
        window.fetch = async (url, options = {}) => {
            window.__requests.push({url: String(url), options});
            return {ok: true, json: async () => ({unread: 2, items: [{id: 7, title: 'Class', body: 'Tomorrow', time: 'Now', url: '#', level: 'info', read: false}]})};
        };
        window.bootstrap = {Modal: class { constructor(element) {this.element = element;} show() {this.element.dataset.shown = 'true';} }};
        localStorage.setItem('lgl:sidebar', 'collapsed');
    `});
    let count = 0;
    async function open(name, html) {
        fixtures.set('/' + name, html);
        await call('Page.navigate', {url: origin + '/' + name});
        for (let i=0; i<100; i++) {
            try {
                if (await evaluate(`location.pathname === ${JSON.stringify('/'+name)} && document.readyState === 'complete'`)) break;
            } catch { /* Navigation replaces the context. */ }
            await new Promise(resolve => setTimeout(resolve, 30));
        }
        assert.equal(await evaluate('document.readyState'), 'complete', name);
    }
    async function check(expression, name) {
        assert.equal(await evaluate(expression), true, name);
        assert.deepEqual(errors, [], `${name}: no runtime exceptions`);
        count++;
    }
    await open('charge-discount', `<form data-page-module="charge-discount" data-current="4500000" data-agreed="7500000" data-paid="3000000" data-currency="Rs.">
        <input name="charge_action" type="hidden" value="correct"><input type="number" name="charge_discount" required min="0" max="44999.99" step="0.01">
        <div data-preview></div><button disabled>Save</button></form>`);
    await check(`document.querySelector('button').disabled`, 'blank discount cannot save');
    await check(`const discountInput = document.querySelector('[name=charge_discount]'); discountInput.value='0'; discountInput.dispatchEvent(new Event('input'));
        document.querySelector('[data-preview]').textContent.includes('75,000.00') && document.querySelector('form').dataset.confirm.includes('45,000.00') && !document.querySelector('button').disabled`, 'correction previews restored balance');
    await open('add-discount', `<form data-page-module="charge-discount" data-current="0" data-agreed="7500000" data-paid="3000000" data-currency="Rs.">
        <input name="charge_action" type="hidden" value="discount"><input type="number" name="charge_discount" required min="0.01" max="45000" step="0.01">
        <div data-preview></div><button disabled>Save</button></form>`);
    await check(`const amount = document.querySelector('[name=charge_discount]'); amount.value='2000'; amount.dispatchEvent(new Event('input'));
        document.querySelector('[data-preview]').textContent === 'Final fee: Rs. 73,000.00 · Remaining: Rs. 43,000.00'`, 'discount deducted once from agreed fee');
    await check(`document.querySelector('[name=charge_discount]').value='50000';
        document.querySelector('[name=charge_discount]').dispatchEvent(new Event('input')); document.querySelector('button').disabled`, 'excess discount cannot save');

    await open('login', `<form><input id="password" type="password"><button id="passwordToggle" type="button"><i></i></button><button type="submit">Sign in</button></form><template data-page-module="auth-login"></template>`);
    await check(`document.getElementById('passwordToggle').click(); document.getElementById('password').type === 'text'`, 'compiled login reveal');
    await check(`document.querySelector('form').dispatchEvent(new Event('submit', {cancelable:true})); document.querySelector('[type=submit]').disabled`, 'login loading state');

    await open('admission', `<form><fieldset id="level_payment_plan"><legend>Payment plan</legend><input type="radio" id="fee_mode_full" name="fee_payment_mode" value="full" checked><input type="radio" id="fee_mode_installments" name="fee_payment_mode" value="installments"></fieldset><select name="batch_id"><option value="">Assign later</option><option value="1" selected>First batch</option></select><div id="plan_start_level_group"><select name="plan_start_level"><option value="A2" selected>A2</option></select></div><input type="radio" name="multi_level" value="0" checked><input type="radio" id="plan" name="multi_level" value="1"><input type="radio" name="plan_payment_mode" value="package" checked><input type="radio" id="upfront" name="plan_payment_mode" value="upfront"><div id="schedule_rows"><div data-installment-rows><div data-installment-row><span data-installment-number></span><input name="schedule[0][amount]" value="40"><input type="date" name="schedule[0][due_date]" value="2026-12-21"><button type="button" data-installment-remove>-</button></div><div data-installment-row><span data-installment-number></span><input name="schedule[1][amount]"><input type="date" name="schedule[1][due_date]"><button type="button" data-installment-remove>-</button></div><div data-installment-row hidden><span data-installment-number></span><input name="schedule[2][amount]"><input type="date" name="schedule[2][due_date]"><button type="button" data-installment-remove>-</button></div><div data-installment-row hidden><span data-installment-number></span><input name="schedule[3][amount]"><input type="date" name="schedule[3][due_date]"><button type="button" data-installment-remove>-</button></div><button type="button" data-installment-add>+</button><output data-schedule-total data-currency="PKR" hidden></output></div></div></form><template data-page-module="partials-admission-schedule"></template>`);
    await check(`document.getElementById('schedule_rows').hidden && document.querySelector('#schedule_rows input').disabled`, 'full pay hides custom schedule');
    await check(`document.getElementById('fee_mode_installments').click();!document.getElementById('schedule_rows').hidden && [...document.querySelectorAll('#schedule_rows input[name]')].slice(0,4).every(i=>i.required && !i.disabled) && !document.querySelectorAll('#schedule_rows input[name]')[4].required`, 'installments open with two required rows');
    await check(`document.getElementById('fee_mode_full').click();!new FormData(document.querySelector('form')).has('schedule[0][amount]')`, 'full pay excludes stale dates');
    await check(`document.getElementById('fee_mode_installments').click();new FormData(document.querySelector('form')).get('schedule[0][amount]')==='40'`, 'installments preserve entered amounts');
    await check(`document.getElementById('plan').click();document.getElementById('upfront').click();document.getElementById('schedule_rows').hidden && !new FormData(document.querySelector('form')).has('schedule[0][amount]')`, 'upfront package disables schedule');
    await check(`document.getElementById('level_payment_plan').hidden`, 'upfront hides and excludes payment plan');
    await check(`document.querySelector('[name=plan_payment_mode][value=package]').click();document.getElementById('level_payment_plan').hidden && !document.getElementById('schedule_rows').hidden`, 'multi-level installments opens dates without duplicate choices');
    await check(`document.querySelector('[name=multi_level][value="0"]').click();![...document.querySelectorAll('[name=fee_payment_mode], [name=plan_payment_mode]')].some(i=>i.checked) && document.getElementById('schedule_rows').hidden && !document.getElementById('level_payment_plan').hidden`, 'switch to single clears payment choices');
    await check(`document.getElementById('fee_mode_installments').click();document.getElementById('plan').click();![...document.querySelectorAll('[name=fee_payment_mode], [name=plan_payment_mode]')].some(i=>i.checked) && document.getElementById('schedule_rows').hidden`, 'switch to multi clears payment choices');
    await check(`document.querySelector('[name=plan_payment_mode][value=package]').click();document.querySelector('[name=batch_id]').value='';document.querySelector('[name=batch_id]').dispatchEvent(new Event('change',{bubbles:true}));!document.querySelector('[name=batch_id]').required && !document.getElementById('schedule_rows').hidden && new FormData(document.querySelector('form')).has('schedule[0][amount]')`, 'pending multi-level keeps dates editable and submitted without batch');
    await check(`!document.getElementById('plan_start_level_group').hidden && new FormData(document.querySelector('form')).get('plan_start_level')==='A2'`, 'no batch shows starting level');
    await check(`document.querySelector('[name=batch_id]').value='1';document.querySelector('[name=batch_id]').dispatchEvent(new Event('change',{bubbles:true}));document.getElementById('plan_start_level_group').hidden && !new FormData(document.querySelector('form')).has('plan_start_level')`, 'selected batch hides and excludes starting level');
    await check(`document.querySelector('[name=batch_id]').value='';document.querySelector('[name=batch_id]').dispatchEvent(new Event('change',{bubbles:true}));!document.getElementById('plan_start_level_group').hidden && new FormData(document.querySelector('form')).get('plan_start_level')==='A2'`, 'clearing batch restores saved starting level');
    await check(`document.querySelector('[name=multi_level][value="0"]').click();document.getElementById('fee_mode_installments').click();!document.getElementById('schedule_rows').hidden && !document.querySelector('#schedule_rows input').disabled`, 'single installments opens section without batch');
    await check(`document.querySelector('[name=batch_id]').value='1';document.querySelector('[name=batch_id]').dispatchEvent(new Event('change',{bubbles:true}));!document.getElementById('schedule_rows').hidden && !document.querySelector('#schedule_rows input').disabled`, 'selecting batch enables visible installment dates');

    const planFeeFixture = `<form><input id="fee_mode_installments" type="radio" name="fee_payment_mode" value="installments"><div id="schedule_rows"><input></div><input type="radio" name="multi_level" value="0"><input type="radio" name="multi_level" value="1" checked><select name="batch_id"><option value="">Later</option><option value="2" data-level="A2" data-level-fee="15000">Special A2 batch</option></select><select name="plan_start_level"><option>A1</option><option>A2</option><option>B1</option></select><select name="plan_target_level"><option>B1</option><option>A2</option></select><input name="plan_price" value="300"><input name="plan_payment_mode" value="package"><div data-plan-fee-preview data-currency="PKR" data-level-order='["A1","A2","B1"]' data-plan-catalogue='[{"level":"A1","fee":10000},{"level":"A2","fee":10000},{"level":"B1","fee":20000}]'></div></form><template data-page-module="partials-admission-schedule"></template>`;
    await open('plan-fees', planFeeFixture);
    await check(`document.querySelector('[data-plan-fee-preview]').textContent.includes('Normal fees (A1 to B1): PKR 400.00') && document.querySelector('[data-plan-fee-preview]').textContent.includes('Discount: PKR 100.00 (25.00%)') && document.querySelector('[data-plan-fee-preview]').textContent.includes('Installments must total PKR 300.00')`, 'multi-level totals discount and installment total preview');
    await open('package-installments', planFeeFixture.replace('<div id="schedule_rows"><input></div>', '<div id="schedule_rows"><div data-installment-rows><div data-installment-row><span data-installment-number></span><input name="schedule[0][amount]" value="100"><input type="date" name="schedule[0][due_date]"><button type="button" data-installment-remove>-</button></div><div data-installment-row><span data-installment-number></span><input name="schedule[1][amount]"><input type="date" name="schedule[1][due_date]"><button type="button" data-installment-remove>-</button></div><div data-installment-row hidden><span data-installment-number></span><input name="schedule[2][amount]"><input type="date" name="schedule[2][due_date]"><button type="button" data-installment-remove>-</button></div><div data-installment-row hidden><span data-installment-number></span><input name="schedule[3][amount]"><input type="date" name="schedule[3][due_date]"><button type="button" data-installment-remove>-</button></div><button type="button" data-installment-add>+</button><output data-schedule-total data-currency="PKR" hidden></output></div></div>'));
    await check(`!document.getElementById('schedule_rows').hidden && document.querySelector('[data-plan-fee-preview]').textContent.includes('Installments must total PKR 300.00') && document.querySelector('[data-schedule-total]').textContent === 'Total PKR 100.00 / Required PKR 300.00 / Remaining PKR 200.00'`, 'package installments show the whole-price total');
    await check(`document.querySelector('[name="schedule[1][amount]"]').value='200';document.querySelector('[name="schedule[1][amount]"]').dispatchEvent(new Event('input',{bubbles:true}));document.querySelector('[data-schedule-total]').textContent.endsWith('Complete')`, 'installment total completes');
    await check(`[...document.querySelectorAll('[data-installment-row]')].filter(r=>!r.hidden).length===2 && [...document.querySelectorAll('[data-installment-remove]')].every(b=>b.hidden)`, 'two installment rows by default without remove buttons');
    await check(`document.querySelector('[data-installment-add]').click();document.querySelector('[data-installment-add]').click();[...document.querySelectorAll('[data-installment-row]')].filter(r=>!r.hidden).length===4 && document.querySelector('[data-installment-add]').hidden`, 'plus adds rows up to the limit');
    await check(`(()=>{const set=(n,a,d)=>{document.querySelector('[name="schedule['+n+'][amount]"]').value=a;document.querySelector('[name="schedule['+n+'][due_date]"]')._flatpickr.setDate(d,true)};set(0,'100','2026-12-25');set(1,'50','2026-12-28');set(2,'150','2026-12-31');document.querySelectorAll('[data-installment-remove]')[0].click();const rows=[...document.querySelectorAll('[data-installment-row]')];const data=[...new FormData(document.querySelector('form'))].filter(([k,v])=>k.startsWith('schedule[')&&v).map(([,v])=>v).join();return data==='50,2026-12-28,150,2026-12-31' && rows.map(r=>r.querySelector('[data-installment-number]').textContent).join()==='1,2,3,4' && rows[3].hidden && rows.slice(0,2).every(r=>[...r.querySelectorAll('input[name]')].every(i=>i.required)) && ![...rows[3].querySelectorAll('input[name]')].some(i=>i.required) && document.querySelector('[data-schedule-total]').textContent.includes('Remaining PKR 100.00')})()`, 'minus removes one row and keeps the other amounts, dates, order and total');
    await open('plan-fees', planFeeFixture);
    await check(`document.querySelector('[name=batch_id]').value='2';document.querySelector('[name=batch_id]').dispatchEvent(new Event('change',{bubbles:true}));document.querySelector('[data-plan-fee-preview]').textContent.includes('Normal fees (A2 to B1): PKR 350.00') && document.querySelector('[data-plan-fee-preview]').textContent.includes('package share PKR 128.57') && document.querySelector('[data-plan-fee-preview]').textContent.includes('package share PKR 171.43')`, 'selected batch overrides start and catalogue fee with exact remainder');
    await check(`document.querySelector('[name=batch_id]').value='';document.querySelector('[name=plan_start_level]').value='A2';document.querySelector('[name=plan_price]').value='250.01';document.querySelector('[name=plan_price]').dispatchEvent(new Event('input',{bubbles:true}));document.querySelector('[data-plan-fee-preview]').textContent.includes('Discount: PKR 49.99') && document.querySelector('[data-plan-fee-preview]').textContent.includes('package share PKR 83.33') && document.querySelector('[data-plan-fee-preview]').textContent.includes('package share PKR 166.68')`, 'start change and fractional pricing update level discount shares');
    await check(`document.querySelector('[name=plan_price]').value='301';document.querySelector('[name=plan_price]').dispatchEvent(new Event('input',{bubbles:true}));document.querySelector('[data-plan-fee-preview]').textContent.includes('no more than the normal fees total') && !document.querySelector('[data-plan-fee-preview]').textContent.includes('Discount:')`, 'overpriced plan clears misleading discount');
    await check(`document.querySelector('[name=plan_start_level]').value='B1';document.querySelector('[name=plan_start_level]').dispatchEvent(new Event('change',{bubbles:true}));document.querySelector('[data-plan-fee-preview]').textContent.includes('Choose an Up to level after the starting level')`, 'invalid level range guidance');
    await open('plan-fees-missing', planFeeFixture.replace('{"level":"B1","fee":20000}', '{"level":"C1","fee":20000}'));
    await check(`document.querySelector('[data-plan-fee-preview]').textContent.includes('Set an active B1 level with a fee')`, 'missing active level does not quote partial total');

    await open('online-status', `<div id="online-state" data-online-refresh>Waiting</div><input id="untouched" value="keep"><p data-online-refresh-message></p><template data-page-module="online-class-status"></template>`);
    await check(`(async()=>{window.fetch=async()=>({ok:true,status:200,redirected:false,text:async()=>'<div id="online-state" data-online-refresh>Live</div>'});document.dispatchEvent(new Event('visibilitychange'));await new Promise(r=>setTimeout(r,30));return document.getElementById('online-state').textContent==='Live' && document.getElementById('untouched').value==='keep'})()`, 'online status refresh updates only class region');
    await check(`(async()=>{window.__onlineCalls=0;window.fetch=async()=>{__onlineCalls++;throw new Error('offline')};Object.defineProperty(document,'hidden',{configurable:true,value:true});document.dispatchEvent(new Event('visibilitychange'));await new Promise(r=>setTimeout(r,20));return __onlineCalls===0})()`, 'online status pauses while hidden');
    await check(`(async()=>{Object.defineProperty(document,'hidden',{configurable:true,value:false});document.dispatchEvent(new Event('visibilitychange'));await new Promise(r=>setTimeout(r,20));return document.getElementById('online-state').textContent==='Live' && document.querySelector('[data-online-refresh-message]').textContent.includes('Retrying')})()`, 'online status retains last state on failure');
    await check(`(async()=>{window.fetch=async()=>({ok:true,status:200,redirected:false,text:async()=>'<div id="online-state" data-online-refresh>Class ended</div>'});document.dispatchEvent(new Event('visibilitychange'));await new Promise(r=>setTimeout(r,20));return document.getElementById('online-state').textContent==='Class ended'})()`, 'online status refresh shows actual end');
    await check(`(async()=>{window.fetch=async()=>({ok:false,status:403,redirected:false});document.dispatchEvent(new Event('visibilitychange'));await new Promise(r=>setTimeout(r,20));return document.querySelector('[data-online-refresh-message]').textContent.includes('access changed')})()`, 'online status stops on access change');
    await check(`(async()=>{window.__stoppedOnlineCalls=0;window.fetch=async()=>{__stoppedOnlineCalls++;return {ok:true,status:200,text:async()=>''}};document.dispatchEvent(new Event('visibilitychange'));await new Promise(r=>setTimeout(r,20));return __stoppedOnlineCalls===0})()`, 'online status does not retry after access denial');
    await check(`(async()=>{window.dispatchEvent(new PageTransitionEvent('pagehide',{persisted:true}));window.fetch=async()=>({ok:true,status:200,redirected:false,text:async()=>'<div id="online-state" data-online-refresh>Live again</div>'});window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true}));await new Promise(r=>setTimeout(r,20));return document.getElementById('online-state').textContent==='Live again'})()`, 'online status resumes after browser back restore');

    await open('exam-form', `<form><select id="batch_id"><option value="">Select</option><option value="1" data-default-rule="overall">A1</option><option value="2" data-default-rule="each_module">B1</option></select><select id="type"><option value="final">Final</option><option value="quiz">Quiz</option></select><select id="marks_mode" name="marks_mode"><option value="modules">Module-wise</option><option value="total">Total only</option></select><select id="pass_rule" name="pass_rule" data-rule-chosen=""><option value="each_module">Every</option><option value="overall">Overall</option><option value="both">Both</option><option value="none">None</option></select><div data-pass-percent><input id="pass_percent" name="pass_percent" value="60"></div><div data-total-marks><input id="total_max_marks" name="total_max_marks" value="20"></div><p data-rule-help></p><p data-rule-warning hidden></p><p data-skill-help></p><div data-module-marks><span data-passing-note hidden></span><table><tr><th><input type="checkbox" data-exam-skill><input type="hidden" name="sections[0][name]" value="Hören"></th><td><input type="number" name="sections[0][max_marks]" value="25"></td><td><input type="number" name="sections[0][passing_marks]" value="15"></td></tr></table></div><template data-page-module="exam-form"></template></form>`);
    await check(`(()=>{const f=new FormData(document.querySelector('form'));return document.querySelector('#marks_mode [value=total]').disabled && document.querySelector('#pass_rule [value=none]').disabled && f.has('sections[0][name]') && !f.has('total_max_marks') && !f.has('pass_percent') && document.querySelector('[data-pass-percent]').hidden})()`, 'exam final starts module-wise without percent');
    await check(`const eb=document.getElementById('batch_id');eb.value='1';eb.dispatchEvent(new Event('change'));document.getElementById('pass_rule').value==='overall' && new FormData(document.querySelector('form')).get('pass_percent')==='60'`, 'exam A1 batch defaults to overall percent');
    await check(`eb.value='2';eb.dispatchEvent(new Event('change'));document.getElementById('pass_rule').value==='each_module' && !new FormData(document.querySelector('form')).has('pass_percent')`, 'exam B1 batch defaults to every module');
    await check(`const et=document.getElementById('type');et.value='quiz';et.dispatchEvent(new Event('change'));const em=document.getElementById('marks_mode');em.value='total';em.dispatchEvent(new Event('change'));(()=>{const f=new FormData(document.querySelector('form'));return document.querySelector('[data-module-marks]').hidden && !f.has('sections[0][name]') && f.get('total_max_marks')==='20' && document.querySelector('#pass_rule [value=each_module]').disabled && document.getElementById('pass_rule').value==='overall'})()`, 'exam total-only quiz submits total marks only');
    await check(`const er=document.getElementById('pass_rule');er.value='none';er.dispatchEvent(new Event('change'));eb.value='1';eb.dispatchEvent(new Event('change'));er.value==='none' && !new FormData(document.querySelector('form')).has('pass_percent')`, 'exam chosen rule survives batch change');
    await check(`et.value='final';et.dispatchEvent(new Event('change'));em.value==='modules' && er.value==='each_module' && new FormData(document.querySelector('form')).has('sections[0][name]')`, 'exam switching to final restores module-wise rule');
    await check(`const eh=()=>document.querySelector('[data-rule-help]').textContent;const ew=document.querySelector('[data-rule-warning]');const en=document.querySelector('[data-passing-note]');er.value='overall';er.dispatchEvent(new Event('change'));eh().includes('15 of 25 marks in total (60%)') && !en.hidden && ew.hidden`, 'exam overall rule explains total needed and unused passing marks');
    await check(`er.value='both';er.dispatchEvent(new Event('change'));!ew.hidden && ew.textContent.includes('already gives 60%') && en.hidden`, 'exam both rule warns when it adds nothing');
    await check(`const ep=document.getElementById('pass_percent');ep.value='70';ep.dispatchEvent(new Event('input',{bubbles:true}));ew.hidden && eh().includes('17.5 of 25')`, 'exam both rule warning clears for a higher percent');

    await open('teacher', `<select id="salary_type"><option value="per_student">Per student</option><option value="monthly">Monthly</option></select><div id="monthly_salary_group"></div><div id="per_student_amount_group"><input id="per_student_amount"></div><template data-page-module="admin-people-form"></template>`);
    await check(`document.getElementById('monthly_salary_group').hidden && document.getElementById('per_student_amount').required`, 'teacher salary initial state');
    await check(`document.getElementById('salary_type').value='monthly';document.getElementById('salary_type').dispatchEvent(new Event('change'));!document.getElementById('monthly_salary_group').hidden && document.getElementById('per_student_amount').disabled`, 'teacher salary switch');

    await open('accounts', `<form id="accountCreateForm"><select id="role"><option value="staff">Staff</option><option value="teacher">Teacher</option></select><select id="salary_type"><option value="per_student">Per student</option></select><input id="email"><input id="phone"><input id="designation"><div data-role-section="staff teacher" data-pay-field="monthly"><input id="monthly_salary"></div><div data-role-section="teacher" data-pay-field="per_student"><input id="per_student_amount"></div></form><template data-page-module="accounts-create"></template>`);
    await check(`document.getElementById('monthly_salary').required && document.getElementById('per_student_amount').disabled && !document.getElementById('email').required`, 'staff account fields');
    await check(`document.getElementById('role').value='teacher';document.getElementById('role').dispatchEvent(new Event('change'));document.getElementById('per_student_amount').required && !document.getElementById('per_student_amount').disabled && document.getElementById('monthly_salary').disabled`, 'teacher account fields');

    const meta = JSON.stringify({'5': {name: `Ali O'Reilly "A"`, level: 'A2'}}).replaceAll('"', '&quot;');
    await open('certificates', `<select id="student_id"><option value="">None</option><option value="5">Student</option></select><input id="student_name"><input id="father_name"><select id="level"><option>A1</option><option>A2</option></select><input id="completion_date"><div id="preview-name"></div><div id="preview-father"></div><div id="preview-level"></div><div id="preview-date"></div><div id="preview-paragraph"></div><template data-page-module="certificates-index" data-students="${meta}" data-paragraphs='{"A1":"A1 wording.","A2":"A2 wording <escaped>"}'></template>`);
    await check(`document.getElementById('student_id').value='5';document.getElementById('student_id').dispatchEvent(new Event('change'));document.getElementById('preview-name').textContent === ${JSON.stringify(`Ali O'Reilly "A"`)} && document.getElementById('preview-level').textContent === 'A2'`, 'certificate metadata and preview');
    await check(`document.getElementById('preview-paragraph').textContent === 'A2 wording <escaped>' && !document.getElementById('preview-paragraph').querySelector('escaped')`, 'certificate level paragraph and safe text rendering');
    await check(`document.getElementById('level').value='A1';document.getElementById('level').dispatchEvent(new Event('change'));document.getElementById('preview-paragraph').textContent === 'A1 wording.'`, 'certificate manual level paragraph switch');
    await open('certificate-view-only', '<template data-page-module="certificates-index" data-students="{}"></template>');
    await check('true', 'certificate without issue permission');

    await open('package', `<select data-package-batch data-level="A1"><option value="1" data-fee="10000">A1</option></select><select data-package-batch data-level="A2"><option value="2" data-fee="10000">A2</option></select><div id="package-allocation"></div><input id="price" value="150"><input id="installments" value="3"><input type="radio" name="plan" value="full" checked><input type="radio" name="plan" value="installments"><div data-plan="full"><select id="method"><option>cash</option></select></div><div data-plan="installments"><input></div><template data-page-module="enrollment-packages-create" data-currency="PKR"></template>`);
    await check(`document.getElementById('package-allocation').textContent.includes('A1: PKR 75.00') && document.getElementById('method').required`, 'package exact preview split');
    await check(`document.querySelector('[value=installments]').click();document.getElementById('installments').required && document.getElementById('method').disabled`, 'package payment plan switch');
    await open('package-view-only', '<template data-page-module="enrollment-packages-create" data-currency="PKR"></template>');
    await check('true', 'package without create permission');

    await open('notifications', `<div id="notifBell" data-feed="/base/feed" data-readall="/base/read-all" data-read-base="/base/notifications" data-user="5" data-csrf="test-csrf"></div><div id="notifCount"></div><div id="notifList"></div><button id="notifReadAll">Read</button><template data-page-module="partials-notification-bell"></template>`);
    await check(`document.getElementById('notifCount').textContent === '2' && document.querySelector('.notif-item').textContent.includes('Tomorrow')`, 'notification feed');
    await check(`document.querySelector('.notif-item').click();__requests.some(r => r.url === '/base/notifications/7/read' && r.options.headers['X-CSRF-TOKEN'] === 'test-csrf')`, 'notification escaped read base and csrf');
    await check(`document.getElementById('notifReadAll').click();__requests.some(r => r.url === '/base/read-all' && r.options.method === 'POST')`, 'notification mark all read');


    const batchForm = await readFile('resources/views/admin/batches/form.blade.php', 'utf8');
    const batchTemplate = batchForm.match(/<template id="schedule-template">([\s\S]*?)<\/template>/)[1]
        .replace(/@foreach[\s\S]*?@endforeach/, ['mon','tue','wed','thu','fri','sat','sun'].map(day => `<option value="${day}">${day}</option>`).join(''));
    await open('batch', `<form><input id="start_date" type="date" value="2026-11-21"><input id="end_date" type="date" value="2026-11-25"><div id="schedule-rows"></div><template id="schedule-template">${batchTemplate}</template><button type="button" id="schedule-add">Add</button></form>`);
    await check(`document.getElementById('schedule-add').click();document.getElementById('schedule-add').click();document.querySelectorAll('.schedule-row').length === 2 && new Set(Array.from(document.querySelectorAll('.schedule-row select'), el=>el.value)).size === 2`, 'compiled batch add and distinct weekdays');
    await check(`document.querySelector('.schedule-remove').click();document.getElementById('schedule-add').click();new Set(Array.from(document.querySelectorAll('#schedule-rows select'), el=>el.name)).size === 2`, 'compiled batch remove and unique field names');

    await open('legacy-fee', `<button data-action="pay-installment" data-installment-id="17" data-student-name="O&#39;Reilly &quot;A&quot;" data-amount="PKR 100.00">Pay</button><div id="studentName"></div><div id="installmentAmount"></div><form id="paymentForm"></form><div id="paymentModal"></div><template data-page-module="admin-fees-student"></template>`);
    await check(`document.querySelector('[data-action]').click();document.getElementById('studentName').textContent === ${JSON.stringify(`O'Reilly "A"`)} && document.getElementById('paymentForm').action.endsWith('/fees/17/pay') && document.getElementById('paymentModal').dataset.shown === 'true'`, 'retained fee modal escaped attributes');
    await open('legacy-student', `<button data-action="enroll-fingerprint" data-student-id="5" data-student-name="O&#39;Reilly">Enroll</button><button data-action="remove-fingerprint" data-student-id="5" data-student-name="O&#39;Reilly">Remove</button><div id="enrollStudentName"></div><div id="removeStudentName"></div><div id="enrollFingerprintModal"></div><div id="removeFingerprintModal"></div><template data-page-module="admin-students-edit"></template>`);
    await check(`document.querySelector('[data-action=enroll-fingerprint]').click();document.getElementById('enrollStudentName').textContent === "O'Reilly" && document.getElementById('enrollFingerprintModal').dataset.shown === 'true'`, 'retained fingerprint modal only, no device call');
    await check(`document.querySelector('[data-action=remove-fingerprint]').click();document.getElementById('removeFingerprintModal').dataset.shown === 'true'`, 'retained fingerprint removal dialog only');

    await open('common', `<button data-print>Print</button><a href="/unsafe" data-confirm-click="Sure?">Confirm</a><button id="sidebarCollapse"></button><nav id="appSidebar"><a class="nav-link">Students</a></nav><form data-notifications-read-all action="/base/read-all"><input name="_token" value="form-csrf"><button type="submit">Read</button></form>`);
    await check(`document.querySelector('[data-print]').click();__prints === 1`, 'shared print');
    await check(`!document.querySelector('[data-confirm-click]').dispatchEvent(new MouseEvent('click', {bubbles:true, cancelable:true}))`, 'cancelled confirmation');
    await check(`document.documentElement.classList.contains('sidebar-collapsed') && document.getElementById('sidebarCollapse').getAttribute('aria-expanded') === 'false'`, 'sidebar persisted state');
    await check(`document.getElementById('sidebarCollapse').click();!document.documentElement.classList.contains('sidebar-collapsed')`, 'sidebar toggle');
    // Keep this last: successful mark-all reloads the page.
    await check(`document.querySelector('form').dispatchEvent(new Event('submit', {cancelable:true}));__requests.some(r => r.options.headers['X-CSRF-TOKEN'] === 'form-csrf')`, 'notification history form csrf');
    console.log(`PASS: ${viewCount} Blade views free of executable inline JS; ${count} production-bundle browser checks under script-src self (mocked requests, no Laravel/database).`);
} finally {
    socket?.close();
    browser.kill();
    server.closeAllConnections();
    await new Promise(resolve => server.close(resolve));
}
