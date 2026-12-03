// MensaOS POS — New Take Out Order intake
// PHP note: on submit this should POST to something like
// api/orders/open with { order_type: 'tab', tab_name: customer,
// phone, source: 'takeout' } (extend orders/tabs schema with a phone
// column and a way to flag tab-orders as take-out vs bar tabs), then
// redirect using the real order_id — exactly the same pattern
// dine-in.js and tabs.js already use for their own "open" flows.

(function () {
  const form = document.getElementById('takeOutForm');
  const nameField = document.getElementById('nameField');
  const phoneField = document.getElementById('phoneField');
  const nameInput = document.getElementById('customerName');
  const phoneInput = document.getElementById('customerPhone');

  function validate() {
    let ok = true;
    if (!nameInput.value.trim()) {
      nameField.classList.add('has-error');
      ok = false;
    } else {
      nameField.classList.remove('has-error');
    }
    if (!phoneInput.value.trim()) {
      phoneField.classList.add('has-error');
      ok = false;
    } else {
      phoneField.classList.remove('has-error');
    }
    return ok;
  }

  [nameInput, phoneInput].forEach(el => {
    el.addEventListener('input', () => {
      el.closest('.field').classList.remove('has-error');
    });
  });

  form.addEventListener('submit', (e) => {
    e.preventDefault();
    if (!validate()) return;

    const customer = nameInput.value.trim();
    const phone = phoneInput.value.trim();

    // Creates the real take-out order, then opens it on the Order Screen.
    fetch('api/takeout/create', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ customer_name: customer, customer_phone: phone, guest_count: 1 }),
    })
      .then(res => {
        if (res.status === 401) { window.location.href = '/'; return null; }
        return res.json();
      })
      .then(data => {
        if (!data) return;
        if (data.ok) window.location.href = `order-screen?order=${data.order_id}`;
        else alert(data.error || 'Could not create this take-out order.');
      })
      .catch(() => alert('Could not reach the server.'));
  });

  nameInput.focus();
})();
