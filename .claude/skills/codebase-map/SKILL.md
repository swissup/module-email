---
name: codebase-map
description: Navigation map of swissup/module-email (Magento 2 module, namespace Swissup\Email) — test command, mail transport, service types and DSN building, message conversion for older mail stacks, Gmail OAuth 2.0, password encryption, email log and gotchas. Use at the start of any task in this repo, before grepping, to find where a transport, service type, SMTP preset, setting, admin action or test lives.
---

# Email — codebase map

Replaces Magento's mail transport with Symfony Mailer. An admin stores mail services (SMTP, Gmail,
Sendmail, …) in a table, each store view picks one in the configuration, and sent messages can be logged.

Admin setup steps, Google credentials included, are in `README.md`.

## Commands

There is no `bin/test`. Run PHPUnit in the php container, from the module installed in Magento:

```bash
cd vendor/swissup/module-email && ../../bin/phpunit -c phpunit.xml.dist [phpunit args]
```

`tests/bootstrap.php` loads Magento's unit test bootstrap, found by a path relative to `vendor/`.
`Test/Unit/Mail/Transport/_files/smtp-server.php` is a small SMTP server for the TLS test.

## Where things are

```
Mail/Transport.php                    preference for the core transport; the whole send flow
Mail/Transport/RequireTlsSmtp         SMTP that refuses to continue without STARTTLS
Mail/Transport/GmailOAuth2            SMTP with an XOAUTH2 token
Mail/Message/Convertor                older Magento messages → Symfony Email
Model/Service                         one mail service: types, SMTP presets, getDsn()
Model/ServiceRepository               load and save, used by the controllers
Model/Service/Source/                 dropdown options
Model/Service/PasswordGuard           empty password field means "keep the stored one"
Model/Service/Encryptor, Model/Data/Encryptor   which fields, and how they are encrypted
Model/History                         one logged email; saveMessage() reads any message class
Plugin/Model/ServiceProtectDataPlugin  password encryption around save and load
Plugin/Model/ServiceOAuth2TokenPlugin  token creation and refresh on load
Service/EmailTestService              the test message of the "Check service" button
Cron/CleanHistory                     deletes old log rows
Controller/Adminhtml/Email/           Service (CRUD, Check) and History (list, view)
Block/Adminhtml/Service/Edit/Form     service form
view/adminhtml/web/js/service-settings.js   shows fields by type, fills SMTP presets
Test/Unit/                            DSN, TLS, ACL, password and cleaner tests
```

## Entry points

| What | Where |
|---|---|
| Preferences for `Magento\Framework\Mail\TransportInterface` and `Magento\Framework\Mail\Transport` | `etc/di.xml` → `Mail/Transport` |
| Admin `adminhtml/email_service`, `adminhtml/email_history` | `Controller/Adminhtml/Email/` |
| Cron `swissup_email_clean_history` | `Cron/CleanHistory` |
| Tables | `swissup_email_service`, `swissup_email_history` |
| ACL | `Swissup_Email::service`, `service_save`, `service_delete`, `history` in `etc/acl.xml` |

Settings are shown in the core group System → Mail Sending Settings, but `config_path` stores them elsewhere:

| Path | Scope the code reads | Meaning |
|---|---|---|
| `email/default/service` | store | id of the service; empty is "Magento built-in service" |
| `email/default/log` | store | write sent messages to the log |
| `email/default/sending_host` | default only | EHLO host name |
| `email/default/log_retention_days` | default | log lifetime, 0 keeps everything |

## Flow 1: choosing the transport

1. `Mail/Transport::getService()` reads `email/default/service` for the current store. It does not look
   at the message, so the sender's process or emulated store decides.
2. Id set: the service is loaded, and a missing row is an error. No id: an empty `Service`, which
   resolves to Sendmail.
