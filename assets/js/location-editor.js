(function () {
  'use strict';

  window.mrnfLocationEditor = function (root, field, sync, labels) {
    const config = field.location || { center: null, country: '', allowed: [], excluded: [], meetings: [] };
    const saved = () => { field.location = config; sync(); };
    root.className = 'mrnf-location-editor';

    function element(tag, text, parent = root) {
      const node = document.createElement(tag);
      if (text) node.textContent = text;
      parent.append(node);
      return node;
    }

    function button(text, action, parent = root) {
      const node = element('button', text, parent);
      node.type = 'button';
      node.className = 'mrnf-location__button';
      node.addEventListener('click', action);
      return node;
    }

    element('p', labels.locationHelp);
    const open = button(labels.openMap, openMap);
    const modal = typeof document.createElement('dialog').showModal === 'function';
    const editor = element(modal ? 'dialog' : 'div');
    editor.className = 'mrnf-coverage-map';
    editor.hidden = !modal;
    const headingId = 'mrnf-coverage-title-' + field.id;
    const header = element('div', '', editor);
    header.className = 'mrnf-coverage-map__header';
    element('h2', labels.coverageMap, header).id = headingId;
    editor.setAttribute('aria-labelledby', headingId);
    if (modal) open.setAttribute('aria-haspopup', 'dialog');
    button(labels.closeMap, closeMap, header);
    const searchRow = element('div', '', editor);
    searchRow.className = 'mrnf-location__row';
    const searchInput = element('input', '', searchRow);
    searchInput.placeholder = labels.mapSearch;
    searchInput.setAttribute('aria-label', labels.mapSearch);
    button(labels.findAddress, search, searchRow);
    searchInput.addEventListener('keydown', event => {
      if (event.key === 'Enter') { event.preventDefault(); search(); }
    });
    const tools = element('div', '', editor);
    tools.className = 'mrnf-location__row';
    const actions = [
      button(labels.drawAllowed, () => start('allowed'), tools),
      button(labels.drawExcluded, () => start('excluded'), tools),
      button(labels.addMeeting, () => start('meetings'), tools)
    ];
    const finish = button(labels.finishShape, finishRing, tools);
    const undo = button(labels.undoCorner, () => { corners.pop(); drawPreview(); }, tools);
    const cancel = button(labels.cancelDrawing, () => end(), tools);
    const meetingLabel = element('input', '', editor);
    meetingLabel.maxLength = 220;
    meetingLabel.placeholder = labels.meetingLabel;
    meetingLabel.setAttribute('aria-label', labels.meetingLabel);
    meetingLabel.addEventListener('keydown', event => {
      if (event.key === 'Enter') event.preventDefault();
    });
    const mapContainer = element('div', '', editor);
    mapContainer.className = 'mrnf-location__map';
    const status = element('p', '', editor);
    status.className = 'mrnf-location__status';
    status.setAttribute('role', 'status');
    const openStatus = element('p');
    openStatus.className = 'mrnf-location__status';
    openStatus.setAttribute('role', 'status');
    const list = element('ul');
    let view;
    let mode;
    let corners = [];
    let drawings = [];
    let preview;
    let vertexPins = [];

    root.mrnfCanSave = () => {
      if (!mode) return true;
      openMap();
      status.textContent = mrnfLocation.finishFirst;
      cancel.focus();
      return false;
    };

    function redraw() {
      drawings.forEach(item => item.setMap(null));
      if (view) {
        drawings = mrnfLocationMap.coverage(view, config);
        drawings.push(...config.meetings.map((item, index) => mrnfLocationMap.pin(view, item.point, String(index + 1))));
      }
      list.replaceChildren();
      const labelsByKind = { allowed: mrnfLocation.allowedCount, excluded: mrnfLocation.excludedCount };
      ['allowed', 'excluded', 'meetings'].forEach(kind => {
        config[kind].forEach((item, index) => {
          const entry = element('li', kind === 'meetings' ? (index + 1) + '. ' + item.label : labelsByKind[kind] + ' ' + (index + 1), list);
          const remove = button(mrnfLocation.remove, () => {
            config[kind].splice(index, 1);
            saved();
            redraw();
          }, entry);
          remove.setAttribute('aria-label', mrnfLocation.remove + ' ' + entry.firstChild.textContent);
        });
      });
    }

    function drawPreview() {
      preview?.setMap(null);
      vertexPins.forEach(item => item.setMap(null));
      vertexPins = [];
      if (!corners.length) return;
      vertexPins = corners.map((point, index) => mrnfLocationMap.pin(view, point, String(index + 1)));
      preview = new view.maps.Polyline({
        path: corners, map: view.map, clickable: false, geodesic: false,
        strokeColor: mode === 'allowed' ? '#167344' : '#3f4650', strokeWeight: 3
      });
    }

    function updateActions() {
      finish.hidden = undo.hidden = mode !== 'allowed' && mode !== 'excluded';
      cancel.hidden = !mode;
      meetingLabel.hidden = mode !== 'meetings';
      actions.forEach(action => { action.disabled = !!mode; });
    }

    function start(kind) {
      mode = kind;
      updateActions();
      status.textContent = kind === 'meetings' ? labels.meetingHint : labels.drawHint;
      if (kind === 'meetings') meetingLabel.focus();
    }

    function end() {
      mode = undefined;
      corners = [];
      meetingLabel.value = '';
      status.textContent = '';
      drawPreview();
      updateActions();
    }

    function finishRing() {
      const origin = corners[0];
      const area = corners.slice(1, -1).reduce((sum, point, index) => {
        const next = corners[index + 2];
        return sum + (point.lng - origin.lng) * (next.lat - origin.lat) - (point.lat - origin.lat) * (next.lng - origin.lng);
      }, 0);
      if (corners.length < 3 || Math.abs(area) <= 1e-14) {
        status.textContent = mrnfLocation.threePoints;
        return;
      }
      config[mode].push(corners);
      config.center = view.map.getCenter().toJSON();
      saved();
      end();
      redraw();
    }

    function closeMap() {
      if (modal) {
        editor.close();
      } else {
        editor.hidden = true;
        open.focus();
      }
    }

    async function openMap() {
      if (modal) {
        if (!editor.open) editor.showModal();
      } else {
        editor.hidden = false;
      }
      if (view || mapContainer.hasAttribute('aria-busy')) return;
      openStatus.textContent = '';
      mapContainer.setAttribute('aria-busy', 'true');
      actions.forEach(action => { action.disabled = true; });
      try {
        await mrnfLocationMap.load();
        if (modal ? !editor.open : editor.hidden) return;
        view = await mrnfLocationMap.create(mapContainer, config, 'greedy');
        view.map.addListener('click', event => {
          if (!mode || !event.latLng) return;
          const raw = event.latLng.toJSON();
          const point = { lat: +raw.lat.toFixed(7), lng: +raw.lng.toFixed(7) };
          if (mode === 'meetings') {
            if (!meetingLabel.value.trim()) {
              status.textContent = mrnfLocation.meetingPrompt;
              meetingLabel.focus();
              return;
            }
            config.meetings.push({ id: 'meet_' + crypto.randomUUID(), point, label: meetingLabel.value.trim() });
            saved();
            end();
            redraw();
          } else if (corners.length < 500 && !corners.some(item => item.lat === point.lat && item.lng === point.lng)) {
            corners.push(point);
            drawPreview();
          }
        });
        redraw();
      } catch (error) {
        closeMap();
        openStatus.textContent = error.message || mrnfLocation.mapError;
      } finally {
        mapContainer.removeAttribute('aria-busy');
        updateActions();
      }
    }

    async function search() {
      if (!view || !searchInput.value.trim()) return;
      status.textContent = mrnfLocation.searching;
      try {
        const matches = await mrnfLocationMap.search(view, searchInput.value.trim(), config.country);
        if (!matches.length) throw new Error();
        view.map.setCenter(matches[0].geometry.location);
        view.map.setZoom(15);
        status.textContent = matches[0].formatted_address;
      } catch {
        status.textContent = mrnfLocation.noAddress;
      }
    }

    updateActions();
    redraw();
  };
}());
