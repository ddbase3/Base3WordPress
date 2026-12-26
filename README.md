# Base3WordPress

BASE3's host integration for WordPress. Its `WordPressUsermanager` implements
`Base3\CoreFoundation\Usermanager\Api\IUsermanager` using WordPress-native identities, site
roles and capability metadata. The WordPress host remains responsible for
account management and authorization decisions. The plugin registers the
adapter under `IUsermanager` without changing its constructor or DI bindings.

## Current identity and membership

`getUser()` and `getUserById()` return detailed identities with native WordPress
role slugs, role metadata, language and the BASE3 compatibility `role` field.
Native role slugs are stable `Role::$id` and `Role::$name` values. The
compatibility `admin` marker is based on the host's `manage_options` capability;
it is **not** an extra native WordPress role. `hasRole()` checks only assigned
WordPress roles, using their ID or slug, and never authorizes an operation.

`getRoles()` lists the current user's native roles; `getAllRoles()` lists the
site's registered roles. Each `Role::$permissions` entry is a BASE3 `Permission`
DTO for an enabled native capability, not a string. `getPermissions()` lists the
current user's enabled WordPress capabilities, excluding the role-name markers
stored in native `allcaps`. Administrators additionally receive descriptive
`system/admin` metadata. `getAllPermissions()` lists the administrator-visible
native capability catalog, including capability definitions with an explicit
false grant, and the BASE3 `system/admin` catalog entry. Neither method makes
a resource-specific authorization decision. Call `IAuthorizationService` for
all actual access checks.

`getGroups()` evaluates code-owned and editable BASE3 groups through the shared
`UserCriterionEvaluator`. The built-in `authenticated` and `anonymous` groups
are owned by `Core`; WordPress contributes `administration`
without redefining either built-in group. The project-owned `development` group's fixed criteria
include WordPress's native `manage_options` check, allowing site administrators
to reach the feature editor without an extra identity allowlist. Only valid
explicit editable membership prevents the
configured nonprivileged default-group assignment. A fallback can never grant
`administration` or `development`. `getAllGroups()` exposes the same code-owned
and managed BASE3 group catalog. BASE3 groups do not modify WordPress roles.

## Native user and role management

The adapter uses WordPress core to create accounts and to verify the current
user's old password before a password change. These calls remain subject to
WordPress's `create_users` permission and password handling.

Native role assignment and revocation require a valid positive user ID, a
registered role, WordPress's `promote_user` capability for the target and the
host's `editable_roles` filter. Revoking the current actor's own role is
rejected to prevent this API from removing their own administrative access.
Role capability additions/removals require native `manage_options`, a native
WordPress permission scope and an editable existing role. They use WordPress's
persistent role-capability API. These operations do **not** edit per-resource
grants. WordPress core has no native group-to-role inheritance contract, so
`assignRoleToGroup()` and `revokeRoleFromGroup()` explicitly return `false`.
The separate common authorization-administration interface continues to
advertise read-only native grant replacement, since WordPress does not provide
atomic per-resource role-grant replacement.

## User directory and search

`getAllUsers()` requires native `list_users` and enumerates the current site's
native users with identity-only results and deterministic display-name ordering.
It requests just ID, login, display name and email through `get_users()` and
reads each user's locale. It does not expand role or capability metadata for
every directory entry. Use `getUserById()` for a detailed native identity.

```php
$users = $usermanager->searchUsers('Mueller');
$users = $usermanager->searchUsers('max.mueller', 20, 0);
$users = $usermanager->searchUsers('max@example.org', 20, 20);
$users = $usermanager->searchUsers('12345');
```

`searchUsers()` treats its query as literal, case-insensitive text, not SQL or
JSON. Login, display name, email, first name, last name, full first/last name
and exact numeric IDs are matched. The query uses one prepared, paginated
native SQL statement against the installed WordPress tables, with site
membership filtering in multisite installations. It returns identity-only
`User` objects, in display-name and native-ID order. A blank search returns
no results; invalid limits or offsets throw `InvalidArgumentException` and
native query failures throw `RuntimeException`.

