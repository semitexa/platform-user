# Changelog

Changes to `semitexa/platform-user` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2027.01.02.0615 — 2027-01-02

### Added
- When the address of an account is changed, in the Users app or with `user:email`, both addresses get a mail: the new one says "sign in with this address", the old one says that the account has moved, and shows the new address in part only. An account that is switched off, or that nobody has confirmed yet, gets none. `EmailChangeMailerInterface` is there for a project that words them itself.
- `ExternalAccounts`: whose account here somebody is, once a provider of `semitexa/auth` (`ExternalSignIn`) has said who they are. An account that merely has the same address is never connected because of it: the person confirms it with the password (an account without one: by signing in through a provider it is connected to), and its owner gets a mail (`SignInConnectedMailerInterface`). Somebody new gets an account without a password, where the site takes sign-ups. What is connected ends with a password reset and with the account switched off, as access tokens do. Its table, `platform_user_external_sign_in`, comes with `orm:sync`; the pages are in `semitexa/os`.
- Two kinds in the security journal: `external_sign_in_connected` and `external_sign_in_disconnected`.
- `AccountLanguageInterface`: a shell that keeps the language each person chose can say it, and the mails to an account then speak it, whoever asked for them. Nothing binds it here.

### Changed
- The mail with a password-reset link is written in English or Ukrainian, as the mails of sign-up are: in the language the account chose, else in that of the page it was asked for on. Its texts are `platform-user.mail.password-reset.*` in the catalog, for a project that adds a language.
- In a process without a catalog, such as a console command, the mails speak Ukrainian too, where it was English only.

## 2027.01.01.1608 — 2027-01-01

### Added
- A confirmation link can be bound to the browser the person signed up in, and then needs no password there. `SignUpService::register()` and `verify()` take `browser`: a secret of at least 32 characters that the page gives the browser in a cookie no script reads, for `browserSecretSeconds()` (an hour at most). `verify()` answers with the account it made active, so that the page can sign the person in. New beside them: `isLive()`, `isOfBrowser()`. Anywhere else, and where a page passes no `browser`, the link asks for the password as before. Without that, whoever signed up with somebody else's address would know the password of the account its owner confirms.

### Changed
- Signing up again with an address nobody has confirmed yet replaces the name as well as the password: the one a stranger had typed stayed on the account.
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
