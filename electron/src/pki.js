'use strict';
// A small certificate authority for the restaurant. The primary till makes one CA once, then a server
// certificate for its current network addresses. Phones install the CA once; after that https://<till-ip>:8443 is trusted.
const forge = require('node-forge');

function newSerial() { return forge.util.bytesToHex(forge.random.getBytesSync(12)); }

function makeCa(commonName = 'MensaOS POS Restaurant CA', years = 10) {
  const keys = forge.pki.rsa.generateKeyPair(2048);
  const cert = forge.pki.createCertificate();
  cert.publicKey = keys.publicKey;
  cert.serialNumber = newSerial();
  cert.validity.notBefore = new Date(Date.now() - 86400000);
  cert.validity.notAfter = new Date(Date.now() + years * 365 * 86400000);
  const attrs = [{ name: 'commonName', value: commonName }, { name: 'organizationName', value: 'MensaOS POS' }];
  cert.setSubject(attrs); cert.setIssuer(attrs);
  cert.setExtensions([
    { name: 'basicConstraints', cA: true, critical: true },
    { name: 'keyUsage', keyCertSign: true, cRLSign: true, critical: true },
    { name: 'subjectKeyIdentifier' },
  ]);
  cert.sign(keys.privateKey, forge.md.sha256.create());
  return { cert: forge.pki.certificateToPem(cert), key: forge.pki.privateKeyToPem(keys.privateKey) };
}

// hosts: IPs and names the phones will type. Valid for 2 years (phones reject longer-lived leaf certificates).
function makeServerCert(ca, hosts, days = 700) {
  const caCert = forge.pki.certificateFromPem(ca.cert);
  const caKey = forge.pki.privateKeyFromPem(ca.key);
  const keys = forge.pki.rsa.generateKeyPair(2048);
  const cert = forge.pki.createCertificate();
  cert.publicKey = keys.publicKey;
  cert.serialNumber = newSerial();
  cert.validity.notBefore = new Date(Date.now() - 86400000);
  cert.validity.notAfter = new Date(Date.now() + days * 86400000);
  cert.setSubject([{ name: 'commonName', value: hosts[0] || 'mentor-pos.local' }]);
  cert.setIssuer(caCert.subject.attributes);
  const altNames = hosts.map((h) => (/^\d+\.\d+\.\d+\.\d+$/.test(h) ? { type: 7, ip: h } : { type: 2, value: h }));
  cert.setExtensions([
    { name: 'basicConstraints', cA: false },
    { name: 'keyUsage', digitalSignature: true, keyEncipherment: true, critical: true },
    { name: 'extKeyUsage', serverAuth: true },
    { name: 'subjectAltName', altNames },
  ]);
  cert.sign(caKey, forge.md.sha256.create());
  return { cert: forge.pki.certificateToPem(cert), key: forge.pki.privateKeyToPem(keys.privateKey) };
}

function sameHosts(certPem, hosts) {
  try {
    const c = forge.pki.certificateFromPem(certPem);
    if (c.validity.notAfter.getTime() < Date.now() + 30 * 86400000) return false;
    const san = c.getExtension('subjectAltName');
    const have = (san ? san.altNames : []).map((a) => a.ip || a.value).sort().join(',');
    return have === [...hosts].sort().join(',');
  } catch (e) { return false; }
}

module.exports = { makeCa, makeServerCert, sameHosts };