`list_users` is required for both directory operations. An HTTP/API caller
must independently perform the proper `IAuthorizationService` check and protect
its endpoint before exposing personal data. Search terms and results are not
persisted or logged by the adapter itself.

For security and architecture see `docs/authorization-wordpress.md`; for
personal-data handling see `PRIVACY.md` and the bridge root `PRIVACY.md`.

## Verification

From the WordPress plugin root, with the framework modules installed:

```sh
php -l modules/Base3WordPress/src/Adapter/WordPressUsermanager.php
php -l modules/Base3WordPress/test/Adapter/WordPressUsermanagerSmokeTest.php
php -l modules/Base3WordPress/test/Adapter/WordPressUsermanagerSearchTest.php
php modules/Base3WordPress/test/Adapter/WordPressUsermanagerSmokeTest.php
php modules/Base3WordPress/test/Authorization/WordPressGroupDiscoverySmokeTest.php
```

The isolated smoke test supplies WordPress fakes and exercises identity,
metadata, directory reads, native role/capability mutations and denied paths.
The separate PHPUnit test checks prepared user-search SQL without needing an
installed WordPress site:

```sh
vendor/bin/phpunit modules/Base3WordPress/test/Adapter/WordPressUsermanagerSearchTest.php
```

These tests cannot replace an integration run in WordPress, especially for
multisite role editing, database permissions, filters and user visibility.

## Dynamic WordPress tools and FileManager

The WordPress Tools menu uses canonical ClientStack `settingsdisplay` and the
`Base3\UiFoundation\Api\ISettingsTab` classmap contributions supplied by all
installed modules. The WordPress bridge checks `system/admin` and a WordPress
`base3_admin_display` nonce at the HTTP boundary; the owning tab's feature
audiences still decide visibility. Public game displays remain embeddable.

The host composes the canonical `Base3\ClientStack\FileManager\FileUploadService`
and `FileManagerHttpService` lazily over its existing
`WordPressManagedFileStorageService`. No FileBridge installation, new database,
new owner index or storage migration is required. `WordPressFileStorage` now
reports metadata types `dir` and `file` matching the common protocol. Files and
chunk-upload directories retain the original `DIR_LOCAL` paths. The project
binds the trusted `chatbot/default` collection owner; browser-provided owner
identities are ignored.

Run from the WordPress plugin directory:

```sh
php modules/Base3WordPress/test/Authorization/WordPressAuthorizationSmokeTest.php
php modules/Base3WordPress/test/Adapter/Base3WordPressFileManagerDispatchSmokeTest.php
```


## Grid transport regression

The WordPress host reserves `action=base3_dispatch` for its AJAX transport.
Fixed BASE3 GET operations must be passed to `ILinkTargetService`, which
encodes them as `base3_action`; dynamic GET grid parameters must not overwrite
the transport action. The existing `WordPressRequest` adapter restores the
domain action, and explicit POST actions take precedence. No new dispatcher
or authorization rule is required.

From this module directory:

```bash
node test/Adapter/WordPressGridActionTransportSmokeTest.mjs
php test/Adapter/WordPressGridActionTransportSmokeTest.php
```

The JavaScript regression executes the actual request mappers and shared
AjaxAdapter with WordPress, standalone and ILIAS URL fixtures, checking
initial list retrieval and HTTP 403 propagation. The PHP smoke exercises the
actual link builders, WordPress adapter and dispatch preparation with isolated
WordPress function stubs. Neither test replaces installed WordPress HTTP
verification or proves live authorization.


## Connection and session lifecycle (CoreFoundation 5.1.7)

The existing WordPress integration requires CoreFoundation >=5.1.7. Its
two adapters use the shared `AbstractDatabase` and `AbstractSession`
lifecycle contracts, without a new service binding or storage migration.

- `WordPressDatabase` continues to own its own mysqli connection using
  the existing WordPress database configuration. It does not manage
  `$wpdb`. Before dispatching new work outside a transaction or connection
  scope, an idle connection is checked with a read-only probe. A known lost
  connection may be replaced; an application statement that failed is never
  retried automatically. Use `withConnectionScope()` for advisory locks,
  temporary tables and connection-specific SQL state. A scope pins the
  connection, as does a transaction. Commit and rollback never reconnect.
  A failed rollback is reported and the uncertain connection is discarded.
