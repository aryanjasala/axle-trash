# Reference

## What gets parked

WordPress deletes these for good, with no trash. Axle Trash catches the delete (`pre_delete_post`, and `pre_delete_attachment` for a deleted user's uploads), moves the post to the internal status `axle_trash` and tells core it worked. The row stays, so its ID, terms, meta, comments and children stay too, and every `ref` that points at it works again after a restore.

| Kind | Post types | Who may see and restore it |
| --- | --- | --- |
| Template | `wp_template` | `edit_theme_options` |
| Template part | `wp_template_part` | `edit_theme_options` |
| Pattern | `wp_block` | `delete_post` on that pattern |
| Navigation menu | `wp_navigation` | `edit_theme_options` |
| Font | `wp_font_family`, `wp_font_face` (a family's faces travel with it) | `edit_theme_options` |
| Media file (off by default) | `attachment` | `delete_post` on that file, and `upload_files` |
| Classic menu | a snapshot of the menu, its items, term meta, theme locations and the top-level pages setting | `edit_theme_options` |
| Widget | a snapshot of the widget's settings, widget area and position | `edit_theme_options` |
| User | an account snapshot, plus everything deleted with it | `delete_users` |

A person only ever sees, counts, restores or deletes items they could have deleted. Everything else looks as if it does not exist.

Deleting a user with "Delete all content" parks the account (the `wp_users` row without its password hash and activation key, and all user meta except `session_tokens` and `_application_passwords`) and every post, page, custom post and attachment that core would have deleted for good. Attachment files stay on disk. Posts and pages that core sends to its own trash stay there, linked to the snapshot. Restore puts the user back with the same ID, login and email (refused with the reason if either now belongs to someone else), their meta, and the content. The old password was never kept, so the account comes back with a new random password and the person who restored it sees a notice with a "Send a password reset link" button. Nothing is emailed until they press it. Restoring a user whose role you could not give to someone is refused. "Attribute all content to" parks the account too, and remembers which posts moved to the other person. Restoring the account hands those posts back, but only the ones that are still owned by that person and were not edited since. The rest stay where they are and the notice says how many. Turn it off with the `axle_trash_return_content` filter.

Deleting a classic menu in Appearance > Menus or the Customizer parks the menu with its items. Restore brings it back with the same term ID and the same items, and puts it back in its theme locations when nothing else took them. Removing one item from a menu is core's plain delete.

Removing a widget for good (from the Widgets screen, its REST endpoint or "Clear inactive widgets") saves its settings first. Restore puts it back in the same widget area at the same place. It keeps its ID unless a newer widget took the number, and it goes to Inactive widgets when the area no longer exists. `wp widget delete` fires no hook, so widgets removed that way are not kept.

Media files are opt in, because their files take disk space while they wait. Tick Media file in the settings and a media file deleted for good keeps its row, and its original, every generated size and the image editor backups move to `uploads/axle-trash/<id>/`. Restore moves them back to the same paths, and is refused with the reason when a newer file took one of those names. Deleting for good, or the daily job, removes the held files. Files that live outside the uploads folder (a CDN or an offload plugin's bucket) are never touched. Files core had already sent to its own media trash are deleted as usual by core's own job.

Held files are deleted content, so they should not be public. The folder gets an `.htaccess` deny rule (Apache) and a `web.config` (IIS). Nginx reads neither. With Media file on, Site Health asks the site's own uploads URL for `axle-trash/probe.txt` and, when the web server serves it, shows the rule to add to the server block, with this site's uploads path, for example `location ^~ /wp-content/uploads/axle-trash/ { deny all; return 403; }`.

Not handled: network-level user deletion and site deletion on multisite. On multisite the trash works per site.

## The Trash screen

Tools > Trash. Views: All, Site Editor, Fonts, Menus, Widgets, Media, Users, each with a count of what you may see. Each row shows what it is, who deleted it, when, and what still points at it ("Used in 34 posts" counts `wp:block` references in posts you can edit; "Not found in posts" means no post you can edit uses it, and theme template files are not scanned). A page of rows is read with one scan of your posts, and the list is read once per request, so the screen stays fast after a big clean-up. Restore, Delete permanently (with a confirm step), bulk actions and Empty the trash. When a newer template or part took the same name, Restore offers "Restore and move the current one to the trash".

In the Site Editor and the block editor, a successful delete shows "Moved to the Axle trash" with Undo. After Users > Delete, the notice says "Moved to Tools > Trash" with an Undo link.

## Retention and settings

Items stay for 30 days. A daily job (`axle_trash_purge`) deletes older ones for good, font files and uploads included. Settings on the Trash screen: which kinds are kept (all by default), the number of days, and "Keep the trash" for when the plugin is deleted. Deactivating the plugin leaves everything parked. Deleting the plugin finishes the deletes, so nothing stays hidden in the database, unless "Keep the trash" is ticked: then every parked item and the settings stay in the database, hidden, until the plugin is installed again.

## Hooks

| Hook | Type | Arguments | Use |
| --- | --- | --- | --- |
| `axle_trash_kinds` | filter | `string[] $kinds` | Kinds that are kept: `template`, `template_part`, `pattern`, `navigation`, `font`, `menu`, `widget`, `media`, `user` |
| `axle_trash_retention_days` | filter | `int $days` | Days before the daily job deletes an item. Clamped to 1 to 3650 |
| `axle_trash_capability` | filter | `string $cap, string $kind` | Capability for a kind. Checked in addition to the item's own `delete_post`, so it can narrow who may act, never widen it |
| `axle_trash_can` | filter | `bool $allowed, WP_Post $post, string $kind, int $user_id` | Final say on whether a person may see and act on an item |
| `axle_trash_park` | filter | `bool $park, WP_Post $post, string $kind` | Return false to let core delete one item for good |
| `axle_trash_park_menu` | filter | `bool $park, WP_Term $term` | Return false to let one classic menu be deleted as before |
| `axle_trash_park_widget` | filter | `bool $park, string $widget_id, array $instance` | Return false to let one widget be removed as before |
| `axle_trash_media_files` | filter | `string[] $files, int $id` | Files, relative to the uploads folder, that move aside with a media file. Paths that leave the uploads folder are dropped |
| `axle_trash_media_exposed` | filter | `?bool $exposed` | Whether the web server hands out the held media files. Return false to silence the Site Health test, true to force it |
| `axle_trash_park_user` | filter | `bool $park, int $user_id` | Return false to let one user be deleted as before |
| `axle_trash_return_content` | filter | `bool $return, int $snapshot_id, int $user_id` | Return false to leave attributed content where it is when an account is restored |
| `axle_trash_moved_limit` | filter | `int $limit, int $user_id` | Most posts remembered for one "Attribute all content to". Default 200000, clamped to 0 to 1000000 |
| `axle_trash_user_meta_skip` | filter | `string[] $keys` | User meta left out of snapshots. Default `session_tokens` |
| `axle_trash_settings_capability` | filter | `string $cap` | Who changes the settings. Default `manage_options` |
| `axle_trash_messages` | filter | `array $messages` | Texts for missing item, conflict, refused conflict and font parent |
| `axle_trash_notice` | filter | `string $text, string $done` | The result notice on the screen |
| `axle_trash_editor_strings` | filter | `array $strings` | The snackbar words |
| `axle_trash_parked` | action | `int $id, string $kind, WP_Post $post, int $batch` | An item was parked. `$kind` is `user_content` for what a deleted user owned |
| `axle_trash_restored` | action | `int $id, string $kind, ?WP_Post $post, bool $replaced` | An item came back. For a user, `$id` is the user's ID and `$post` is null |
| `axle_trash_deleted` | action | `int $id, string $kind, WP_Post $post` | An item was deleted for good |
| `axle_trash_user_parked` | action | `int $snapshot, WP_User $user, bool $content` | A user account was saved just before core deleted it |
| `axle_trash_menu_parked` | action | `int $snapshot, WP_Term $term, int $items` | A classic menu was saved just before core deleted it |
| `axle_trash_widget_parked` | action | `int $snapshot, string $widget_id, string $sidebar_id` | A widget was saved just before core removed it |
| `axle_trash_content_returned` | action | `int $user_id, int $moved, int $skipped` | A restored account got its attributed content back. `$skipped` stayed where it was |
| `axle_trash_purged` | action | `int $deleted` | The daily job finished a batch |

Editor JS: filter `axleTrash.undoNotice` (`{ message, label }`, item info), actions `axleTrash.parked` and `axleTrash.restored`.

```php
// Keep deleted items for two weeks, and never park patterns.
add_filter( 'axle_trash_retention_days', fn() => 14 );
add_filter( 'axle_trash_park', fn( $park, $post ) => 'wp_block' === $post->post_type ? false : $park, 10, 2 );
```

## WP-CLI

```sh
wp axle-trash list [--kind=<kind>] [--format=<format>]
wp axle-trash restore <id>... [--replace]
wp axle-trash delete <id>... [--yes]
wp axle-trash empty [--older-than=<days>] [--yes]
```

WP-CLI runs with full rights, so it lists every item. `delete` and `empty` stop and say so when a plugin vetoes the delete of an item, instead of trying for ever. A pattern that core had sent to its own trash comes back out of it on restore, as the status core remembered, so core's own daily job does not delete it again.

## REST API

`POST /wp-json/axle-trash/v1/items/{id}/restore` with optional `replace` (boolean). The permission is the item's own `delete_post` check plus the kind's capability. With `replace`, the person also needs `delete_post` on the live item that gets moved to the trash, or the answer is 403 (`axle_trash_conflict_denied`). The request needs a valid REST nonce or an application password. Restoring a deleted user adds `user_id` and `password_reset_required: true` to the response, and sends nothing. A successful `DELETE` on `/wp/v2/blocks`, `/templates`, `/template-parts`, `/navigation` and `/font-families` carries `axle_trash: { id, kind, restore }` in its response when the item was parked.

## Privacy

Deleted accounts are kept for the retention period, so the plugin adds a suggested privacy policy paragraph, a personal data exporter and an eraser keyed by email. The eraser deletes the snapshot and the content parked with it. A user removed through core's personal data eraser is never parked.

The snapshot holds the account's profile row (username, email, display name, URL, registration date) and its user meta, in the same database the account was in. It does **not** hold the password hash, the password reset key or hashed application passwords. When an account is restored it gets a new random password, and the restorer can send a reset link from the notice on Tools > Trash (core's `retrieve_password()`), or with `wp user reset-password <id>`. The plugin never sends one by itself. Snapshots saved by an earlier build have those fields blanked once, on the first load after the update.

## Site Health

"The Axle trash is emptied on time": recommended when items are older than the retention plus a day, which means WP-Cron is not running.

"Files held by the Axle trash are private": only when Media file is kept. Recommended when the web server serves the probe file in `uploads/axle-trash`, with the nginx rule to add. The check runs in the background of the Site Health screen and makes one request to the site itself.

## Data

Parked posts keep their rows with status `axle_trash` and these meta keys: `_axle_trash_status`, `_axle_trash_by`, `_axle_trash_at`, `_axle_trash_theme`, `_axle_trash_batch`. A deleted user is a record of the type `axle_trash_user` with `_axle_trash_user` (JSON) and `_axle_trash_email`. Options: `axle_trash_settings` (kinds, retention, keep), `axle_trash_data_version`. Cron: `axle_trash_purge`, `axle_trash_purge_more`. Uninstall removes all of it.