3. `Service::getDsn()` builds a Symfony DSN by type. `buildDsnString()` adds the EHLO host.
4. `createTransportFromDsn()`: `gmail+oauth2://` → `GmailOAuth2`; `smtp://` with `encryption=tls` →
   `RequireTlsSmtp`; anything else → Symfony's own factories.

SSL means implicit TLS (`smtps`), TLS means mandatory STARTTLS, None still upgrades if the server offers it.

## Flow 2: sending and logging

1. `sendMessage()` gets a Symfony message (next section) and sends it. Any failure becomes a
   `MailException` with the original message in it.
2. After a successful send `logMessage()` saves a `History` row when logging is on. A logging error is only
   a warning in the log. Failed messages are never in the table.
3. The grid collection leaves the body out; `Controller/Adminhtml/Email/History/View` loads and filters it.

## Different Magento mail stacks

| Message | What happens |
|---|---|
| Has `getSymfonyMessage()` | sent as it is |
| `EmailMessageInterface` or `MailMessageInterface` without it | `Convertor` takes the raw text, parses it with `zbateson/mail-mime-parser`, builds a new Symfony `Email` |
| Nothing gives raw text | `constructRawEmailString()` builds a plain text message from the getters |

- The converter copies addresses, subject, bodies and attachments. Other headers are lost.
- It reads address headers with `getHeaderValue()`, which returns one bare address per header.
- `History::saveMessage()` has its own branches: core and Symfony address classes, part objects and strings.
- "Check service" builds the old `Magento\Framework\Mail\Message`, so it goes through the converter even
  where real mail does not, and `History` cannot log it.

## Gmail OAuth 2.0

1. Client id and secret are in the `user` and `password` columns, the token is in `swissup/module-oauth2-client`.
2. Loading the service creates the token row if there is none and refreshes an expired token: a load can
   write to the database and call Google.
3. If the token is not authorized yet, `Save` redirects the admin to `swissup_oauth2client/google/getToken`.
   A new service has no token row until it is loaded once, so its first save does not redirect.
4. All this needs both the type Gmail OAuth 2 and the auth type OAuth 2.0; otherwise there is no token.

## Add a provider

- Plain SMTP preset: one item in `Service::getPreDefinedSmtpProviderSettings()`. It is offered for new
  services only, and is saved as an SMTP service.
- New type: `TYPE_` constant in `Api/Data/ServiceInterface`; `getTypes()`, `getDSNScheme()` and the switch in
  `getDsn()`; a branch in `Mail/Transport::createTransportFromDsn()` if Symfony has no factory for the
  scheme; visible fields in `service-settings.js`; a case in `Test/Unit/Model/ServiceDsnTest.php`.

## Gotchas

- "Magento built-in service" is not the core transport: the core `system/smtp` host, login and return path
  are never read. Only the core plugin for "Disable Email Communications" still works, and it also silences
  "Check service", which then reports success.
- Disabling a service only hides it from the dropdown. A store that already uses it keeps sending.
- The `auth` column has no effect on SMTP: Symfony negotiates the method, and a stored login is used even
  with "None". It matters only for Gmail OAuth 2.0.
- "Email (from)" does not change the sender of real mail. It is the OAuth login and the test sender.
- Passwords are stored with an `encrypted:` prefix. The plugin decrypts on model load only, so a service
  taken from a collection still has the encrypted value: load it by id before using the password.
- `PasswordGuard` asks for the password again when host, port or user changes. `Save` and `Check` use it.
- `Ses` and `Mandrill` types need a host, but the form hides that field for them. Amazon SES also needs a
  Symfony bridge that `composer.json` does not require. The Mandrill SMTP preset does not have these problems.
- `Mail/TransportPlugin.php` is dead code: its declaration in `etc/di.xml` is commented out.
- `Model/Service/Collection` only extends the resource collection; the dropdown and the encryption patch use it.

## Keeping this map current

Update it in the PR that adds or removes a service type, transport class, setting, table, admin action or
directory. Stable facts only: no versions or counts. If the code disagrees, fix the map.
