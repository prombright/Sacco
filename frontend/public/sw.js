// The app on phones: opens fast and from the home screen. Members' data is never stored here -
// the API always goes to the server; only the app's own files are kept.
const VERSION = 'sacco-app-v5'
const BASE = new URL(self.registration.scope).pathname

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(VERSION).then((c) => c.addAll([BASE, BASE + 'brand/theme-init.js', BASE + 'brand/splash.js', BASE + 'brand/icon-192.png'])).then(() => self.skipWaiting()),
  )
})

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== VERSION).map((k) => caches.delete(k)))).then(() => self.clients.claim()),
  )
})

self.addEventListener('fetch', (event) => {
  const req = event.request
  const url = new URL(req.url)
  if (req.method !== 'GET' || url.origin !== self.location.origin || url.pathname.startsWith(BASE + 'api/')) return

  // Pages: the newest from the server, the kept copy when offline
  if (req.mode === 'navigate') {
    event.respondWith(
      fetch(req)
        .then((res) => {
          const copy = res.clone()
          caches.open(VERSION).then((c) => c.put(BASE, copy))
          return res
        })
        .catch(() => caches.match(BASE)),
    )
    return
  }

  // The app's files: their names change with every version, so a kept copy is always right
  if (url.pathname.startsWith(BASE + 'assets/')) {
    event.respondWith(
      caches.match(req).then((hit) => hit || fetch(req).then((res) => {
        if (res.ok) {
          const copy = res.clone()
          caches.open(VERSION).then((c) => c.put(req, copy))
        }
        return res
      })),
    )
    return
  }

  // Icons and start-up scripts keep their names, so the kept copy is used while a fresh one is fetched
  if (url.pathname.startsWith(BASE + 'brand/')) {
    event.respondWith(
      caches.open(VERSION).then((c) => c.match(req).then((hit) => {
        const fresh = fetch(req).then((res) => {
          if (res.ok) c.put(req, res.clone())
          return res
        })
        return hit || fresh
      })),
    )
  }
})

// A push alert from the SACCO, shown even when the app is closed. The payload is { title, body, link }.
self.addEventListener('push', (event) => {
  let data = {}
  try {
    data = event.data ? event.data.json() : {}
  } catch (e) {
    data = { body: event.data && event.data.text ? event.data.text() : '' }
  }
  const title = data.title || 'SMACON SACCO'
  event.waitUntil(
    (async () => {
      // Put the unread count on the app icon (installed app only; a no-op elsewhere)
      if (typeof data.count === 'number' && self.navigator && 'setAppBadge' in self.navigator) {
        try {
          data.count > 0 ? await self.navigator.setAppBadge(data.count) : await self.navigator.clearAppBadge()
        } catch (e) {
          /* the badge is a nicety; never let it stop the alert */
        }
      }
      await self.registration.showNotification(title, {
        body: data.body || '',
        icon: BASE + 'brand/icon-192.png',
        badge: BASE + 'brand/favicon-64.png',
        data: { link: data.link || null },
        tag: 'sacco-message',
        renotify: true,
      })
    })(),
  )
})

// Tapping the alert opens the app at the right page (or focuses it if already open).
self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  const link = event.notification.data && event.notification.data.link
  const path = link ? BASE + String(link).replace(/^\/+/, '') : BASE
  const url = new URL(path, self.location.origin).href
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clients) => {
      for (const c of clients) {
        if (c.url.startsWith(self.location.origin + BASE) && 'focus' in c) {
          if ('navigate' in c) c.navigate(url).catch(() => {})
          return c.focus()
        }
      }
      return self.clients.openWindow(url)
    }),
  )
})