- `WordPressSession` retains the existing PHP session, the `_base3`
  namespace, cookie configuration and WordPress login-bound identity
  rotation. `release()` saves changes and releases the session lock.
  `getId()` retains the established ID without locking. Short
  `withSession()` callbacks load current data, operate under the original
  lock, and release a lock acquired by the callback, including on exceptions.
  After release, individual accesses also use short scopes. Use a single
  scope for read/modify/write sequences; scopes are not transactions and
  must not enclose model calls or sandbox waits.
- On reopening, the adapter verifies both the original native PHP session
  and its persisted login binding. WordPress may retain its current user
  and user metadata in memory during a long request. The adapter therefore
  invalidates the native user-meta cache entry and verifies the existing
  login token with WordPress's own `WP_Session_Tokens` manager. Revoked
  tokens, changed bindings and missing native sessions do not start a
  replacement session. This revalidation applies to resumed session access;
  it is not an immediate cancellation mechanism for all agent work and is
  not atomic with WordPress logout. Native WordPress authorization checks
  remain independently required.
- The shared native lifecycle does not establish a new session in CLI.
  It can adopt an already active native PHP session and resume its own
  released session. Web initialization retains the existing cookie policy;
  the WordPress lab bootstrap already skips WP-CLI session initialization.
  The native save handler must implement locking and strict session-ID
  validation. Deployments with a custom handler or token manager must
  verify those properties and fresh token checks.

Apply the integration-only ZIP from the `base3-wordpress` plugin root,
not from the WordPress installation root. Regenerate the BASE3 classmap
and constructor caches if present. With the default bridge configuration
these are `wp-content/base3-private/cache/classmap.php` and
`wp-content/base3-private/cache/ctorcache.php`. If
`BASE3_WORDPRESS_DATA_DIR` is configured, use its `cache/` directory.
No other cache or persisted user data needs to be removed.

Run from the plugin root:

```sh
php modules/Base3WordPress/test/Adapter/WordPressSessionLifecycleSmokeTest.php
php modules/Base3WordPress/test/Authorization/WordPressAuthorizationSmokeTest.php
php modules/Base3WordPress/test/Bootstrap/WordPressCoreSplitBootstrapSmokeTest.php
```

The session smoke uses real PHP file sessions and a child PHP process
(`proc_open`), with isolated WordPress function/token-manager doubles.
It checks release/reopen after output, concurrent updates, nested scopes,
exception cleanup, ID stability, deletion, identity changes and native token
revocation despite stale cached metadata. It does not boot WordPress.

The database smoke needs mysqli and an explicitly configured disposable
MySQL/MariaDB database. Set `BASE3_WP_TEST_DB_HOST`,
`BASE3_WP_TEST_DB_NAME`, `BASE3_WP_TEST_DB_USER` and
`BASE3_WP_TEST_DB_PASSWORD` in the test process environment, then run:

```sh
php modules/Base3WordPress/test/Adapter/WordPressDatabaseLifecycleSmokeTest.php
```

It tests idle disconnect/reconnect, physical connection pinning, lost locks,
lost transactions, actual rollback and non-strict mysqli errors. The test
uses only per-connection state, a unique advisory lock and a temporary table;
it does not alter application tables or global server configuration.
On an installed WordPress site, additionally test a long chatbot request
with a second authenticated request in parallel, and a separate session
revoked while the first request waits. These runtime tests must be run in
the target PHP/WordPress environment; static checks do not prove them.

## Classmap authorization smoke fixture

The WordPress authorization smoke fixture implements the current CoreFoundation
IClassMap discovery methods getInterfaces and getClassesByInterface using
its existing synthetic registry. It enumerates indexed interfaces and
registered concrete classes without instantiating services. The smoke checks
known group discovery and an unknown interface before the existing authorization
assertions. Production discovery and authorization are unchanged.

## Shared audience dialog smoke

The authorization smoke renders ClientStack through the real MvcView with
the owning module English language catalog. It exercises the current grid
and selected-dialog requests, valid and invalid CSRF handling, and persisted
audiences instead of the obsolete bulk form and server success text. Existing
host authorization and storage checks remain active.
