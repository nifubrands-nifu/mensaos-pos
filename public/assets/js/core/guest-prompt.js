// MensaOS POS — "How many guests?" asked the moment a free table is picked.
//   GuestPrompt.ask({ label: '12', seats: 4, tables: ['12','13'] }) -> Promise<number|null>   (null = cancelled)
// Big touch targets: a row of quick numbers, a stepper for anything higher, and one clear button to open the table.
// The guests then appear as Guest 1, Guest 2 … tabs on the order screen, and every item goes under the selected guest.
(function () {
  if (window.GuestPrompt) return;
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  const CSS = `
  .gp-overlay{position:fixed;inset:0;z-index:10001;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(7,13,34,.66);backdrop-filter:blur(4px);animation:gp-fade .16s ease-out}
  .gp-card{width:min(520px,100%);background:var(--cream-050,#F3F9FC);border-radius:24px;box-shadow:0 30px 80px rgba(7,13,34,.5);overflow:hidden;animation:gp-pop .2s cubic-bezier(.2,.9,.3,1.2);font-family:var(--font-body,Inter,system-ui,sans-serif);color:var(--ink-900,#0B1633)}
  .gp-hero{position:relative;padding:26px 28px 22px;color:#fff;background:linear-gradient(135deg,var(--navy-900,#072D59) 0%,#0d4a8f 100%)}
  .gp-hero::after{content:"";position:absolute;right:-40px;top:-40px;width:170px;height:170px;border-radius:50%;background:rgba(255,255,255,.08)}
  .gp-eyebrow{font-size:12px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;opacity:.75}
  .gp-title{margin:6px 0 2px;font-family:var(--font-display,Georgia,serif);font-size:30px;font-weight:700;line-height:1.1}
  .gp-sub{margin:0;font-size:14px;opacity:.8}
  .gp-body{padding:22px 24px 8px;display:grid;gap:18px}
  .gp-q{margin:0;text-align:center;font-size:17px;font-weight:600;color:var(--ink-700,#2B3957)}
  .gp-stepper{display:flex;align-items:center;justify-content:center;gap:22px}
  .gp-step{width:64px;height:64px;border-radius:50%;border:2px solid var(--navy-900,#072D59);background:#fff;color:var(--navy-900,#072D59);font-size:34px;font-weight:600;line-height:1;cursor:pointer;touch-action:manipulation;transition:transform .08s,background .12s}
  .gp-step:active{transform:scale(.92);background:var(--sage-500,#DBF2FC)}
  .gp-num{min-width:110px;text-align:center;font-family:var(--font-mono,monospace);font-size:84px;font-weight:700;line-height:1;color:var(--navy-950,#070D22)}
  .gp-people{display:flex;justify-content:center;gap:5px;flex-wrap:wrap;min-height:30px;color:var(--navy-900,#072D59)}
  .gp-people svg{width:26px;height:26px;animation:gp-in .18s ease-out both}
  .gp-quick{display:grid;grid-template-columns:repeat(6,1fr);gap:8px}
  .gp-quick button{height:50px;border-radius:12px;border:1.5px solid var(--ink-200,#C9D3E3);background:#fff;font-size:19px;font-weight:700;color:var(--navy-900,#072D59);cursor:pointer;touch-action:manipulation;transition:all .12s}
  .gp-quick button.on{background:var(--navy-900,#072D59);border-color:var(--navy-900,#072D59);color:#fff;box-shadow:0 6px 16px rgba(7,45,89,.3)}
  .gp-foot{display:grid;grid-template-columns:1fr 2fr;gap:10px;padding:14px 24px 24px}
  .gp-foot button{height:58px;border-radius:14px;font-size:17px;font-weight:700;cursor:pointer;touch-action:manipulation;border:0}
  .gp-cancel{background:transparent;color:var(--ink-600,#4A5873);border:1.5px solid var(--ink-200,#C9D3E3)!important}
  .gp-go{background:var(--gold-500,#FD6E88);color:var(--navy-950,#070D22);box-shadow:0 8px 20px rgba(253,110,136,.35)}
  .gp-go:active{transform:scale(.98)}
  .gp-hint{margin:0;text-align:center;font-size:13px;color:var(--ink-500,#66738C)}
  @keyframes gp-fade{from{opacity:0}to{opacity:1}}
  @keyframes gp-pop{from{opacity:0;transform:translateY(18px) scale(.94)}to{opacity:1;transform:none}}
  @keyframes gp-in{from{opacity:0;transform:scale(.4)}to{opacity:1;transform:none}}
  @media (max-width:480px){.gp-num{font-size:68px}.gp-quick{grid-template-columns:repeat(4,1fr)}}
  `;
  let styled = false;
  const PERSON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>';

  function ask(o) {
    o = o || {};
    if (!styled) { const s = document.createElement('style'); s.textContent = CSS; document.head.appendChild(s); styled = true; }
    const max = o.max || 50;
    let n = Math.max(1, Math.min(max, o.value || (o.seats ? Math.min(o.seats, 2) : 2)));
    const names = o.tables && o.tables.length > 1 ? 'Tables ' + o.tables.join(' + ') : 'Table ' + (o.label || '');
    return new Promise(resolve => {
      const ov = document.createElement('div');
      ov.className = 'gp-overlay';
      ov.innerHTML = `<div class="gp-card" role="dialog" aria-modal="true" aria-label="Number of guests">
        <div class="gp-hero"><div class="gp-eyebrow">Opening</div><h2 class="gp-title">${esc(names)}</h2>
          <p class="gp-sub">${o.seats ? 'Seats ' + esc(o.seats) + ' · ' : ''}each guest gets their own tab on the order</p></div>
        <div class="gp-body">
          <p class="gp-q">How many guests are sitting down?</p>
          <div class="gp-stepper"><button type="button" class="gp-step" data-d="-1" aria-label="One fewer">−</button><div class="gp-num" id="gpNum">${n}</div><button type="button" class="gp-step" data-d="1" aria-label="One more">+</button></div>
          <div class="gp-people" id="gpPeople"></div>
          <div class="gp-quick" id="gpQuick">${[1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12].map(k => `<button type="button" data-n="${k}">${k}</button>`).join('')}</div>
          <p class="gp-hint">You can add more guests later with the + Guest button.</p>
        </div>
        <div class="gp-foot"><button type="button" class="gp-cancel">Cancel</button><button type="button" class="gp-go" id="gpGo"></button></div></div>`;
      document.body.appendChild(ov);
      const $ = s => ov.querySelector(s);
      const paint = () => {
        $('#gpNum').textContent = n;
        $('#gpPeople').innerHTML = Array.from({ length: Math.min(n, 14) }, () => PERSON).join('') + (n > 14 ? `<b>+${n - 14}</b>` : '');
        $('#gpGo').textContent = `Open with ${n} guest${n === 1 ? '' : 's'}`;
        ov.querySelectorAll('#gpQuick button').forEach(b => b.classList.toggle('on', Number(b.dataset.n) === n));
      };
      const done = v => { document.removeEventListener('keydown', onKey, true); ov.remove(); resolve(v); };
      const onKey = e => {
        if (e.key === 'Escape') { e.preventDefault(); done(null); }
        else if (e.key === 'Enter') { e.preventDefault(); done(n); }
        else if (e.key === 'ArrowUp' || e.key === '+') { n = Math.min(max, n + 1); paint(); }
        else if (e.key === 'ArrowDown' || e.key === '-') { n = Math.max(1, n - 1); paint(); }
        else if (/^[0-9]$/.test(e.key)) { const v = Number(e.key); if (v >= 1) { n = v; paint(); } }
      };
      document.addEventListener('keydown', onKey, true);
      ov.addEventListener('click', e => {
        if (e.target === ov) return done(null);
        const st = e.target.closest('.gp-step'); if (st) { n = Math.max(1, Math.min(max, n + Number(st.dataset.d))); paint(); return; }
        const q = e.target.closest('[data-n]'); if (q) { n = Number(q.dataset.n); paint(); return; }
        if (e.target.closest('.gp-cancel')) return done(null);
        if (e.target.closest('#gpGo')) return done(n);
      });
      paint();
      $('#gpGo').focus();
    });
  }
  window.GuestPrompt = { ask };
})();
