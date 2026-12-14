(() => {
  const normalize = (text) => text.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase('es-MX');

  document.querySelectorAll('select[data-search-select]').forEach((select) => {
    if (select.disabled || select.multiple || select.options.length < 2) return;
    const label = select.labels[0];
    if (!label) return;

    const input = document.createElement('input');
    input.id = `${select.id}-search`;
    input.type = 'text';
    input.autocomplete = 'off';
    input.spellcheck = false;
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', `${select.id}-options`);
    if (select.required) input.setAttribute('aria-required', 'true');

    const control = document.createElement('div');
    control.className = 'select-search-control';
    control.append(input);

    const popup = document.createElement('div');
    popup.className = 'select-search-popup';
    popup.hidden = true;
    const list = document.createElement('ul');
    list.id = `${select.id}-options`;
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-labelledby', label.id);
    const empty = document.createElement('p');
    empty.className = 'select-search-message';
    empty.setAttribute('role', 'status');
    popup.append(list, empty);

    const error = document.createElement('span');
    error.id = `${select.id}-error`;
    error.className = 'select-search-error';
    error.setAttribute('role', 'status');
    input.setAttribute('aria-describedby', error.id);

    const wrapper = document.createElement('div');
    wrapper.className = 'select-search';
    wrapper.append(control, popup, error);

    const options = Array.from(select.options, (option, index) => ({
      index, option, text: option.label, key: normalize(option.label),
    })).filter(({option}) => !option.disabled && !option.closest('optgroup[disabled]') && (!select.required || option.value !== ''));
    let active = -1;
    let results = [];

    const syncSelection = () => {
      const selected = select.selectedOptions[0];
      input.value = selected?.value ? selected.label : '';
      input.placeholder = select.options[0].label;
      if (select.validity.valid) {
        input.removeAttribute('aria-invalid');
        error.textContent = '';
      }
    };

    const clearActive = () => {
      list.children[active]?.removeAttribute('data-active');
      active = -1;
      input.removeAttribute('aria-activedescendant');
    };

    const render = () => {
      clearActive();
      const words = normalize(input.value).trim().split(/\s+/);
      results = options.filter(({key}) => words.every((word) => key.includes(word)));
      list.replaceChildren(...results.map(({index, text}) => {
        const item = document.createElement('li');
        item.id = `${select.id}-option-${index}`;
        item.dataset.optionIndex = String(index);
        item.setAttribute('role', 'option');
        item.setAttribute('aria-selected', String(select.selectedIndex === index));
        item.textContent = text;
        return item;
      }));
      list.scrollTop = 0;
      list.hidden = results.length === 0;
      empty.textContent = results.length ? '' : 'No hay opciones que coincidan.';
    };

    const open = (clear = true) => {
      if (!popup.hidden) return;
      if (clear) input.value = '';
      input.placeholder = select.dataset.searchPlaceholder || 'Buscar opción';
      popup.hidden = false;
      input.setAttribute('aria-expanded', 'true');
      render();
    };

    const close = () => {
      clearActive();
      popup.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      syncSelection();
    };

    const choose = (index) => {
      const changed = select.selectedIndex !== index;
      select.selectedIndex = index;
      if (changed) {
        select.dispatchEvent(new Event('input', {bubbles: true}));
        select.dispatchEvent(new Event('change', {bubbles: true}));
      }
      close();
      input.focus({preventScroll: true});
    };

    const move = (direction) => {
      const next = active === -1 ? (direction > 0 ? 0 : results.length - 1) : active + direction;
      const item = list.children[next];
      if (!item) return;
      clearActive();
      active = next;
      item.dataset.active = '';
      input.setAttribute('aria-activedescendant', item.id);
      const rowBounds = item.getBoundingClientRect();
      const listBounds = list.getBoundingClientRect();
      if (rowBounds.bottom > listBounds.bottom) list.scrollTop += rowBounds.bottom - listBounds.bottom;
      if (rowBounds.top < listBounds.top) list.scrollTop -= listBounds.top - rowBounds.top;
    };

    input.addEventListener('focus', () => {
      if (popup.hidden) input.select();
    });
    input.addEventListener('click', () => open());
    input.addEventListener('input', () => {
      if (popup.hidden) open(false);
      else render();
    });
    input.addEventListener('keydown', (event) => {
      if (event.isComposing) return;
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        open();
        move(event.key === 'ArrowDown' ? 1 : -1);
      } else if (event.key === 'Escape' && !popup.hidden) {
        event.preventDefault();
        close();
      } else if (event.key === 'Enter') {
        event.preventDefault();
        if (popup.hidden) open();
        else if (results[active]) choose(results[active].index);
      } else if (event.key === 'Tab') {
        close();
      }
    });
    list.addEventListener('mousedown', (event) => event.preventDefault());
    list.addEventListener('click', (event) => {
      const option = event.target.closest('[data-option-index]');
      if (option) choose(Number(option.dataset.optionIndex));
    });
    document.addEventListener('pointerdown', (event) => {
      if (!popup.hidden && !wrapper.contains(event.target)) close();
    });
    document.addEventListener('focusin', (event) => {
      if (!popup.hidden && !wrapper.contains(event.target)) close();
    });
    select.addEventListener('change', () => {
      if (popup.hidden) syncSelection();
    });
    select.addEventListener('invalid', (event) => {
      event.preventDefault();
      input.setAttribute('aria-invalid', 'true');
      error.textContent = 'Selecciona una opción de la lista.';
      open();
      input.focus();
    });
    select.form?.addEventListener('reset', () => queueMicrotask(close));
    window.addEventListener('pageshow', close);

    select.after(wrapper);
    select.hidden = true;
    label.htmlFor = input.id;
    syncSelection();
  });
})();
