// Real Agent settings HTML on loopback; only the Electron IPC bridge is synthetic.
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { assertLocalOnlyBaseUrl, launchLocalBrowser, saveEvidenceScreenshot } from './lib/local-browser.mjs';
const require = createRequire(import.meta.url);
const { createBuildInfo, parseBuildInfo } = require('../pra-agent/src/build-info');
const version = require('../pra-agent/package.json').version;
const identity = parseBuildInfo(createBuildInfo(version, new Date('2026-10-17T14:05:06.000Z')), version);
const html = readFileSync(new URL('../pra-agent/index.html', import.meta.url), 'utf8');
const displayScript = readFileSync(new URL('../pra-agent/src/build-info-view.js', import.meta.url), 'utf8');
const imsScript = readFileSync(new URL('../pra-agent/src/ims-visibility.js', import.meta.url), 'utf8');
const launchScript = readFileSync(new URL('../pra-agent/src/pos-launch-ui.js', import.meta.url), 'utf8');
const paperScript = readFileSync(new URL('../pra-agent/src/printer-paper-ui.js', import.meta.url), 'utf8');
const printHistoryScript = readFileSync(new URL('../pra-agent/src/windows-print-history-ui.js', import.meta.url), 'utf8');
const server = createServer((request, response) => {
  const mode = new URL(request.url, 'http://127.0.0.1').searchParams.get('mode') || 'valid';
  if (request.url.split('?')[0] === '/src/build-info-view.js') {
    response.writeHead(200, { 'Content-Type': 'text/javascript' }); response.end(displayScript); return;
  }
  if (request.url.split('?')[0] === '/src/ims-visibility.js') {
    response.writeHead(200, { 'Content-Type': 'text/javascript' }); response.end(imsScript); return;
  }
  if (request.url.split('?')[0] === '/src/pos-launch-ui.js') {
    response.writeHead(200, { 'Content-Type': 'text/javascript' }); response.end(launchScript); return;
  }
  if (request.url.split('?')[0] === '/src/printer-paper-ui.js') {
    response.writeHead(200, { 'Content-Type': 'text/javascript' }); response.end(paperScript); return;
  }
  if (request.url.split('?')[0] === '/src/windows-print-history-ui.js') {
    response.writeHead(200, { 'Content-Type': 'text/javascript' }); response.end(printHistoryScript); return;
  }
  if (request.url === '/favicon.ico') { response.writeHead(204); response.end(); return; }
  const info = mode === 'missing' ? { version, builtAt: null } : identity;
  const bridge = `<script>
    window.__unexpectedAgentCalls=[];
    window.__connectOptionsReads=0;
    window.__emitStatus=null;
    window.__imsInstalls=0;
    window.__imsRunning=false;
    window.__fixturePosLaunches=0;window.__fixtureBrowserLaunches=0;
    window.__installationFolderOpens=0;window.__installedAppsOpens=0;
    window.agentAPI=new Proxy({
      getVersion:async()=>{if(${JSON.stringify(mode)}==='ipc-error')throw new Error('Synthetic identity IPC unavailable');return ${JSON.stringify(info)};},
      getConfig:async()=>({serverUrl:location.origin+'/api/agent',companyId:'Fictional company',apiKey:''}),
      connectLabOptions:async()=>{window.__connectOptionsReads++;return ${JSON.stringify(mode)}==='private-staging'
        ? {id:'00000000-0000-4000-8000-000000000001',pc:'QA counter',setupOrigin:'https://review.lab.internal',canPrint:false}
        : {id:null,pc:null,canPrint:false};},
      ...(${JSON.stringify(mode)}==='private-staging'?{connectLabHeartbeat:async(value)=>{
        window.__qaHeartbeatCalls=(window.__qaHeartbeatCalls||0)+1;
        return value==='synthetic-setup-input';
      }}:{}),
      getPrinters:async()=>({printers:[]}),getStatus:async()=>({running:false,connected:false}),
      getWindowsPrintHistory:async()=>({
        health:'online',
        printers:[{name:'Synthetic kitchen printer',driver:'Test driver'}],
        jobs:[
          {jobId:701,orderId:801,kind:'kot',printer:'Synthetic kitchen printer',state:'paper_out',startedAt:0},
          {jobId:702,transactionId:802,kind:'bill',printer:'Synthetic counter printer',state:'completed',startedAt:0},
          {jobId:703,transactionId:803,kind:'bill',printer:'Synthetic counter printer',state:'cancelled',startedAt:0},
        ],
      }),
      onStatusUpdate:fn=>{window.__emitStatus=fn;},
      checkImsService:async()=>({running:window.__imsRunning,pra_reachable:window.__imsRunning,services:window.__imsRunning?[{protocol:'soap',url:'http://127.0.0.1:8524/TcpService/IMSHttp'}]:[]}),
      openInstallationFolder:async()=>{window.__installationFolderOpens++;return {ok:true};},
      openInstalledApps:async()=>{window.__installedAppsOpens++;return {ok:true};},
      installFbrIms:async()=>{window.__imsInstalls++;return {ok:true};},
      getAutoUpdate:async()=>true,
      checkUpdate:async()=>({available:false}),
      imsMode:()=>null,
      openPosWindow:async()=>{window.__fixturePosLaunches++;return {ok:false};},
      openPosInBrowser:async()=>{window.__fixtureBrowserLaunches++;return {ok:true};},
      getPosSettings:async()=>({}),getLanSettings:async()=>({enabled:false}),getLanStatus:async()=>({enabled:false}),
    },{get:(target,key)=>key in target?target[key]:String(key).startsWith('on')?()=>{}:async()=>{window.__unexpectedAgentCalls.push(String(key));return {};}});
  </script>`;
  response.writeHead(200, { 'Content-Type': 'text/html' });
  response.end(html.replace('<script src="src/build-info-view.js">', bridge + '<script src="src/build-info-view.js">'));
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = assertLocalOnlyBaseUrl('http://127.0.0.1:' + server.address().port);
let browser;
try {
  ({ browser } = await launchLocalBrowser());
  const width = process.argv.includes('--mobile') ? 390 : 720;
  const context = await browser.newContext({ viewport: { width, height: 720 }, timezoneId: 'Asia/Karachi' });
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.route('**/*', route => route.request().url().startsWith(origin + '/') ? route.continue() : route.abort());
  for (const mode of ['valid', 'missing', 'ipc-error']) {
    await page.goto(origin + '/?mode=' + mode, { waitUntil: 'load' });
    await page.waitForFunction(() => !document.getElementById('agentVersion').textContent.includes('Loading'));
    assert.equal(await page.locator('#agentVersion').textContent(), mode === 'ipc-error' ? 'Unavailable' : 'v' + version);
    const date = page.locator('#buildVer');
    assert(await date.isVisible());
    if (mode === 'valid') {
      assert.equal(await date.getAttribute('datetime'), identity.builtAt);
      assert.match(await date.textContent(), /2026/);
      assert.match(await date.getAttribute('title'), /UTC/);
      assert(await date.evaluate(el => parseFloat(getComputedStyle(el).fontSize) >= 13));
      const box = await date.boundingBox(); assert(box.x >= 0 && box.x + box.width <= width);
      await saveEvidenceScreenshot(page, 'agent-version-build-date');
    } else {
      assert.equal(await date.textContent(), 'Not available');
      assert.equal(await date.getAttribute('datetime'), null);
    }
    assert.equal(await page.locator('#serverUrl').inputValue(), origin + '/api/agent');
    await page.locator('#openPosBtn').click();
    await page.waitForFunction(()=>document.getElementById('posLaunchStatus').textContent.includes('POS nahi khul saki'));
    assert.equal(await page.evaluate(()=>window.__fixturePosLaunches),1);
    assert.equal(await page.evaluate(()=>window.__fixtureBrowserLaunches),0,'failure must not automatically launch a browser');
    await page.locator('#openPosBrowserBtn').click();
    await page.waitForFunction(()=>document.getElementById('posLaunchStatus').textContent.includes('Browser mein POS kholne ki darkhwast'));
    assert.equal(await page.evaluate(()=>window.__fixtureBrowserLaunches),1);
    await saveEvidenceScreenshot(page,'agent-pos-launch-recovery-'+mode);
    assert.deepEqual(await page.evaluate(() => window.__unexpectedAgentCalls), []);
    if (mode === 'valid') {
      const history = page.locator('#printHistoryList');
      await page.locator('#printHistory > summary').click();
      await page.waitForFunction(() => document.getElementById('printHistoryList').textContent.includes('Paper out'));
      assert.match(await history.textContent(), /job #701/);
      await page.locator('#printCompleted').click();
      assert.match(await history.textContent(), /job #702.*Completed by Windows/s);
      await page.locator('#printCancelled').click();
      assert.match(await history.textContent(), /job #703.*Cancelled in Windows/s);
      await page.locator('#printHistorySearch').fill('802');
      assert.match(await history.textContent(), /No cancelled jobs match/);
      await page.locator('#printHistory > summary').click();
      for (const connectionMode of ['cloud', 'fiscal_device', null]) {
        await page.evaluate(connectionMode => window.__emitStatus({running:true,connected:true,
          serverInfo:{product_type:'fbrpos',fbr_connection_mode:connectionMode}}), connectionMode);
        await page.waitForFunction(() => document.getElementById('imsInstallBtn').style.display === 'inline-block');
        assert(await page.locator('#imsCard').isVisible());
        assert(await page.locator('#imsInstallBtn').isVisible());
        if (connectionMode !== 'fiscal_device') assert.match(await page.locator('#imsRoutingNote').textContent(), /remains unchanged/);
        assert.equal(await page.evaluate(() => window.__imsInstalls), 0, 'discovery never installs automatically');
      }
      await page.locator('#imsInstallBtn').click();
      await page.waitForFunction(() => document.getElementById('imsProgress').textContent.includes('installer launched'));
      assert.equal(await page.evaluate(() => window.__imsInstalls), 1, 'explicit click reaches only the fictional installer');
      await page.evaluate(() => { window.__imsRunning=true; });
      await page.locator('#imsCheckBtn').click();
      await page.waitForFunction(() => document.getElementById('imsBadge').textContent.includes('Compatible SOAP IMS detected'));
      assert.equal(await page.locator('#imsInstallBtn').isVisible(), false);
      assert.match(await page.locator('#imsOkNote').textContent(), /127\.0\.0\.1:8524\/TcpService\/IMSHttp/);
      assert.match(await page.locator('#imsOkNote').textContent(), /environment need verification/);
      await page.evaluate(() => window.__emitStatus({running:true,connected:true,deviceUid:'fixture-counter',localIms:[{url:'http://127.0.0.1:8524/TcpService/IMSHttp'}],serverInfo:{product_type:'pos',pra_connection_mode:'fiscal_device',fbr_alongside_pra:true}}));
      await page.waitForFunction(() => document.getElementById('imsHeading').textContent==='PRA + optional FBR IMS setup' && document.getElementById('imsOkNote').textContent.includes('PRA local address: responding'));
      assert.match(await page.locator('#imsDeviceInfo').textContent(), /fixture-counter/);
      await page.locator('#installationFolderBtn').click();
      await page.locator('#installedAppsBtn').click();
      assert.equal(await page.evaluate(()=>window.__installationFolderOpens),1);
      assert.equal(await page.evaluate(()=>window.__installedAppsOpens),1);
      await saveEvidenceScreenshot(page,'agent-pra-fbr-ims-identified');
      await page.evaluate(()=>{window.__imsRunning=false;});
      await page.locator('#imsCheckBtn').click();
      await page.waitForFunction(()=>document.getElementById('imsInstallBtn').style.display==='inline-block');
      await page.locator('#imsInstallBtn').click();
      await page.waitForFunction(()=>window.__imsInstalls===2);

      await page.evaluate(() => { window.__imsRunning=false; window.__emitStatus({running:true,connected:true,serverInfo:{product_type:'pos',pra_connection_mode:'fiscal_device'}}); });
      await page.waitForFunction(() => document.getElementById('imsInstallBtn').style.display === 'inline-block');
      assert(await page.locator('#imsCard').isVisible());
      assert.match(await page.locator('#imsHeading').textContent(), /PRA/);
      assert.equal(await page.locator('#imsInstallBtn').isVisible(), true);
      assert.equal(await page.evaluate(() => window.__imsInstalls), 2, 'PRA preparation does not install or enable automatically');
      await page.evaluate(() => window.__emitStatus({running:true,connected:true,deviceUid:'fixture-pra-cloud',serverInfo:{product_type:'pos',pra_connection_mode:'cloud',fbr_alongside_pra:false}}));
      await page.waitForFunction(() => document.getElementById('imsHeading').textContent==='FBR IMS setup / connection check');
      assert.equal(await page.locator('#imsCard').isVisible(), true);
      assert.match(await page.locator('#imsRoutingNote').textContent(), /even while FBR reporting is disabled/);
      assert.match(await page.locator('#imsDeviceInfo').textContent(), /fixture-pra-cloud/);
      await page.locator('#imsInstallBtn').click();
      await page.waitForFunction(()=>window.__imsInstalls===3);
      await page.evaluate(()=>{window.__imsRunning=true;});
      await page.locator('#imsCheckBtn').click();
      await page.waitForFunction(()=>document.getElementById('imsBadge').textContent.includes('Compatible SOAP IMS detected'));
      await saveEvidenceScreenshot(page, 'agent-pra-disabled-fbr-preparation');
      await page.evaluate(() => window.__emitStatus({running:true,connected:true,serverInfo:{product_type:'unknown'}}));
      assert.equal(await page.locator('#imsCard').isVisible(), false);
      await page.evaluate(() => window.__emitStatus({running:false,connected:false}));
      assert.equal(await page.locator('#imsCard').isVisible(), false);
      assert.deepEqual(await page.evaluate(() => window.__unexpectedAgentCalls), []);
      await saveEvidenceScreenshot(page, 'agent-ims-discovery');
    }
    // Options discovery is read-only and runs once even when status changes. The
    // deny-by-default IPC proxy still records any heartbeat, print or settings write.
    assert.equal(await page.evaluate(() => window.__connectOptionsReads), 1);
    assert.equal(await page.locator('#connectLabCard').isHidden(), true);
    assert.equal(await page.locator('#connectPrintCard').isHidden(), true);
    assert.deepEqual(errors, []);
  }
  await page.goto(origin + '/?mode=private-staging', { waitUntil: 'load' });
  await page.waitForFunction(() => !document.getElementById('connectLabCard').hidden);
  assert.match(await page.locator('#connectLabDevice').textContent(), /QA counter.*00000000-0000-4000-8000-000000000001.*https:\/\/review\.lab\.internal/);
  assert.equal(await page.locator('#connectPrintCard').isHidden(), true);
  assert.equal(await page.locator('#connectLabKey').getAttribute('type'), 'password');
  await page.locator('#connectLabKey').fill('synthetic-setup-input');
  await page.locator('#connectLabSend').click();
  await page.waitForFunction(() => document.getElementById('connectLabResult').textContent.includes('Fiscal reporting remains OFF'));
  assert.equal(await page.locator('#connectLabKey').inputValue(), '');
  assert.equal(await page.evaluate(() => window.__qaHeartbeatCalls), 1);
  assert.deepEqual(await page.evaluate(() => window.__unexpectedAgentCalls), []);
  assert.deepEqual(errors, []);
  console.log('PASS at ' + width + 'px: actual Agent version/build date and FBR cloud/fiscal/unknown-mode IMS; explicit fictional install, running service, PRA fiscal/cloud, unknown/disconnected; no settings writes or pageerrors');
} finally {
  if (browser) await browser.close();
  await new Promise(resolve => server.close(resolve));
}
