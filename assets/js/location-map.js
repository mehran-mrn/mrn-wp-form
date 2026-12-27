(function () {
  'use strict';

  let loading;
  async function ready() {
    const maps = window.google.maps;
    if (!maps.Geocoder) await maps.importLibrary('geocoding');
    return maps;
  }

  function load() {
    if (window.google?.maps?.Map) return ready();
    if (!mrnfLocation.key) return Promise.reject(new Error(mrnfLocation.noKey));
    if (loading) return loading;

    loading = new Promise((resolve, reject) => {
      const callback = 'mrnfLocationMapReady';
      const url = new URL('https://maps.googleapis.com/maps/api/js');
      url.search = new URLSearchParams({ key: mrnfLocation.key, loading: 'async', callback });
      const script = document.createElement('script');
      script.async = true;
      script.src = url.href;
      const timer = window.setTimeout(fail, 15000);
      function fail() {
        window.clearTimeout(timer);
        window[callback] = () => {};
        script.remove();
        reject(new Error(mrnfLocation.mapError));
      }
      script.onerror = fail;
      window[callback] = () => {
        window.clearTimeout(timer);
        delete window[callback];
        ready().then(resolve, reject);
      };
      document.head.append(script);
    }).catch(error => {
      loading = undefined;
      throw error;
    });
    return loading;
  }

  async function create(container, config, gestureHandling = 'cooperative') {
    const maps = await load();
    const map = new maps.Map(container, {
      center: config.center || { lat: 0, lng: 0 },
      zoom: config.center ? 12 : 2,
      streetViewControl: false,
      fullscreenControl: false,
      mapTypeControl: false,
      clickableIcons: false,
      gestureHandling
    });
    const bounds = new maps.LatLngBounds();
    config.allowed.flat().concat(config.meetings.map(meeting => meeting.point)).forEach(point => bounds.extend(point));
    if (!bounds.isEmpty()) map.fitBounds(bounds, 28);
    return { maps, map, bounds };
  }

  function coverage(view, config) {
    const createPolygon = (paths, color, zIndex) => new view.maps.Polygon({
      map: view.map, paths, clickable: false, geodesic: false, zIndex,
      fillColor: color, fillOpacity: 0.28, strokeColor: color, strokeOpacity: 0.85, strokeWeight: 2
    });
    return config.allowed.map(paths => createPolygon(paths, '#167344', 1))
      .concat(config.excluded.map(paths => createPolygon(paths, '#3f4650', 2)));
  }

  function pin(view, point, text) {
    const overlay = new view.maps.OverlayView();
    const element = document.createElement('span');
    element.className = 'mrnf-location__pin';
    element.textContent = text || '●';
    element.setAttribute('aria-hidden', 'true');
    overlay.onAdd = () => overlay.getPanes().overlayLayer.append(element);
    overlay.onRemove = () => element.remove();
    overlay.draw = () => {
      const position = overlay.getProjection().fromLatLngToDivPixel(new view.maps.LatLng(point));
      if (position) {
        element.style.left = position.x + 'px';
        element.style.top = position.y + 'px';
      }
    };
    overlay.setMap(view.map);
    return overlay;
  }

  async function search(view, address, country) {
    if (typeof window.mrnfAddressSearch === 'function') {
      return window.mrnfAddressSearch(address, country, view.bounds);
    }
    const geocoder = new view.maps.Geocoder();
    const reversed = address.match(/^([^0-9,]+?)\s+(\d+[a-z]?)$/i);
    const request = { address: reversed ? reversed[2] + ' ' + reversed[1] : address };
    if (country) request.componentRestrictions = { country };
    if (!view.bounds.isEmpty()) request.bounds = view.bounds;
    const response = await geocoder.geocode(request);
    return response.results.slice(0, 5);
  }

  window.mrnfLocationMap = { load, create, coverage, pin, search };
}());
