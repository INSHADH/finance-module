# 11 — Users, Multi-Tenancy, Security and Notifications in Firefly III

> Source: Firefly III shallow clone, commit `e1a90bf` (Nov 2026). All paths are relative to the repository root. Everything here was checked against the code. Where the code shows intent that is not finished, the report says so.

---

## Executive summary

- **Two authorization layers sit side by side.** A *site* layer uses `roles` / `role_user` (Laravel-style `Role`: `owner` = site admin, `demo` = demo user). A *tenant* layer uses `user_groups`, `group_memberships` and `user_roles`. In the UI a user group is called a **"financial administration"**. Each user has a default administration (`users.user_group_id`). Membership is a triple `(user, group, role)`.
- **The tenant model is half-migrated.** Since 2021, every top-level financial table has a nullable `user_group_id` next to the original `user_id`. Repositories hold both (`UserGroupTrait`: `setUser()` plus `setUserGroup()`). Most queries still scope by `user_id`: there are 186 `$this->user->…` references against 33 `$this->userGroup->…` references in `app/Repositories`. Model route binders (for example `Account::routeBinder`) also resolve through `$user->accounts()`. Group-scoped variants exist in parallel (`findForGroup`, `getAccountsByIdForGroup`).
- **The role catalogue is fine-grained (22 roles), but only partly enforced.** `UserRoleEnum` defines `owner`, `full`, `ro`, `mng_trx`, `mng_meta`, read and manage pairs for budgets, piggies, subscriptions, rules, recurring, webhooks and currencies, plus `view_reports` and `view_memberships`. API controllers declare `$acceptedRoles` and call `validateUserGroup()` (35 call sites). About 100 request classes declare an empty `acceptedRoles` array, which means "logged in is enough". The membership-management endpoints (`update-membership`, `use`, `destroy`) are commented out in `routes/api.php`.
- **Invitations are site-level, not tenant-level.** `invited_users` lets the site owner invite an e-mail address to *register*. The new user gets their own new administration. No flow exists to invite a user into an existing administration.
- **Authentication options:** built-in `web` session guard (bcrypt passwords, login throttling, optional TOTP MFA via `pragmarx/google2fa` with backup codes and replay protection); `remote_user_guard` for header-based SSO behind a reverse proxy (it auto-provisions users); and Laravel Passport OAuth2 for the API. LDAP was removed ("LDAP is no longer supported" in `.env.example`), and only deprecated stubs remain in `app/User.php`.
- **Hardening is solid at the HTTP layer:** strict CSP with per-request nonces, `X-Frame-Options: deny`, COOP/CORP, `Referrer-Policy: no-referrer`, encrypted sessions that expire when the browser closes, and an opt-in HIBP k-anonymity password check (16-character minimum). Security events (new IP, MFA changes, backup codes, failed logins, unknown-user logins) raise events that notify the user or the site owner by mail, Slack or Pushover. Ntfy is present but commented out.
- **Lessons for the Finance Module:** design the tenant key (`company_id` / `entity_id`) as **NOT NULL from day one** and enforce it centrally, with a global scope or row-level security, not per-repository. Keep "site admin" separate from tenant roles. Model roles as permission sets with explicit implication. Attribute every change to the **acting** principal. Build invitation-to-tenant and segregation-of-duties (maker/checker) as first-class features.

---

## 1. Identity and tenancy data model

### 1.1 Entities

| Entity / table | Model | Key columns | Purpose |
|---|---|---|---|
| `users` | `app/User.php` | `id`, `email`, `password` (60), `remember_token`, `reset`, `blocked` (tinyint), `blocked_code` (25), `mfa_secret`, `user_group_id` (FK, nullable, `ON DELETE SET NULL`), legacy `objectguid`/`domain` | Login identity. `user_group_id` = currently active / default administration |
| `roles` + `role_user` | `app/Models/Role.php` | `name`, `display_name`, `description` | **Site-level** roles. Seeded by `database/seeders/PermissionSeeder.php`: `owner` ("Site Owner") and `demo` ("Demo User") |
| `user_groups` | `app/Models/UserGroup.php` | `id`, `title` (unique), timestamps, `deleted_at` | The tenant: a "financial administration" |
| `user_roles` | `app/Models/UserRole.php` | `title` (unique) | Tenant role catalogue, seeded from `UserRoleEnum` by `database/seeders/UserRoleSeeder.php` |
| `group_memberships` | `app/Models/GroupMembership.php` | `user_id`, `user_group_id`, `user_role_id`, unique on all three; FKs cascade on delete | One row per (user, group, role). A user with three roles has three rows |
| `invited_users` | `app/Models/InvitedUser.php` | `user_id` (inviter), `email`, `invite_code` (64), `expires` (+`expires_tz`), `redeemed` | Site-registration invitations |
| `transaction_currency_user_group` | pivot | `user_group_id`, `transaction_currency_id`, `group_default` | Currencies enabled per administration (`2023_10_21_113213_add_currency_pivot_tables.php`) |

