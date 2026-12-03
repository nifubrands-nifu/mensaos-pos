'use strict';
const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('desktop', {
  setRole: (role) => ipcRenderer.invoke('setup:role', role),
  activate: (v) => ipcRenderer.invoke('setup:activate', v),
  pairClient: (v) => ipcRenderer.invoke('client:pair', v),
});

// On a client till the pages talk to the main till; every request carries the device token (public/assets/js/csrf.js reads it from here).
ipcRenderer.invoke('client:token').then((t) => { if (t) { try { localStorage.setItem('posDeviceToken', t); } catch (e) { /* storage blocked */ } } }).catch(() => {});
