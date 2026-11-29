// ============================================================
// File: assets/js/tracking.js — V4
// Reads device_data.php (top-level path, tank from settings)
// ============================================================
(function () {
    'use strict';

    const MIN_DISTANCE_M         = 50;    // Record every 50m of riding so short hops always log
    const MIN_MOVED_FOR_TIME_M   = 15;    // Avoid logging 0m rows while parked
    const MIN_INTERVAL_MS        = 30000; // Fallback interval while moving slowly
    const IOT_ONLINE_MAX_AGE_MS  = 75000; // Tolerate brief ThingSpeak jitter mid-ride
    const IOT_POLL_MS            = 20000;

    let lastSent        = null;
    let lastFuelPct     = null;
    let iotOnline       = false;
    let gpsErrorMsg     = '';
    let segmentsSaved   = 0;
    let deviceDbId      = null;
    let deviceLoaded    = false;
    let watchId         = null;
    let pollTimer       = null;

    function updateRecorderStatus(customText) {
        const el = document.getElementById('tripRecorderStatus');
        if (!el) return;
        if (customText) {
            el.textContent = customText;
            return;
        }
        if (gpsErrorMsg) {
            el.style.color = '#ef4444';
            el.textContent = '⚠ GPS blocked/unavailable: ' + gpsErrorMsg + ' (HTTPS & Location permission required)';
        } else if (!iotOnline) {
            el.style.color = '#eab308';
            el.textContent = '⏸ Trip recording paused — ESP32 is offline.';
        } else if (lastSent) {
            el.style.color = '#22c55e';
            el.textContent = `● Recording active (ESP32 Online · ${segmentsSaved} point(s) saved this session)`;
        } else {
            el.style.color = '#3b82f6';
            el.textContent = '● ESP32 Online — waiting for GPS lock…';
        }
    }

    function distanceM(lat1, lng1, lat2, lng2) {
        const R = 6371000;
        const toRad = d => d * Math.PI / 180;
        const dLat = toRad(lat2 - lat1);
        const dLng = toRad(lng2 - lng1);
        const a = Math.sin(dLat/2)**2
                + Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLng/2)**2;
        return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a));
    }

    async function refreshDeviceAndFuel() {
        try {
            const res = await fetch('device_data.php', { cache: 'no-store' });
            const data = await res.json();
            if (!res.ok || !data._device) {
                iotOnline = false;
                lastSent = null;
                return false;
            }
            deviceDbId = data._device.id;
            deviceLoaded = true;
            const pct = parseFloat(data.field1);
            if (Number.isFinite(pct)) lastFuelPct = pct;

            const ageMs = data.created_at ? (Date.now() - new Date(data.created_at).getTime()) : Infinity;
            const wasOnline = iotOnline;
            iotOnline = Number.isFinite(ageMs) && ageMs <= IOT_ONLINE_MAX_AGE_MS;
            if (!iotOnline) {
                lastSent = null; // Reset anchor when IoT is off
            } else if (!wasOnline && !lastSent && navigator.geolocation) {
                // Capture immediate starting point once ESP32 comes online
                navigator.geolocation.getCurrentPosition(onPosition, () => {}, {
                    enableHighAccuracy: true, maximumAge: 10000, timeout: 10000
                });
            }
            updateRecorderStatus();
            return iotOnline;
        } catch (e) {
            iotOnline = false;
            updateRecorderStatus();
            console.warn('tracking.js: device_data fetch failed', e);
            return false;
        }
    }

    async function sendSegment(lat, lng) {
        if (!deviceLoaded || !iotOnline) {
            const ok = await refreshDeviceAndFuel();
            if (!ok) return;
        }
        if (lastFuelPct === null || !iotOnline) return;
        const body = new URLSearchParams({
            device_id:       String(deviceDbId),
            fuel_percentage: String(lastFuelPct),
            gps_lat:         String(lat),
            gps_lng:         String(lng),
        });
        try {
            const res = await fetch('track.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString(),
                keepalive: true,
            });
            if (res.status === 401) {
                stopTracking();
                updateRecorderStatus('⚠ Session ended — please log in again to record trips.');
                return;
            }
            const data = await res.json();
            if (data && data.reason === 'device_offline') {
                iotOnline = false;
                lastSent = null;
                updateRecorderStatus();
            } else if (res.ok && data && data.status === 'ok') {
                segmentsSaved++;
                updateRecorderStatus();
            } else if (!res.ok) {
                console.warn('tracking.js: rejected', data);
            }
        } catch (e) {
            console.warn('tracking.js: POST failed', e);
        }
    }

    function shouldSend(lat, lng) {
        const now = Date.now();
        if (!lastSent) return true;
        const moved   = distanceM(lastSent.lat, lastSent.lng, lat, lng);
        const elapsed = now - lastSent.ts;
        return moved >= MIN_DISTANCE_M || (elapsed >= MIN_INTERVAL_MS && moved >= MIN_MOVED_FOR_TIME_M);
    }

    function onPosition(pos) {
        gpsErrorMsg = '';
        if (!iotOnline) { updateRecorderStatus(); return; } // Do not record GPS trips when ESP32 IoT is offline
        const lat = pos.coords.latitude, lng = pos.coords.longitude;
        if (!shouldSend(lat, lng)) { updateRecorderStatus(); return; }
        lastSent = { lat, lng, ts: Date.now() };
        updateRecorderStatus();
        sendSegment(lat, lng);
    }

    function startTracking() {
        if (watchId !== null) return;
        if (!navigator.geolocation) {
            gpsErrorMsg = 'Geolocation unsupported';
            updateRecorderStatus();
            return;
        }
        if (window.location.protocol !== 'https:' && window.location.hostname !== 'localhost' && window.location.hostname !== '127.0.0.1') {
            gpsErrorMsg = 'Site must be opened over HTTPS';
            updateRecorderStatus();
        }
        refreshDeviceAndFuel();
        if (!pollTimer) pollTimer = setInterval(refreshDeviceAndFuel, IOT_POLL_MS);
        watchId = navigator.geolocation.watchPosition(
            onPosition,
            (err) => {
                gpsErrorMsg = err.message || 'Location denied';
                updateRecorderStatus();
                console.warn('tracking.js: geo error', err);
            },
            { enableHighAccuracy: true, maximumAge: 5000, timeout: 15000 }
        );
    }

    function flushCurrentPositionOnReturn() {
        if (document.hidden || watchId === null || !navigator.geolocation) return;
        refreshDeviceAndFuel().then((ok) => {
            if (!ok) return;
            navigator.geolocation.getCurrentPosition(onPosition, () => {}, {
                enableHighAccuracy: true, maximumAge: 5000, timeout: 10000
            });
        });
    }
    document.addEventListener('visibilitychange', flushCurrentPositionOnReturn);
    window.addEventListener('focus', flushCurrentPositionOnReturn);
    function stopTracking() {
        if (watchId !== null) { navigator.geolocation.clearWatch(watchId); watchId = null; }
        if (pollTimer !== null) { clearInterval(pollTimer); pollTimer = null; }
    }

    function initBackgroundTracking() {
        // Record automatically across all pages whenever logged in (only saves while ESP32 IoT is online)
        const mainApp = document.getElementById('mainApp');
        const checkAndRun = () => {
            const loggedIn = document.body.classList.contains('logged-in')
                || (mainApp && mainApp.classList.contains('active'));
            if (loggedIn) startTracking();
            else stopTracking();
        };
        if (mainApp) {
            const mo = new MutationObserver(checkAndRun);
            mo.observe(mainApp, { attributes: true, attributeFilter: ['class'] });
        }
        checkAndRun();
    }

    document.addEventListener('DOMContentLoaded', initBackgroundTracking);
})();