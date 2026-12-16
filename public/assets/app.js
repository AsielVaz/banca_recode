document.querySelectorAll('[data-confirm]').forEach((form) => {
  form.addEventListener('submit', (event) => {
    if (!window.confirm(form.dataset.confirm || '¿Continuar?')) event.preventDefault();
  });
});

const normalizeMoney = (value) => {
  const cleaned = String(value).replace(/[^0-9.]/g, '');
  const dot = cleaned.indexOf('.');
  if (dot === -1) return cleaned;
  return `${cleaned.slice(0, dot)}.${cleaned.slice(dot + 1).replace(/\./g, '').slice(0, 2)}`;
};

const formatMoney = (normalized) => {
  if (normalized === '') return '';
  const hasDot = normalized.includes('.');
  const [rawInteger, decimals = ''] = normalized.split('.');
  const integer = (rawInteger || '0').replace(/^0+(?=\d)/, '');
  const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  return hasDot ? `${grouped}.${decimals}` : grouped;
};

const limitMoney = (normalized, maximumCents) => {
  const [integer, decimals = ''] = normalized.split('.');
  const cents = Number(integer) * 100 + Number(decimals.padEnd(2, '0'));
  return cents > maximumCents ? (maximumCents / 100).toFixed(2) : normalized;
};

document.querySelectorAll('[data-money-input]').forEach((input) => {
  const maximumCents = Number(input.dataset.moneyMaxCents ?? Infinity);
  const status = input.closest('label')?.querySelector('[data-money-limit-status]');
  input.addEventListener('input', () => {
    const normalized = normalizeMoney(input.value);
    const limited = limitMoney(normalized, maximumCents);
    input.value = formatMoney(limited);
    if (status) {
      status.textContent = limited !== normalized ? 'Monto ajustado al máximo disponible.' : '';
    }
    input.setSelectionRange(input.value.length, input.value.length);
  });
  input.addEventListener('blur', () => {
    input.value = formatMoney(limitMoney(normalizeMoney(input.value), maximumCents));
  });
  input.form?.addEventListener('submit', () => {
    input.value = limitMoney(normalizeMoney(input.value), maximumCents);
  }, {capture: true});
});

document.querySelectorAll('[data-lock-submit]').forEach((form) => {
  form.addEventListener('submit', () => {
    const button = form.querySelector('button[type="submit"], button:not([type])');
    if (button) {
      button.disabled = true;
      button.textContent = 'Procesando…';
    }
  });
});

const setOperationStatus = (status, message, state = '') => {
  status.querySelector('[data-status-text]').textContent = message;
  status.dataset.state = state;
};

const contactPicker = document.querySelector('#contact-picker');
if (contactPicker) {
  contactPicker.addEventListener('change', () => {
    const option = contactPicker.selectedOptions[0];
    if (!option || !option.value) return;
    const form = contactPicker.closest('form');
    form.elements.name.value = option.dataset.name || '';
    form.elements.account.value = option.dataset.account || '';
    form.elements.email.value = option.dataset.email || '';
    form.elements.phone.value = option.dataset.phone || '';
    form.elements.concept.value = option.dataset.concept || '';
    form.elements.account.dispatchEvent(new Event('input'));
  });
}

