// MensaOS POS — "Open shift" dialog, shared by the cash register and the order screen.
// Asks for the opening amount (cash already in the drawer, if any) and a comment saying what it is.
// window.ShiftOpen.ensure()  -> Promise<true|false>: true when the cashier has an open shift (offers to open one if not)
// window.ShiftOpen.open()    -> Promise<shift|null>: runs the dialog and opens the shift
(function () {
  const PRESETS = ['Float', 'Change fund', 'Carried over from previous shift'];
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);

  async function post(body) {
    try {
      const res = await fetch('api/till/open', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'Idempotency-Key': key() }, body: JSON.stringify(body) });
      if (res.status === 401) { window.location.href = '/'; return { ok: false }; }
      return Object.assign(await res.json().catch(() => ({})), { http: res.status });
    } catch (e) { return { ok: false, error: 'The connection was lost. Check before trying again.' }; }
  }

  async function open() {
    const amount = await PosModal.number({ title: 'Open shift', message: 'Opening amount: the cash already in your drawer to start with. Leave at 0 if there is none.', label: 'Opening amount', value: '0' });
    if (amount == null) return null;
    let comment = '';
    if (Number(amount) > 0) {
      comment = await PosModal.text({ title: 'What is the opening amount?', message: 'Say whether it is a float, a change fund or something else.', label: 'Comment', presets: PRESETS, maxLength: 250 });
      if (comment == null) return null;
    } else {
      const c = await PosModal.text({ title: 'Comment (optional)', label: 'Comment', maxLength: 250, okLabel: 'Open shift' });
      if (c == null) return null;
      comment = c;
    }
    const body = { opening_amount: Number(amount), comment };
    let r = await post(body);
    if (r.authorization_required) {
      const pin = await PosModal.pin({ message: r.error || 'Someone with permission must confirm opening the till. Enter their PIN.' });
      if (!pin) return null;
      r = await post(Object.assign({}, body, { authorizer_pin: pin }));
    }
    if (!r.ok) {
      if (r.code === 'SHIFT_ALREADY_OPEN') return { already: true };
      await PosModal.alert({ title: 'Shift not opened', kind: 'warn', message: r.error || 'The shift could not be opened.' });
      return null;
    }
    return r.shift;
  }

  async function ensure() {
    let d;
    try { d = await (await fetch('api/till', { headers: { Accept: 'application/json' } })).json(); } catch (e) { return true; }   // can't tell: let the server decide
    if (d && d.ok && d.shift) return true;
    const go = await PosModal.confirm({ title: 'Open your shift first', message: 'Payments need an open till shift. Orders can still be taken and sent to the kitchen. Open your shift now?', okLabel: 'Open shift', cancelLabel: 'Not now' });
    if (!go) return false;
    return !!(await open());
  }

  window.ShiftOpen = { open, ensure };
})();
