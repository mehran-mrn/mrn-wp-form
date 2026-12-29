(() => {
  'use strict';
  const form = document.querySelector('[data-week-editor]');
  if (!form) return;
  const root = form.closest('.mrnf-agenda');
  const dialog = root.querySelector('dialog');
  const rows = Array.from(form.querySelectorAll('[data-day]'));
  const error = form.querySelector('[data-week-error]');
  const check = row => row.querySelector('input[type=checkbox]');
  const periods = row => row.querySelector('[data-periods]');
  const minutes = input => input.valueAsNumber / 60000;
  const setting = key => form.elements.namedItem('config[' + key + ']');
  let source, dirty = false;
  function refresh(row) {
    const enabled = check(row).checked;
    row.querySelector('[data-closed]').hidden = enabled;
    row.querySelector('[data-tools]').hidden = !enabled;
    periods(row).hidden = !enabled;
    Array.from(periods(row).children).forEach((item, index) => {
      item.querySelectorAll('input').forEach((input, edge) => {
        input.disabled = !enabled;
        input.name = 'windows[' + row.dataset.day + '][' + index + '][' + edge + ']';
      });
    });
    row.querySelector('[data-add]').disabled = periods(row).childElementCount >= 3;
  }
  rows.forEach(refresh);
  const tab = document.querySelector('.mrnf-admin__tabs .is-active');
  if (tab) tab.parentElement.scrollLeft = tab.offsetLeft - tab.parentElement.offsetLeft - 16;
  form.querySelectorAll('.mrnf-tool').forEach(button => button.setAttribute('aria-label', button.title));
  const picker = root.querySelector('[data-profile-picker]');
  if (picker) picker.onchange = () => {
    const url = picker.value;
    picker.selectedIndex = Array.from(picker.options).findIndex(opt => opt.defaultSelected);
    if (url) location.href = url;
  };
  window.addEventListener('beforeunload', event => {
    if (dirty) { event.preventDefault(); event.returnValue = true; }
  });
  form.addEventListener('input', () => {
    dirty = true;
    error.hidden = true;
    form.querySelectorAll('[aria-invalid]').forEach(node => node.removeAttribute('aria-invalid'));
  });
  form.addEventListener('change', event => {
    const row = event.target.closest('[data-day]');
    if (row) refresh(row);
  });
  form.addEventListener('click', async event => {
    const button = event.target.closest('button');
    if (!button) return;
    if (button.matches('[data-clip]')) {
      const field = button.previousElementSibling;
      field.select();
      try {
        await navigator.clipboard.writeText(field.value);
        const label = button.textContent;
        button.textContent = button.dataset.done;
        setTimeout(() => {button.textContent = label;},1800);
      } catch { field.focus(); field.select(); }
      return;
    }
    const row = button.closest('[data-day]');
    if (!row) return;
    const list = periods(row);
    if (button.matches('[data-copy-day]')) {
      source = row;
      const targets = dialog.querySelector('[data-targets]');
      targets.replaceChildren();
      rows.filter(r => r !== row).forEach(r => {
        const label = document.createElement('label');
        const box = document.createElement('input');
        box.type = 'checkbox';
        box.value = r.dataset.day;
        label.append(box, r.getAttribute('aria-label'));
        targets.append(label);
      });
      dialog.returnValue = '';
      dialog.showModal();
      return;
    }
    if (button.matches('[data-add]') && list.childElementCount < 3) {
      const item = list.firstElementChild.cloneNode(true);
      item.querySelectorAll('input').forEach(input => {input.value = '';});
      list.append(item);
      refresh(row);
      item.querySelector('input').focus();
    } else if (button.matches('[data-remove]') && list.childElementCount > 1) {
      button.closest('.mrnf-period').remove();
      refresh(row);
      row.querySelector('[data-add]').focus();
    }
    form.dispatchEvent(new Event('input'));
  });
  dialog.addEventListener('close', () => {
    if (dialog.returnValue !== 'apply') return;
    dialog.querySelectorAll('input:checked').forEach(box => {
      const row = rows.find(r => r.dataset.day === box.value);
      check(row).checked = true;
      periods(row).replaceChildren(...Array.from(periods(source).children, item => item.cloneNode(true)));
      refresh(row);
    });
    form.dispatchEvent(new Event('input'));
  });
  form.addEventListener('invalid', event => {
    for (let node = event.target; node !== form; node = node.parentElement) {
      if (node.tagName === 'DETAILS') node.open = true;
    }
  }, true);
  form.addEventListener('submit', event => {
    let bad;
    if (!rows.some(row => check(row).checked)) bad = check(rows[0]);
    for (const row of rows.filter(r => check(r).checked)) {
      let earliest = 0;
      for (const item of periods(row).children) {
        const [start,end] = item.querySelectorAll('input');
        if (minutes(start) < earliest || minutes(end)-minutes(start) < Number(setting('duration').value)) {
          bad = start;
          break;
        }
        earliest = minutes(end) + Number(setting('gap').value);
      }
      if (bad) break;
    }
    if (bad) {
      event.preventDefault();
      error.hidden = false;
      bad.setAttribute('aria-invalid','true');
      bad.focus();
      return;
    }
    dirty = false;
  });
})();
