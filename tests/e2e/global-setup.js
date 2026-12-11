// Starts the isolated test site (tests/e2e/start-test-site.php) before the browser tests and stops
// it afterwards. The site's address and test accounts reach the tests through E2E_SITE.
const { spawn } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

function phpBinary() {
  if (process.env.PHP_BINARY) return process.env.PHP_BINARY;
  const xampp = 'C:\\xampp\\php\\php.exe';
  return process.platform === 'win32' && fs.existsSync(xampp) ? xampp : 'php';
}

module.exports = async function globalSetup() {
  const root = path.resolve(__dirname, '..', '..');
  const site = spawn(phpBinary(), [path.join(__dirname, 'start-test-site.php')], { cwd: root, stdio: ['pipe', 'pipe', 'pipe'] });
  let errors = '';
  site.stderr.on('data', (chunk) => { errors += chunk; });

  const info = await new Promise((resolve, reject) => {
    let output = '';
    const timer = setTimeout(() => reject(new Error(`The test site did not start in 60 s.\n${errors}`)), 60000);
    site.stdout.on('data', (chunk) => {
      output += chunk;
      const line = output.split('\n').find((text) => text.trim().startsWith('{'));
      if (line) { clearTimeout(timer); resolve(JSON.parse(line)); }
    });
    site.on('exit', (code) => {
      clearTimeout(timer);
      reject(new Error(`The test site stopped (exit code ${code}). Is the test database reachable? See README, Tests and checks.\n${errors}`));
    });
  });

  process.env.E2E_SITE = JSON.stringify(info);
  return async () => {
    site.stdin.end();
    await new Promise((resolve) => { site.once('exit', resolve); setTimeout(resolve, 10000); });
  };
};