Migration `database/migrations/2021_08_28_073733_user_groups.php` creates `user_groups`, `user_roles` and `group_memberships`. It adds `users.user_group_id` and a **nullable** `user_group_id` (FK `…_to_ugi`, `ON DELETE SET NULL`) to 15 tables: `accounts, attachments, available_budgets, bills, budgets, categories, recurrences, object_groups, preferences, rule_groups, rules, tags, transaction_groups, transaction_journals, webhooks`. `2022_08_21_104626_add_user_groups.php` adds the same column to `currency_exchange_rates`. Later migrations add it to `preferences` (`2024_04_01_174351_expand_preferences_table.php`), index it (`2024_03_03_174645_add_indices.php`), and create `period_statistics` with a **non-null** `user_group_id` (`2025_09_25_175248_create_period_statistics.php`). That is the only table designed group-first.

Child tables (`transactions`, `budget_limits`, `piggy_banks`, `account_meta`, `notes`, `audit_log_entries`, …) have **no** tenant column. They inherit tenancy through their parent, for example `UserGroup::piggyBanks()` is a `HasManyThrough` via `Account`.

```mermaid
erDiagram
    USERS ||--o{ ROLE_USER : has
    ROLES ||--o{ ROLE_USER : "site role (owner/demo)"
    USERS }o--|| USER_GROUPS : "default administration (users.user_group_id)"
    USERS ||--o{ GROUP_MEMBERSHIPS : member
    USER_GROUPS ||--o{ GROUP_MEMBERSHIPS : has
    USER_ROLES ||--o{ GROUP_MEMBERSHIPS : "tenant role"
    USERS ||--o{ INVITED_USERS : invites
    USER_GROUPS ||--o{ ACCOUNTS : "user_group_id (nullable)"
    USERS ||--o{ ACCOUNTS : "user_id (NOT NULL, legacy owner)"
    USER_GROUPS ||--o{ TRANSACTION_JOURNALS : "user_group_id"
    USER_GROUPS ||--o{ PERIOD_STATISTICS : "user_group_id NOT NULL"
    ACCOUNTS ||--o{ TRANSACTIONS : "inherits tenancy"
```

### 1.2 Tenant roles (`app/Enums/UserRoleEnum.php`)

| Value | Enum case | Comment in source |
|---|---|---|
| `ro` | READ_ONLY | "most basic rights, cannot see other members, can see everything else" |
| `mng_trx` | MANAGE_TRANSACTIONS | "required to even USE the group properly" |
| `mng_meta` | MANAGE_META | edit categories / tags / object groups |
| `read_budgets`, `read_piggies`, `read_subscriptions`, `read_rules`, `read_recurring`, `read_webhooks`, `read_currencies` | READ_* | read specific object types |
| `mng_budgets`, `mng_piggies`, `mng_subscriptions`, `mng_rules`, `mng_recurring`, `mng_webhooks`, `mng_currencies` | MANAGE_* | manage specific object types |
| `view_reports` | VIEW_REPORTS | view and generate reports |
| `view_memberships` | VIEW_MEMBERSHIPS | "view memberships AND roles. needs FULL to manage them." |
| `full` | FULL | "everything the creator can, except remove/change original creator and delete group" |
| `owner` | OWNER | "reserved for original creator" |

`config/user_roles.php` builds an empty array per role, a placeholder for a future permission map.

**Role evaluation** (`app/User.php`):

- `hasRoleInGroupOrOwner(group, role)` checks for `[role, owner, full]`. **OWNER and FULL imply every role.** No other implication exists: `mng_budgets` does not imply `read_budgets` in code.
- `hasSpecificRoleInGroup()` checks the exact role only.
- `hasRole('owner')` checks the **site** role via `roles`.
- `hasAnyRoleInGroup()` logs an error for every denial, including the user's e-mail address.

