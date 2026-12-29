(function () {
  'use strict';

  function values(form, key) {
    var escaped = CSS.escape(key);
    var elements = form.querySelectorAll('[name="mrnf[' + escaped + ']"], [name="mrnf[' + escaped + '][]"], [name="' + escaped + '"]');
    if (!elements.length) {
      return '';
    }
    if (elements[0].type === 'file') {
      return elements[0].files && elements[0].files.length ? elements[0].files[0].name : '';
    }
    if (elements[0].multiple && elements[0].tagName === 'SELECT') {
      return Array.from(elements[0].selectedOptions, function (option) { return option.value; }).join(',');
    }
    if (elements[0].type === 'checkbox' || elements[0].type === 'radio') {
      return Array.prototype.filter.call(elements, function (element) { return element.checked; })
        .map(function (element) { return element.value; }).join(',');
    }
    return elements[0].value || '';
  }

  function conditionMatches(condition, actual) {
    if (!condition || !condition.enabled || !condition.field) {
      return true;
    }
    var target = String(condition.value || '');
    actual = String(actual || '');
    if (condition.operator === 'not_equals') { return actual !== target; }
    if (condition.operator === 'contains') { return actual.indexOf(target) !== -1; }
    if (condition.operator === 'not_empty') { return actual.trim() !== ''; }
    if (condition.operator === 'empty') { return actual.trim() === ''; }
    return actual === target;
  }

  function updateConditions(form) {
    form.querySelectorAll('[data-condition]').forEach(function (field) {
      var condition;
      try { condition = JSON.parse(field.dataset.condition); } catch (error) { condition = {}; }
      var visible = conditionMatches(condition, values(form, condition.field));
      field.hidden = !visible;
      field.querySelectorAll('input, select, textarea').forEach(function (control) {
        if (control.dataset.mrnfOriginallyRequired == null) {
          control.dataset.mrnfOriginallyRequired = control.required ? '1' : '0';
        }
        control.required = visible && control.dataset.mrnfOriginallyRequired === '1';
        control.disabled = !visible;
      });
    });
    updateRelatedRequirements(form);
    form.querySelectorAll('select[data-mrnf-picker]').forEach(function (select) {
      if (select.mrnfSyncPicker) { select.mrnfSyncPicker(); }
    });
  }

  function updateRelatedRequirements(form) {
    form.querySelectorAll('[data-required-without]').forEach(function (field) {
      var otherKey = field.dataset.requiredWithout || '';
      var required = !field.hidden && !values(form, otherKey).trim();
      var indicator = field.querySelector('[data-mrnf-required-indicator]');
      var control = field.querySelector('input, select, textarea');
      if (indicator) { indicator.hidden = !required; }
      if (control) {
        if (required) {
          control.setAttribute('aria-required', 'true');
        } else if (!control.required) {
          control.removeAttribute('aria-required');
        }
      }
    });
  }

  function clearErrors(form) {
    form.querySelectorAll('.is-invalid').forEach(function (field) { field.classList.remove('is-invalid'); });
    form.querySelectorAll('.mrnf-field__error').forEach(function (error) { error.textContent = ''; });
    form.querySelectorAll('[aria-invalid="true"]').forEach(function (control) {
      control.removeAttribute('aria-invalid');
      control.removeAttribute('aria-describedby');
    });
  }

  function fieldLabel(field) {
    var label = field && field.querySelector('.mrnf-field__label');
    return label ? label.textContent.replace('*', '').trim() : '';
  }

  function relatedRequirementErrors(form) {
    var errors = {};
    form.querySelectorAll('[data-validation]').forEach(function (field) {
      var rules;
      try { rules = JSON.parse(field.dataset.validation); } catch (error) { rules = {}; }
      var otherKey = rules && rules.requiredWithout ? String(rules.requiredWithout) : '';
      var key = field.dataset.mrnfField || '';
      var other = otherKey ? form.querySelector('[data-mrnf-field="' + CSS.escape(otherKey) + '"]') : null;
      if (!key || !other || field.hidden || values(form, key).trim() || values(form, otherKey).trim()) {
        return;
      }
      errors[key] = String(mrnfFrontend.requiredWithout || '')
        .replace('%1$s', fieldLabel(field))
        .replace('%2$s', fieldLabel(other));
    });
    return errors;
  }

  function showErrors(form, errors) {
    var first = null;
    Object.keys(errors || {}).forEach(function (key) {
      var field = form.querySelector('[data-mrnf-field="' + CSS.escape(key) + '"]');
      if (!field) { return; }
      field.classList.add('is-invalid');
      var message = field.querySelector('.mrnf-field__error');
      if (message) { message.textContent = errors[key]; }
      var control = field.querySelector('.mrnf-picker-trigger, .mrnf-schedule') || field.querySelector('input:not([type="hidden"]), select, textarea');
      if (control) {
        control.setAttribute('aria-invalid', 'true');
        control.setAttribute('aria-describedby', message ? message.id : '');
      }
      first = first || control;
    });
    if (first) { first.focus(); }
  }

  function showNotice(form, message, type) {
    var notice = form.querySelector('.mrnf-form__notice');
    var text = notice.querySelector('.mrnf-form__notice-text');
    var close = notice.querySelector('.mrnf-form__notice-close');
    notice.className = 'mrnf-form__notice is-' + type;
    notice.hidden = false;
    text.textContent = message || '';
    if (close) { close.setAttribute('aria-label', mrnfFrontend.close || 'Close'); }
    notice.tabIndex = -1;
    notice.focus({ preventScroll: true });
    notice.scrollIntoView({ behavior: 'instant', block: 'center' });
  }

  function refreshNonce(form) {
    var url = new URL(mrnfFrontend.restUrl + form.dataset.mrnfForm + '/nonce', window.location.href);
    url.searchParams.set('_', String(Date.now()));
    return window.fetch(url, {
      method: 'GET',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'Accept': 'application/json' }
    }).then(function (response) {
      return response.json().then(function (data) {
        if (!response.ok || !data.nonce) {
          throw new Error(data.message || mrnfFrontend.network);
        }
        var input = form.querySelector('[name="_mrnf_nonce"]');
        if (!input) {
          throw new Error(mrnfFrontend.network);
        }
        input.value = data.nonce;
      });
    });
  }

  function responseData(response) {
    return response.json().then(function (data) {
      if (!response.ok) {
        var error = new Error(data.message || mrnfFrontend.network);
        error.fields = data.data && data.data.fields ? data.data.fields : {};
        error.challenge = response.status === 428 && data.data && data.data.challenge;
        throw error;
      }
      return data;
    });
  }

  function setupSms(form) {
    var panel = form.querySelector('[data-mrnf-sms]');
    if (!panel) { return null; }

    var key = panel.dataset.mrnfSms;
    var phone = form.elements.namedItem('mrnf[' + key + ']');
    var button = panel.querySelector('[data-mrnf-send-code]');
    var codeField = panel.querySelector('[data-mrnf-code-field]');
    var code = form.elements.namedItem('_mrnf_sms_code');
    var challenge = form.elements.namedItem('_mrnf_sms_challenge');
    var status = panel.querySelector('.mrnf-sms__status');
    var initialLabel = button.textContent;
    var timer;
    var pending = false;

    function reset() {
      challenge.value = '';
      code.value = '';
      codeField.hidden = true;
      code.required = false;
      status.textContent = '';
      status.classList.remove('is-error');
      window.clearInterval(timer);
      button.disabled = pending;
      button.textContent = initialLabel;
    }

    function countdown(seconds) {
      var deadline = Date.now() + seconds * 1000;
      function tick() {
        var remaining = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        button.textContent = button.dataset.resendLabel + (remaining ? ' (' + remaining.toLocaleString(document.documentElement.lang || undefined) + ')' : '');
        button.disabled = remaining > 0;
        if (!remaining) { window.clearInterval(timer); }
      }
      timer = window.setInterval(tick, 1000);
      tick();
    }

    phone.addEventListener('input', reset);
    phone.addEventListener('change', function () {
      if (challenge.value && phone.value !== phone.mrnfCodePhone) { reset(); }
    });
    button.addEventListener('click', function () {
      if (pending || button.disabled) { return; }
      if (!phone.reportValidity()) { return; }
      var requestedPhone = phone.value;
      pending = true;
      reset();
      panel.setAttribute('aria-busy', 'true');
      button.textContent = mrnfFrontend.processing;

      refreshNonce(form).then(function () {
        var payload = new URLSearchParams();
        payload.set(phone.name, requestedPhone);
        payload.set('_mrnf_nonce', form.elements.namedItem('_mrnf_nonce').value);
        payload.set('_mrnf_company', form.elements.namedItem('_mrnf_company').value);
        function send() {
          return window.fetch(mrnfFrontend.restUrl + form.dataset.mrnfForm + '/sms', {
            method: 'POST',
            body: payload,
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'application/json' }
          }).then(responseData);
        }
        return send().catch(function (error) {
          if (!error.challenge) { throw error; }
          return import(error.challenge.script).then(function () {
            return window.AnarChallenge.solve(error.challenge);
          }).then(function (proof) {
            if (phone.value !== requestedPhone) { return null; }
            payload.set('proof', JSON.stringify(proof));
            return send();
          });
        });
      }).then(function (data) {
        if (!data || phone.value !== requestedPhone) { return; }
        phone.mrnfCodePhone = requestedPhone;
        challenge.value = data.challenge;
        codeField.hidden = false;
        code.required = true;
        status.textContent = data.message;
        countdown(Number(data.resendAfter) || 0);
        code.focus();
      }).catch(function (error) {
        if (phone.value !== requestedPhone) { return; }
        status.textContent = error.message || mrnfFrontend.network;
        status.classList.add('is-error');
        showErrors(form, error.fields);
      }).finally(function () {
        pending = false;
        panel.removeAttribute('aria-busy');
        if (!challenge.value) {
          button.textContent = initialLabel;
          button.disabled = false;
        }
      });
    });

    return {
      ready: function () {
        if (challenge.value && phone.value === phone.mrnfCodePhone) { return true; }
        status.textContent = mrnfFrontend.smsCodeRequired;
        status.classList.add('is-error');
        if (!button.disabled) { button.focus(); }
        return false;
      },
      reset: reset
    };
  }

  function setupPicker(select, index) {
    var dialog = document.createElement('dialog');
    if (!dialog.showModal || !window.fetch) { return; }
    var field = select.closest('[data-mrnf-field]');
    var multiple = select.multiple;
    var placeholder = multiple ? select.dataset.placeholder : select.options[0].text;
    var title = fieldLabel(field) || placeholder;
    var fa = select.matches(':lang(fa)');
    var id = 'mrnf-picker-' + index;
    function button(text, style, action) {
      var node = document.createElement('button');
      node.type = 'button';
      node.textContent = text;
      node.className = 'mrnf-picker-' + style;
      node.onclick = action;
      return node;
    }

    var trigger = button('', 'trigger', openPicker);
    trigger.id = id;
    trigger.setAttribute('aria-haspopup', 'dialog');
    field.querySelector('.mrnf-field__label').htmlFor = id;
    select.after(trigger);
    select.hidden = true;
    select.addEventListener('invalid', function (event) { event.preventDefault(); });
    select.mrnfSyncPicker = function () {
      var selected = Array.from(select.selectedOptions, function (option) { return option.text; });
      var value = selected.length ? selected.join(', ') : placeholder;
      var summary = JSON.stringify(selected);
      if (trigger.dataset.summary !== summary) {
        trigger.dataset.summary = summary;
        trigger.textContent = value;
        if (multiple && selected.length) {
          var tags = selected.map(function (text) {
            var tag = document.createElement('span');
            tag.className = 'mrnf-picker-tag';
            tag.textContent = text;
            return tag;
          });
          trigger.replaceChildren(...tags);
        }
      }
      trigger.setAttribute('aria-label', title + (select.hasAttribute('aria-required') ? ' * ' : ' ') + value);
      trigger.disabled = select.disabled;
    };
    window.addEventListener('pageshow', select.mrnfSyncPicker);
    select.form.addEventListener('reset', function () { window.setTimeout(select.mrnfSyncPicker, 0); });
    select.addEventListener('change', function () {
      clearErrors(field);
      field.classList.remove('is-invalid');
    });

    dialog.className = 'mrnf-picker' + (multiple ? ' mrnf-picker--multiple' : '');
    dialog.setAttribute('aria-labelledby', id + '-title');
    var header = document.createElement('div');
    var heading = document.createElement('strong');
    heading.textContent = title;
    heading.id = id + '-title';
    var close = button('×', 'close', function () { dialog.close(); });
    close.setAttribute('aria-label', fa ? 'بستن' : mrnfFrontend.close);
    header.append(heading, close);
    var list = document.createElement('div');
    list.className = 'mrnf-picker-list';
    dialog.append(header, list);
    var draft = new Set();
    var clearLabel = fa ? 'پاک کردن انتخاب' : mrnfFrontend.clearSelection;
    if (multiple) {
      var footer = document.createElement('div');
      footer.className = 'mrnf-picker-footer';
      var clear = button(clearLabel, 'clear', function () {
        draft.clear();
        list.querySelectorAll('[aria-pressed="true"]').forEach(function (row) {
          row.setAttribute('aria-pressed', 'false');
        });
      });
      footer.append(clear, button(mrnfFrontend.applySelection, 'apply', function () {
        var changed = false;
        Array.from(select.options).forEach(function (option) {
          var selected = draft.has(option);
          if (option.selected !== selected) {
            option.selected = selected;
            changed = true;
          }
        });
        dialog.close();
        if (changed) { selectionChanged(); }
      }));
      dialog.append(footer);
    }
    dialog.onclick = function (event) {
      if (event.target !== dialog) { return; }
      var box = dialog.getBoundingClientRect();
      if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) {
        dialog.close();
      }
    };
    function openPicker() {
      if (!dialog.isConnected) { select.form.after(dialog); }
      list.textContent = '';
      draft = new Set(select.selectedOptions);
      Array.from(select.options).forEach(function (option) {
        if (option.disabled || option.hidden || !option.value) { return; }
        var row = button(option.text, 'choice', function () {
          if (!multiple) { choose(option.value); return; }
          if (draft.has(option)) {
            draft.delete(option);
          } else {
            draft.add(option);
          }
          row.setAttribute('aria-pressed', String(draft.has(option)));
        });
        row.setAttribute('aria-pressed', String(option.selected));
        list.append(row);
      });
      if (!multiple && select.value) {
        list.append(button(clearLabel, 'clear', function () { choose(''); }));
      }
      var active = list.querySelector('[aria-pressed="true"]') || list.firstElementChild || close;
      active.autofocus = true;
      dialog.showModal();
      active.focus();
    }
    function choose(value) {
      dialog.close();
      if (select.value === value) { return; }
      select.value = value;
      selectionChanged();
    }
    function selectionChanged() {
      select.dispatchEvent(new Event('input', { bubbles: true }));
      select.dispatchEvent(new Event('change', { bubbles: true }));
    }
  }

  function setupSchedule(select) {
    if (!window.Intl || !Intl.DateTimeFormat) { return; }
    var fa = select.matches(':lang(fa)');
    var locale = fa ? 'fa-IR-u-ca-gregory' : 'en-US';
    function format(options) {
      options.timeZone = select.dataset.scheduleZone;
      return new Intl.DateTimeFormat(locale, options).format;
    }
    var days = [];
    try {
      var full = format({weekday: 'long', month: 'long', day: 'numeric', year: 'numeric'});
      var weekday = format({weekday: 'short'});
      var number = format({day: 'numeric'});
      var month = format({month: 'short'});
      var clock = format({hour: 'numeric', minute: '2-digit', hour12: !fa});
      Array.from(select.options).forEach(function (option) {
        if (!option.value) { return; }
        var date = new Date(Number(option.value) * 1000);
        var title = full(date);
        var day = days[days.length - 1];
        if (!day || day.title !== title) {
          day = {title: title, weekday: weekday(date), number: number(date), month: month(date), times: []};
          days.push(day);
        }
        day.times.push({option: option, text: clock(date)});
      });
    } catch (error) { return; } // Keep the native control if the browser lacks this time zone.
    if (!days.length) { return; }

    function add(parent, tag, className, text) {
      var item = document.createElement(tag);
      item.className = className;
      if (text) { item.textContent = text; }
      if (tag === 'button') { item.type = 'button'; }
      parent.appendChild(item);
      return item;
    }
    var box = document.createElement('div');
    box.className = 'mrnf-schedule';
    box.tabIndex = -1;
    box.setAttribute('role', 'group');
    var label = select.labels[0];
    box.setAttribute('aria-label', label.textContent);
    var row = add(box, 'div', 'mrnf-dates');
    var prev = add(row, 'button', 'mrnf-arrow', '‹');
    var strip = add(row, 'div', 'mrnf-days');
    var next = add(row, 'button', 'mrnf-arrow', '›');
    prev.setAttribute('aria-label', fa ? 'روزهای قبل' : 'Earlier dates');
    next.setAttribute('aria-label', fa ? 'روزهای بعد' : 'Later dates');
    var heading = add(box, 'div', 'mrnf-day-title');
    heading.setAttribute('aria-live', 'polite');
    var grid = add(box, 'div', 'mrnf-hours');
    var footer = add(box, 'div', 'mrnf-selection');
    var summary = add(footer, 'span', '');
    summary.setAttribute('role', 'status');
    var clear = add(footer, 'button', 'mrnf-clear', fa ? 'پاک کردن' : 'Clear');
    var current = 0;
    var start = 0;
    var size = 5;

    function choose(value) {
      if (select.value === value) { return; }
      select.value = value;
      select.dispatchEvent(new Event('input', {bubbles: true}));
      select.dispatchEvent(new Event('change', {bubbles: true}));
    }
    function highlight() {
      Array.from(grid.children).forEach(function (button) {
        button.setAttribute('aria-pressed', String(button.value === select.value));
      });
      summary.textContent = select.value ? '✓ ' + select.selectedOptions[0].text : (select.required ? '' : select.options[0].text);
      clear.hidden = !select.value;
      footer.hidden = !select.value && select.required;
    }
    function paint(focus) {
      strip.textContent = '';
      prev.disabled = start === 0;
      next.disabled = start + size >= days.length;
      days.slice(start, start + size).forEach(function (day, offset) {
        var button = add(strip, 'button', 'mrnf-day');
        button.setAttribute('aria-label', day.title);
        button.setAttribute('aria-pressed', String(current === start + offset));
        add(button, 'span', '', day.weekday);
        add(button, 'strong', '', day.number);
        add(button, 'span', '', day.month);
        button.onclick = function () { openDay(start + offset); };
      });
      heading.textContent = days[current].title;
      grid.textContent = '';
      days[current].times.forEach(function (slot) {
        var button = add(grid, 'button', '', slot.text);
        button.value = slot.option.value;
        button.setAttribute('aria-label', slot.option.text);
        button.onclick = function () { choose(button.value); };
      });
      highlight();
      if (focus) { strip.children[current - start].focus({preventScroll: true}); }
    }
    function openDay(index) {
      if (index !== current) {
        current = index;
        choose('');
      }
      paint(true);
    }
    prev.onclick = function () { start = Math.max(0, start - size); openDay(start); };
    next.onclick = function () { start += size; openDay(start); };
    clear.onclick = function () { choose(''); grid.firstChild.focus(); };
    function restore() {
      current = Math.max(0, days.findIndex(function (day) {
        return day.times.some(function (slot) { return slot.option.selected; });
      }));
      start = Math.floor(current / size) * size;
      paint(false);
    }
    select.after(box);
    restore();
    select.hidden = true;
    label.removeAttribute('for');
    label.onclick = function () { strip.children[current - start].focus(); };
    select.mrnfSyncPicker = restore;
    select.addEventListener('invalid', function (event) { event.preventDefault(); });
    select.addEventListener('change', function () {
      highlight();
      if (select.value) {
        var field = select.closest('[data-mrnf-field]');
        field.classList.remove('is-invalid');
        field.querySelector('.mrnf-field__error').textContent = '';
        box.removeAttribute('aria-invalid');
        box.removeAttribute('aria-describedby');
      }
    });
    select.form.addEventListener('reset', function () { window.setTimeout(restore, 0); });
    window.addEventListener('pageshow', restore);
    if (window.ResizeObserver) {
      new ResizeObserver(function () {
        var count = box.clientWidth < 400 ? 3 : 5;
        if (count === size) { return; }
        size = count;
        start = Math.floor(current / size) * size;
        paint(false);
      }).observe(box);
    }
  }

  document.querySelectorAll('[data-mrnf-form] select[data-schedule-zone]').forEach(setupSchedule);
  document.querySelectorAll('[data-mrnf-form] select[data-mrnf-picker="dialog"]').forEach(setupPicker);
  document.querySelectorAll('[data-mrnf-form]').forEach(function (form) {
    var initialNotice = form.querySelector('.mrnf-form__notice');
    var noticeClose = initialNotice.querySelector('.mrnf-form__notice-close');
    var actions = form.querySelector('.mrnf-form__actions');
    if (actions) { actions.before(initialNotice); }
    noticeClose.addEventListener('click', function () {
      initialNotice.hidden = true;
      form.querySelector('.mrnf-submit').focus();
    });
    if (!initialNotice.hidden && initialNotice.classList.contains('is-success')) {
      showNotice(form, initialNotice.querySelector('.mrnf-form__notice-text').textContent, 'success');
    }
    function clearConfirmation() {
      if (initialNotice.classList.contains('is-success')) { initialNotice.hidden = true; }
    }
    form.addEventListener('input', clearConfirmation);
    form.addEventListener('change', clearConfirmation);

    updateConditions(form);
    var sms = setupSms(form);
    var submitting = false;
    form.addEventListener('input', function () { updateConditions(form); });
    form.addEventListener('change', function () { updateConditions(form); });

    form.addEventListener('submit', function (event) {
      if (typeof window.fetch !== 'function') {
        return;
      }
      event.preventDefault();
      if (submitting) { return; }
      clearConfirmation();
      clearErrors(form);
      updateConditions(form);

      var relatedErrors = relatedRequirementErrors(form);
      if (Object.keys(relatedErrors).length) {
        showErrors(form, relatedErrors);
        return;
      }

      if (!form.checkValidity()) {
        var invalid = form.querySelector('input:invalid, select:invalid, textarea:invalid');
        if (invalid && invalid.mrnfSyncPicker) {
          var errors = {};
          errors[invalid.closest('[data-mrnf-field]').dataset.mrnfField] = invalid.validationMessage;
          showErrors(form, errors);
        } else {
          form.reportValidity();
        }
        return;
      }
      if (sms && !sms.ready()) { return; }

      var button = form.querySelector('.mrnf-submit');
      if (button.disabled) { return; }
      var label = button.querySelector('span');
      var original = label.textContent;
      button.disabled = true;
      submitting = true;
      label.textContent = mrnfFrontend.processing;

      refreshNonce(form).then(function () {
        if (form.dataset.ajax !== '1') {
          window.HTMLFormElement.prototype.submit.call(form);
          return null;
        }

        return window.fetch(mrnfFrontend.restUrl + form.dataset.mrnfForm + '/submit', {
          method: 'POST',
          body: new FormData(form),
          credentials: 'same-origin',
          cache: 'no-store',
          headers: { 'Accept': 'application/json' }
        }).then(responseData);
      }).then(function (data) {
        if (!data) {
          return;
        }
        form.reset();
        if (sms) { sms.reset(); }
        updateConditions(form);
        showNotice(form, data.message, 'success');
        if (data.redirect) {
          window.setTimeout(function () { window.location.assign(data.redirect); }, 500);
        }
        form.dispatchEvent(new CustomEvent('mrnf:success', { detail: data, bubbles: true }));
      }).catch(function (error) {
        showNotice(form, error.message || mrnfFrontend.network, 'error');
        showErrors(form, error.fields);
        form.dispatchEvent(new CustomEvent('mrnf:error', { detail: error, bubbles: true }));
      }).finally(function () {
        submitting = false;
        button.disabled = false;
        label.textContent = original;
      });
    });
  });
}());

document.addEventListener('click', function (event) {
  const trigger = event.target.closest('.mrnf-booking > a');
  if (!trigger || event.ctrlKey || event.metaKey || event.shiftKey) return;
  const panel = trigger.nextElementSibling;
  if (!panel.showModal) return;
  event.preventDefault();
  const frame = panel.querySelector('iframe');
  panel.querySelector('button').onclick = () => panel.close();
  panel.onclick = function (e) {
    if (e.target !== panel) return;
    const rect = panel.getBoundingClientRect();
    if (e.clientX < rect.left || e.clientX > rect.right || e.clientY < rect.top || e.clientY > rect.bottom) panel.close();
  };
  panel.onclose = function () {
    frame.removeAttribute('src');
    trigger.focus({ preventScroll: true });
  };
  panel.showModal();
  frame.src = frame.dataset.calendar;
});