const withdrawForm = document.querySelector('[data-withdraw-form]');
if (withdrawForm) {
  const accountInput = withdrawForm.elements.account;
  const bankDisplay = withdrawForm.querySelector('[data-bank-display]');
  const bankStatus = withdrawForm.querySelector('[data-bank-status]');
  const submit = withdrawForm.querySelector('button[type="submit"]');
  const submitStatus = withdrawForm.querySelector('[data-withdraw-status]');
  let bankRequest;
  let submitting = false;

  withdrawForm.addEventListener('submit', (event) => {
    if (event.defaultPrevented || submitting) {
      event.preventDefault();
      return;
    }
    submitting = true;
    submit.disabled = true;
    setOperationStatus(submitStatus, 'Registrando el retiro…', 'loading');
  });
  window.addEventListener('pageshow', (event) => {
    if (!event.persisted || !submitting) return;
    submitting = false;
    submit.disabled = false;
    setOperationStatus(submitStatus, '');
  });

  accountInput.addEventListener('input', async () => {
    bankRequest?.abort();
    accountInput.value = accountInput.value.replace(/\D/g, '').slice(0, 18);
    accountInput.setCustomValidity('');
    bankDisplay.value = '';
    bankDisplay.setCustomValidity('');
    const account = accountInput.value;
    if (![16, 18].includes(account.length)) {
      bankDisplay.placeholder = 'Esperando tarjeta o CLABE';
      setOperationStatus(bankStatus, account.length > 0
        ? 'Ingresa 16 dígitos de tarjeta o 18 de CLABE.'
        : 'Ingresa los 16 o 18 dígitos para identificar el banco.');
      return;
    }

    bankDisplay.placeholder = 'Identificando banco…';
    accountInput.setCustomValidity('Espera a que se identifique el banco.');
    setOperationStatus(bankStatus, 'Identificando el banco…', 'loading');
    const request = new AbortController();
    bankRequest = request;
    const payload = new FormData();
    payload.append('_csrf', accountInput.form.elements._csrf.value);
    payload.append('account', account);
    try {
      const response = await fetch(accountInput.form.dataset.bankResolveUrl, {
        method: 'POST',
        body: payload,
        signal: request.signal,
        headers: { Accept: 'application/json' },
      });
      const result = await response.json();
      if (!response.ok || !result.ok) throw new Error(result.message || 'Banco no reconocido.');
      if (request.signal.aborted || accountInput.value !== account) return;
      bankDisplay.value = result.bank.name;
      bankDisplay.dataset.bankCode = result.bank.code;
      accountInput.setCustomValidity('');
      setOperationStatus(bankStatus, `${result.bank.name} · identificado automáticamente (${result.bank.source})`);
    } catch (error) {
      if (request.signal.aborted || accountInput.value !== account) return;
      bankDisplay.value = '';
      bankDisplay.placeholder = 'Banco no identificado';
      accountInput.setCustomValidity(error.message || 'No se pudo identificar el banco.');
      setOperationStatus(bankStatus, error.message || 'No se pudo consultar el banco.', 'error');
    }
  });
}

const sidebar = document.querySelector('#sidebar');
const menuToggle = document.querySelector('.menu-toggle');
const menuClose = document.querySelector('.menu-close');
const menuToggles = document.querySelectorAll('.menu-toggle, [data-menu-toggle]');
let menuTrigger = menuToggle;

function setMenu(open, trigger = menuTrigger) {
  if (!sidebar || !menuToggles.length) return;
  if (open) menuTrigger = trigger;
  sidebar.classList.toggle('open', open);
  document.body.classList.toggle('menu-open', open);
  menuToggles.forEach((toggle) => toggle.setAttribute('aria-expanded', String(open)));
  menuToggle?.setAttribute('aria-label', open ? 'Cerrar navegación' : 'Abrir navegación');
  if (open) menuClose?.focus();
  else menuTrigger?.focus();
}

menuToggles.forEach((toggle) => toggle.addEventListener('click', () => setMenu(!sidebar?.classList.contains('open'), toggle)));
menuClose?.addEventListener('click', () => setMenu(false));
document.querySelector('[data-menu-close]')?.addEventListener('click', () => setMenu(false));
document.addEventListener('keydown', (event) => {
  if (event.key === 'Escape' && sidebar?.classList.contains('open')) setMenu(false);
});

// En móvil las tablas se leen como tarjetas, conservando la tabla original
// para escritorio y lectores de pantalla.
document.querySelectorAll('.table-wrap:not(.batch-table-wrap) table').forEach((table) => {
  const labels = [...table.querySelectorAll('thead th')].map((header) => header.textContent.trim());
  table.querySelectorAll('tbody tr').forEach((row) => {
    [...row.cells].forEach((cell, index) => {
      if (!cell.classList.contains('empty')) cell.dataset.label = labels[index] || '';
    });
  });
});

requestAnimationFrame(() => document.body.classList.add('app-ready'));