**Role simplification and owner invariants** live in `UserGroupRepository::updateMembership()` (`app/Repositories/UserGroup/UserGroupRepository.php`):

- If the submitted list contains `owner`, the list is reduced to `[owner]`. If it contains `full`, it is reduced to `[full]`.
- The last member of a group cannot lose all roles.
- The last member must keep `owner`.
- The last owner must keep `owner`.
- Existing roles are deleted and new rows are inserted.

### 1.3 Lifecycle of administrations

| Event | Code | What happens |
|---|---|---|
| Registration | `app/Listeners/Security/System/HandlesNewUserRegistration.php` | Creates a `UserGroup` titled with the user's e-mail, using `-1`, `-2`… suffixes up to 99, then throws. Adds an `owner` membership and sets `users.user_group_id`. If this is the first user, also attaches the **site** role `owner`. Seeds exchange rates |
| Remote-user auto-provision | `app/Support/Authentication/RemoteUserProvider.php` | Creates the user if missing, with a random 64-character password. The first user becomes site owner. Then calls `CreatesGroupMemberships::createGroupMembership()` |
| Repair | `app/Console/Commands/Correction/CreatesGroupMemberships.php` (`correction:create-group-memberships`) and `CorrectsGroupInformation.php` (`correction:group-information`) | Ensures every user has a group and `owner` membership. Back-fills `user_group_id` with `WHERE user_id = ? AND user_group_id IS NULL` for 16 model classes |
| New administration | `app/Factory/UserGroupFactory.php` | Creates the group and an `owner` membership for the creator |
| Rename / set primary currency | `UserGroupRepository::update()` via `PUT /v1/user-groups/{userGroup}` | See the observation in §2.3 |
| Switch active administration | `UserGroupRepository::useUserGroup()` | Updates `users.user_group_id`. The API route `…/use` is commented out |
| Destroy administration | `UserGroupRepository::destroy()` | Moves each member to another group or a fresh one, deletes memberships, then deletes every object **one by one** "to trigger the necessary observers", then the group. API route commented out |

**Code observation:** in `destroy()`, a member with other memberships gets `$user->user_group_id = $first->id;`, where `$first` is a `GroupMembership`. That stores the *membership* id rather than `$first->user_group_id`. This is an example of how the half-migrated tenant key invites subtle bugs.

### 1.4 Site admin vs. normal users vs. demo users

| Capability | How it is decided | Code |
|---|---|---|
| Site admin ("owner") | `roles.name = 'owner'` | `IsAdmin` (web, redirects home) and `IsAdminApi` (throws `AuthorizationException`) middleware, `app/Http/Middleware` |
| Admin pages | `/settings/*` route group with middleware `admin` | `routes/web.php` ~line 1410: users, invites, link types, notifications, update check, global configuration |
| Admin API | `api-admin` group | `routes/api.php`: `PUT /v1/configuration/{key}`, `/v1/users` CRUD |
| Implicit owner on single-user installs | On every `Login` event, if exactly one user exists and lacks `owner`, grant it | `app/Listeners/Security/User/RespondsToNewLogin.php` |
| Site owner can see any administration | `UserGroup::routeBinder()` allows READ_ONLY-or-better membership **or** site `owner` | `app/Models/UserGroup.php` |
| Admin edits users | Change password, grant or remove `owner` (not on self), block or unblock with a `blocked_code`, change e-mail | `app/Http/Controllers/Admin/UserController.php::update()` |
| Demo user | `roles.name = 'demo'` | `IsDemoUser` middleware (27 references) blocks profile, MFA, export, admin, debug, create-administration actions with a flash message and redirect. Demo attachment API calls are refused and written to the audit channel. Demo users' mail goes to `SITE_OWNER` (`User::routeNotificationFor`). On login their language resets to `en_US` |

**Observation:** the `admin` middleware group in `bootstrap/app.php` is `[IsAdmin, Range, InterestingMessage]`. It does **not** include `Authenticate` or the Google2FA middleware, while `user-full-auth` does. I did not trace runtime behaviour, but a team copying this pattern should make sure admin routes also require completed MFA.

---

## 2. How scoping is enforced

### 2.1 Layers

