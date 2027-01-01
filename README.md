# Semitexa Platform User

`semitexa/platform-user`

The identity store behind the `semitexa/auth` contracts: people who sign in, their password credentials, roles and tenant binding, and the lockout that follows repeated failed sign-ins.

## Install

Not included by the installer. Add it to an existing project from the project root:

```bash
docker compose run --rm --no-deps --user "$(id -u):$(id -g)" app composer require semitexa/platform-user
bin/semitexa server:restart
bin/semitexa orm:sync
```

`semitexa/os` already requires it.

## What it provides

- The `platform_user` table, the `PlatformUser` domain model and `PlatformUserRepositoryInterface`.
- `PlatformUserProvider`, bound to `Semitexa\Auth\Domain\Contract\UserProviderInterface`, and `UserAuthenticator` (password check, lockout).
- Roles `owner`, `admin`, `editor` (the site's staff) and `member` (a signed-in person of one site who is not on its staff: manages no users, and opens only what a feature declares for members).
- Lockout settings: `PLATFORM_USER_MAX_ATTEMPTS` (default 5) and `PLATFORM_USER_LOCK_SECONDS` (default 900).
- Console commands:
  - `bin/semitexa user:add --email=… [--tenant=…] [--role=owner|admin|editor|member] [--name=…]` (`--tenant` is required for every role except owner; the password is prompted for when omitted). Refused when an account that signs in at the same place has the address: an owner signs in on every site, and with a second account of the address there neither could;
  - `bin/semitexa user:list [--tenant=…] [--all]`;
  - `bin/semitexa user:password --email=…` (also clears a lockout);
  - `bin/semitexa user:disable --email=… [--enable]`: switched off, an account loses for good what it was given (its sessions, the owners acting as it and, with `semitexa/api`, its access tokens and connected agents); `--enable` lets it sign in again, and brings none of that back.
  - `bin/semitexa user:email --email=… --new=…`: the same account, another address; reset links sent before stop working, and both addresses are told by mail.
- An owner acting as a user: `ActingAsUser` starts it with a reason and a time limit, checks it on every request, records what was done and ends it. `startForAgent()` gives the owner's agent an act of its own for 7, 30 or 90 days, which does not need the owner's session. A handler reads who is acting from `UserPrincipal::$act`. The screens are in `semitexa/os`.
- Sign-up: `SignUpService` (a pending account, a single-use link that expires, `PLATFORM_USER_VERIFY_TTL_SECONDS`, default a day) and `MailSignUpMailer`, which mails in the language of the page once `PLATFORM_USER_VERIFY_URL` (a URL with `{token}`) is set. The link activates the account for whoever typed its password: in the browser that signed up, when the page gave it a secret (`browser`), and elsewhere with the password. Its pages are in semitexa/os.
- Password reset: `PasswordResetService` (single-use, expiring links) and `MailPasswordResetMailer`, which mails the link once `PLATFORM_USER_RESET_URL` (a URL with `{token}`) is set; platform-ui ships the forms' actions.
- Sign-in through a provider: `ExternalAccounts` takes the identity `semitexa/auth` brings back (`ExternalSignIn`) and says whose account it is. The same address is not enough to connect it: the person proves the account is theirs, with its password (without one, with a fresh sign-in through a provider it is connected to), and a mail tells its owner. An account made this way has no password until its owner asks for a reset link, which also ends what was connected before. The pages are in semitexa/os.
- The mails speak the language the account chose (`AccountLanguageInterface`, bound by semitexa/os), else that of the page a sign-up or a reset was asked for on; whoever changes an address may not be its owner, so that mail falls back to the site's default language. They name the service as the site does. English and Ukrainian are here; a project adds another with texts for the keys `platform-user.mail.*`.
- Usage counters per account: `AccountUsage::record('notes.created', $amount)` counts for the signed-in account, `used($metric, UsagePeriod::Month)` reads its own (day, month or all time, in UTC; a period that ended stays readable), and `bin/semitexa usage:show [--period=day|month|all] [--metric=…] [--at=YYYY-MM-DD] [--json]` shows every account of every site to the operator. Entries live in `platform_account_usage`, scoped by site and by account; counting is append-only, so concurrent requests both count.
- Stored roles for semitexa/rbac: the `platform_role` and `platform_user_role` tables and `StoredRolePermissionProvider`, managed with `role:create`, `role:grant`, `role:assign`, `role:list` and `role:delete` (a site's role grants only on that site; see the RBAC guide).

## Documentation

Commands: https://semitexa.com/docs/reference/commands-user

## License

MIT, see [LICENSE](LICENSE).
