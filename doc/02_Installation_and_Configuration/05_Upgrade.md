# Upgrade Information

The following steps are necessary during updating to newer versions.

## Upgrade to 2027.1.0
- [Classification Store] Changed: applying or importing a store configuration spills it to a `TEMPORARY` table instead
  of holding it in memory, so peak memory no longer scales with the size of the file; it needs the
  `CREATE TEMPORARY TABLES` privilege on the application's database connection, and under the `dev` environment
  `doctrine.dbal.profiling: false` must be set, because the profiler holds every query and so peak memory grows with
  the file again (`--no-debug` does not switch profiling off, as it is bound to `kernel.debug`).
- [Export] Changed: the CSV and XLSX export header of a Classification Store column now carries the title of its group,
  as `Group - Key`, so an importer configuration that matches on header text needs remapping. The group part is
  resolved in the export's locale while the key part is the title saved when the column was configured, so the two
  halves can be in different languages. Two groups that share a title still export identical headers for the same key.
- [Custom Reports] Changed: a report is no longer assumed to use the `sql` adapter while it has no data source yet.
  With the `sql` adapter disabled (`pimcore_custom_reports.enabled_adapters.sql: false`), `POST
  /bundle/custom-reports/config/add` answers success for the new, empty report, and `PUT
  /bundle/custom-reports/config/{name}` looks up the adapter of the data source that is sent instead of the one of the
  stored report, so a report of another adapter type can be created and saved. A report without any data source can be
  saved without an adapter. Before, these calls answered `404` `Adapter with type: sql not found`.
- [Custom Reports] Changed: opening or listing a stored report whose adapter is not available (e.g. a `sql` report
  while the `sql` adapter is disabled) answers success; the columns are returned without the adapter's metadata (order,
  filter and label restrictions). Before, the call answered `404`. Running such a report (data, chart, export) still
  answers `404` until the adapter is enabled again.
- [Versions] Added: the versions of an element (`GET /pimcore-studio/api/versions/{elementType}/{id}`) carry `draft`.
  It is `true` for a version that is newer than the saved state of the element and is not an auto-save version, the
  version `POST /pimcore-studio/api/versions/{id}` publishes in place. `Version` (schema) has the optional constructor
  argument `draft` and `isDraft()`.
- [Assets, Documents, Data Objects] Changed: a locked element, whether it carries the lock itself or inherits it from a
  parent, is no longer renamed or moved through `PATCH` or `PUT` (the same rule as for delete). The request answers
  `403`, also when it unlocks the element and moves or renames it at once. Unlock the element first.
- [Elements] Changed: setting an edit lock (`POST /elements/{elementType}/editlock/{id}`) needs the `save` permission
  of the element (`publish` for assets), not only `view`. Before, a user who may only view an element could lock it.
- [Elements] Changed: creating a folder (`POST /elements/{elementType}/folder/{parentId}`) checks the `create`
  permission of the parent before it looks for an existing folder of the same name, so a user without it gets `403`
  whether the name is taken or not. Before, a taken name answered `409` first.
- [Elements] Changed: creating a replace usages job (`POST /elements/usage/replace/{elementType}/{id}`) needs the
  `view` permission on the source and on the target and answers `404` for a missing and `403` for a hidden element.
  Before, the job was created and ended without a change.