```mermaid
flowchart LR
    R[HTTP request] --> B["Route model binder<br/>e.g. Account::routeBinder<br/>user->accounts()->find()"]
    B --> C{API controller?}
    C -- yes --> V["validateUserGroup()<br/>ValidatesUserGroupTrait<br/>user_group_id param or default<br/>membership + acceptedRoles"]
    C -- web --> FR["FormRequest::authorize()<br/>ChecksLogin trait<br/>acceptedRoles (often empty)"]
    V --> RP["Repository<br/>setUser() -> also sets userGroup = user.userGroup<br/>setUserGroup() / setUserGroupById()"]
    FR --> RP
    RP --> Q1["Legacy queries: $this->user->accounts()"]
    RP --> Q2["Group queries: $this->userGroup->accounts()"]
```

### 2.2 `UserGroupTrait` (`app/Support/Repositories/UserGroup/UserGroupTrait.php`)

- `setUser(User)` stores the user **and** sets `$this->userGroup = $user->userGroup`. It throws if the user has no group.
- `setUserGroup(UserGroup)` has the in-code comment "TODO This method does not check if the user has access to this particular user group."
- `setUserGroupById(int)` *does* check: it counts `group_memberships` for `(user, group)` and throws "User #%d has no access to administration #%d". It checks membership only, not a specific role.
- `checkUserGroupAccess(UserRoleEnum)` delegates to `hasRoleInGroupOrOwner`.

30 repositories use the trait. Their queries are mostly still `$this->user->…`. `AccountRepository` shows the pattern: `find()` is marked `@deprecated` and scoped by user, and `findForGroup()` is scoped by group.

### 2.3 API enforcement (`app/Support/Http/Api/ValidatesUserGroupTrait.php`)

1. Read `user_group_id` from the request, or use `users.user_group_id`. The source calls this an "undocumented" filter with a TODO to document it.
2. Require at least one membership in that group.
3. If the controller declares no `acceptedRoles`, deny ("no roles defined, so no access"). This is safe by default.
4. Accept if any declared role passes `hasRoleInGroupOrOwner`.

Examples: `Data/DestroyController` and `Data/PurgeController` require `FULL`. `Data/Bulk/TransactionController` and `Models/Transaction/StoreController` require `MANAGE_TRANSACTIONS`. Exchange-rate controllers require `OWNER`. Most autocomplete and chart controllers require `READ_ONLY`.

For web form requests, `app/Support/Request/ChecksLogin.php` does the reverse. An **empty** `acceptedRoles` means **allow any logged-in user** (it logs "has 0 entries in acceptedRoles array" and returns true). About 100 request classes, mostly under `app/Http/Requests`, use the empty default.

**Observation:** `PUT /v1/user-groups/{userGroup}` (`app/Api/V1/Controllers/Models/UserGroup/UpdateController.php`) does not call `validateUserGroup()`. Its `UpdateRequest` has `acceptedRoles = []`, so the only gate is the route binder (READ_ONLY member or site owner). As written, a read-only member can rename the administration and change its primary currency. Treat this as a reminder to test authorization per endpoint.

A rule class `app/Rules/IsAllowedGroupAction.php` (OWNER/FULL, plus READ_ONLY for GET or MANAGE_TRANSACTIONS for writes) is unfinished. It ends in `exit('here we are')` and is not referenced anywhere.

---

## 3. Authentication

### 3.1 Guards (`config/auth.php`)

| Guard | Driver | Notes |
|---|---|---|
| `web` (default; `AUTHENTICATION_GUARD`) | session / Eloquent | "Remember me" lifetime of 364 days. Password reset tokens expire after 60 minutes and are throttled to one per 300 s. `password_timeout` of 10800 s for re-confirmation |
| `remote_user_guard` | `app/Support/Authentication/RemoteUserGuard.php` | Reads the identity from `$_SERVER[AUTHENTICATION_GUARD_HEADER]` (default `REMOTE_USER`), with `apache_request_headers()` as fallback. An optional `AUTHENTICATION_GUARD_EMAIL` header is stored as the `remote_guard_alt_email` preference and used for mail routing. `validate()`, `hasUser()` and token methods throw "not implemented". `viaRemember()` returns false |
| `api` | Laravel Passport (`laravel/passport ^13`) | OAuth2 clients and personal access tokens. Keys come from `PASSPORT_PRIVATE_KEY`/`PUBLIC_KEY` or generated files. `correction:restore-oauth-keys` keeps a copy in the DB and restores it to disk |

