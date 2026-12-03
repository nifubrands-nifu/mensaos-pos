'use strict';
// Talks to the main till over https, trusting only the restaurant CA that was pinned at pairing, and sending the device token.
const https = require('https');
const fs = require('fs');

function make({ base, caPem, token, timeout = 20000 }) {
  const u = new URL(base);
  const opts = (method, p, extra = {}) => ({ host: u.hostname, port: u.port || 443, path: p, method, ca: caPem, timeout, headers: { accept: 'application/json', 'x-device-token': token, ...extra } });

  function request(method, p, { json } = {}) {
    return new Promise((resolve, reject) => {
      const body = json ? JSON.stringify(json) : null;
      const req = https.request(opts(method, p, body ? { 'content-type': 'application/json', 'content-length': Buffer.byteLength(body) } : {}), (res) => {
        let b = ''; res.setEncoding('utf8'); res.on('data', (c) => (b += c));
        res.on('end', () => { let j; try { j = JSON.parse(b); } catch (e) { /* not json */ } resolve({ status: res.statusCode, headers: res.headers, json: j }); });
      });
      req.on('timeout', () => req.destroy(new Error('The main till did not answer in time.')));
      req.on('error', reject); body && req.write(body); req.end();
    });
  }

  function download(p, toFile) {
    return new Promise((resolve, reject) => {
      const req = https.request(opts('GET', p), (res) => {
        if (res.statusCode !== 200) { res.resume(); return resolve({ status: res.statusCode, headers: res.headers }); }
        const out = fs.createWriteStream(toFile);
        res.pipe(out);
        out.on('finish', () => resolve({ status: 200, headers: res.headers }));
        out.on('error', reject); res.on('error', reject);
      });
      req.on('timeout', () => req.destroy(new Error('The main till did not answer in time.')));
      req.on('error', reject); req.end();
    });
  }
  return { request, download };
}

module.exports = { make };
