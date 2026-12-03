'use strict';
const fs = require('fs');
const crypto = require('crypto');

// desktop.json: what this machine is (primary or client), and secrets that never go to the cloud.
function load(file) {
  let c = {};
  try { c = JSON.parse(fs.readFileSync(file, 'utf8')); } catch (e) { /* first run */ }
  if (!c.appKey) { c.appKey = 'base64:' + crypto.randomBytes(32).toString('base64'); save(file, c); }
  return c;
}
function save(file, c) {
  const tmp = file + '.tmp';
  fs.writeFileSync(tmp, JSON.stringify(c, null, 2), { mode: 0o600 });
  fs.renameSync(tmp, file);
}
module.exports = { load, save };
