# Base3WordPress: source-verified data processing

`Base3WordPressFileManagerOutput` authorizes FileManager calls through
`IAuthorizationService::decide()` for `system/admin`, a WordPress nonce check,
and a nonzero authenticated user identifier. It receives the trusted `chatbot/default` owner from the project composition,
never from client-supplied identities.

`Base3\ClientStack\FileManager\FileUploadService` associates upload session metadata and temporary
chunks with that identifier under `DIR_LOCAL/filemanager-upload/`.
`WordPressManagedFileStorageService` persists resources under
`DIR_LOCAL/storage/` using a hash of the configured owner. The existing
FileManager operations can remove resources; automatic lifetime and
retention/deletion guarantees are not established by this patch.

The module uses the active WordPress host capabilities and does not introduce
new external recipients or cross-border transfers. Actual deployments must
verify access to private directories (including Nginx), backups, retention,
delete workflows, legal bases, security, and data-subject rights separately.

## WordPress-native BASE3 groups and audiences (2026-10-19)

The active WordPress integration uses `IAuthorizationService` for the sole native
permission decision and `UserCriterionEvaluator` for both BASE3 group memberships
and feature eligibility. The former `WordPressUsermanager::can()` path is removed.
Feature and group requests use the authenticated WordPress identity, role slugs and
native capability APIs; the host supplies that data and no separate user table is
created.

The DB-backed `ISettingsStore` persists editable BASE3 group rules under
`base3wordpress/groups` and feature override expressions under
`base3_authorization_features/catalog`. Records may contain native user IDs,
role slugs, group descriptions, email domains, exact login/email criteria and
other plugin-defined criterion parameters. Operators can edit group rules and
feature audiences or remove unreferenced custom groups; code-owned group
memberships require code/deployment edits. Historical records may remain in
independent backups, logs or database copies. Source inspection does not establish
a retention policy, backup deletion frequency, or host access restrictions.

The existing `WordPressAudienceAdministrationService` exposes the host-owned
datasets to the unchanged `ClientStack` Groups/Features displays. No parallel
policy store, separate WordPress user table or new external recipient is added.
`base3wordpress/groups` may also store one `defaultGroup` name. When configured,
this names an editable, nonprivileged group for authenticated users with no
other effective group beyond the built-in `authenticated` group. It cannot be
used to grant `development` or `administration` automatically.

Read and write operations require both native `manage_options` and the BASE3
`development` group. The project-owned group's fixed membership includes
native site administrators with `manage_options`, so no extra allowlist is
needed. The generic WordPress AJAX bridge additionally checks its
`base3_admin_display` nonce; the shared ClientStack forms independently use
BASE3 session CSRF tokens bound to the validated WordPress login. User/role
identifiers and configured criteria are submitted to the same-site host;
public `chatbotdisplay` and game outputs are not converted into admin-only
endpoints. WordPress role slugs are edited via the shared schema-backed
`wordpressrolecriterion`, without creating native roles or grants. Authorization and nonce checks generate requests to the same
WordPress host; no new external recipient is introduced by this code.

An exact developer login/email allowlist is configured in the host's
`wp-config.php`; those values can be present in configuration deployment
artifacts and backups. Revoke a fixed entry through deployment configuration
and remove UI-managed additions through the Groups editor. An email domain
alone is not an administrator grant. Privileged identities and installed
criteria should be reviewed by the operator for collection, retention, transfer,
accessibility and misuse. This describes inspected source behavior only, not a
claim of GDPR compliance or production accessibility conformance.

## Bounded WordPress user-directory search (2026-10-21)

`WordPressUsermanager::searchUsers()` accepts an administrative free-text search
term and queries the host's existing `users` and `usermeta` tables. Matching
fields can include native user ID, login, display name, first name, last name,
email and locale. The function returns BASE3 `User` identities including email
and locale; it does not resolve or disclose role/capability grants per result.
ClientStack is responsible for limiting the public-facing AJAX projection and
performing explicit BASE3 authorization, native administrative access and CSRF
checks before it exposes any results.

The WordPress adapter also retains the host's `list_users` visibility restriction
and, for multisite, filters to users associated with the current site. Search
terms are parameterized and SQL LIKE metacharacters are escaped as literal
input. The query is limited to 1..100 matching identities per call with stable
pagination. Neither the query nor results are deliberately written to plugin
persistence, caches or application logs. Existing WordPress database storage,
backup processing, query diagnostics and possible host-level SQL logging remain
outside this adapter; those operator-controlled processes may retain or expose
query contents, and their retention must be verified for each deployment.

