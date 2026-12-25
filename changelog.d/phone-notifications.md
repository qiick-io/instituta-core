### Added

- **Notifications on your phone.** Register a phone in **Settings → Profile → Phone notifications**, with a passkey, or your password and an authenticator code, and send a test. Android and desktop browsers work directly. On iPhone, add Instituta to the Home Screen first. The list shows every registered phone, and you can remove each one. Signing out, a new password, account recovery and a removed passkey or authenticator app end the registration. So far only the test notification is sent.
- **A web app manifest.** Instituta can be added to the Home Screen with the name and icon of the instance.

### Upgrade notes

- Run `composer install` and `php artisan migrate`. It adds the table `web_push_subscriptions`.
- Set `INSTITUTA_VAPID_PUBLIC_KEY` and `INSTITUTA_VAPID_PRIVATE_KEY` to let people register a phone. The switch in **Settings → General** is on by default. [Setup](docs/configuration.md#phone-notifications)
