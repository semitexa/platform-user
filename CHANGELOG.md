# Changelog

Changes to `semitexa/platform-user` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## Unreleased

### Changed
- The two mails of sign-up, the link that confirms an address and "you already have an account", are written in the language of the page the person signed up on: English or Ukrainian. Where there are no words in theirs, they speak the site's `LOCALE_FALLBACK`, then English. They name the service as your project sets it, in the site's settings or with `PRODUCT_NAME`. A project adds another language with its own texts for the keys `platform-user.mail.*`. The package now requires `semitexa/locale` and `semitexa/ssr`, which `semitexa/mail` already brought.

## 2026.12.31.0130 — 2026-12-31

### Added
- `AppGroups`: groups for app access as people keep them in a window. An admin of a site makes, names and fills that site's groups; a group that carries a permission and a group shared by every site stay the owner's. Each change is in the history that `app:access --events` shows, as `group:<id>`.
- `AppAccessStore::sites()` tells the owner what every site says about one app.

## 2026.12.30.0435 — 2026-12-30

### Security
- A password reset, `user:password` and switching an account off end its access tokens and connected applications. When that could not be passed on to the package that keeps them, they went on working. The account now stores from when its tokens count, together with the new password or status, and `semitexa/os` refuses older ones. A password that people change themselves leaves their tokens, as before.

### Changed
- The table `platform_user` has a new column, `tokens_count_from`, which may be empty. `orm:sync` adds it, so run it if your deploy does not. If your own code sets a password without asking for the old one, call `withPasswordHash($hash, endsTokens: true)`, so that older tokens end with it.