No new external recipients, independent user data store, schema migration,
or automated retention/deletion process is introduced. Native WordPress user
changes and deletion remain owned by the host; existing backend copies and
backups follow deployment-specific rules. The effective permissions, role
assignments, lawful basis, security controls, and completeness of deletion
cannot be established from this repository alone. This is a technical source
inventory, not an assertion of GDPR compliance.

## WordPress usermanager completion (2026-10-22)

The active `WordPressUsermanager` reads current identity fields and assigned
native role slugs through WordPress core. Detailed identities may contain user
ID, login, display name, email, language, compatibility role and effective
native-role capability metadata. Directory enumeration now requests only ID,
login, display name and email with WordPress's site-bound user query and reads
locale separately, without resolving every result's roles. Both enumeration
and search require `list_users` and must be protected at their actual HTTP
entry points with the required BASE3 authorization.

Native user creation, credential changes, role assignment/removal and role
capability writes modify WordPress's existing stores only when their native
capabilities and role filtering permit the action. WordPress owns password
hashing, invalidation and event notifications. The BASE3 adapter does not
persist an additional copy of user identities, passwords, capabilities or
search queries. WordPress user metadata, options, third-party plugins, logs,
backups and retention/deletion remain deployment-owned and require independent
verification. Native group-to-role changes are not implemented because
WordPress core does not provide such a relationship. No new external recipient
or cross-border transfer follows from the inspected adapter code.

## Shared FileManager without a storage migration

WordPress retains `WordPressFileStorageFactory` and
`WordPressManagedFileStorageService` and the existing deterministic owner hash.
Only HTTP dispatch and chunk-upload processing now use the already installed
ClientStack services through lazy DI factories. The storage metadata vocabulary
`dir`/`file` matches `IFileStorage` and ClientStack without changing filesystem
layout or existing file contents. The host still authorizes native administration,
the same-site WordPress nonce and a trusted current user at each HTTP request.
There are no new recipients or retention policies; deployment access protection
and backup deletion are outside this change.

## Canonical group discovery correction (2026-11-06)

WordPress now uses the unchanged framework-owned `anonymous` and
`authenticated` groups instead of two duplicate WordPress declarations.
The WordPress-specific `administration` and project-owned `development`
membership rules remain unchanged. No stored membership records are migrated,
no new personal data is collected, and existing `ISettingsStore` records and
retention behaviors remain the same. The existing private file storage is untouched.


## Database and session lifecycle (2026-12-25)

The existing BASE3 PHP session namespace and login binding
(`_base3`, `_base3_auth_context`) are unchanged. The binding contains an
anonymous marker or the native WordPress user ID and a keyed hash of the
WordPress login session token. The raw token is used in request memory by
the existing host binding and its native token verification, not deliberately
persisted or logged by this adapter. On resume, the adapter invalidates the
existing WordPress user-meta cache entry and uses the native token manager
to verify whether the token is still valid. Rejected sessions are not replaced
or written by the resume operation. Normal session release saves current
state to the same configured PHP session handler while freeing its lock;
short scopes do not create an additional data store. Explicit session
destruction still destroys the native PHP session and does not itself log
the user out of WordPress.

WordPress owns login-token issuance, expiry and revocation. PHP session
retention/deletion, access to the configured native save handler, backups,
cache storage and any custom WordPress token-manager processing remain
deployment-specific. Native-token verification at resume does not guarantee
immediate cancellation of unrelated in-flight agent work. The native
session handler's locking and strict-ID support must be verified.

BASE3 continues to use its existing separate mysqli connection to the
configured WordPress database. Read-only liveness probes do not carry
application user data; application statements with uncertain outcomes are
not replayed. No new database, schema, external recipient or transfer is
introduced. Host SQL/error logging, database retention and backup deletion
remain the operator's responsibility. The new isolated regression scripts
use synthetic session identities and temporary test data, not production
user metadata. These source-level changes do not establish deployment
compliance or actual host retention and revocation behavior.

## Classmap authorization test fixture

The WordPress authorization smoke enumerates only its synthetic in-process
class registry. The test-only contract alignment does not create sessions,
inspect real users, resolve production services, change grants, persist data
or introduce new processing, recipients, transfers or retention.

## Shared audience dialog smoke

The test uses the real shared presentation and language catalog over synthetic
users, in-memory settings and an isolated in-memory session. It verifies
request protection and the unchanged host settings authority without accessing
real accounts or creating a new production endpoint, store, recipient or
retention policy.