Remote-user mode **trusts the header completely**. `RemoteUserProvider::retrieveById()` looks up the user by e-mail and creates one if absent. The first user created becomes site owner. Security therefore depends on the proxy stripping client-supplied headers (`TRUSTED_PROXIES`, `config/trustedproxy.php`). In this mode, registration and password reset are turned off (`LoginController::showLoginForm`), and logout redirects to `CUSTOM_LOGOUT_URL`.

`ValidatesEnvironmentVariables` (`integrity:validates-environment-variables`) refuses guards other than `web` and `remote_user_guard`, and requires `STATIC_CRON_TOKEN` to be empty or exactly 32 characters.

### 3.2 Login flow (`app/Http/Controllers/Auth/LoginController.php`)

```mermaid
sequenceDiagram
    participant U as User
    participant L as LoginController
    participant T as Throttle (IP key)
    participant E as Events
    U->>L: POST /login
    L->>L: audit log "User is trying to login using X"
    L->>T: incrementLoginAttempts()
    alt too many attempts
        L->>L: audit warn, sleep(5), LockedOutException
    end
    L->>L: attemptLogin()
    alt success
        L->>E: UserSuccessfullyLoggedIn -> StoresNewIpAddress -> (new IP) UserLoggedInFromNewIpAddress -> mail
        L->>L: session()->regenerate(), clearLoginAttempts
        L-->>U: redirect (Steam::getSafeUrl on url.intended)
        U->>L: next request hits Google2FA middleware if mfa_secret set
    else failure
        alt unknown e-mail
            L->>E: UnknownUserTriedLogin -> notify site owner
        else known user
            L->>E: UserFailedLoginAttempt -> notify user
        end
        L->>T: incrementLoginAttempts() again
    end
```

Details worth copying, and pitfalls:

- Throttling uses Laravel's `ThrottlesLogins` trait; limits are not overridden in the controller. The throttle key is **IP only** (`throttleKey()` = transliterated IP), so it does not protect a single account against a distributed attack. Each failed attempt increments the counter twice: once before validation, once after failure.
- The session is regenerated on login. Logout invalidates the session, regenerates the CSRF token and forgets the MFA cookie.
- `Steam::getSafeUrl()` guards the post-login redirect against open redirects.
- `ProfileController::postLogoutOtherSessions()` calls `Auth::logoutOtherDevices($password)`.
- **Blocked users:** `users.blocked` and `blocked_code`. The `Authenticate` middleware logs a blocked user out with a flash message (special text when `blocked_code = 'email_changed'`). `CatchBlockedUsers` in the API stack throws `AuthenticationException`.
- **E-mail change** (`UserRepository::changeEmail`): the old address is kept as `previous_email_*` preferences. Undo and confirm tokens are created, and the user is **blocked** with `email_changed` until they confirm. `HandlesChangeOfUserEmailAddress` sends a confirm link to the new address and an undo link to the old one (undo link carries `sha256(APP_KEY . oldEmail)`).

### 3.3 Multi-factor authentication

- Packages: `pragmarx/google2fa ^9` and a fork `jc5/google2fa-laravel` (`composer.json`). The middleware `PragmaRX\Google2FALaravel\Middleware` is in the `user-full-auth` and `2fa-check` groups (`bootstrap/app.php`).
- Config (`config/google2fa.php`): `lifetime` 0 (never expires), `keep_alive` true, `window` 1, `store_in_cookie` true (cookie `firefly_iii_mfa_token`), secret column `users.mfa_secret`, `forbid_old_passwords` false (replay is handled in app code instead).
- Enrolment (`app/Http/Controllers/Profile/MfaController.php`): the secret is generated into the `temp-mfa-secret` preference and shown as an SVG QR code. Activation requires the **account password** plus a valid code. The code is added to `mfa_history` so it cannot be replayed. Events: `UserHasEnabledMFA` / `UserHasDisabledMFA`, each sending a notification.
- Backup codes: 8 codes × 2 blocks × 6 lowercase characters (`PragmaRX\Recovery`), stored in the `mfa_recovery` preference as **plain values, not hashed**. Using one fires `UserHasUsedBackupCode`. At three or fewer remaining, `UserHasFewMFABackupCodesLeft` fires. At zero, `UserHasNoMFABackupCodesLeft` fires.
- Verification (`app/Http/Controllers/Auth/TwoFactorController.php`):
  - Replay protection: `mfa_history` keeps codes for 300 s.
  - Exponential back-off: `sleep(2 ** mfa_failure_count)`.
  - At 3 and 10 failures, `UserKeepsFailingMFA` notifies the user.
  - Above 20 failures, the user is logged out.
  - Every step writes to the audit log channel.