const batchForm = document.querySelector('[data-batch-form]');
if (batchForm) {
  const fileInput = batchForm.querySelector('input[type="file"]');
  const fileLabel = batchForm.querySelector('[data-file-label]');
  const defaultFileLabel = fileLabel.textContent;
  const status = batchForm.querySelector('[data-batch-status]');
  const preview = batchForm.querySelector('[data-batch-preview]');
  const rowsBody = batchForm.querySelector('[data-batch-rows]');
  const totp = batchForm.querySelector('[data-batch-totp]');
  const submit = batchForm.querySelector('[data-batch-submit]');
  const submitStatus = batchForm.querySelector('[data-batch-submit-status]');
  const operation = batchForm.elements.operation;
  const alternateEmail = batchForm.elements.email_alterno;
  let previewRequest;
  let submitting = false;

  const money = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' });
  const setStatus = (message, state) => setOperationStatus(status, message, state);
  const cell = (value, className = '') => {
    const element = document.createElement('td');
    element.textContent = String(value ?? '');
    if (className) element.className = className;
    return element;
  };
  const resetAuthorization = () => {
    operation.value = '';
    alternateEmail.disabled = true;
    totp.disabled = true;
    totp.value = '';
    submit.disabled = true;
  };
  const renderRows = (rows) => {
    rowsBody.replaceChildren();
    rows.forEach((item) => {
      const row = document.createElement('tr');
      if (!item.valid) row.classList.add('invalid-row');
      row.append(
        cell(item.row),
        cell(item.name),
        cell(item.account, 'batch-account-number'),
      );
      const bank = cell(item.bank || 'No identificado');
      if (item.bank_source) bank.title = `Origen: ${item.bank_source}`;
      row.append(bank, cell(item.phone), cell(money.format(Number(item.amount) || 0), 'number'));
      const validation = document.createElement('td');
      const badge = document.createElement('span');
      badge.className = `badge ${item.valid ? 'in' : 'out'}`;
      badge.textContent = item.valid ? 'Correcto' : item.error;
      validation.append(badge);
      row.append(validation);
      rowsBody.append(row);
    });
  };

  fileInput.addEventListener('change', async () => {
    previewRequest?.abort();
    preview.hidden = true;
    rowsBody.replaceChildren();
    setOperationStatus(submitStatus, '');
    resetAuthorization();
    const file = fileInput.files?.[0];
    if (!file) {
      fileLabel.textContent = defaultFileLabel;
      setStatus('Selecciona el archivo para cargar su información.');
      return;
    }
    fileLabel.textContent = file.name;
    setStatus('Leyendo la plantilla y determinando bancos…', 'loading');
    const request = new AbortController();
    previewRequest = request;
    const payload = new FormData(batchForm);
    payload.delete('totp');
    try {
      const response = await fetch(batchForm.dataset.previewUrl, {
        method: 'POST',
        body: payload,
        signal: request.signal,
        headers: { Accept: 'application/json' },
      });
      const result = await response.json();
      if (request.signal.aborted) return;
      if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo leer la plantilla.');

      renderRows(result.rows);
      batchForm.querySelector('[data-summary-balance]').textContent = money.format(result.summary.balance);
      batchForm.querySelector('[data-summary-after]').textContent = money.format(result.summary.after);
      batchForm.querySelector('[data-summary-total]').textContent = money.format(result.summary.total);
      batchForm.querySelector('[data-summary-count]').textContent = String(result.summary.count);
      preview.hidden = false;
      if (result.valid && result.operation) {
        operation.value = result.operation;
        setStatus('Plantilla validada. Revisa la información y autoriza el envío.', 'success');
        alternateEmail.disabled = false;
        totp.disabled = false;
        submit.disabled = false;
      } else if (!result.sufficientBalance) {
        setStatus('El saldo disponible no cubre el total de la plantilla. Revisa también las filas marcadas.', 'error');
      } else if (!result.valid) {
        setStatus('La plantilla contiene errores. Corrige las filas marcadas antes de continuar.', 'error');
      } else {
        setStatus('Plantilla válida. La autorización requiere la cola SPEI local.', 'error');
      }
    } catch (error) {
      if (request.signal.aborted) return;
      setStatus(error.message || 'No se pudo procesar la plantilla.', 'error');
    }
  });

  batchForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (submitting || !operation.value) return;
    submitting = true;
    const payload = new FormData(batchForm);
    fileInput.disabled = true;
    alternateEmail.disabled = true;
    totp.disabled = true;
    submit.disabled = true;
    setOperationStatus(submitStatus, 'Registrando los retiros de la plantilla…', 'loading');
    try {
      const response = await fetch(batchForm.action, {
        method: 'POST',
        body: payload,
        headers: { Accept: 'application/json' },
      });
      const result = await response.json();
      if (!response.ok || !result.ok) {
        throw new Error(result.message || 'No se pudo registrar la plantilla.');
      }
      window.location.assign(result.redirect);
    } catch (error) {
      setOperationStatus(submitStatus, error instanceof SyntaxError
        ? 'No se pudo confirmar la respuesta. Puedes reintentar con la misma plantilla.'
        : error.message || 'No se pudo registrar la plantilla.', 'error');
      submitting = false;
      fileInput.disabled = false;
      alternateEmail.disabled = false;
      submit.disabled = false;
      totp.disabled = false;
      totp.value = '';
      totp.focus();
    }
  });
}
