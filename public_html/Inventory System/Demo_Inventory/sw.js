// KM Castillo Inventory System — Mobile & Tablet Notification Service Worker
self.addEventListener('install', function(event) {
  self.skipWaiting();
});

self.addEventListener('activate', function(event) {
  event.waitUntil(self.clients.claim());
});

// Lock-Screen Push Notifications Handler (iOS 16.4+ APNs & Android Web Push)
self.addEventListener('push', function(event) {
  var data = {};
  if (event.data) {
    try {
      data = event.data.json();
    } catch(e) {
      data = { message: event.data.text() };
    }
  }

  var title = data.title || 'KM Castillo • Action Required';
  var options = {
    body: data.message || 'New stock transfer or adjustment needs your approval.',
    icon: data.icon || 'assets/images/logo.png',
    badge: 'assets/images/logo.png',
    vibrate: [200, 100, 200],
    data: { url: data.url || 'index.php?page=transfers' },
    requireInteraction: true
  };

  event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', function(event) {
  event.notification.close();
  var targetUrl = (event.notification.data && event.notification.data.url) ? event.notification.data.url : 'index.php?page=dashboard';

  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function(clientList) {
      for (var i = 0; i < clientList.length; i++) {
        var client = clientList[i];
        if ('focus' in client) {
          client.focus();
          if (targetUrl) {
            client.navigate(targetUrl);
          }
          return;
        }
      }
      if (self.clients.openWindow) {
        return self.clients.openWindow(targetUrl);
      }
    })
  );
});