- `users.mfa_secret` is stored as-is. The model hides it in serialisation (`$hidden`), but it is not encrypted at the application level.
- MFA preferences are **system preference keys** (`config/firefly.php` `system_preference_keys`: `mfa_failure_count`, `mfa_history`, `mfa_recovery`, `temp-mfa-secret`, `access_token`, `login_ip_history`, `remote_guard_alt_email`, e-mail change tokens). `app/Support/Preferences.php` refuses user writes or deletes to these keys unless `$overrule` is set.

### 3.4 Passwords

- Hashing: `bcrypt()` (`UserRepository::changePassword`).
- Minimum length is 16 for registration, reset and profile change. `UserFormRequest` (admin) applies `secure_password` without `min:16`.
- `secure_password` validator (`app/Validation/FireflyValidator.php::validateSecurePassword`) runs only when the form submits `verify_password=1`. It calls `app/Services/Password/PwndVerifierV2.php`:
  - HIBP k-anonymity: SHA-1, 5-character prefix, `Add-Padding: true`, 3.14 s timeout.
  - **Fails open**: a network error or 404 returns "valid".
  - CSP `connect-src` includes `https://api.pwnedpasswords.com`.

### 3.5 HTTP security headers and session

`app/Http/Middleware/SecureHeaders.php` runs globally:

| Header | Value |
|---|---|
| Content-Security-Policy | `default-src 'none'; object-src 'none'; script-src 'strict-dynamic' 'nonce-…'; style-src 'self' 'unsafe-inline'; base-uri 'self'; font-src 'self' data:; connect-src 'self' https://api.pwnedpasswords.com [tracker]; img-src 'self' data: https://tile.openstreetmap.org 'nonce-…'; manifest-src 'self'` (+ `form-action` for a custom logout URL) |
| X-Frame-Options | `deny` (can be disabled with `DISABLE_FRAME_HEADER`) |
| X-Content-Type-Options | `nosniff` |
| Referrer-Policy | `no-referrer` |
| Permissions-Policy | `unload=(), geolocation=(), microphone=(), camera=(), payment=(), magnetometer=(), gyroscope=()` |
| Cross-Origin-Opener-Policy / Resource-Policy | `same-origin` |
| X-Permitted-Cross-Domain-Policies | `none` |
| X-Robots-Tag | `none` |
| X-XSS-Protection | `1; mode=block` |

The nonce is a fresh 16 random bytes per request, shared with Vite and views (`JS_NONCE`). CSP can be disabled with `DISABLE_CSP_HEADER`.

Session (`config/session.php`): `lifetime` 120 minutes, `expire_on_close` true, `encrypt` true, `http_only` true, `same_site` from `COOKIE_SAMESITE` (default `lax`), `secure` from `COOKIE_SECURE` (`.env.example` ships `false`). The web group includes `EncryptCookies`, `VerifyCsrfToken`, and a custom `StartFireflyIIISession` that adds a better "previous URL" feature.

Other protections:

- Error e-mails to the site owner (`app/Exceptions/Handler.php`) remove `password`, `password_confirmation`, `secret`, `token`, `api_key`, `client_secret` from the POST body, and `authorization`, `cookie`, `x-csrf-token` from headers. They are rate-limited (5 per 5 min, 15 per hour, 15 per 24 h) in `app/Jobs/MailError.php`.
- CSV export uses `League\Csv\EscapeFormula` against formula injection (`app/Support/Export/ExportDataGenerator.php`).
- `#[SensitiveParameter]` marks passwords and tokens in stack traces.

### 3.6 Registration and invitations

- `RegisterController` allows registration unless `single_user_mode` (an `AppConfiguration` key) is on and users already exist, or the guard is not `web`.
- The site owner invites by e-mail from `/settings/users/invite`. `UserRepository::inviteUser()` creates a 64-character random code that expires after **2 days**. Registration with a valid, unexpired, unredeemed code bypasses single-user mode, and `redeemCode()` marks it used.
- Events `InvitationCreated` / `NewInvitationCreated` notify the owner. Owner notification keys include `invite_created` and `invite_redeemed`.
- **There is no invite-into-administration flow.** The `invited_users.user_group_id` attribute is in `$fillable`, but the migration does not create that column.

