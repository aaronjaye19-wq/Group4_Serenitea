/**
 * Checkout helpers: (1) Philippine phone-number input rules, (2) map picker modal.
 * Map = Leaflet + OpenStreetMap tiles; addresses come from OSM Nominatim (all free, no API key).
 */
(function () {
    'use strict';

    /* ---------- 1. Phone number: 09XXXXXXXXX (11 digits) or +639XXXXXXXXX ---------- */
    var phone = document.getElementById('checkout-phone');
    var PHONE_RE = /^(09\d{9}|\+?639\d{9})$/;

    function cleanPhone(value) {
        var v = value.replace(/[^\d+]/g, '');
        var plus = v.charAt(0) === '+';
        v = v.replace(/\+/g, '');
        var max = plus ? 12 : (v.indexOf('63') === 0 ? 12 : 11); // digits allowed
        v = v.slice(0, max);
        return (plus ? '+' : '') + v;
    }

    function checkPhone() {
        if (!phone) return;
        phone.setCustomValidity(
            phone.value === '' || PHONE_RE.test(phone.value)
                ? ''
                : 'Enter a valid Philippine mobile number: 09XXXXXXXXX (11 digits) or +639XXXXXXXXX.'
        );
    }

    if (phone) {
        phone.addEventListener('input', function () {
            var cleaned = cleanPhone(phone.value);
            if (cleaned !== phone.value) phone.value = cleaned;
            checkPhone();
        });
        phone.value = cleanPhone(phone.value);
        checkPhone();
    }

    /* ---------- 2. Map picker modal ---------- */
    var openBtn = document.getElementById('open-map-btn');
    var modal = document.getElementById('map-modal');
    if (!openBtn || !modal || typeof L === 'undefined') {
        if (openBtn && typeof L === 'undefined') openBtn.style.display = 'none'; // map library failed to load
        return;
    }

    var address = document.getElementById('checkout-address');
    var confirmBtn = document.getElementById('map-confirm-btn');
    var selectedBox = document.getElementById('map-selected');
    var searchInput = document.getElementById('map-search-input');
    var CEBU = [10.3157, 123.8854];
    var NOMINATIM = 'https://nominatim.openstreetmap.org';
    var map = null, marker = null, pickedAddress = '', reqId = 0;

    var pinIcon = L.icon({
        iconUrl: 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/images/marker-icon.png',
        iconRetinaUrl: 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/images/marker-icon-2x.png',
        shadowUrl: 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/images/marker-shadow.png',
        iconSize: [25, 41], iconAnchor: [12, 41], popupAnchor: [1, -34], shadowSize: [41, 41]
    });

    function setSelected(text, ok) {
        pickedAddress = ok ? text : '';
        selectedBox.textContent = text;
        confirmBtn.disabled = !ok;
    }

    // Turns a pin position into a readable address (reverse geocoding).
    function reverseGeocode(lat, lng) {
        var id = ++reqId;
        setSelected('Finding address…', false);
        fetch(NOMINATIM + '/reverse?format=jsonv2&addressdetails=1&zoom=18&accept-language=en&lat=' + lat + '&lon=' + lng)
            .then(function (r) { if (!r.ok) throw new Error('bad response'); return r.json(); })
            .then(function (data) {
                if (id !== reqId) return; // a newer click replaced this request
                if (data && data.display_name) setSelected(data.display_name, true);
                else setSelected('No address found here. Try another spot.', false);
            })
            .catch(function () {
                if (id !== reqId) return;
                setSelected('Could not load the address. Check your connection and try again.', false);
            });
    }

    function placePin(lat, lng, zoomTo) {
        if (!marker) {
            marker = L.marker([lat, lng], { draggable: true, icon: pinIcon }).addTo(map);
            marker.on('dragend', function () {
                var p = marker.getLatLng();
                reverseGeocode(p.lat, p.lng);
            });
        } else {
            marker.setLatLng([lat, lng]);
        }
        if (zoomTo) map.setView([lat, lng], zoomTo);
        reverseGeocode(lat, lng);
    }

    function initMap() {
        if (map) { map.invalidateSize(); return; }
        map = L.map('map-canvas').setView(CEBU, 13);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
        }).addTo(map);
        map.on('click', function (e) { placePin(e.latlng.lat, e.latlng.lng, null); });
    }

    function searchPlace() {
        var q = searchInput.value.trim();
        if (!q) return;
        setSelected('Searching…', false);
        fetch(NOMINATIM + '/search?format=jsonv2&limit=1&countrycodes=ph&accept-language=en&q=' + encodeURIComponent(q))
            .then(function (r) { if (!r.ok) throw new Error('bad response'); return r.json(); })
            .then(function (res) {
                if (!res.length) { setSelected('No results found. Try a different search.', false); return; }
                placePin(parseFloat(res[0].lat), parseFloat(res[0].lon), 17);
            })
            .catch(function () { setSelected('Search failed. Check your connection and try again.', false); });
    }

    function useMyLocation() {
        if (!navigator.geolocation) { setSelected('Your browser does not support location.', false); return; }
        setSelected('Getting your location…', false);
        navigator.geolocation.getCurrentPosition(
            function (pos) { placePin(pos.coords.latitude, pos.coords.longitude, 18); },
            function () { setSelected('Location access was denied. Search or tap the map instead.', false); },
            { enableHighAccuracy: true, timeout: 10000 }
        );
    }

    function openModal() {
        modal.hidden = false;
        document.body.classList.add('map-open');
        initMap();
        setTimeout(function () { map.invalidateSize(); }, 50); // modal was hidden, so recalc map size
        searchInput.focus();
    }

    function closeModal() {
        modal.hidden = true;
        document.body.classList.remove('map-open');
        openBtn.focus();
    }

    openBtn.addEventListener('click', openModal);
    modal.addEventListener('click', function (e) {
        if (e.target.hasAttribute('data-map-close')) closeModal();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !modal.hidden) closeModal();
    });
    document.getElementById('map-search-btn').addEventListener('click', searchPlace);
    document.getElementById('map-locate-btn').addEventListener('click', useMyLocation);
    searchInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); searchPlace(); }
    });
    confirmBtn.addEventListener('click', function () {
        if (!pickedAddress) return;
        address.value = pickedAddress; // auto-fill the delivery address
        address.dispatchEvent(new Event('input', { bubbles: true }));
        closeModal();
    });
})();
