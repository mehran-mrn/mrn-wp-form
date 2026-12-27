(function () {
  'use strict';

  document.querySelectorAll('[data-mrnf-location]').forEach(root => {
    const config = JSON.parse(root.dataset.mrnfLocation);
    const form = root.closest('form');
    const get = name => root.querySelector('[data-location-' + name + ']');
    const address = get('address');
    const status = get('status');
    const value = get('value');
    const meeting = get('meeting');
    const confirmButton = get('confirm');
    const clearButton = get('clear');
    const results = get('results');
    let view;
    let opening;
    let marker;
    let candidate;
    let accepted = false;
    let checkVersion = 0;
    let searchVersion = 0;
    let timer;

    function dismiss() {
      clearTimeout(timer);
      ++searchVersion;
      results.hidden = true;
      results.replaceChildren();
    }

    function setValue(next) {
      value.value = next;
      value.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function showMeetings(meetings) {
      config.meetings = meetings;
      const selected = meeting.value;
      meeting.replaceChildren(new Option(mrnfLocation.selectMeeting, ''));
      meetings.forEach(item => meeting.add(new Option(item.label, item.id)));
      meeting.value = meetings.some(item => item.id === selected) ? selected : '';
      get('meetings').hidden = !meetings.length;
    }

    function clear() {
      ++checkVersion;
      dismiss();
      candidate = undefined;
      accepted = false;
      setValue('');
      marker?.setMap(null);
      marker = undefined;
      meeting.value = '';
      confirmButton.hidden = true;
      clearButton.hidden = true;
      get('center').hidden = false;
      status.textContent = '';
    }

    function openMap() {
      get('map-panel').hidden = false;
      get('open').hidden = true;
      if (view) return Promise.resolve(view);
      if (opening) return opening;
      opening = mrnfLocationMap.create(get('map'), config).then(result => {
        view = result;
        mrnfLocationMap.coverage(view, config);
        view.map.addListener('click', event => {
          if (event.latLng) choosePin(event.latLng.toJSON());
        });
        return view;
      }).catch(() => {
        get('map-panel').hidden = true;
        get('open').hidden = false;
        status.textContent = mrnfLocation.mapError;
        return null;
      }).finally(() => { opening = undefined; });
      return opening;
    }

    async function check(save = false) {
      if (!candidate) return;
      const version = ++checkVersion;
      const choice = candidate;
      setValue('');
      confirmButton.disabled = true;
      confirmButton.hidden = false;
      clearButton.hidden = false;
      get('center').hidden = true;
      status.textContent = mrnfLocation.checking;
      try {
        const key = root.closest('[data-mrnf-field]').dataset.mrnfField;
        const response = await fetch(mrnfLocation.restUrl + form.dataset.mrnfForm + '/location/' + encodeURIComponent(key), {
          method: 'POST',
          cache: 'no-store',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(choice)
        });
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (version !== checkVersion) return;
        showMeetings(data.meetings);
        accepted = data.accepted === true;
        confirmButton.hidden = !accepted || save;
        status.textContent = accepted ? (save ? mrnfLocation.confirmed : mrnfLocation.accepted) : mrnfLocation.outside;
        if (accepted && save) setValue(JSON.stringify(choice));
      } catch {
        if (version !== checkVersion) return;
        accepted = false;
        status.textContent = mrnfLocation.checkError;
      } finally {
        if (version === checkVersion) confirmButton.disabled = false;
      }
    }

    function choosePin(point, label = '') {
      dismiss();
      address.value = label;
      meeting.value = '';
      marker?.setMap(null);
      marker = mrnfLocationMap.pin(view, point);
      candidate = { mode: 'pin', point, label };
      accepted = false;
      check();
    }

    async function search(manual = false) {
      const query = address.value.trim();
      if (!query) { address.focus(); return; }
      clear();
      const version = ++searchVersion;
      const map = await openMap();
      if (!map || version !== searchVersion) return;
      status.textContent = mrnfLocation.searching;
      try {
        const matches = await mrnfLocationMap.search(map, query, config.country);
        if (version !== searchVersion) return;
        results.replaceChildren();
        results.hidden = !matches.length;
        status.textContent = matches.length ? '' : mrnfLocation.noAddress;
        matches.forEach(match => {
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'mrnf-location__button';
          button.textContent = match.formatted_address;
          button.addEventListener('click', () => {
            const point = match.geometry.location.toJSON();
            map.map.setCenter(point);
            map.map.setZoom(17);
            choosePin(point, match.formatted_address);
          });
          results.append(button);
        });
        if (manual) results.querySelector('button')?.focus();
      } catch {
        if (version === searchVersion) status.textContent = mrnfLocation.noAddress;
      }
    }

    showMeetings(config.meetings);
    get('open').addEventListener('click', openMap);
    get('center').addEventListener('click', () => {
      if (view) choosePin(view.map.getCenter().toJSON());
    });
    get('search').addEventListener('click', () => search(true));
    address.addEventListener('input', () => {
      clear();
      if (address.value.trim().length >= 3) timer = setTimeout(search, 400);
    });
    root.addEventListener('keydown', event => {
      if (event.key === 'Escape' && (!results.hidden || event.target === address)) {
        dismiss();
        status.textContent = '';
        address.focus();
      }
      if (!['ArrowDown', 'ArrowUp'].includes(event.key) || results.hidden) return;
      if (event.target !== address && !results.contains(event.target)) return;
      event.preventDefault();
      const items = [address, ...results.querySelectorAll('button')];
      const step = event.key === 'ArrowDown' ? 1 : -1;
      items[(items.indexOf(event.target) + step + items.length) % items.length].focus();
    });
    address.addEventListener('keydown', event => {
      if (event.key === 'Enter' && !event.isComposing) {
        event.preventDefault();
        event.stopPropagation();
        if (results.hidden) search(true);
        else results.querySelector('button')?.click();
      }
    });
    meeting.addEventListener('change', () => {
      const id = meeting.value;
      clear();
      if (!id) return;
      address.value = '';
      meeting.value = id;
      candidate = { mode: 'meeting', id };
      const selected = config.meetings.find(item => item.id === id);
      if (view && selected) {
        view.map.panTo(selected.point);
        marker = mrnfLocationMap.pin(view, selected.point);
      }
      check();
    });
    confirmButton.addEventListener('click', () => check(true));
    clearButton.addEventListener('click', () => { address.value = ''; clear(); });
    form.addEventListener('reset', clear);
    form.addEventListener('submit', event => {
      if (root.closest('[data-mrnf-field]').hidden || value.value || !candidate) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      if (accepted) status.textContent = mrnfLocation.accepted;
      (confirmButton.hidden ? (get('meetings').hidden ? address : meeting) : confirmButton).focus();
    }, true);
  });
}());