---

## 4. Notifications

### 4.1 Channels (`config/notifications.php`, `app/Notifications/ReturnsAvailableChannels.php`)

| Channel | Status | Owner config | User config |
|---|---|---|---|
| Mail | Always on. Owner address = `SITE_OWNER` | — | user e-mail, or `remote_guard_alt_email` |
| Slack | Enabled | `AppConfiguration::getEncrypted('slack_webhook_url')`, checked with `UrlValidator::isValidWebhookURL` | encrypted user preference `slack_webhook_url` |
| Pushover | Enabled | encrypted app config `pushover_app_token` / `pushover_user_token` | encrypted user preferences with the same names |
| Ntfy | **Commented out** (config file `config/ntfy-notification-channel.php` and test classes remain) | — | — |
| Gotify, Pushbullet | Commented placeholders | — | — |

Secrets for channels are stored **encrypted** (`Preferences::setEncrypted` uses Laravel `encrypt()`). There is a small inconsistency: in `returnUserChannels()` the Pushover check is gated by `notifications.channels.slack.enabled`, not by the Pushover flag.

`NotificationSender::send()` sends in the user's language and catches transport errors (logging common SMTP misconfigurations) so a notification failure never breaks the request.

### 4.2 Notification catalogue

| Audience | Key (config) | Class(es) | Trigger |
|---|---|---|---|
| User | `bill_reminder` | `User/BillReminder`, `SubscriptionsOverdueReminder` | Cron `BillWarningCronjob` |
| User | `transaction_creation` | `User/TransactionCreation` | `MailsNewTransactionsReport` listener |
| User | `rule_action_failures` | `User/RuleActionFailed` | `NotifiesUserAboutFailedRuleAction` |
| User (security) | `new_access_token` | `User/NewAccessToken` | `NotifiesUserAboutNewAccessToken` |
| User (security) | `user_login` | `User/UserLogin` | New IP address (6-month history in `login_ip_history`) |
| User (security) | `login_failure` | `Security/UserFailedLoginAttempt` | Failed password |
| User (security, not configurable) | `new_password`, `enabled_mfa`, `disabled_mfa`, `few_left_mfa`, `no_left_mfa`, `many_failed_mfa`, `new_backup_codes` | `User/UserNewPassword`, `Security/*MFA*`, `NewBackupCodesNotification` | Password reset and MFA events |
| Owner | `admin_new_reg`, `user_new_reg` | `Admin/UserRegistration`, `User/UserRegistration` | `HandlesNewUserRegistration` |
| Owner | `new_version` | `Admin/VersionCheckResult` | `ChecksForNewVersion`, update cron |
| Owner | `invite_created`, `invite_redeemed` | `Admin/UserInvitation` | Invitation events |
| Owner | `unknown_user_attempt` | `Admin/UnknownUserLoginAttempt` | Login with an e-mail that does not exist |
| Both | test | `Test/*Test Notification{Email,Slack,Pushover,Ntfy}` | "Send test" buttons |

Security notifications are marked `configurable: false`, so users cannot turn them off. That is a good pattern for a finance product. Users toggle the configurable ones through `notification_<key>` preferences (`PreferencesController`). The owner is modelled as a non-user `OwnerNotifiable` (`app/Notifications/Notifiables/OwnerNotifiable.php`), so system alerts do not depend on any user row.

All security listeners implement `ShouldQueue` and are auto-discovered from `app/Listeners` (`bootstrap/app.php` `withEvents(discover: …)`). The default queue connection is `sync` (`config/queue.php`, `.env.example` `QUEUE_DRIVER=sync`).

---

## 5. Assessment

