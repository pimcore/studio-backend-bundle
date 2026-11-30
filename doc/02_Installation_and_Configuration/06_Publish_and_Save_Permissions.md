---
title: Publish and Save Permissions
description: How the publish, unpublish and save workspace permissions interact for data objects.
---

# Publish and Save Permissions

The workspace permissions `save`, `publish` and `unpublish` are configured separately per user and workspace.
For data objects, however, the **publish permission includes saving**: a user who may publish an object may also
persist the changes sent together with the publish request, without additionally holding `save`.

## Data Objects

| Request                                                        | Required workspace permission |
|----------------------------------------------------------------|-------------------------------|
| `PUT /data-objects/{id}` with `task: publish`                  | `publish`                     |
| `PUT /data-objects/{id}` with `task: unpublish`                | `unpublish`                   |
| `PUT /data-objects/{id}` with `task: save`, `autoSave`, `version` or without a task | `save`   |

Publishing an object saves it as published. The data that is part of the same request, for example
`editableData`, is saved together with the publication. The Studio Backend therefore does
not check the `save` permission additionally for a `publish` or `unpublish` task; the `publish` or `unpublish`
permission is checked instead.

Without a `publish` or `unpublish` task, writing data object data always requires the `save` permission. The `PATCH`
endpoints follow the same rule for data: patching `editableData` of a data object requires `save`, also when a
publish task is sent along with it.

## Assets

Assets have no `save` permission. The `publish` permission is their edit permission.

## Properties

An update that contains `properties` additionally requires the `properties` workspace permission on the element, for
assets, documents and data objects, with every task. Without it the whole request is rejected with `403`.

## Lock, Position and Children Sort

An update or patch that contains `locked` additionally requires the `settings` workspace permission on the element, for
assets, documents and data objects. The same applies to `index`, `childrenSortBy` and `childrenSortOrder` of documents
and data objects. Without it the request is rejected with `403`.

For data objects and object folders, `childrenSortBy` also requires the `objects_sort_method` user permission. Both
permissions are needed; the `settings` workspace permission alone is not enough.

## Practical Consequences

- Grant `publish` (and `unpublish`) only to users who are also trusted to change the content of the data objects in
  the workspace; they can change data by publishing it.
- A user with `save` but without `publish` can store and version changes, but cannot publish them.