- [Versions] Changed: an auto-save version of another user is no longer reachable by its id: reading, publishing and
  updating it (`GET`, `POST` and `PUT /versions/{id}`, and the version's binary and preview routes) answer `403`, as
  the version list and the delete already do.

## Upgrade to 2026.4.1
- [Documents, Assets] Fixed: `GET /documents/{id}` and `GET /assets/{id}` now return the `permissions` restricted by the
  current workflow place, as `GET /data-objects/{id}` does. A permission the place denies (for example `save`,
  `publish` or `unpublish`) is returned as `false`, so Studio no longer offers save and publish actions or their
  keyboard shortcuts that the server then rejects with `403`. The same applies to the response of `PUT /documents/{id}`
  and `PUT /assets/{id}`. Clearing the thumbnails of an asset (`DELETE /assets/{id}/thumbnail/clear`) now also returns
  `403` when the place denies `publish`.
- [Workflows] Fixed: when an element is in several workflows whose current places disagree on a permission, the
  `permissions` of the grid and of the detail responses now follow the workflow with the higher priority, as the
  write endpoints already do. Before, the workflow with the lower priority won.
- [Workflow] Security: submitting a workflow transition now requires the permission needed for the change it applies:
  `publish` for transitions that publish the element, `unpublish` for transitions that unpublish it, `save` or
  `publish` for transitions that save a version, and otherwise `publish` for published elements and `save` or
  `publish` for unpublished ones. Transitions on assets require `publish`. Global actions that save the element need
  the same permission as saving it, and global action guards are now also checked on submit. Refused requests return
  `403`. The workflow details only list transitions and global actions the current user may submit.
- [Documents, Data Objects] Security: cloning a published document or data object into a target where the user has
  the `create` but not the `publish` permission now creates the copy unpublished. This also applies to the children of
  a recursive clone. Users with the `publish` permission on the target are not affected.
- [Data Objects] Read-only fields are now ignored on write: updating (`PUT /data-objects/{id}`) or patching a data
  object no longer changes fields marked as `noteditable` (including `noteditable` fields inside localized fields) or
  the fields that store the marking of a workflow supporting the class. Change a workflow marking through a workflow
  transition and other read-only fields through the Pimcore PHP API.
- [Elements] Security: workflow place permissions (`save`, `delete`, `rename`, `view`, `settings`, `versions`,
  `properties` and `modify`) are now enforced on all Studio API element permission checks, not only `publish` and
  `unpublish`. Requests that the current workflow place denies (for example updating, patching, renaming, moving or
  locking an element, or reading its versions) now return `403`, like the core `isAllowed()` and the Classic admin UI.
- [Element tree] Security: the element tree endpoints now apply the element permissions consistently. A tree request with a
  PQL filter (`pqlQuery`) only considers elements the user may view. For elements the user may only list, the asset
  metadata and the document title and description are returned empty.
- [Users] Security: the password reset mail is no longer written to the email log, because its body contains a
  temporary login link.
- [Data Objects] Security: search requests that address a localized field language the user may not view (language
  permission "Localized Fields - view" of the workspace) now return `403`. This applies to the PQL filter of the grid
  and tree endpoints (`system.pql` column filter, `pqlQuery`), including raw `QUERY(...)` strings, to sort keys with a
  language and to column filters with a `locale`. A language is only accepted if the user may view it in every data
  object workspace they have. Administrators and users without language restrictions are not affected.
- [Users, Roles] Security: for non-admin users who may manage users (`users` permission), saving and cloning users
  and roles now also compares workspaces, restrictions and copies with the caller's own rights. Administrators are
  not affected.
  - Saving a user or role (`PUT /user/{id}`, `PUT /role/{id}`) returns `403` and changes nothing if a submitted asset,
    document or data object workspace carries a right the caller does not hold on that element (for data objects
    including the localized view and edit languages and the custom layouts), or if the class, document type or
    website translation language restrictions would allow more than the caller is allowed (an empty list means
    "unrestricted"). The whole submitted set is checked, so a user or role whose workspaces exceed the
    caller's rights has to be reduced first.
  - Cloning a user or role (`POST /user/clone/{id}`, `POST /role/clone/{id}`) returns `403` and creates nothing if the
    source holds a permission, role, restriction or workspace right the caller does not hold.
  - Creating a service user from a user (`POST /service-user/from-user/{id}`) follows the same rule as cloning. Creating
    and updating a service user (`POST /service-user`, `PUT /service-user/{id}`) applies the workspace and restriction
    rules above, including the document types.
- [Grid Export] Security: CSV and XLSX exports no longer contain the path of related elements the exporting user may
  not view. For data objects this applies to relation, reverse relation, advanced relation, image, hotspot image and
  image gallery fields: such targets are left out of the cell. For assets, custom metadata columns of type object,
  document and asset are exported empty for such targets. Targets the user may view are exported as before.
- [GDPR] Changed: the GDPR export of Pimcore users (`providerKey=pimcore_users`) does not contain the
  `passwordRecoveryToken` field any more, and `twoFactorAuthentication` only contains `enabled`, `required` and `type`.
  Non-admin users no longer find or export administrators through this provider (the export returns `403`).
- [Documents] Security: the renderlet endpoint (`GET /documents/renderlet/render`) only renders controllers that can be
  selected as document controllers (public `*Action` methods of app/bundle controllers outside the `Pimcore`,
  `Symfony`, `Doctrine` and `Sensio` namespaces, in `Class::method` or `service.id::method` notation). Other
  controllers, including all Studio API controllers, are rejected with `403`.
- [Recycle Bin] Security: deleting an element (`DELETE /elements/{elementType}/delete/{id}`, batch delete and the
  recycle-bin step of the delete job) now checks the `delete` permission and the lock before the recycle bin item is
  written; the delete job checks them for every child as well, and a direct delete also checks a veto of the delete
  event first. A delete refused by these checks no longer leaves a recycle bin item behind.
- [Recycle Bin] Security: restoring a recycle bin item (`POST /recycle-bin/restore`, also as a job) is now refused with
  the error key `error_recycle_bin_restore` if the stored element, or one of its stored children, still exists.
  Before, the restore overwrote the live element and renamed it to `<key>_restore`. Recycle bin items of elements that
  were never deleted can no longer be restored and can be deleted from the recycle bin.

## Upgrade to 2026.4.0
- [Export] Changed: the CSV and XLSX export of elements and folders escapes header and cell values that start with `=`,
  `+`, `-` or `@` with a leading `'`, as the translation, asset metadata and SEO redirect exports already do, so
  spreadsheet programs no longer read them as formulas. This includes negative numbers stored as text (`-5` becomes
  `'-5`).
- [Assets] Changed: a list or object sent as the value of a metadata which stores a single value (e.g. `input`,
  `textarea`, `select`, `checkbox`, or `numeric`, `country`, `language`, `wysiwyg` and `user` of
  `pimcore/asset-metadata-class-definitions`) is refused, and nothing of that asset is saved. Before, the call answered
  success and removed the stored value. `PUT /assets/{id}` and `PATCH /assets` with one asset return `422`; patching
  several assets or a folder runs as a job, which reports the refused asset as failed. The message names the metadata
  and the value. `null`, `""` and `[]` clear the value; `""` also clears a `user` metadata, which raised a `TypeError`
  (HTTP 500) before. The check runs when the value is converted, so on `PUT /assets/{id}` it comes before the
  `pre_set.asset_custom_metadata` event: a listener can no longer turn a list or object sent for such a metadata into a
  scalar. Such a listener has to convert the value in the request or in a custom data definition (`transformSetterData`).
- [MCP] Changed: a tool call to a configured MCP server (`/pimcore-mcp/studio/<slug>`) with an argument the tool does
  not declare answers a tool error naming it and the accepted arguments, and the tool does not run. Before, the argument
  was dropped and the call reported success. A tool whose input schema allows additional properties still receives
  them. Prompts and MCP clients that send other arguments must leave them out. A bundle with an MCP server of its own
  refuses the same calls with `UndeclaredToolArguments::refusal()`.
- [MCP] **Changed, custom MCP tools must be adapted:** the bundle requires `mcp/sdk` `^0.10` (before:
  `^0.7 || ^0.8 || ^0.9`).
  - Update with `composer update -W`, so that a locked older SDK is replaced.
  - mcp/sdk 0.10 moved its classes without aliases. Change the imports in your own tools and servers:

    | Before | After |
    |---|---|
    | `Mcp\Capability\Attribute\McpTool` | `Mcp\Server\Capability\Attribute\McpTool` |
    | `Mcp\Capability\Attribute\Schema` | `Mcp\Server\Capability\Attribute\Schema` |
    | `Mcp\Capability\*` | `Mcp\Server\Capability\*` |
    | `Mcp\Server` (the class) | `Mcp\Server\Server` |
    | `Mcp\Event\*` | `Mcp\Server\Event\*` |
    | `Mcp\JsonRpc\MessageFactory` | `Mcp\Schema\MessageFactory` |
    | `Mcp\Exception\ToolCallException` | `Mcp\Server\Exception\ToolCallException` |
    | `Mcp\Exception\*` | `Mcp\Server\Exception\*`, `Mcp\Client\Exception\*` or `Mcp\Schema\Exception\*` |

    The result and content classes under `Mcp\Schema\` (`CallToolResult`, `TextContent`, `ToolAnnotations`, ...) keep
    their names. The [mcp/sdk changelog](https://github.com/modelcontextprotocol/php-sdk/blob/main/CHANGELOG.md)
    has the full list.
  - A tagged tool whose method still uses `Mcp\Capability\Attribute\McpTool`, or that has the old
    `Mcp\Capability\Attribute\Schema` on the method or a parameter, stops the container compile: 0.10 would ignore the
    old `Schema` silently and the parameter would lose its schema.
  - Behaviour changes of mcp/sdk 0.10 your tools may meet:
    - A parameter typed `mixed`, `object` or not at all receives `\stdClass` for a JSON object. A parameter typed
      `array` receives arrays at every level, as before.
    - A nullable parameter with a default receives `null` when the client sends `null`.
    - `CallToolResult` sends an explicit `structuredContent: null`. Leave the argument out when there is none.
    - A session saved by the earlier SDK is not accepted: the client reconnects. JSON-RPC batches are refused.
  - On the Studio MCP servers, an object parameter no longer accepts an array: a client sends `{}`, `null` or leaves
    the parameter out, not `[]`.
  - On the Studio MCP servers, arguments that do not fit a tool are answered as a tool error (`isError: true`)
    instead of the JSON-RPC error `-32602`.
  - On the Studio MCP servers, the `arguments` of a `tools/call` request are an object or left out. `"arguments": []`
    and `"arguments": null` are refused with `-32602`, also for tools without parameters; send `{}` or leave
    `arguments` out.
- [MCP] On the configured Studio MCP servers, an MCP session belongs to the user who initialized it. A request with
  that `Mcp-Session-Id` from another user is answered with `404`, like an unknown session. A session initialized before
  the update is answered with `404` as well; the client initializes a new one.
- [MCP] Deprecated: `Pimcore\Bundle\StudioBackendBundle\Mcp\Tool\ObjectParameterNormalizer` and
  `Pimcore\Bundle\StudioBackendBundle\Mcp\Tool\ToolInputSchemaNormalizer`. mcp/sdk 0.10 keeps `{}` and `[]` apart,
  so declare an object parameter with `#[Schema(type: 'object')]` instead. Both keep working on 2026.x, raise a
  deprecation and are removed in 2027.1.
- [Tags] Changed: the element tag endpoints (list `GET /pimcore-studio/api/tags/{elementType}/{id}`, assign,
  unassign and batch) require the permission of the element type (`assets`, `documents` or `objects`) in addition to
  the tag permission, as the other element endpoints do. A user without it receives `403`. These endpoints also
  answer `403` (before: `422`) for an element type they do not know.
- [Perspectives] Changed: creating, updating or deleting a perspective or element tree widget that cannot be written
  now fails with `NotWriteableException` (HTTP 500) and stores nothing. This covers definitions from configuration
  files, built-in IDs, the write target `disabled`, and `symfony-config` outside debug mode. Before, these calls
  answered `200`, mostly without effect. With `symfony-config` outside debug mode they wrote a file to `var/config`.
  Deleting a built-in ID, or an unknown ID while the write target is read-only, answers `500` instead of `404`.
  - Affects API clients and custom code that write these configurations.
  - Check `isWriteable` before updating or deleting. An element tree widget now answers `isWriteable` as its schema
    documents and keeps `writeable` beside it, so the widget editor disables Save and Delete as the perspective editor
    does. To change such configurations through the API, use a writeable write target
    (`config_location.studio_perspectives` and `config_location.element_tree_widgets`). A definition from a
    configuration file is changed in that file.
  - A custom widget config that exposes its flag only as `isWriteable()` is serialized as `writeable`, which the
    widget editor does not read: add a `getIsWriteable()` getter (see [Custom Widget Types](../03_Extending/11_Perspectives/01_Extending_Widgets.md)).
- [Mercure] Changed: Studio works with Mercure 0.x and 1.x hubs (with or without `protocol_version_compatibility 8`)
  and detects the hub's protocol (`mercure_settings.protocol_version`, default `auto`).
  See [Mercure Setup](./01_Mercure_Setup.md).
  - Restart the Messenger workers after updating.
  - Fixed: long-running workers no longer publish with an expired token.
  - The 0.x protocol is removed in the next major (https://github.com/pimcore/platform-version/issues/889).
- [Elements] Deprecated: `coauthorType` and `coauthor` in the bodies of the element patch and update endpoints
  and of `PUT /pimcore-studio/api/versions/{id}`. They still work, are marked `deprecated` in the OpenAPI schema and
  raise a deprecation notice. They are removed in 2027.1 (https://github.com/pimcore/platform-version/issues/814).
  The coauthor is set by the server.
- [Authentication] Deprecated: static MCP personal access tokens (`pimcore_studio_backend.mcp.authentication.tokens`,
  handled by `PatAuthenticator`). They keep working on 2026.x; configuring them and each request they authenticate
  raise a deprecation. They are removed in 2027.1. Migrate integrations to MCP access tokens issued for a dedicated
  Pimcore user (`McpAccessTokenServiceInterface::issue()`), and people to OAuth `authorization_code`. See [MCP Server](../04_Development_Details/08_MCP_Server.md#patauthenticator-external-clients---deprecated).
- [Service Users] Added: machine identities, a Pimcore user of type `serviceuser` (a `Pimcore\Model\User` whose `isServiceUser()` is true),
  managed through the new "Service User Management" endpoints and the console command
  `studio-backend-bundle:service-user:mcp-token`. Everything is additive: no existing endpoint, schema or user type
  changes. The service-user endpoints need a core release that provides `User::newServiceUser()`
  (pimcore/pimcore#19692). See [Service Users](./08_Service_Users.md).
- [Service Users] Semantic notes, for code that works with users:
  - A service user never logs in with a password. Setting one or setting it as an administrator is refused on the
    core class; every save stores an unusable random value that no password verifies against (as users created
    through OpenID Connect have), so `Authentication::isValidUser()` treats it like any user. It is never an administrator, has no two-factor authentication and cannot log in to
    Studio. Its `email` is an optional contact address for the team responsible. Logging in and password recovery do
    not use it.
  - Identity kinds never mix. `User::getByName()`, `User\Listing` and the user endpoints return humans only: the
    user tree and lists leave service users out, and the endpoints that read or change one user by id (detail,
    update, password, delete, login link, two-factor reset, object dependencies) answer `404` for a service-user id.
    Only the user image is served for any id, as authors are shown by id. A service user is reached through the
    service-user endpoints, and its name is unique across humans and service users. Nothing converts one kind into
    the other: creating a service user from a human copies permissions, roles and workspaces and leaves the human
    unchanged.
  - `User::getById()` returns the `User` for a service-user id as for any user id, with `isServiceUser()` true. Code that
    assumes an id always names a human must call `isServiceUser()` first.
- [Service Users] MCP server sharing: a service user's entry in `access.shared_users` is stored with `canRead` and `canEdit` false, whatever the client sent; `canAccess` is kept as sent. See [MCP Server Management](../04_Development_Details/09_MCP_Server_Management.md#access-and-sharing).
- [Service Users] Added: the service-user schema carries `responsibleUsers` and `responsibleRoles` (lists of ids, the
  people and the roles who answer for the service user), and `POST /service-user` and `PUT /service-user/{id}` accept
  both as optional lists. On create a missing list means none; on update a missing (or `null`) list keeps the stored
  values and an empty list clears them. An unknown user or role id answers `404`; a
  service-user id in `responsibleUsers` answers `422`. Needs `pimcore/pimcore` with `User::getResponsibleUsers()` and
  `getResponsibleRoles()`. Additive; no endpoint or permission changes.
- [Service Users] Added: the service-user schema (`GET /pimcore-studio/api/service-users` and
  `/service-user/{id}`, and the responses that return it) carries `clientCredentialsEnabled` (whether the OAuth
  `client_credentials` grant is on) and `mcpTokens` (`active`, `latestExpiresAt`; a summary of the MCP access tokens,
  read with one grouped query for the whole collection, as are the client ids). Additive; no endpoint, permission
  or token lifetime changes.
- [Service Users] Changed: `clientSecret` is nullable in the service-user credentials response (create, create from a
  user, rotate secret). It is `null` while `pimcore_studio_backend.oauth.client_credentials.enabled` is off; the key is
  still present. See [Service Users](./08_Service_Users.md#which-credential-to-use).
- [OAuth] Added: the Client Credentials grant for clients bound to a service user, behind
  `pimcore_studio_backend.oauth.client_credentials.enabled` (default `false`). Its tokens last
  `oauth.client_credentials.access_token_ttl` seconds (default 900, minimum 60) and carry no refresh token. Nothing
  changes until the switch is turned on. The guarantee that every token acts for a logged-in human no longer holds
  once it is on. See [OAuth Server](./06_OAuth_Server.md#service-user-clients-client-credentials).
- [Classification Store] Changed: a store created through Studio or by a configuration import is created on the
  `document` engine instead of EAV. Existing stores are untouched, and `pimcore:classificationstore:flip` still
  changes a store's engine. `engine` now reports the resolved engine, so a store that stores none reports `eav`.
- [Classification Store] Changed: a configuration import refuses a `multiValue` key in a store whose engine cannot
  address qualifiers, reporting it as a conflict and skipping it. A key the store already carries is not refused.
- [Classification Store] Changed: an `imageGallery` or `encryptedField` key now exports its value in the grid
  export, where it previously produced an empty cell.
- [Classification Store] Added: disabled keys can be listed and re-enabled.
- [Classification Store] Added: the key and key-group assignment reads carry a key's resolved select options and
  unit vocabulary, so a configuration screen no longer needs the object editor to learn them.
- [Classification Store] Added: a saved grid column showing a classification store attribute also records the
  identifiers of its group and key. Configurations saved earlier keep working.
- [Classification Store] Changed: a classification store column filter addresses the search index by group and key
  identifier instead of by name. It needs `generic-data-index:deployment:reindex` and finds nothing on an index
  built before that.
- [Classification Store] Fixed: a classification store column filter searches the language the key is kept in — the
  column's language only for a localized key — where it previously returned no row for a non-localized key.
- [Classification Store] Changed: a classification store filter the grid cannot apply is refused with a `422`
  naming the key, instead of returning every row.
- [Classification Store] Added: collections, groups, sub groups and keys carry free-form custom metadata, readable,
  editable and exportable with the store configuration. Pimcore itself reads none of it.
- [Classification Store] Changed: a group's key relations are loaded once per request and shared by every consumer,
  and the within-group key order of `objectData` and the search preview is now deterministic (`sorter` ascending,
  then id), where it was whatever the database returned.
- [Classification Store] Added: every key of the three layout responses carries an optional `title`, the key
  configuration's label resolved for the requesting user's language, or `null` when no language of the chain holds
  one. It is resolved server-side: do not treat it as a translation key, and keep falling back to `name` for display.
- [Classification Store] Added: the key configuration responses carry the raw stored `title`, untranslated and with
  no fallback to `name`. `POST /classification-store/configuration/keys/add` accepts an optional `title`; sending
  none, `null` or `""` keeps writing the name.
- [Classification Store] Changed: `title` or `description` sent as `null` to
  `PUT /classification-store/configuration/keys/{id}` now clears the stored value instead of leaving it alone.
  Leaving the field out still keeps it.
- [Classification Store] Changed: `layout-by-group`, `layout-by-collection` and `key-group-relations` return their
  items in a new order (`sorter` then id; relations grouped by group id first). A client that pages
  `key-group-relations` gets different relations on a given page than before. No response schema changed.
- [Classification Store] Added: the three object layout responses carry a `title` on every active group and key of a
  classification store field. The key title falls back to the key's `name` as a last resort, so the editor never
  renders a blank label; the group title is the group's `name`.
- [Classification Store] Added: `GroupLayout` carries an optional `title` holding the group's `name`, so a group
  added in the session reports the same shape as a pre-loaded one.
- [Classification Store] Added: sub groups, the per-store vocabulary a key's assignment to a group can be tagged
  with.
- [Classification Store] Added: a key reports and accepts its own `localized` flag; no value means the class field
  decides.
- [Classification Store] Added: a key's assignment to a group can be written and read with its own per-assignment
  options — definition override, sub group and metadata — and the generated identifiers are published alongside.
  The definition override is stored and published but not yet applied to the rendered field definitions.
- [Classification Store] Changed: adding a key's assignment no longer resets its sort order and mandatory flag when
  the payload omits them. Two payloads that used to pass are now refused: a create or update carrying an identifier,
  and an assignment naming a key id that does not exist.
- [Classification Store] Added: `indexed`, a reserved member of a key's own definition rather than of an
  assignment's `metadata`. Changing it enqueues a deferred remap of every search index the key's store reaches.
- [Classification Store] Added: a key of type `multiValue` declares one value per variant, and the object data
  endpoints read and write it through the core store's qualified API. `variants` or `multiValue` written into the
  definition of any other type are ignored, not migrated.
- [Classification Store] Added: a store's whole configuration can be exported and imported as one file, from the
  store editor, the store-scoped import endpoint and the commands
  `studio-backend-bundle:classificationstore:export` and `:apply`. Importing a file describing the same store
  creates and updates but never deletes, so un-assigning a key stays a manual step. Importing a file describing a
  *different* store duplicates it: the configuration the target held is replaced, **which removes the stored values
  under every removed group, and importing again does not bring them back**. Send `dryRun` for the report without
  writing.
- [Classification Store] Changed: a key's own `localized` flag is honoured by the object data endpoints, so a key
  localized inside a non-localized field is read and written per language.
- [Classification Store] Changed: a classification store grid column reads the language its key decides, and may be
  offered a language where the field itself is not localized.
- [Classification Store] Changed: a store configuration export refuses when the configuration changed while it was
  being written, and must be run again — a truncated download over HTTP, a failed command on the console.
- [Listing] Changed: a collection request body that omits `filters` is paged with the documented defaults instead of
  returning every row. Send `filters.page` and `filters.pageSize` and walk the pages until you have `totalItems`.
- [Listing] Fixed: a client-supplied `equals` filter on the column a route-scoped listing is already scoped by
  narrows that scope instead of replacing it. Reach another scope through its own route.
- [Listing] Fixed: a `date` filter on a date column stored as a Unix timestamp selects the window it names, instead
  of matching nothing or everything. Such a filter returns different rows than before.
- [User] Added: `welcomeScreenTarget`, the page Studio opens after login when the welcome screen is on, as
  `<provider>:<id>` (e.g. `studio-dashboards:<dashboard id>`). The user (`GET /pimcore-studio/api/user/{id}`) and the
  login user info (`GET /pimcore-studio/api/user/current-user-information`) always return it (`null` when nothing is
  chosen); `PUT /pimcore-studio/api/user/{id}` and `PUT /pimcore-studio/api/user/update-profile` accept it. A missing
  (or `null`) value keeps the stored target and an empty string clears it; more than 255 characters answer `422`.
  Needs `pimcore/pimcore` with `User::getWelcomeScreenTarget()` (column `users.welcomeScreenTarget`).
- [Elements] Changed: the `422` response of a failed element validation (`PUT /pimcore-studio/api/assets/{id}`,
  `.../data-objects/{id}`, `.../documents/{id}` and the synchronous `POST .../assets/add/{parentId}` and
  `POST .../assets/{id}/replace`) now carries `validationErrors` next to `message` and `errorKey`, one entry per failed
  field with `field`, `fieldTitle`, `path`, `message`, `messageKey` and `parameters`. `message` and `errorKey` are
  unchanged. A client that translates the errors needs `pimcore/pimcore` `^2026.4` (`StructuredValidationException`).
  The synchronous asset upload and replace answer `422` instead of `500` when the validation of the asset fails. An
  error of a data object in a language the user may not view is reduced to the generic message
  `The value is not valid.`, its `messageKey` and empty `parameters`; the top-level `message` is then
  `Validation failed`. `message` is untrusted text and must be escaped before it is rendered.
- [API] Changed: when the `message` of a Studio API error response would show the text of a database error, it now
  says `Database error, see logs for details`. The status code and `errorKey` are unchanged, and the original error is
  still logged; in the dev environment the original message is also part of `detail`. All other messages are unchanged.
- [Authorization] Added: `GET /pimcore-studio/api/session` tells whether the request carries a Studio session
  (`{"authenticated": true|false}`, plus the two-factor step of a login that waits for its code). It always answers 200
  and reveals only the state of the caller's own session. With the matching Studio UI the login page no longer shows a
  failed `user/current-user-information` request. The bundle opens the route itself with a `PUBLIC_ACCESS` rule for
  `<url_prefix>/session`, put in front of the application's `security.access_control` rules when the container is
  compiled: `config/packages/security.yaml` needs no change, and this works with a custom `url_prefix` as well. The rule
  has no `ips`, `host` or `channel` restriction, so an IP or https restriction of the application does not apply to this
  one route. `user/current-user-information` keeps answering 401 without a session.
- [Assets] Fixed: an empty `date` metadata value is read as `null` instead of `0` (asset metadata and asset version
  reads), so saving the asset no longer stores 01/01/1970 for it. Values already stored as `0` are not changed.
- [Assets] Added: the maximum size of a text asset that Studio loads for preview and editing (2 MB, HTTP 413 above)
  is configurable with `pimcore_studio_backend.asset_text_settings.max_file_size`. The default is unchanged. The
  `TextEncoder` got the optional constructor argument `$maxFileSize`.
- [Data Objects] Changed: the version detail (`GET /pimcore-studio/api/versions/{id}`) of a data object shows the
  values of calculated fields the version stores when `pimcore.objects.versions.calculated_value_snapshot` is enabled
  in Pimcore 2026.4+; the edit view keeps showing freshly computed values. `FieldContextData` (`@internal`) got the
  constructor argument `historicalVersion` and `isHistoricalVersion()`; `DataService::setObjectDetailData()` passes
  it for a `DataObjectVersion`, and the localized fields adapter forwards it for the localized fields of the object
  itself. A custom `DetailDataInterface` adapter that computes values can use it the same way. A version that stores
  no value for a field (created before the option, auto-save, field of an object brick or field collection) is shown
  the way the edit view shows it, as before. The new `@internal` `CalculatedValueSnapshotServiceInterface` reads the
  stored values; the bundle now requires `pimcore/pimcore` `^2026.4`.
- [Grid] Changed: `twigOperator` templates render in a dedicated Twig environment with the sandbox always enabled
  and without Pimcore's Twig extensions or the application's Twig configuration. Method calls and property access on
  objects are denied. Values are converted to plain data first: dates become ISO 8601 strings, consent values,
  `JsonSerializable` objects and enums become their data, other objects render as empty. `range()` returns at most
  1000 elements (best effort). See `doc/01_Architecture_Overview/01_Grid.md`.

> **Note:** `SandboxExtensionInitializer` implements the new `TwigOperatorEnvironmentProviderInterface`. A custom
> `SandboxExtensionInitializerInterface` implementation or decorator should implement it too: without it, templates keep
> rendering through the shared `twig` service with a deprecation, and fail if the returned sandbox is not registered
> there. `SandboxExtensionInitializer::initialize()` returns the isolated environment's sandbox, which is not registered
> on the shared `twig` service; render through `TemplateGeneratorInterface` instead. The initializer's
> `$blockedClasses`, `$allowedClasses` and `$hardBlockedMethods` arguments no longer apply, since all object access is
> denied. To add a filter, function or tag, tag a Twig extension with `pimcore_studio_backend.twig_operator_extension`
> and add its name to `sandbox_security_policy`.

- [Grid] Added: asset and data object grid rows carry an optional `score` (the search engine score of the hit, `null`
  without a scored query). The `Asset` and `DataObject` response schemas implement the new public
  `ScoreAwareInterface` (`getScore()`/`setScore()`); subclasses that already declare these methods must match the
  new signatures.

- [Grid] Changed: the data object `available-columns` response
  (`GET /pimcore-studio/api/data-object/grid/available-columns`) now reports relation (`manyToOneRelation`,
  `manyToManyRelation`, `manyToManyObjectRelation`, `advancedManyToManyRelation`, `advancedManyToManyObjectRelation`),
  `image`, `imageGallery`, `geopoint` and `quantityValue` columns as `filterable: true`; they were `false`. These
  fields can now be added in the listing's filter panel. Relations and quantity values show a value filter that
  already existed but was never reachable; image, image gallery and geo point fields can only be searched for "no
  value" or "any value" with the new `operator` of a column filter (see `doc/01_Architecture_Overview/01_Grid.md`).
  This is additive and intended, but an API client that treated `filterable: false` as "never filterable" will see a
  difference for these fields.

- [OpenAPI] Improved: `zircote/swagger-php` 6.x is now supported (`^5.0 || ^6.0`); the previous `>=5.6` conflict was removed. The generated Studio OpenAPI document is unchanged.

> **Note:** since swagger-php 5.6 an explicit `type:` or `ref:` on a `#[Property]` attribute no longer inherits the nullability of the PHP parameter it annotates. A property such as `#[Property(type: 'string')] private ?string $title` is emitted as `"type": "string"` instead of `"type": ["string", "null"]` once an installation resolves swagger-php >= 5.6. All Studio schemas now declare `nullable: true` explicitly. Bundles that register their own `open_api_scan_paths` must do the same for every PHP-nullable (or `mixed`) parameter whose attribute sets `type:` or `ref:`, otherwise their schemas silently lose `null` in the generated document and in clients generated from it. Properties without an explicit `type:` are not affected. The static `OpenApi\Generator::scan()` was removed in swagger-php 6.0; `OpenApiService` now uses `(new Generator())->generate()`.

- [Recycle Bin] Changed: restoring an element whose parent no longer exists puts it into a `/__restored` folder of
  its element type at the root, created on demand, instead of failing. A taken key gets a number (`_1`, `_2`, ...).
- [Security] Added: two-factor authentication for the Studio login (authenticator app codes). See
  [Two-Factor Authentication](./07_Two_Factor_Authentication.md).
  - New configuration: `pimcore_studio_backend.two_factor_authentication.issuer` (default `Pimcore`) and
    `server_name` (default: the main domain `pimcore.general.domain` if set, otherwise no host).
  - New rate limiter `studio_two_factor_code` (5 wrong codes per user in 5 minutes).
  - New endpoints: `POST /login/2fa`, `POST /user/two-factor/setup`, `POST /user/two-factor/confirm`,
    `DELETE /user/two-factor`, `DELETE /user/{id}/two-factor`. No change to `access_control` is needed.

> **Note:** `POST /login` changes for users with two-factor authentication required: it answers `200` with
> `{"twoFactorRequired": true, "twoFactorStep": "verify"|"setup", "digits": 6}` instead of an empty body, and the user is not logged
> in until the code is sent to `POST /login/2fa`. Clients that treat any `200` from `POST /login` as logged in break
> for these users only; users without two-factor authentication get the same empty `200` as before. Users who have
> `required` set but no authenticator app yet can no longer use Studio with the password alone: they set it up during
> the login. The login token (`POST /login/token`) still skips the code. While a code is pending, other endpoints
> answer `401` with the same `twoFactorRequired`, `twoFactorStep` and `digits`, e.g. for a client returning from an OpenID
> Connect (SSO) login.
## Upgrade to 2026.3.9
- [Users] Changed: `PUT /user/{id}/password` for the own account requires `oldPassword` and returns `422` without it.
  Clients which change the password of the logged-in user must send the current password, also for administrators and
  users with the `users` permission. It is not needed for the password of another user and for the first password change
  of a session opened with `POST /login/token` (password reset, invitation and login links).
- [Users] Changed: `PUT /user/update-profile` and `PUT /user/{id}` for the own account return `422` and change nothing
  when the `email` differs from the stored one and `oldPassword` is missing or wrong. Clients which change the email of
  the logged-in user must send the current password, also for administrators and users with the `users` permission. A
  session opened with `POST /login/token` needs it too; set a password first. Saving with the stored email needs no
  password, and changing the email of another user works as before.
- [Users] Changed: the reset-password mail is no longer written to the e-mail log, because its link contains a login
  token. It can no longer be read or resent from the e-mail log. We recommend deleting existing e-mail log entries with
  the subject `Pimcore lost password service`, as they may contain login links.
- [Export] Changed: the CSV and XLSX export of elements and folders escapes header and cell values that start with `=`,
  `+`, `-` or `@` with a leading `'`, as the translation, asset metadata and SEO redirect exports already do, so
  spreadsheet programs no longer read them as formulas. This includes negative numbers stored as text (`-5` becomes
  `'-5`).
- [Schedules] Changed: `PUT /schedules/{elementType}/{id}` returns `422` and changes nothing when a new or an active
  task has no date (`date` of `0` or lower). Before, such a task was stored and ran at the next scheduled tasks run.
  To run a task at the next run, send a past or the current timestamp. A stored inactive task with `date` `0` is still
  accepted.
- [Workflows] Changed: `GET /workflows/details` and `POST /workflows/action` need the user permission of the element's
  type (`objects`, `assets` or `documents`) in addition to the workspace permissions on the element and return `403`
  otherwise. Tools that apply workflow actions through these services (for example the agent and collaboration tools)
  report a permission error for such users.
- [Versions, Export] Changed: the version routes (`GET`, `PUT`, `POST` and `DELETE /versions/{id}` and the version
  download and preview routes) and the CSV and XLSX export of elements and folders require the `objects`, `assets` or
  `documents` permission of the element's type, as the element routes do, in addition to the workspace permissions.
  Without it, `403` is returned and no export job is created. The folder export now asks for the permission of the
  exported type instead of always `assets`: an object folder needs `objects`, a document folder `documents`. An unknown
  element type returns `422`. Deleting an auto-save version stays restricted to its owner.
- [Data Objects] Changed: a relation, image or video target which is sent and cannot be stored is refused, and the
  object is not saved. This covers a target which is not found or has an unusable reference, an asset which is not an
  image in image, hotspot image and image gallery fields, and a class which is not allowed in advanced many-to-many
  object relations. It applies to every caller of the data adapters, including Change Control review amendments. Before,
  the request succeeded and the stored value was removed or shortened. `PUT /data-objects/{id}` and
  `PATCH /data-objects` with one object return `422` with `errorKey` `error_element_validation_failed` and a message
  naming the field and the ID; patching several objects or a folder runs as a job, which reports the refused object as
  failed. This includes a target which was deleted while an editor still holds it. Clearing a field (`null`, `[]`), the
  `remove` action and the select options lookup behave as before. Reverse relation owners of the same request may
  already have been written when a later field is refused.
- [Assets] Changed: a value of an `asset`, `document` or `object` metadata that cannot be stored (target not found,
  wrong shape or type) is refused, and nothing of that asset is saved. `PUT /assets/{id}` and `PATCH /assets` with one
  asset return `422`; patching several assets or a folder runs as a job, which reports the refused asset as failed. The
  message names the metadata and the value. `null`, `""` and `[]` clear the relation. A `type` naming the subtype of the
  target is compared with it only if the user may view the target. Patching a single asset with a metadata without a
  name or one which does not exist returns `422` as well instead of `500`.
- [Documents, Data Objects] Fixed: the `published` field of `PUT /documents/{id}` and `PUT /data-objects/{id}` is now
  applied on a save without `task` or with `task: save`; before, it was ignored. With any other `task`, the task
  decides the state and the field is not applied. A missing field or `null` keeps the state of the loaded data, unless
  `settingsData.published` of a document sets it. A value
  that is not a boolean is rejected. Publishing validates mandatory fields.
- [Documents, Data Objects] A save without `task` or with `task: save` that changes the published state requires the
  `publish` or `unpublish` workspace permission, whether the state comes from `published`, from
  `settingsData.published` of a document or from the draft (`useDraftData`). Without it, `403` is returned and nothing
  of the request is saved. A published draft of an unpublished element is still stored as a version without the
  `publish` permission.
- [Documents] On such a save a boolean `published` takes precedence over `settingsData.published`, which is then
  neither applied nor permission-checked.
- [Properties] Fixed: updating an asset, document or data object keeps the value of a `date` property. Its `data` is
  accepted as date text or timestamp; an empty value or the timestamp `0` stores no date (send 1 January 1970 as date
  text).

> **Note:** `PUT /assets/{id}`, `PUT /documents/{id}` and `PUT /data-objects/{id}` now return `422` and do not save the
> element if a `date` property value cannot be read as a date, or if a property `type` contains other characters than
> the lowercase letters `a` to `z`. If the same data object update also changes a reverse relation, the related owner
> objects may already be saved.

## Upgrade to 2026.3.8
- [Documents] Fixed: updating a link document with `settingsData` without `path` keeps the stored link target. The
  target fields `linkType`, `internalType`, `internal` and `direct` are only applied together with `path`; send `path`
  as `null` or an empty string to clear the target.
- [Documents, Data Objects] Security: replacing the content of an element (`POST /documents/{sourceId}/replace/{targetId}`,
  `POST /data-objects/{sourceId}/replace/{targetId}`) now requires the `save` permission on the target in addition to
  `create`. If the target is published, the `publish` permission on the target is required as well. Otherwise the
  request returns `403` and nothing is changed.
- [Properties] Fixed: updating an asset, document or data object with `properties` requires the `properties` workspace
  permission on the element, as reading them does. Without it, `PUT /assets/{id}`, `PUT /documents/{id}` and
  `PUT /data-objects/{id}` return `403` and nothing of the request is saved. Requests without `properties` are not
  affected.
- [Elements] Changed: updating and patching assets, data objects and documents checks the workspace permissions when
  the key or the parent of an element changes. Values equal to the stored ones are not checked. A request without the
  needed permission returns `403`:
  - a new key needs `rename`;
  - a new parent needs `create` on the new parent, and `settings` or `rename` on the element.
- [Data Objects] Changed: updating a data object folder (`PUT /data-objects/{id}`) needs the `view` and `save`
  permissions on the folder and returns `403` otherwise.
- [Documents] Changed: `settingsData` of a document update applies only the settings of the document type, other names
  are ignored. A project's own setters on document classes are no longer reached through it. For custom document type
  adapters, `id`, `key`, `parentId`, `locked`, `index` and `values` are removed from `settingsData` before the adapter
  receives it.
- [Elements] Changed: updating and patching assets, data objects and documents with `locked`, and data objects and
  documents with `index`, `childrenSortBy` or `childrenSortOrder`, needs the `settings` permission on the element and
  returns `403` otherwise, also when the value equals the stored one. For assets, `publish` stays required as well. For
  data objects, `childrenSortBy` still requires the `objects_sort_method` user permission too. A patch of several
  elements or of a folder runs as a job, where the refusal is a job error.
- [Documents] Changed: a `published` value in `settingsData` which differs from the current state needs the `publish` or
  `unpublish` permission and returns `403` otherwise. A value which is not a boolean is ignored.

## Upgrade to 2026.3.5
- [Data Objects] Fixed: `POST /data-objects/select-options` resolves the keys of a classification store, so select
  and multiselect keys with an options provider load their options. They are addressed as
  `<storeFieldName>.<groupId>.<keyId>`, or `<storeFieldName>.<groupId>.<language>.<keyId>` in the language comparison
  view. The provider receives the same owner context as on the initial layout load (`ownerType`, `ownerName`, `keyId`,
  `groupId`, `keyDefinition`). This needs `pimcore/studio-ui-bundle` 2026.3.5 or later, which sends the new field name.

> **Note:** a field name this endpoint cannot resolve now returns `422` with the parse error instead of `404`
> "Class with ID: ... not found". This applies to every field type, not only classification store keys. The context of
> the request stays in the nested `context` key of the options provider context and does not overwrite the keys above.

- [Data Objects] Fixed: the auto-save of a data object draft no longer writes the owner objects of a reverse object relation. These edits are applied only on an explicit save (and on updates without a task). The same applies to `PATCH` requests carrying an auto-save task.

> **Note:** edits of such a field that were skipped by an auto-save are not part of the stored draft, so reopening the draft cannot recover them; the client has to send them again with the explicit save. This also applies to custom data adapters that implement the public marker `RemoteStorageDataInterface`: they are skipped while an auto-save stores a draft, and in `POST /data-objects/select-options`. The marker is only checked on the adapter of a top-level field; adapters nested in localized fields, object bricks or field collections are not checked. `DataServiceInterface::updateEditableData()` gained an optional `bool $applyRemoteChanges = true` parameter; the default keeps the previous behavior.
- [Users] Security (GHSA-x3pq-323g-f95v): a user who may manage users (`users` permission) can no longer hand out more
  privilege than they hold themselves. This changes the behavior of the following endpoints for non-admin user
  managers (admins are not affected):
  - Saving a user or role (`PUT /user/{id}`, `PUT /role/{id}`) returns `403` if the submitted permissions contain one
    the caller does not hold (directly or through a role). The full submitted set is checked, so re-saving a user or
    role that carries a permission the caller lacks fails until it is reduced first.
  - Assigning a role the caller does not hold returns `403`. Clearing roles stays allowed. Role ids that are unknown or
    not integers return `404`.
  - Changing the password (`PUT /user/{id}/password`) or the email (`PUT /user/{id}`) of another user is admin-only
    and returns `403` otherwise. Users can still change their own password and email.
  - Login token links for another user (`POST /user/token-link/{id}`) are admin-only and return `403` otherwise. A
    link for the caller's own account still works.
- [Users] Changed: the login token link is built on the server as
  `<scheme>://<host><base url><pimcore_studio_ui.url_path>/login/?token=...`. A `tokenLink` request body is ignored;
  `TokenLinkRequestBody` and `TokenLink` are deprecated and without effect. Scheme, host and port come from the
  request context, so behind a reverse proxy configure `framework.trusted_proxies` (and `trusted_headers`), otherwise
  the link may point to a different origin than the one the browser uses.
- [Studio UI] The "login as different user" action and the role options in the user form should be limited to what the
  backend now allows (admins only for login links, the caller's own roles for non-admins). Until then, non-admin user
  managers see `403` errors for these actions.

## Upgrade to 2025.4.21
- [Documents] Security (GHSA): updating a document (`PUT /documents/{id}`) now checks the per-element workspace
  permissions. This changes the behavior for users who relied on the `documents` permission alone:
  - The caller needs the `save` permission on the document (not required for the `publish`/`unpublish` tasks, which
    keep their own checks), otherwise the request returns `403` and nothing is changed.
  - Moving a document to a different parent (`parentId`) additionally requires the `create` permission on the
    destination document and returns `403` otherwise. A non-existent destination returns `404`.
- [Properties] Security: listing the predefined properties (`GET /properties`) now requires the
  `predefined_properties` permission, like creating, updating and deleting them. Users without it get `403`.

## Upgrade to 2025.4.20
- [Users] Security (GHSA-x3pq-323g-f95v): a user who may manage users (`users` permission) can no longer hand out more
  privilege than they hold themselves. This changes the behavior of the following endpoints for non-admin user
  managers (admins are not affected):
  - Saving a user or role (`PUT /user/{id}`, `PUT /role/{id}`) returns `403` if the submitted permissions contain one
    the caller does not hold (directly or through a role). The full submitted set is checked, so re-saving a user or
    role that carries a permission the caller lacks fails until it is reduced first.
  - Assigning a role the caller does not hold returns `403`. Clearing roles stays allowed. Role ids that are unknown or
    not integers return `404`.
  - Changing the password (`PUT /user/{id}/password`) or the email (`PUT /user/{id}`) of another user is admin-only
    and returns `403` otherwise. Users can still change their own password and email.
  - Login token links for another user (`POST /user/token-link/{id}`) are admin-only and return `403` otherwise. A
    link for the caller's own account still works.
- [Users] Changed: the login token link is built on the server as
  `<scheme>://<host><base url><pimcore_studio_ui.url_path>/login/?token=...`. A `tokenLink` request body is ignored;
  `TokenLinkRequestBody` and `TokenLink` are deprecated and without effect. Scheme, host and port come from the
  request context, so behind a reverse proxy configure `framework.trusted_proxies` (and `trusted_headers`), otherwise
  the link may point to a different origin than the one the browser uses.
- [Studio UI] The "login as different user" action and the role options in the user form should be limited to what the
  backend now allows (admins only for login links, the caller's own roles for non-admins). Until then, non-admin user
  managers see `403` errors for these actions.

## Upgrade to 2026.3.4
- [Translations] Fixed: the `admin` translation domain is maintained in Studio with the website languages, but the
  backend still used the admin UI languages for it. Columns of website languages that are no admin UI language
  (e.g. `fr_BE`) stayed empty and sorting by them failed. `POST /translations/list`, `POST /translations/export` and
  the CSV import now use the website translation languages the user is allowed to view for the `admin` domain, and the
  list only returns the values of these languages. Only the `studio` domain uses the admin UI languages.

> **Note:** this replaces the `admin` domain part of the 2025.4.15 entry below. As for the other website domains, a
> user without any valid website translation language receives `403` for list, export and import of the `admin` domain.

## Upgrade to 2026.3.3
- [Data Objects] Changed: the data object detail loads `manyToManyObjectRelation` and `manyToManyRelation` values of
  fields with `optimizedAdminLoading` without instantiating the related elements. Requires `pimcore/pimcore` 2026.3.3
  or later, which provides `LightweightRelationLoadingInterface`.
- [Documents] Added: `pimcore_studio_backend.documents.default_controllers` sets the controller of new page, snippet
  and email documents per document type (for documents created without a predefined document type). Types without an
  entry keep using `pimcore.documents.default_controller`, so existing installations are unaffected.
- [Grid] Fixed: block fields were silently dropped from the data object grid column configuration because no grid
  column definition existed for them. Block fields with `visibleGridView` enabled are now offered as grid columns and
  render through the existing block cell. Like field collections they are not sortable, filterable or exportable.
  A field type without a grid column definition is now logged at `warning` level instead of `info`.

## Upgrade to 2026.3.2
- [Permissions] Fixed: grids, advanced search, quick search and the element detail endpoints now require the `view`
  permission instead of `list`. Requires `pimcore/generic-data-index-bundle` 2026.3.2 or later, which limits the
  parent paths of a workspace to the `list` permission, and `pimcore/asset-metadata-class-definitions` 2026.3.2 or
  later, if installed.
  - Grids (data objects, assets, documents), advanced search, quick search and relation search dialogs only return
    elements the workspaces of the user allow to view. This also applies to grid export, folder batch patch and asset
    folder zip. Workspaces with `list` but without `view` therefore no longer show up there. The trees still show the
    parent folders of a workspace. The folders a tree PQL filter reveals only depend on elements the workspaces of the
    user allow to view.
  - `GET /data-objects/{id}`, `GET /documents/{id}` and `GET /assets/{id}` return `403` for elements the user may
    list but not view, and `404` for elements the user may not list. This check uses the core permissions, including
    workflow place permissions. Grids and search use the workspace permissions of the search index only.
    `GET /dependencies/{elementType}/{id}` requires `view` on the element in the same way.
  - Update endpoints (`PUT`) return the updated element, so for users with save or publish permission but without
    `view` the response is `403` or `404`. The update itself is applied as before.
  - Grids and advanced search return `404` for a folder the user may not list. In the grid, the asset metadata
    columns of type asset, document and object stay empty for a related element without `view`. The export still
    contains the path of that element.
- [Grid] Fixed: exporting an advanced column with a transformer filled empty localized source fields with the system
  default language, ignoring the configured fallback languages. The export now uses only the configured fallback
  languages, with or without a transformer. The interactive grid is unchanged. A missing source value now exports as
  an empty string instead of `"null"`.
- [Elements] Fixed: asynchronous batch edits, replacing usages and updating references after a copy removed
  unpublished related elements from the saved relations. Grid exports left them out. All of them now keep unpublished
  related elements, as the grid and the element editors do. Batch edits, replacing usages and updating references
  also no longer save localized fallback values into empty languages.

## Upgrade to 2026.3.0
- [Data Objects] Improved: every `inheritanceData.metaData` entry of the data object detail response (and the `inheritance` of a grid column) now carries two additional properties next to `objectId` and `inherited`:
  - `inheritable` (bool): whether the field type can take part in inheritance at all. It is `false` for field types whose `supportsInheritance()` returns `false` (e.g. `urlSlug`, `calculatedValue`, `fieldcollections`) and for field types without a Studio data adapter, so a client can tell an overridden value (`inherited: false, inheritable: true`) apart from a field that can never inherit (`inheritable: false`).
  - `inheritedValue` (mixed): the value the field inherits — or would inherit if its own value were removed — from the nearest ancestor that holds a non-empty value, normalized to the same shape as `objectData`. It is `null` when no ancestor holds a value, when the field is not inheritable, or when it was not requested: resolving it costs a walk up the tree for every field holding an own value, so it is opt-in. The data object detail response requests it; grid columns do not and always report `null`.

> **Note:** both properties are additive; `objectId` and `inherited` keep their meaning. `InheritanceServiceInterface::getInheritanceData()` gained a `bool $resolveInheritedValues = false` parameter and `getFieldInheritanceData()`, which returns the complete `InheritanceData` for a single field. The opt-in travels through the recursion as `FieldContextData::shouldResolveInheritedValue()` (constructor argument `resolveInheritedValue`). Custom `DataInheritanceInterface` adapters that build `InheritanceData` themselves should switch to `getFieldInheritanceData()` and pass `resolveInheritedValue` on to the `FieldContextData` they create for their child fields; instances they construct directly keep working and default to `inheritable: true`, `inheritedValue: null`.

## Upgrade to 2025.4.15
- [Translations] Fixed: website translations for locales that are not admin UI languages (e.g. `fr_BE`, `nl_BE`) could not be maintained. `POST /translations/list` only returned values for the available admin UI languages, so these columns stayed empty, and sorting by such a locale failed. The list now returns the languages the user is allowed to view for the requested domain (admin UI languages for the `admin` and `studio` domains), as in the classic admin UI.

> **Note:** this comes with the following behavioral changes for the translation list (`POST /translations/list`) and, where noted, the CSV export (`POST /translations/export`) and import:
> - Users with restricted website translation languages only receive values for their allowed languages, also for requests without `filters`.
> - Website translation languages configured on a user or role that are not valid system languages are ignored. A user without any valid website translation language left receives `403` for list, export and import (previously an empty result).
> - All `translationLike` column filters of a request are applied (previously only the first one). A `translationLike` filter on a language that is not available to the user returns `422`. The filter only applies to translation listings.
> - Additional sort filters on a locale are supported (previously failed with a database error).
> - The translation list no longer uses the core translation listing cache for the list of keys, as that cache does not take the requested languages into account. Translation values are still cached per key and language.

## Upgrade to 2025.4.13
- [Data Objects] Fixed: `POST /data-objects/select-options` failed with `Call to a member function getDataFromEditmode() on null` as soon as `changedData` contained unsaved localized fields. The endpoint decoded `changedData` with the classic editmode format (localized fields as language → attribute) while Studio sends its own data format (attribute → language). `changedData` is now applied through the same data adapters as a regular save, so it expects the Studio data format for every field type. Language edit permissions of non-admin users are now respected per language as well, instead of being matched against attribute names.

> **Note:** the internal `ApplyChangesHelper` (`DataObject\Legacy`) and its interface are deprecated and will be removed in 2027.1.0, since the select-options endpoint was their only consumer. They still expect the classic editmode data format; use `DataServiceInterface::updateEditableData()` with the Studio data format instead.

## Upgrade to 2025.4.7
- [User Management] Fixed: `GET /user/{id}` could time out or run out of memory when the user was referenced by a very large number of DataObjects (e.g. via a `User`-type class field), because the full, unbounded list of referencing objects was hydrated and embedded in every response. The `objectDependencies.dependencies` array on the `User` schema is now capped at 20 entries, and a new paginated `GET /user/{id}/object-dependencies` endpoint was added to browse the full list.

> **Note:** the `objectDependencies` schema itself has no breaking change - `dependencies` and `hasHidden` keep their existing names, types, and meaning. The new `totalItems` field is marked optional in the OpenAPI schema (even though it is always present in the actual response) specifically so that generated SDK types remain source-compatible with any existing code that constructs or mocks an `objectDependencies`-shaped value without it. There is, however, a behavioral compatibility impact worth knowing about: `dependencies` previously contained the user's *complete* list of referencing objects, and now stops at 20. Any existing integration that assumed `dependencies` was exhaustive (rather than checking `totalItems`) will now silently see only the first 20 - such integrations must start reading `totalItems` and, if it exceeds `dependencies.length`, call the new paginated `GET /user/{id}/object-dependencies?page=&pageSize=` endpoint to get the rest. `hasHidden` is affected the same way: it now only reflects permission-denied objects within that 20-item window, not across the full list as before. In both the preview and the new paginated endpoint, `totalItems` counts every referencing object regardless of the caller's view permission on it - it does not shrink to match what the caller can actually see, so a page (or the preview) can legitimately come back shorter than requested, or empty, while `totalItems` stays the same.

## Upgrade to 2025.4.6
- [GDPR Objects Export] Fixed: the data object export now includes inherited values (including inherited localized fields).

> **Note:** the structure of the exported data changed slightly to align with the Studio API data structure (e.g., relations are now exported as structured element data instead of plain `id`/`type` pairs).

## Upgrade to 2025.4.5
- [Grid Configuration] Fixed: Changed the length of `classId` column in `bundle_studio_grid_configurations` and `bundle_studio_grid_configuration_favorites` tables from 10 to 50 characters to support longer class IDs.

### Migration execution required
After upgrading, please execute the migration to apply the necessary database changes.

> **Note:** Grid configurations that were previously saved with a class ID longer than 10 characters have a truncated `classId` value in the database and will not be recovered by this migration. These configurations need to be deleted and re-saved after upgrading.
