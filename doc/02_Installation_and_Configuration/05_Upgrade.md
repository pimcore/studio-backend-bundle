# Upgrade Information

The following steps are necessary during updating to newer versions.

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
