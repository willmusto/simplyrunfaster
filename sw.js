/**
 * SimplyRunFaster â€” Service Worker
 *
 * Cache strategy:
 *   - App shell (CSS, JS, icons): cache-first
 *   - Plan pages (/plan, /): network-first, fallback to cache
 *   - Everything else: network-first, fallback to offline page
 */

// â”€â”€ IMPORTANT: bump CACHE_NAME on every deploy â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
// The activate event deletes all caches whose name differs from
// CACHE_NAME. If this string never changes, stale CSS/HTML stays
// cached indefinitely. Update to today's date (YYYYMMDD) before
// committing; the deploy checklist runs the cache-bump command.
const CACHE_NAME = 'srf-public-v2';
const OFFLINE_URL = '/app/offline';
// True only on this service worker's very FIRST install for the scope (no prior
// active worker). Used to gate clients.claim() in activate: we claim a fresh
// first load so Chrome marks the page installable (WebAPK), but we never claim
// on an update/deploy, which would swap the controller of an already-open
// authenticated page mid-session (see the activate comment below).
let isFirstInstall = false;

// â”€â”€ Install â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
self.addEventListener('install', function (event) {
    // On a first install there is no already-active worker; on an update,
    // self.registration.active is the outgoing worker. Read it now (before
    // skipWaiting) so activate can decide whether claiming is safe.
    isFirstInstall = !self.registration.active;
    event.waitUntil(
        caches.open(CACHE_NAME).then(() => self.skipWaiting())
    );
});

// â”€â”€ Activate â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
self.addEventListener('activate', function (event) {
    // Delete stale caches, then claim clients ONLY on the very first install.
    //
    // On an UPDATE (a deploy) we deliberately do NOT call self.clients.claim().
    // Claiming would swap the controller of an already-open, authenticated page
    // mid-session the instant a deploy lands; paired with the cache flush below
    // that produced stale "logged-out" navigations. Without claim on update,
    // open pages keep their current controller until the next natural
    // navigation/relaunch, and the active session is never interrupted.
    // skipWaiting() (in install) still makes the new SW take over on next launch.
    //
    // On a FIRST install there is no prior controller and no established session
    // to disrupt, so claiming is safe AND necessary: a fresh first load is
    // otherwise uncontrolled until the next navigation, which makes Chrome
    // withhold "Install app" (WebAPK) and offer only "Add to Home Screen".
    // Claiming brings that first page under control so Chrome marks it installable.
    event.waitUntil(
        caches.keys().then(function (keys) {
            return Promise.all(
                keys.filter(function (k) { return /^srf-/.test(k) && k !== CACHE_NAME; })
                    .map(function (k) { return caches.delete(k); })
            );
        }).then(function () {
            if (isFirstInstall) {
                return self.clients.claim();
            }
        })
    );
});

// â”€â”€ Message â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
self.addEventListener('message', function (event) {
    if (event.data && event.data.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }
});

// â”€â”€ Fetch â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
self.addEventListener('fetch', function(event) {
    const req=event.request;
    if (req.method !== 'GET') return;
    const url=new URL(req.url);
    if (url.origin !== self.location.origin) return;
    if (isStaticAsset(req.url)) {
        event.respondWith(publicAsset(req));
    } else {
        // Never store authenticated responses, even successful 200s.
        event.respondWith(networkOnly(req));
    }
});

self.addEventListener('push', function (event) {
    if (!event.data) return;

    let data;
    try {
        data = event.data.json();
    } catch (e) {
        data = { title: 'SimplyRunFaster', body: event.data.text() };
    }

    // Always-on (high-value) types stay on screen until the user taps them, which
    // also signals to Chrome that these notifications are intentional, not spam.
    const ALWAYS_ON = ['plan_approved', 'critical_flag', 'message_from_coach', 'message_from_athlete'];

    const options = {
        body:    data.body    || '',
        icon:    '/assets/icons/icon-192.png',
        badge:   '/assets/icons/badge-96.png',
        data:    data.url     || '/',
        // Tag by notification type so Chrome groups/dedupes related notifications;
        // renotify makes a new one of the same type replace + re-alert (not silently drop).
        tag:      data.type   || 'srf-notification',
        renotify: true,
        vibrate:  [200, 100, 200],
        actions:  data.actions || [],
    };

    if (data.type && ALWAYS_ON.indexOf(data.type) !== -1) {
        options.requireInteraction = true;
    }

    event.waitUntil(
        self.registration.showNotification(data.title || 'SimplyRunFaster', options)
    );
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    const raw = new URL(event.notification.data || '/app', self.location.origin);
    const url = raw.origin===self.location.origin ? raw.href : self.location.origin+'/app';
    event.waitUntil(
        clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
            // Focus an already-open app window and navigate it to the target.
            for (const client of list) {
                if (new URL(client.url).origin===self.location.origin && new URL(client.url).pathname.startsWith('/app') && 'focus' in client) {
                    return client.focus().then(function (c) {
                        return (c && 'navigate' in c) ? c.navigate(url) : c;
                    });
                }
            }
            if (clients.openWindow) return clients.openWindow(url);
        })
    );
});

// â”€â”€ Helpers â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
function isStaticAsset(raw) {
    const url=new URL(raw);
    // Only same-origin, non-personalized asset directories. No arbitrary
    // URL ending in a static extension, user uploads, or app/API path.
    return url.origin===self.location.origin &&
        /^\/assets\/(?:css|js|icons|fonts)\/[A-Za-z0-9_.\/-]+\.(?:css|js|png|svg|ico|woff2)$/.test(url.pathname) &&
        !url.pathname.split('/').some(p=>p==='..'||p==='.') &&
        (!url.search || /^\?v=[A-Za-z0-9_.-]{1,80}$/.test(url.search));
}

function offlineResponse(navigation) {
    return navigation
        ? new Response('<!doctype html><html lang="en"><meta name="viewport" content="width=device-width"><title>Offline</title><h1>Offline</h1><p>Reconnect to open your training account.</p></html>',{status:503,headers:{'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store'}})
        : new Response('Offline',{status:503,headers:{'Content-Type':'text/plain','Cache-Control':'no-store'}});
}
async function networkOnly(req) {
    try {return await fetch(req,{cache:'no-store'});}
    catch (_) {return offlineResponse(req.mode==='navigate');}
}
async function publicAsset(req) {
    const cache=await caches.open(CACHE_NAME);
    // Versioned public assets may be reused. Never read the old cache of
    // private pages or store a response marked private/no-store.
    const cached=await cache.match(req);
    if(cached)return cached;
    try {
        const response=await fetch(req,{credentials:'omit',redirect:'error',cache:'no-cache'});
        const policy=response.headers.get('Cache-Control')||'';
        const mime=response.headers.get('Content-Type')||'';
        if(response.ok&&!response.redirected&&response.type==='basic'&&!/private|no-store/i.test(policy)&&
            !response.headers.has('Set-Cookie')&&/^(?:text\/css|(?:text|application)\/javascript|image\/|font\/|application\/font)/i.test(mime)) {
            await cache.put(req,response.clone());
        }
        return response;
    } catch (_) {return offlineResponse(false);}
}