| Area | Strengths | Weaknesses / gaps |
|---|---|---|
| Tenancy | Clear tenant concept; FK and index on `user_group_id`; correction commands back-fill it | Nullable tenant key; dual `user_id`/`user_group_id` scoping; route binders still user-scoped; no global scope or row-level security |
| RBAC | Fine-grained role catalogue; safe-by-default API check (no roles means deny); owner invariants in membership updates | Most web form requests allow any logged-in user; no permission implication beyond OWNER/FULL; membership management not exposed; unfinished `IsAllowedGroupAction` |
| Site admin | Separate `roles` table; admin middleware; demo-user isolation | Site owner can bind any administration (break-glass access, not audited separately) |
| AuthN | Session regeneration; MFA with replay protection and back-off; HIBP; strong headers | IP-only throttle key; backup codes and MFA secret stored in clear; HIBP fails open; `COOKIE_SECURE=false` default; remote-user header trusted blindly |
| Notifications | Security alerts cannot be switched off; owner modelled separately; encrypted channel secrets | Only mail, Slack and Pushover active; no notification persistence or audit beyond logs |

---

## 6. Lessons for our Finance Module

### 6.1 Multi-company / multi-entity

1. **Make the tenant key mandatory and first-class.** Every business table gets `company_id` (or `entity_id`), `NOT NULL`, FK, and a leading position in composite indexes. Firefly's nullable `user_group_id`, added years later, needed back-fill commands (`correction:group-information`) and left two parallel query styles.
2. **Enforce scoping once, centrally.** Use an ORM global scope bound to a request-level `TenantContext`, plus PostgreSQL row-level security as defence in depth. Do not rely on each repository remembering `->where('company_id', …)`. Firefly's `setUserGroup()` carries a TODO admitting it does not check access.
3. **Separate the owner of a record from its tenant.** Keep `created_by` (user) for audit. Authorize only on `company_id` plus permission, never on `created_by`.
4. **Support group structures early.** Plan for legal entity → company group → consolidation scope, intercompany relationships, and per-entity base currency (Firefly's `transaction_currency_user_group.group_default` is the seed of that idea).
5. **Context switching.** Firefly stores the active administration on the user row (`users.user_group_id`). That is per-user, not per-session or per-tab. We should carry the entity in the URL or a request header, validate membership on every request, and never trust a body parameter alone. Firefly's `user_group_id` request parameter is checked, but it is "undocumented".

### 6.2 RBAC

1. Model **permissions** (for example `journal.post`, `journal.approve`, `period.close`, `vendor.bank_details.edit`) and **roles as named permission sets**, stored as data. Firefly's `config/user_roles.php` placeholder shows where this was heading.
2. Give implication an explicit definition, and test it. Firefly hard-codes "OWNER/FULL imply all", and nothing else is implied.
3. **Default deny everywhere.** Firefly's API trait denies when no roles are declared, but its form-request trait allows. Pick one rule and lint for it in CI, for example by failing the build if an endpoint declares no permission.
4. Keep a small **platform-admin** role outside tenants. Every cross-tenant access (Firefly's site-owner bypass in `UserGroup::routeBinder`) should be time-boxed, justified and audited.
5. Ship the membership-management UI and API (invite to entity, change role, remove member, transfer ownership) together with the invariants Firefly already codes (cannot remove the last owner).

### 6.3 Segregation of duties (SoD)

Firefly has no maker/checker concept. A finance module needs:

- **Approval workflows:** draft → submitted → approved → posted. Configure "creator cannot approve" per document type and amount threshold.
- **Conflicting-permission matrix:** for example, `vendor.create` + `payment.release`, or `journal.post` + `period.reopen`. Validate it when roles are assigned, and report on it periodically.
- **Privileged actions need step-up authentication:** re-enter password or MFA, the way Firefly requires the password for enabling MFA or deleting the account.
- **Read-only auditor** and **external accountant** roles, time-limited, with export rights tracked.

### 6.4 Authentication and security

- MFA mandatory for privileged roles; hash backup codes; encrypt TOTP secrets with a KMS key; add WebAuthn.
- Throttle by **account + IP**, add account lockout notifications (Firefly's owner "unknown user" alert is a nice touch), and fail **closed** or at least alert when the breached-password service is unavailable for admins.
- SSO via OIDC/SAML rather than a trusted header. If header auth is required, require mTLS or a signed assertion from the proxy.
- Reuse Firefly's header set (strict CSP with nonces, COOP/CORP, `no-referrer`), with `Secure` cookies by default.
- Keep Firefly's protected-preference idea: sensitive per-user keys that ordinary settings endpoints cannot overwrite.
- Notifications: make security and approval notifications non-optional, persist them (in-app inbox plus delivery log), and add Teams or webhook channels with signed payloads.
