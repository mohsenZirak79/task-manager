# Chat Web Push

A browser can opt in from the Chat page. The existing live chat and unread indicator continue to work. A push notification contains a generic new-message alert and conversation identifier, with no message body or sender name. Clicking opens the relevant chat. Delivery is best effort by the browser push service, including when the PWA has been closed.

## Deployment prerequisites

- A secure HTTPS origin. Installed iOS/iPadOS Home Screen apps support Web Push starting at 16.4 and require user activation. Plain HTTP on the public domain cannot subscribe.
- Run `composer install --no-dev --optimize-autoloader` on compatible PHP 8.4, then `php artisan migrate --force`.
- Generate a VAPID key pair **once per installation** using `Minishlink\WebPush\VAPID::createVapidKeys()` in a protected administrative process. Set `CHAT_PUSH_VAPID_PUBLIC_KEY`, `CHAT_PUSH_VAPID_PRIVATE_KEY` and `CHAT_PUSH_VAPID_SUBJECT` in the server environment. The subject must be a real HTTPS URL or mailto address. Keep the private key server-side; the config endpoint exposes only the public key. Never regenerate keys on each deployment.
- Rebuild Laravel configuration cache and publish the frontend (including `public/sw.js`). Supervise a dedicated worker for the existing database queue: `php artisan queue:work --queue=chat-push --tries=1 --timeout=60`. Ensure real Internet egress to the browser push services and PHP crypto support. Configure worker restart on new releases.
- Open Chat over HTTPS and click فعال کردن اعلان on each device. On iOS open the installed Home Screen app. After opting in, close the app and send a message from another account; verify the system notification opens the conversation. Logout revokes the current personal access token and its subscription through a foreign key. Push failure does not undo messages. Failed delivery is logged without endpoints or keys. Only active, current members with unread messages are selected. Expired subscriptions are removed.

## Endpoints (authenticated, active users)

- `GET /api/v1/chat/push/config` returns `{ "enabled": true, "public_key": "..." }` or `{ "enabled": false, "public_key": null }`.
- `POST /api/v1/chat/push/subscriptions` accepts browser `PushSubscription.toJSON()` (`endpoint`, `keys.p256dh`, `keys.auth`); returns `{ "subscribed": true }`. Server validates the endpoint host and encrypts subscription secrets at rest.
- `DELETE /api/v1/chat/push/subscriptions` accepts `{ "endpoint": "..." }` and returns `{ "subscribed": false }`. Scoped to caller/token; repeated removal is safe.

Existing message API remains unchanged. No VAPID keys or worker have been configured by the source change. Actual cloud push delivery must be tested on the target device after deployment.
