'use strict';
const path = require('path');
const fs = require('fs');

// Where the bundled PHP and Laravel app live: next to the exe when installed, in resources/ when developing.
function layout(app, isPackaged, resourcesPath) {
  const res = isPackaged ? resourcesPath : path.join(__dirname, '..', 'resources');
  const data = app.getPath('userData');
  const dirs = { data, storage: path.join(data, 'storage'), cache: path.join(data, 'bootstrap-cache'), db: path.join(data, 'pos.sqlite'), backups: path.join(data, 'backups'), config: path.join(data, 'desktop.json'), pki: path.join(data, 'pki') };
  for (const d of [dirs.storage, dirs.cache, dirs.backups, dirs.pki, path.join(dirs.storage, 'app'), path.join(dirs.storage, 'framework', 'cache', 'data'), path.join(dirs.storage, 'framework', 'sessions'), path.join(dirs.storage, 'framework', 'views'), path.join(dirs.storage, 'logs')]) fs.mkdirSync(d, { recursive: true });
  if (!fs.existsSync(dirs.db)) fs.closeSync(fs.openSync(dirs.db, 'a'));
  const exe = process.platform === 'win32' ? 'php.exe' : 'php';
  const devApp = path.join(__dirname, '..', '..');                         // the Laravel project that contains electron/
  const appDir = fs.existsSync(path.join(res, 'app', 'artisan')) ? path.join(res, 'app') : devApp;
  return { ...dirs, php: path.join(res, 'php', exe), phpIni: path.join(res, 'php', 'php.ini'), app: appDir };
}

module.exports = { layout };
