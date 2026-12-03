'use strict';
// The HTTPS front door for phones and other tills. PHP only listens on 127.0.0.1; this gateway listens on the
// network, sends each request on to PHP, and tells PHP who the real caller was (X-Hub-Client-Ip). Anything a
// caller sends in that header is thrown away first, so a phone cannot pretend to be the till itself.
const http = require('http');
const https = require('https');

function stripHop(headers) {
  const h = { ...headers };
  for (const k of ['x-hub-client-ip', 'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto', 'connection', 'keep-alive', 'proxy-authorization', 'te', 'trailer', 'upgrade']) delete h[k];
  return h;
}

function clean(addr) { return String(addr || '').replace(/^::ffff:/, ''); }

function start({ phpPort, tls, httpsPort = 8443, caPem, httpPort = 8080, host = '0.0.0.0' }) {
  const forward = (scheme) => (req, res) => {
    const headers = stripHop(req.headers);
    headers['x-hub-client-ip'] = clean(req.socket.remoteAddress);
    headers['x-forwarded-proto'] = scheme;
    const up = http.request({ host: '127.0.0.1', port: phpPort, method: req.method, path: req.url, headers }, (r) => {
      res.writeHead(r.statusCode, r.headers);
      r.pipe(res);
    });
    up.on('error', () => { if (!res.headersSent) res.writeHead(502, { 'content-type': 'application/json' }); res.end(JSON.stringify({ ok: false, error: 'The main till is not answering.', code: 'HUB_DOWN' })); });
    req.pipe(up);
  };

  const secure = https.createServer({ key: tls.key, cert: tls.cert }, forward('https'));

  // Plain http carries only the certificate download (a phone needs it before it can trust https) and a redirect.
  const plain = http.createServer((req, res) => {
    const path = (req.url || '/').split('?')[0];
    if (path === '/ca.crt' || path === '/ca.cer') {
      res.writeHead(200, { 'content-type': 'application/x-x509-ca-cert', 'content-disposition': 'attachment; filename="mentor-pos-ca.crt"' });
      return res.end(caPem);
    }
    const h = (req.headers.host || '').replace(/:\d+$/, '');
    res.writeHead(302, { location: `https://${h}:${httpsPort}${req.url || '/'}` });
    res.end();
  });

  return new Promise((resolve, reject) => {
    secure.once('error', reject); plain.once('error', reject);
    secure.listen(httpsPort, host, () => plain.listen(httpPort, host, () => resolve({
      httpsPort, httpPort,
      close: () => Promise.all([new Promise((r) => secure.close(r)), new Promise((r) => plain.close(r))]),
    })));
  });
}

module.exports = { start };
