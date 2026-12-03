'use strict';
// Copies the Laravel project (without dev files) into resources/app so electron-builder can package it.
// PHP itself: put an official Windows PHP 8.3 "Non Thread Safe" x64 build in resources/php/ (php.exe) and a php.ini with
//   extension=pdo_sqlite, sqlite3, mbstring, openssl, curl, fileinfo, gd, intl(optional), zip(optional)
// then run `composer install --no-dev --optimize-autoloader` in the Laravel project before this script.
const fs = require('fs');
const path = require('path');
const src = path.join(__dirname, '..', '..');
const dst = path.join(__dirname, '..', 'resources', 'app');
const skip = new Set(['electron', 'node_modules', 'tests', '.git', '.env', 'database.sqlite', 'storage', 'bootstrap/cache']);
fs.rmSync(dst, { recursive: true, force: true });
function copy(from, to, rel = '') {
  for (const e of fs.readdirSync(from, { withFileTypes: true })) {
    const r = rel ? rel + '/' + e.name : e.name;
    if (skip.has(r) || skip.has(e.name) && !rel || e.name === '.env' || e.name.endsWith('.sqlite')) continue;
    const a = path.join(from, e.name), b = path.join(to, e.name);
    if (e.isDirectory()) { fs.mkdirSync(b, { recursive: true }); copy(a, b, r); } else fs.copyFileSync(a, b);
  }
}
fs.mkdirSync(dst, { recursive: true });
copy(src, dst);
fs.mkdirSync(path.join(dst, 'bootstrap', 'cache'), { recursive: true });
if (!fs.existsSync(path.join(dst, 'vendor', 'autoload.php'))) { console.error('Run `composer install --no-dev` in the Laravel project first.'); process.exit(1); }
console.log('Laravel app copied to', dst);
