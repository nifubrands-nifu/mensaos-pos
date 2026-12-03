// MensaOS POS — attendance behaviour
// Identify with a PIN, then clock in or clock out through /api/attendance/*.
// This page never touches POS selling endpoints and the POS dashboard never
// touches these ones: attendance creates POS eligibility, menu consumes it.

(function () {
  const MAX_LEN = 4;
  const RESET_AFTER_MS = 6000;

  const el = (id) => document.getElementById(id);
  const dots = Array.from(document.querySelectorAll('#pinDots i'));
  const prompt = el('attPrompt');
  const stepPin = el('stepPin');
  const stepAction = el('stepAction');
  const keys = Array.from(document.querySelectorAll('#keypad .key'));
  const btnIn = el('btnIn');
  const btnOut = el('btnOut');
  const btnCancel = el('btnCancel');

  let pin = '';
  let busy = false;
  let resetTimer = null;

  function say(text, kind) {
    prompt.textContent = text;
    prompt.className = 'att-prompt' + (kind ? ' is-' + kind : '');
  }

  function renderDots() {
    dots.forEach((d, i) => d.classList.toggle('filled', i < pin.length));
  }

  function setBusy(value) {
    busy = value;
    keys.forEach((k) => { k.disabled = value; });
    [btnIn, btnOut, btnCancel].forEach((b) => { b.disabled = value; });
  }

  function reset(message) {
    clearTimeout(resetTimer);
    pin = '';
    renderDots();
    stepAction.hidden = true;
    stepPin.hidden = false;
    setBusy(false);
    btnOut.dataset.confirm = '';
    say(message || 'Enter your PIN to clock in or out');
  }

  function clockText() {
    const now = new Date();
    el('attTime').textContent = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    el('attDate').textContent = now.toLocaleDateString([], { weekday: 'long', day: 'numeric', month: 'long' });
  }
  clockText();
  setInterval(clockText, 15000);

  async function call(path, body) {
    const res = await fetch('api/attendance/' + path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
    const type = res.headers.get('content-type') || '';
    if (!type.includes('application/json')) {
      throw new Error('The attendance service is not reachable.');
    }
    return res.json();
  }

  function formatSince(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    return 'Since ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) +
      ' · ' + d.toLocaleDateString([], { day: 'numeric', month: 'short' });
  }

  function showStatus(data, note) {
    const clockedIn = data.status === 'clocked_in';
    el('whoName').textContent = data.staff.name;
    el('whoAvatar').textContent = data.staff.name.charAt(0).toUpperCase();

    const state = el('whoState');
    state.textContent = clockedIn ? 'Clocked in' : 'Not clocked in';
    state.className = 'state ' + (clockedIn ? 'state--in' : 'state--out');
    el('whoSince').textContent = clockedIn ? formatSince(data.since) : '';

    const noteEl = el('whoNote');
    const wait = Number(data.pending_sync || 0);
    const syncText = wait > 0 ? wait + ' clock ' + (wait === 1 ? 'entry is' : 'entries are') + ' saved here and will reach the Back Office when it is reachable.' : '';
    const text = [note, syncText].filter(Boolean).join(' ');
    noteEl.hidden = !text;
    noteEl.textContent = text;

    btnIn.hidden = clockedIn;
    btnOut.hidden = !clockedIn;
    btnOut.textContent = btnOut.dataset.confirm ? 'Clock out anyway' : 'Clock out';

    stepPin.hidden = true;
    stepAction.hidden = false;
    setBusy(false);
  }

  async function identify() {
    setBusy(true);
    say('Checking PIN…');
    try {
      const data = await call('status', { pin });
      if (!data.ok) {
        pin = '';
        renderDots();
        setBusy(false);
        say(data.error || 'Incorrect PIN. Try again.', 'error');
        return;
      }
      say('');
      showStatus(data, data.status === 'clocked_in' && data.open_orders > 0
        ? 'You have ' + data.open_orders + ' open ' + (data.open_orders === 1 ? 'order' : 'orders') + '.'
        : '');
    } catch (err) {
      pin = '';
      renderDots();
      setBusy(false);
      say(err.message || 'Could not reach the server.', 'error');
    }
  }

  async function act(path, extra) {
    setBusy(true);
    try {
      const data = await call(path, Object.assign({ pin }, extra || {}));
      if (data.ok) {
        reset(data.message);
        prompt.className = 'att-prompt is-ok';
        resetTimer = setTimeout(() => reset(), RESET_AFTER_MS);
        return;
      }
      if (data.code === 'OPEN_ORDERS_CONFIRM') {
        // Ask once more; the second tap sends confirm=true.
        btnOut.dataset.confirm = '1';
        showStatus(data, data.error);
        return;
      }
      showStatus(data.staff ? data : { staff: { name: el('whoName').textContent }, status: 'clocked_in' }, data.error);
    } catch (err) {
      setBusy(false);
      el('whoNote').hidden = false;
      el('whoNote').textContent = err.message || 'Could not reach the server.';
    }
  }

  el('keypad').addEventListener('click', (e) => {
    const btn = e.target.closest('.key');
    if (!btn || busy) return;
    const key = btn.dataset.key;
    if (key === 'clear') pin = '';
    else if (key === 'back') pin = pin.slice(0, -1);
    else if (pin.length < MAX_LEN) pin += key;
    renderDots();
    if (pin.length === MAX_LEN) identify();
  });

  window.addEventListener('keydown', (e) => {
    if (busy || stepPin.hidden) return;
    if (/^[0-9]$/.test(e.key) && pin.length < MAX_LEN) {
      pin += e.key;
      renderDots();
      if (pin.length === MAX_LEN) identify();
    } else if (e.key === 'Backspace') {
      pin = pin.slice(0, -1);
      renderDots();
    }
  });

  btnIn.addEventListener('click', () => act('clock-in'));
  btnOut.addEventListener('click', () => act('clock-out', btnOut.dataset.confirm ? { confirm: true } : {}));
  btnCancel.addEventListener('click', () => reset());

  renderDots();
})();
