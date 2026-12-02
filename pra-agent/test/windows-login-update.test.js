'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const { retireLegacyElectronLogin } = require('../src/windows-login-item');
const { buildUpdateHandoffScript } = require('../src/update-handoff');
const pkg = require('../package.json');

test('Windows executable edits branded resources without requiring a signing certificate', () => {
  assert.equal(pkg.build.productName, 'TaxNest PRA Agent');
  assert.equal(pkg.build.win.signAndEditExecutable, true);
  assert.equal(pkg.build.win.signExecutable, false);
  assert.equal(pkg.build.nsis.shortcutName, 'TaxNest PRA Agent');
  assert.equal(require('../package-lock.json').version, pkg.version);
  assert.equal(pkg.build.win.icon, 'assets/icon.ico');
  const icon = fs.readFileSync(path.join(__dirname, '..', pkg.build.win.icon));
  assert.equal(icon.readUInt16LE(2), 1); // Windows ICO container
  const sizes = Array.from({ length: icon.readUInt16LE(4) }, (_, i) => icon[6 + i * 16] || 256);
  assert.ok(sizes.includes(32) && sizes.includes(256), 'Start Menu and taskbar icon sizes');
  assert.notDeepEqual(icon, fs.readFileSync(path.join(__dirname, '../assets/nestpos.ico')));
});

test('only retire an Electron startup entry bound to the same exact executable', async () => {
  const exePath = 'C:\\Users\\QA\\AppData\\Local\\TaxNest PRA Agent\\TaxNest PRA Agent.exe';
  const calls = [];
  const exec = async (_program, args) => {
    calls.push(args);
    return { stdout: `\r\n    Electron    REG_SZ    "${exePath}" --autostart\r\n` };
  };
  assert.equal(await retireLegacyElectronLogin({ platform: 'win32', exePath, exec }), true);
  assert.deepEqual(calls.map((x) => x[0]), ['query', 'delete']);
  assert.deepEqual(calls[1].slice(-3), ['/v', 'Electron', '/f']);

  for (const command of [
    '"C:\\Other\\Electron.exe" --autostart',
    '"C:\\Users\\QA\\AppData\\Local\\TaxNest PRA Agent\\TaxNest PRA Agent.exe.old"',
    '"C:\\Users\\QA\\AppData\\Local\\TaxNest PRA Agent\\TaxNest PRA Agent.exe"junk',
  ]) {
    const attempted = [];
    const other = async (_program, args) => {
      attempted.push(args);
      return { stdout: `Electron REG_SZ ${command}\r\n` };
    };
    assert.equal(await retireLegacyElectronLogin({ platform: 'win32', exePath, exec: other }), false);
    assert.equal(attempted.length, 1);
  }
  assert.equal(await retireLegacyElectronLogin({ platform: 'linux', exePath, exec }), false);
});

test('updater waits for graceful quit and retains rollback and relaunch', () => {
  const script = buildUpdateHandoffScript({
    exePath: 'C:\\Agent\\TaxNest PRA Agent.exe',
    srcDir: 'C:\\Temp\\new',
    destDir: 'C:\\Agent',
    backupDir: 'C:\\Temp\\backup',
    logPath: 'C:\\Temp\\apply-update.log',
    resultPath: 'C:\\Temp\\apply-update.result',
    sourcePid: 4412,
  });
  assert.doesNotMatch(script, /taskkill|uninstall/i);
  assert.match(script, /robocopy "C:\\Temp\\backup" "C:\\Agent"/);
  assert.match(script, /start "" "C:\\Agent\\TaxNest PRA Agent.exe"/);
  assert.match(script, /apply-update\.log" 2>&1/);
  assert.match(script, /Get-Process -Id 4412.*WaitForExit\(15000\)/);
  assert.ok(script.indexOf('goto agent_busy') < script.indexOf('robocopy'));
  assert.match(script, /GEQ 2 goto restore/);
  assert.match(script, /Applying update files/);
  assert.match(script, /failed_agent_busy/);
  assert.doesNotMatch(script, /Start-Sleep -Seconds 2\b/);
  assert.doesNotMatch(script, /timeout \/t/);
  assert.match(script, /fc \/b "C:\\Temp\\new\\resources\\app\.asar" "C:\\Agent\\resources\\app\.asar"/);
  assert.match(script, /failed_copy_or_verify/);
  assert.match(script, /failed_backup/);
  assert.match(script, /installed>"C:\\Temp\\apply-update\.result"/);
  assert.throws(() => buildUpdateHandoffScript({ exePath: '"bad"' }), /path/);
  assert.throws(() => buildUpdateHandoffScript({ exePath: 'C:\\Agent\\Agent.exe', sourcePid: '1 & erase C:' }), /PID/);
});

test('check install and resources write access without changing installed files', () => {
  const { canWriteUpdateDestination } = require('../src/update-install-access');
  const folder = fs.mkdtempSync(path.join(require('node:os').tmpdir(), 'taxnest-install-acl-'));
  try {
    const resources = path.join(folder, 'resources');
    fs.mkdirSync(resources);
    const archive = path.join(resources, 'app.asar');
    fs.writeFileSync(archive, 'existing installation');
    assert.equal(canWriteUpdateDestination(folder), true);
    assert.deepEqual(fs.readdirSync(resources), ['app.asar']);

    for (const deniedFolder of [folder, resources]) {
      const restricted = {
        mkdtempSync(prefix) {
          if (path.dirname(prefix) === deniedFolder) {
            throw Object.assign(new Error('Access is denied'), { code: 'EACCES' });
          }
          return fs.mkdtempSync(prefix);
        },
        rmdirSync: fs.rmdirSync,
      };
      assert.equal(canWriteUpdateDestination(folder, restricted), false);
      assert.deepEqual(fs.readdirSync(folder), ['resources']);
      assert.equal(fs.readFileSync(archive, 'utf8'), 'existing installation');
    }
  } finally {
    fs.rmSync(folder, { recursive: true, force: true });
  }
});
