# Changelog

All notable changes to `laravel-mail-log-channel` will be documented in this file.

## Unreleased

### Security

- Redaction (`redact_keys` and the built-in list) only applied to the request payload. It now applies everywhere in the email and in its **subject**: request URL (parameters and route parameters), log context, Laravel `Context`, command line (`--password=x`, `--password x`), log and exception messages, and uploaded file names
- Named secrets are redacted inside text values too: URL parameters, connection strings and JSON
- Credentials are removed from URLs (`user:pass@`)

### Changed

- Redacted names ignore dashes and underscores (`api_key`, `api-key` and `apiKey` are the same name), and each segment of nested names is checked (`user[password]`, `auth.token`)
- In `$record->extra['additional_context']`, objects are now arrays, as they were displayed

SQL bindings are still shown as-is, as documented.

## 3.3.0 - 2026-08-03

### Added

- "Application Context" section in error emails: data added via Laravel's `Context` facade (`Context::add(...)`) is now automatically rendered in a dedicated section, using the same key/value style as the existing "Context" section
- Array/object values are displayed as pretty-printed JSON; scalar values are escaped; values longer than 2 000 characters are truncated with an ellipsis
- The section only appears when extra keys not already consumed by the formatter are present — fully backward-compatible with Laravel 10 (where `ContextLogProcessor` does not exist)

## 3.2.0 - 2026-07-02

### Added

- Optional request payload capture (`log_request_payload`, off by default) with recursive, case-insensitive redaction of authentication and payment fields (Stripe, Braintree, PayPal, generic card forms)
- Configurable redaction (`redact_keys`, merged with built-in defaults) and size limits (`payload_max_value_length`, `payload_max_keys`)
- Uploaded files are described (name, type, size) without dumping their contents
- "Request Payload" and "Uploaded Files" sections in the error email
- Configurable `query_limit` option to control how many SQL queries are included (default: 10)
- Multi-guard support: authenticated user is now resolved across all configured auth guards (not just the default)
- `mail-log:test` gained `--with-query`, `--with-payload`, `--with-context` and `--all` flags to exercise the corresponding features

### Fixed

- Normalize query bindings (DateTime → string, bool → int) so displayed values match what the database receives
- Use atomic cache operations (`add()`) in ThrottleState to prevent race conditions under high concurrency
- Deep clone mailable before each send to prevent shared state when using custom mailables with nested objects; warn when the deep clone falls back to a shallow copy
- Boolean values in the request payload and context sections now render as `true`/`false` instead of `1`/empty
- Escape the authenticated user id when rendering the execution context
- Multi-guard user resolution no longer pollutes the SQL section with internal auth lookups
- `mail-log:test` auto-detects the first channel using the mail driver when `--channel` is omitted, and reports channel initialization errors instead of falling back to the emergency logger

### Changed

- QueryExecuted listener is only registered when a mail log channel is actually configured (reduces overhead)
- Throttle and level-based routing are evaluated before the context processors run, skipping expensive work for records that will not produce an email

## 3.1.0 - 2026-05-21

### Added

- Level-based routing: configure different recipients per log level
- Artisan `mail-log:test` command to send a test notification
- Memory peak and execution time in environment context
- Exception throttling via cache to avoid mail flooding
- Clickable IP address link (whatismyipaddress.com)
- `rel="noopener noreferrer"` on external links
- Integration test suite
- Laravel Pint and Larastan (PHPStan level 5) with composer scripts

### Fixed

- Clone mailable per send and resolve mailer lazily (fixes reuse issues)
- Return null for closure routes in `resolveController`
- Use scoped binding for `QueryCollector` to reset state between queued jobs

### Changed

- Rework README with updated documentation

## 3.0.2 - 2026-03-25

- Fix context processor leaking execution data into other log channels when using a stack

## 3.0.1 - 2026-03-18

- Fix code snippet gutter width for 3-digit line numbers

## 3.0.0 - 2026-03-18

- Redesign error mail with structured sections
- Add execution context (HTTP request, Artisan command, Queue job)
- Add environment info badges (app env, Laravel/PHP versions, hostname)
- Add code snippet with error line highlighting
- Collapse vendor frames in stack trace, show relative paths
- Add SQL queries section with execution time
- Add ContextProcessor Monolog processor
- Add clickable file paths to open in editor (via `app.editor` config)
- Redesign subject format with custom placeholders (`%level_name%`, `%message%`, `%env%`, `%context%`, `%app_name%`, `%channel%`, `%datetime%`)
- Add built-in SQL query collector with bindings (enabled by default, configurable via `log_queries`)
- Display additional context from `Exception::context()` and Monolog record context

### Breaking Changes

- HTML output format completely redesigned
- `HtmlFormatter::addRow()` removed in favor of new section-based rendering
- `subject_format` no longer uses Monolog's `LineFormatter` syntax — uses simple `%placeholder%` replacements instead
- Requires PHP 8.1+ and Laravel 10+ (Monolog 3)

## 2.6.0 - 2026-03-18

- Add support for Laravel 13

## 2.5.0 - 2025-02-24

- Add support for Laravel 12

## 2.4.0 - 2024-03-12

- Add support for Laravel 11

## 2.3.0 - 2023-01-17

- Add support for Laravel 10

## 2.2.1 - 2023-01-11

- Fix issue where subjects were empty on content with >255 characters (thanks to @dev-idsys-mi #5)

## 2.2.0 - 2022-02-09

- Add support for Laravel 9 (thanks to @hetznet #3)

## 2.1.0 - 2021-02-17

- Add support for Laravel 8 (thanks to @jbeales #1)

## 2.0.2 - 2020-02-21

**DEPRECATED RELEASE**
- Add support for Laravel 8 (thanks to @jbeales #1)

## 2.0.1 - 2020-02-21

- Support multiple `to` configuration formats

## 2.0.0 - 2020-01-29

- Add support for Laravel 6 and 7 (thanks to @jbeales https://github.com/designmynight/laravel-log-mailer/pull/7)
- Remove extra configuration and view files
- Improve exception layout in mails

## 1.0.2 - 2018-09-09

- Fix logging levels

## 1.0.1 - 2018-09-05

- Fix dependency

## 1.0.0 - 2018-09-04

- Initial release
