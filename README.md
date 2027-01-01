# Presence API

[![CI](https://github.com/WordPress/presence-api/actions/workflows/ci.yml/badge.svg)](https://github.com/WordPress/presence-api/actions/workflows/ci.yml)

A feature plugin for system-wide presence and awareness in WordPress. The [docs](https://wordpress.github.io/presence-api/docs/) explain how it works, with a diagram for each part.

> [!IMPORTANT]
> **Built for the lowest common denominator of environments.** No object cache, no WebSockets, no extra services: a dedicated table with a TTL is the only moving part. Anything a managed host offers on top is a bonus, never a dependency.

## Problem

Tracking who is logged in, on which screen and in which post takes frequent writes, and in `wp_postmeta` or `wp_options` those invalidate caches site-wide ([#64696](https://core.trac.wordpress.org/ticket/64696)). This plugin writes them to its own `wp_presence` table instead, with a 150-second TTL.

> "This idea of presence I think is really cool and seeing where people are... you log into your WordPress, I see oh Matias is moderating some comments, Lynn is on the dashboard maybe reading some news... that idea of like you log in and you can kind of see the neighborhood of like who else is also there."
>
> [Matt Mullenweg, WordPress 7.0 planning session](https://youtu.be/F-xMPY9WqG4?si=YK0rIUM2nuYy7x45&t=2435)

![The dashboard with 101 people online, the admin bar's presence menu open, and Active Posts listing who is editing each post and page](plugins/presence-api/.wordpress-org/screenshot-1.png)

## Features

Each feature has a switch on Settings > Presence API, on until switched off.

| Feature | Switch |
| --- | --- |
| Faces in the admin bar showing who is online and who is on this page | Admin bar |
| An Active Posts dashboard widget, grouped by post | Dashboard widget |
| An Editors column on post lists | Posts list |
| An Online view and count on the Users list | Users list |
| A notice when someone else saves the screen you have open (see [Stale-screen detection](#stale-screen-detection)) | Stale-screen notice |
| A notice on a synced pattern in the block editor while someone else edits the pattern itself | Synced patterns |
| Post locks kept out of post meta (see [Post locks](#post-locks)) | Post locks |
| On multisite, a Who's Online widget in Network Admin, an Online column on Sites, and an Online view and column on Users | Network Admin screens, on the network's settings page |

AI agents are labelled in the admin bar, the Active Posts widget and the Editors column (see [Agents](#agents)).

## Run locally

```bash
npm install
npm run build
npx wp-env start
```

Then open [localhost:8888/wp-admin/](http://localhost:8888/wp-admin/) (admin / password).

This also activates [Presence Scenes](plugins/presence-scenes/README.md), which plays real users through situations like two people editing one post: `wp presence scene run editing-together`.

## WordPress Playground

No install needed: launch a scratch site straight from `main`.

| Presence API | Multisite | RTC | Presence Scenes |
| --- | --- | --- | --- |
| [![Launch Presence API](https://img.shields.io/badge/Launch-3858E9?style=for-the-badge&logo=wordpress&logoColor=white)](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/WordPress/presence-api/main/blueprint.json) | [![Launch Multisite](https://img.shields.io/badge/Launch-3858E9?style=for-the-badge&logo=wordpress&logoColor=white)](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/WordPress/presence-api/main/blueprint-multisite.json) | [![Launch RTC](https://img.shields.io/badge/Launch-3858E9?style=for-the-badge&logo=wordpress&logoColor=white)](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/WordPress/presence-api/main/blueprint-rtc.json) | [![Launch Presence Scenes](https://img.shields.io/badge/Launch-3858E9?style=for-the-badge&logo=wordpress&logoColor=white)](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/WordPress/presence-api/main/blueprint-scenes.json) |

Presence Scenes plays a [scene](plugins/presence-scenes/README.md) on the Posts screen.

[Presence for WooCommerce Orders](plugins/presence-woo-orders/README.md), an example of a plugin built on the API, has [its own demo](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/WordPress/presence-api/main/blueprint-woo-orders.json).

## Data flow

1. Browser sends `presence-ping` via Heartbeat
2. Server upserts into `wp_presence`
3. Server answers with the admin bar node's markup, the Active Posts list, and a hash of the `admin/online` room
4. The admin bar swaps its node when the markup changes, its menu staying open, and Active Posts redraws when its posts change
5. After a run of ticks with an unchanged hash, the ping widens the Heartbeat interval; a new hash snaps it back

Only Heartbeat refreshes a row between page loads. With its script removed, or its interval too long for the TTL, someone who stays on one screen drops out of the room while still there. Site Health reports both.

## Rooms

| Room | Who is in it |
| --- | --- |
| `admin/online` | Everyone on an admin screen |
| `postType/{type}:{id}` | Everyone editing that post, such as `postType/post:42` |
| Any other string | A plugin's own room, such as `my-plugin/order:123` (see [Custom rooms](#custom-rooms)) |

Each post type with presence support gets a room; see [Post type support](#post-type-support).

### Client IDs

A row's `client_id` prefix says who wrote it, and these are reserved:

| Prefix | Room | Written by |
| --- | --- | --- |
| `user-{user_id}` | `admin/online` | Heartbeat, login and logout |
| `editor-{user_id}` | Post rooms | Heartbeat and post locks, and counted as the room's editors |
| `agent-{user_id}` | Post rooms | An AI agent's save (see [Agents](#agents)) |
| `cli-{user_id}` | Any | `wp presence set` when given no client ID |
| `_collab`, `_lock`, `_version` | Post rooms, `_version` any | Bookkeeping: the last editor count, the post's `_edit_lock`, and the room's version counter |

Anything else writing to a room, such as a plugin relaying awareness or a REST client, must use its own prefix, like `wp-rtc-` for [Real-Time Collaboration](https://github.com/WordPress/real-time-collaboration), and passes it as `client_prefix` to read back only its rows.

Rows starting with `_` aren't participants, so reads leave them out and the REST routes refuse to write or delete them, though `wp_set_presence()` still writes them with recording off, which is how a post lock outlasts the switch.

### Custom rooms

A screen for something that isn't a post, such as an order kept in its own table, can have a room named under your plugin, joined and read back on the screen's own Heartbeat:

```js
jQuery( document )
	.on( 'heartbeat-send', ( event, data ) => {
		data[ 'my-plugin-order' ] = myPluginOrderId;
	} )
	.on( 'heartbeat-tick', ( event, data ) => {
		if ( data[ 'my-plugin-order' ] ) {
			myPluginShowViewers( data[ 'my-plugin-order' ] ); // Names, so set them as text.
		}
	} );
```
```php
add_filter( 'heartbeat_received', function ( $response, $data ) {
	$order_id = absint( $data['my-plugin-order'] ?? 0 );
	if ( ! $order_id || ! current_user_can( 'edit_shop_orders' ) ) {
		return $response;
	}

	$user_id = get_current_user_id();
	$entries = wp_presence_exchange(
		"my-plugin/order:{$order_id}",
		"my-plugin-{$user_id}",
		array(),
		array( 'user_id' => $user_id, 'client_prefix' => 'my-plugin-' )
	);

	$response['my-plugin-order'] = array();
	foreach ( $entries as $entry ) {
		if ( (int) $entry->user_id !== $user_id ) {
			$response['my-plugin-order'][] = get_the_author_meta( 'display_name', $entry->user_id );
		}
	}
	return $response;
}, 10, 2 );
```

Use the screen's own Heartbeat key rather than [`presence-api.liveSurfaces`](#presence-apilivesurfaces), which rides a ping only one tab per screen sends, so two tabs on different orders would share one answer.

Anyone who can edit a post type can read a custom room over the [REST API](#rest-api), so keep `$state` free of anything only the screen's own users should see.

## Agents

An AI agent working over REST or MCP runs no Heartbeat, so the plugin writes its row when it saves a post. That row puts it, labelled, in the admin bar, the Active Posts widget and the post list's Editors column.

The row is written on `wp_after_insert_post` (REST, abilities and WP-CLI) when the current user is an agent. It is `agent-{user_id}` in `postType/{post_type}:{post_id}` and expires on its own, so an agent that stops saving drops out. People's saves and trashing a post write nothing.

Before it saves, an agent can read the room through two read-only abilities: `presence-api/get-post-presence` takes a `post_id` and `presence-api/get-room-presence` takes a `room`. Both show each entry as `GET /wp-presence/v1/presence` would show it to that user, and return the 100 most recently active unless `limit` asks for another number, up to 1000.

To show up before its first save, an agent can still write the row itself:

```php
// Join: write a row that expires in 60 seconds if nothing renews it.
wp_set_presence( 'postType/post:42', 'agent-' . $user_id, array(), array( 'user_id' => $user_id, 'expires_in' => 60 ) );

// While still working, write again before the window runs out, to stay present.
wp_set_presence( 'postType/post:42', 'agent-' . $user_id, array(), array( 'user_id' => $user_id, 'expires_in' => 60 ) );

// Leave, once done. Otherwise the row simply expires on its own.
wp_remove_presence( 'postType/post:42', 'agent-' . $user_id );
```

Renew a short row instead of writing one long `$expires_in`, since an untouched row reads as idle long before a long window runs out. [`wp_presence_max_expires_in`](#wp_presence_max_expires_in) caps `$expires_in` at one hour by default.

`agent-{user_id}` is only a convention. What matters is `$user_id`: a row without one, or with a person's, is never labelled.

Another plugin, such as [Agent Users](https://github.com/WordPress/ai/pull/961), decides who is an agent. `wp_presence_is_agent_user( $user_id )` is a filter, `false` by default:

```php
add_filter( 'wp_presence_is_agent_user', function ( $is_agent, $user_id ) {
    return function_exists( 'wpai_is_agent_user' ) ? wpai_is_agent_user( $user_id ) : $is_agent;
}, 10, 2 );
```

This plugin already registers it, so nothing more is needed once `wpai_is_agent_user()` is loaded.

[`wp_presence_collaboration_started`](#wp_presence_collaboration_started) does not count agents, since it watches `editor-` rows only.

## PHP API

<details>
<summary>Functions, return shapes, and network variants</summary>

These functions are the stable API. Treat every other function as internal, since it may change without notice. Optional arguments go in `$args`, an array or query string as core's `wp_parse_args()` takes them; the positional parameters from before 0.17.0 still work, with a deprecation notice.

```php
// Read all presence entries in a room, or only those whose client_id starts
// with 'client_prefix'. The prefix is matched literally, in the query.
// A 'timeout' you pass is the window used; with null, each row counts until its own expiry.
$entries = wp_get_presence( $room, array( 'timeout' => null, 'client_prefix' => '' ) );

// Read every room whose identifier starts with $prefix, newest first.
// 'postType/' lists who is editing which post.
$entries = wp_get_presence_by_room_prefix( $prefix, $timeout = null );

// Upsert a client's presence state. Atomic via INSERT … ON DUPLICATE KEY UPDATE.
// 'date_gmt' ('Y-m-d H:i:s') lets a relay keep each client's own timestamp.
// Future values are clamped to now, invalid dates return false. Defaults to now.
// 'expires_in' (seconds from 'date_gmt') is how long the row counts as present,
// for a writer that removes its own rows when clients leave. Capped by
// wp_presence_max_expires_in (default one hour); under one second returns
// false. Defaults to the site TTL.
// Passing either one always writes, even when the row is unchanged.
// 'wp_error' => true returns a WP_Error instead of false, coded
// presence_recording_disabled, presence_missing_table, presence_invalid_date_gmt,
// presence_invalid_expires_in or presence_write_failed.
wp_set_presence( $room, $client_id, $state, array( 'user_id' => 0, 'date_gmt' => null, 'expires_in' => null, 'wp_error' => false ) );

// Remove a single client from a room.
wp_remove_presence( $room, $client_id );

// Write or remove a client, then read the room back, in one call.
// With 'wp_error' => true, a refused write returns its WP_Error instead of the room.
$entries = wp_presence_exchange( $room, $client_id, $state, array( 'user_id' => 0, 'timeout' => null, 'client_prefix' => '', 'wp_error' => false ) );
$entries = wp_presence_leave( $room, $client_id, array( 'timeout' => null, 'client_prefix' => '' ) );

// Wait for a room to change without reading its rows. The version moves when
// what peers see changes: a client arriving (over its own expired row too),
// changing its state or user, or being removed. A refresh that only restamps a
// row does not move it, and neither does a row expiring, so read the room again
// once its next expiry passes. Both return null for a room with nothing to say.
$versions = wp_get_presence_room_versions( $rooms ); // array( $room => '12', ... )
$expiry   = wp_get_presence_room_next_expiry( $rooms ); // array( $room => 'Y-m-d H:i:s', ... )

// Remove all presence entries for a user across all rooms.
wp_remove_user_presence( $user_id );

// The same, but keeping their post locks, as logout does.
wp_remove_user_presence( $user_id, array( 'skip_reserved' => true ) );

// Which browser this request comes from, as seen from one room; see session_hash below.
$session_hash = wp_presence_session_hash( $room, $client_id = '' );

// Check whether a user can access a room (edit_post for a post's room, otherwise any post type).
wp_can_access_presence_room( $room, $user_id = 0 );

// Return the canonical room string for a post, or false if the post type
// does not support presence.
$room = wp_presence_post_room( $post );

// The reverse: array( 'post_type' => 'post', 'post_id' => 42 ), or false
// for a room that is not a post's.
$parts = wp_presence_parse_room( $room );

// Return the site-wide room, 'admin/online'.
$room = wp_presence_admin_room();

// Build the state Heartbeat stores on 'user-{id}' in the admin room and
// 'editor-{id}' in a post room, for a relay writing those rows itself.
$state = wp_presence_admin_state( $screen, array( 'post_id' => 0, 'title' => '', 'object_id' => 0, 'user_id' => 0 ) );
$state = wp_presence_editor_state( $screen_id, $locked );

// Whether a user is an AI agent; see Agents.
wp_presence_is_agent_user( $user_id );

// Whether this site records presence at all.
wp_presence_recording_enabled();

// Whether presence can be used here: the table exists and recording is on.
wp_presence_is_available();
```

The plugin's screens also call internal helpers. A plugin can get the same result this way:

| Internal helper | Use instead |
| --- | --- |
| `wp_presence_online_user_ids()` | `wp_list_pluck( $entries, 'user_id' )`, plus `get_current_user_id()` if the viewer always counts |
| `wp_presence_render_avatar_stack()` | `get_avatar()` for each user, with your own markup |
| `wp_presence_render_agent_badge()` | `wp_presence_is_agent_user()`, with your own label |
| `wp_presence_fragment_request()` | Core's `heartbeat_received` filter, under a key of your own |

If you build on this plugin, check `wp_presence_is_available()` before you depend on it. The `function_exists()` guard covers the plugin not being loaded:

```php
if ( function_exists( 'wp_presence_is_available' ) && wp_presence_is_available() ) {
	// Read and write presence.
}
```

Without that check, a site with no table or with recording off still accepts your calls: `wp_set_presence()` returns `false`, and once leftover rows expire, `wp_get_presence()` returns an empty array that reads the same as an empty room.

Each entry object returned by `wp_get_presence()` or `wp_get_presence_by_room_prefix()` has:

| Field | Type | Notes |
| --- | --- | --- |
| `room` | `string` | The room the entry belongs to. |
| `client_id` | `string` | A `varchar` column, opaque, and not guaranteed numeric even when it looks like one. See [Client IDs](#client-ids). |
| `user_id` | `string` | `"0"` for an entry with no signed-in user. Every column comes back as a string, so cast before a strict comparison. |
| `session_hash` | `string` | The same for every tab of one login, so two values for one user mean two browsers. It is keyed per room and never the session token itself. Empty for a row written without the user's own login session, such as WP-CLI, cron or an application password, and for the rows kept one per person, the admin room's and a post room's `editor-{id}`. |
| `data` | `array` | Decoded from the stored JSON; an empty array if that JSON failed to decode. |
| `date_gmt` | `string` | A MySQL `datetime` string in UTC (e.g. `2024-01-01 12:00:00`), not a Unix timestamp. Convert with `strtotime( $entry->date_gmt . ' UTC' )`. See below for how far behind a live client it can sit. |

An unchanged row isn't rewritten on every ping, so `date_gmt` can trail a live client. `wp_get_presence()` already filters on each row's expiry, so this only matters for a tighter window of your own.

### Network

These load only on multisite, so check `function_exists()` before calling them on a single site.

```php
// Whether this network assembles its sites' rows into the network-wide view.
wp_presence_network_aggregation_enabled();
```

</details>

## Extension points

### Post type support

The plugin adds `presence` support to templates, template parts, and every post type with `show_ui` and `editor` support, including ones registered after it loads. To leave one out, remove support once it is registered:

```php
add_action( 'init', function () {
    remove_post_type_support( 'my-post-type', 'presence' );
}, 11 );
```

Without support, `wp_presence_post_room()` returns `false` for that post type and no per-post room is created. Its post locks still move out of post meta.

### React hook

Add `wp-presence` to a script's dependencies to use [`wp.presence.usePresenceUsers()`](plugins/presence-api/src/README.md), which lists who else is in a room.

<details>
<summary>Filters and actions</summary>

### Filters
#### `wp_presence_default_ttl`
The TTL in seconds a write stamps on a row that names no `expires_in`, while a read with no `timeout` goes by each row's own expiry. Default: 150. Stored rows pick up a new value on their next ping.

Values under 120 drop open tabs, since 120 is core's Heartbeat interval for an unfocused or idle tab.

An explicit `timeout`, such as `wp_get_presence( $room, array( 'timeout' => 30 ) )`, is left alone, so widening the TTL never makes that caller read stale clients as present.
```php
add_filter( 'wp_presence_default_ttl', function( $timeout ) {
    return 300; // Override TTL to 5 minutes.
} );
```

Or define the constant before the plugin loads:
```php
define( 'WP_PRESENCE_DEFAULT_TTL', 300 );
```

#### `wp_presence_heartbeat_idle_ticks`
How many unchanged ticks in a row widen the Heartbeat interval. Default: 5. Return 0 to turn the backoff off.
```php
add_filter( 'wp_presence_heartbeat_idle_ticks', fn() => 0 );
```

#### `wp_presence_heartbeat_idle_interval`
The widened Heartbeat interval, in seconds. Default: 45. The ping keeps it inside the TTL, so idle people never drop out; see [Data flow](#data-flow).

#### `wp_presence_cleanup_batch_size`
How many expired rows cron deletes per pass. Default: 1000.

#### `wp_presence_cleanup_max_passes`
How many delete passes one cron run makes. Default: 10. Anything left waits for the next run.

#### `wp_presence_max_expires_in`
The longest `$expires_in` a writer may ask for, in seconds. Default: 3600. The privacy policy text and personal data export report it as the retention period.
```php
add_filter( 'wp_presence_max_expires_in', fn() => 15 * MINUTE_IN_SECONDS );
```

#### `wp_presence_current_screen_key`
The current admin screen's key for [stale-screen detection](#stale-screen-detection). Core screens and Settings API pages have their own, and `$key` is `''` elsewhere. Return a non-empty string to opt a custom screen in.
```php
add_filter( 'wp_presence_current_screen_key', function( $key, $screen ) {
    if ( 'toplevel_page_my-plugin' === $screen->id ) {
        return 'options/my-plugin-settings';
    }
    return $key; // Leave other screens untouched.
}, 10, 2 );
```

Keys are slash-separated like rooms. The filter cuts them to 191 characters (`WP_PRESENCE_SCREEN_KEY_LIMIT`), while the REST route behind `wp.presence.markScreenStale()` rejects longer keys and any characters other than lowercase letters, digits, `/`, `_` and `-`, so pass it the same key.

#### `wp_presence_current_user_can_access_screen`
Whether the current user can read a screen key's revision and mark it stale. Default: the screen's own capability for core keys, `manage_options` for `options/` keys, and anyone who can edit any post type for other custom keys. It runs for every key, so return `$can_access` for keys that aren't yours.
```php
add_filter( 'wp_presence_current_user_can_access_screen', function( $can_access, $screen_key ) {
    if ( 0 === strpos( $screen_key, 'my-plugin/report/' ) ) {
        return current_user_can( 'view_my_plugin_reports' );
    }
    return $can_access; // Leave other screens untouched.
}, 10, 2 );
```

#### `wp_presence_editor_state`
Filters the state saved in an editor's post room row on each tick, so a plugin can add its own data. Keep it stable between ticks, or every tick writes.
```php
add_filter( 'wp_presence_editor_state', function( $state, $post_id, $user_id ) {
    $state['my_plugin_panel'] = 'seo';
    return $state;
}, 10, 3 );
```

#### `wp_presence_recording_enabled`
Whether this site records presence. Default: the **Presence** checkbox on Settings > General, on for new installs. Return `false` and writes stop, so surfaces empty as existing rows expire, within one TTL for Heartbeat rows.
```php
add_filter( 'wp_presence_recording_enabled', '__return_false' );
```

On multisite, `wp_presence_network_recording_enabled` does the same for every site, defaulting to the **Presence** checkbox on Network Admin > Settings. Either switch turning recording off wins.

#### `wp_presence_feature_enabled`
Whether a piece of the plugin is on for this site, passed the feature key. Default: its checkbox on Settings > Presence API, on until switched off. On multisite, the same checkbox on Network Admin > Settings > Presence API switches a feature off for every site. `network-admin`, the Network Admin screens, has its checkbox on the network page alone and follows only the network's choice. Hooks are registered when the plugin loads, so add this from a must-use plugin. Each switchable piece has a checkbox on Settings > Presence API, saved under its key in the `wp_presence_features` option.
```php
add_filter( 'wp_presence_feature_enabled', function ( $enabled, $feature ) {
    return 'post-locks' === $feature ? false : $enabled;
}, 10, 2 );
```

#### `wp_presence_is_agent_user`
Filters whether a user is an AI agent, for labelling its presence rows. Default: `false`, deferred to `wpai_is_agent_user()` when it is loaded (see [Agents](#agents)).

#### `wp_presence_network_aggregation_enabled`
Whether a network builds the network-wide view behind Network Admin. Default: `true` unless [`wp_is_large_network()`](https://developer.wordpress.org/reference/functions/wp_is_large_network/). Recording is separate, so sites keep recording with this off.
```php
add_filter( 'wp_presence_network_aggregation_enabled', '__return_false' );
```

#### `wp_presence_network_capability`
The capability needed to see network-wide presence. Default: `manage_network`. A site-level capability such as `edit_posts` shows every holder who is online on every site, including sites they don't belong to.

#### `wp_presence_network_summary_refresh_interval`
How stale a site's row in the network summary may get, in seconds, before a write refreshes it. It can only be lowered, since the default is the longest that keeps rows inside the TTL.

#### `wp_presence_debugger_indicators`
Filters the icons beside the admin bar debugger's countdown, which refresh with each Heartbeat. The debugger is a separate development plugin, `presence-debugger`, that loads only under `WP_DEBUG`. From WordPress 7.2, `icon` also takes a registered icon name such as `core-admin/next`.
```php
add_filter( 'wp_presence_debugger_indicators', function( $indicators ) {
    $indicators[] = array( 'icon' => 'dashicons-controls-play', 'label' => __( 'Import running', 'my-plugin' ) );
    return $indicators;
} );
```

### Actions
#### `wp_presence_screen_revision_bumped`
Fires after an admin screen revision has been bumped. Useful for triggering custom sync or WebSocket integrations.
```php
add_action( 'wp_presence_screen_revision_bumped', function( $screen_key, $revision, $actor_id ) {
    // Custom sync logic
}, 10, 3 );
```

#### `wp_presence_collaboration_started`
Fires when a room goes from one editor to two or more. Only `editor-` rows count, but `$entries` holds every client except bookkeeping rows. The previous count lives in `_collab` and expires on the TTL, so the next pair after everyone leaves is a fresh start.
```php
add_action( 'wp_presence_collaboration_started', function( $room, $entries ) {
    // Announce room active or update integration state
}, 10, 2 );
```

#### `wp_presence_collaboration_ended`
Fires when a room goes from two or more editors to one. It runs on an editor's Heartbeat tick, so if everyone leaves at once it never fires and the room resets when `_collab` expires.
```php
add_action( 'wp_presence_collaboration_ended', function( $room, $entries ) {
    // Announce room inactive or update integration state
}, 10, 2 );
```

#### `wp_presence_debugger_menu`
Fires after the debugger's Interval and TTL rows, on page load and on each Heartbeat refresh. Add nodes under `presence-debug` with the `presence-debug-row` class; a `presence-debug-value` span right-aligns a value.
```php
add_action( 'wp_presence_debugger_menu', function( $wp_admin_bar ) {
    $wp_admin_bar->add_node( array(
        'parent' => 'presence-debug',
        'id'     => 'presence-debug-imports',
        'title'  => '<span>Imports</span><span class="presence-debug-value">3</span>',
        'meta'   => array( 'class' => 'presence-debug-row' ),
    ) );
} );
```

#### `wp_presence_admin_room_changed`
Fires after a write changes at least one row in the `admin/online` room, including when `wp_remove_user_presence()` removes one there. For every removal of a user's rows, use `removed_user_presence`. Multisite uses it to refresh the network summary.
```php
add_action( 'wp_presence_admin_room_changed', function() {
    // Refresh a cached headcount.
} );
```

#### `wp_presence_room_changed`
Fires when a room reads differently without a row being written or removed: today, when a post someone is editing changes its title or status, once for the post's room and once for `admin/online`. A transport that refreshes on `set_presence` and `removed_presence` should refresh on this too.
```php
add_action( 'wp_presence_room_changed', function( $room ) {
    // Tell open tabs to fetch the room again.
} );
```

#### `set_presence`
Fires after `wp_set_presence()` writes a row, named like core's `set_transient`. A write skipped because the row was unchanged and recently stamped fires nothing, and neither does a reserved row such as `_lock` or `_collab`. The skip holds on MySQL; SQLite counts an unchanged write as a change, so it fires there.
```php
add_action( 'set_presence', function( $room, $client_id, $state, $user_id ) {
    // Push the change to a WebSocket server.
}, 10, 4 );
```

#### `removed_presence`
Fires after `wp_remove_presence()` deletes a client's row from a room, and not when there was no row to delete or the row is a reserved one. A row that expires fires nothing: it stops counting as present at its expiry and is cleaned up later by cron.
```php
add_action( 'removed_presence', function( $room, $client_id ) {
    // Tell the room this client left.
}, 10, 2 );
```

#### `removed_user_presence`
Fires once after `wp_remove_user_presence()` deletes a user's rows, such as on logout. It does not fire `removed_presence` for each row.
```php
add_action( 'removed_user_presence', function( $user_id ) {
    // Drop anything cached for this user.
} );
```

### JS actions

Run through `wp.hooks`, not PHP. Only the plugin's ping script computes these, so a consumer listens for them rather than polling, except `presence-api.roomChanged`, which a consumer fires.

#### `presence-api.watchingRoom`
Fires once, before Heartbeat's first tick, on the edit screen of a post type with `presence` support, so a listener can tell "presence-api isn't here" from "no tick yet."
```js
wp.hooks.addAction( 'presence-api.watchingRoom', 'my-plugin', ( room ) => {
    // room is 'postType/{type}:{id}'
} );
```

#### `presence-api.collaborationStarted`
Fires on the same edge as `wp_presence_collaboration_started`. `count` includes you, so it is at least 2. A third editor joining later fires nothing, so read the room for a live number.
```js
wp.hooks.addAction( 'presence-api.collaborationStarted', 'my-plugin', ( room, count ) => {
    // Someone besides you is now in the room.
} );
```

#### `presence-api.collaborationEnded`
Fires on the same edge as `wp_presence_collaboration_ended`. `count` is 1, meaning you. If everyone leaves at once, it never fires.
```js
wp.hooks.addAction( 'presence-api.collaborationEnded', 'my-plugin', ( room, count ) => {
    // You are alone in the room again.
} );
```

#### `presence-api.surfaceUpdated`
Fires after a live surface's markup is swapped for a fresh copy from Heartbeat. Swaps wait while the pointer, focus or a checked checkbox is inside the surface, except that the admin bar menu re-renders while open and waits only for focus inside it.
```js
wp.hooks.addAction( 'presence-api.surfaceUpdated', 'my-plugin', ( key, element ) => {
    // key names the surface, such as 'admin-bar', or one you registered.
} );
```

#### `presence-api.roomChanged`
Fire this to refresh presence now instead of on the next Heartbeat tick, such as from a push transport that heard `set_presence`, `removed_presence` or `wp_presence_room_changed`. A hidden tab waits until it is shown.
```js
wp.hooks.doAction( 'presence-api.roomChanged', room );
```

### JS filters

#### `presence-api.liveSurfaces`
The surfaces the plugin's ping script keeps current. A surface asks Heartbeat for its key while `target()` finds it on the page, and the server answers with HTML under the same key. That HTML goes in as is, so escape it in your `heartbeat_received` callback.

| Property | Required | Description |
| --- | --- | --- |
| `key` | Yes | The key sent under `presence-fragments` and answered under the same key. |
| `target( id )` | Yes | Returns the element to fill, or null when it is not on the page. |
| `request()` | No | Returns what to send instead of `true`, such as row IDs, which each visible tab sends for itself; a falsy value skips the ask. |
| `apply( element, html )` | No | Swaps the markup in, instead of setting `innerHTML`. |

A response can also be an object of HTML keyed by ID, in which case each entry fills `target( id )`.
```js
wp.hooks.addFilter( 'presence-api.liveSurfaces', 'my-plugin', ( surfaces ) => [
    ...surfaces,
    { key: 'my-plugin-count', target: () => document.getElementById( 'my-plugin-count' ) },
] );
```
```php
add_filter( 'heartbeat_received', function( $response, $data ) {
    if ( ! empty( $data['presence-fragments']['my-plugin-count'] ) && wp_can_access_presence_room( wp_presence_admin_room() ) ) {
        $response['presence-fragments']['my-plugin-count'] = esc_html( my_plugin_count() );
    }
    return $response;
}, 10, 2 );
```

#### `presence-api.keepalive`
Whether the tab keeps its `user-{id}` and `editor-{id}` rows alive over Heartbeat. Return false only while a push transport writes them, building their state with `wp_presence_admin_state()` and `wp_presence_editor_state()`, and since each is one per person, remove them when the user's last connection closes. Heartbeat still runs for live surfaces, the collaborator count and core's post lock.
```js
wp.hooks.addFilter( 'presence-api.keepalive', 'my-plugin', ( keepalive ) => keepalive && ! myTransport.isConnected() );
```

</details>

## REST API

The presence and rooms routes require editing at least one post type, and a post room also requires editing that post. Marking a screen stale requires only that screen's own capability. GET responses include `Cache-Control: no-store`.

<details>
<summary>Endpoints</summary>

| Method | Path | Description |
|---|---|---|
| `GET` | `/wp-presence/v1/presence` | List entries in a room |
| `POST` | `/wp-presence/v1/presence` | Upsert a presence entry |
| `DELETE` | `/wp-presence/v1/presence` | Remove a presence entry |
| `GET` | `/wp-presence/v1/presence/rooms` | List active rooms |
| `POST` | `/wp-presence/v1/presence/screen-revisions/stale` | Mark a screen key stale |

### Network

Multisite only, and gated on `manage_network` by default rather than `edit_posts`.

| Method | Path | Description |
|---|---|---|
| `GET` | `/wp-presence/v1/presence/network` | List sites with users online, busiest first |
| `GET` | `/wp-presence/v1/presence/network/<blog_id>` | One site's users online |

The collection takes `page` and `per_page` (default 50, max 100), with site counts in `X-WP-Total` and `X-WP-TotalPages` the network headcount in `X-WP-Presence-Users-Online`, and whether the network view is being built in `X-WP-Presence-Aggregating`. Both routes take `users_per_site` to cap the users named per site (default 0, all), while `user_count` stays the real total. Only an unknown `blog_id` is a 404.

</details>

## WP-CLI

<details>
<summary>Commands</summary>

```
wp presence list <room>   # List a room's entries, reserved rows included
wp presence summary       # Summary grouped by room
wp presence set           # Manually upsert an entry
wp presence cleanup       # Delete every entry, live or expired, after confirmation
wp presence network       # Network-wide summary (multisite only)
wp presence recording     # Read or set the recording switch
```

```
wp presence recording get
wp presence recording set off
wp presence recording set off --network   # Multisite only
```

</details>

## Relationship to the block editor

Cursors, selections and who is in which block belong to the plugin implementing the block editor's collaboration storage, which can keep its awareness rows in this table. When it does, someone editing a post also shows up in the admin bar and the post list.

Gutenberg's [`__unstable_wp_sync_storage`](https://github.com/WordPress/gutenberg/pull/81697) filter takes one `WP_Sync_Storage` for both awareness and the CRDT update log, and [WordPress/gutenberg#83165](https://github.com/WordPress/gutenberg/issues/83165) asks for them to be separable. Until then, a plugin can route awareness to `wp_get_presence()`, `wp_set_presence()` and `wp_remove_presence()` behind its own filter, as [Real-Time Collaboration](https://github.com/WordPress/real-time-collaboration) does with `wp_rtc_awareness_backend`. CRDT updates stay in the editor plugin's table.

Both sides use `postType/{type}:{id}`, the grammar of Gutenberg's `WP_Sync_Config::parse_room()` and what [`wp_presence_post_room()`](#php-api) returns. The `client_id` prefix keeps their rows apart: `wp-rtc-{id}` for the editor plugin, `editor-{user_id}` for this one.

A consumer like Gutenberg's sync poll loop ([presence-api#444](https://github.com/WordPress/presence-api/issues/444)) can wait for `presence-api.collaborationStarted` instead of polling to learn whether anyone else is in the room.

## Post locks

Keeps `_edit_lock` in the post room's `_lock` row instead of post meta, so refreshing a lock no longer makes cached post queries stale. Meta short-circuits keep `wp_check_post_lock()` and other callers working, and it applies to every post type even with recording off. Switch off **Post locks** on Settings > Presence API and locks stay in post meta, as core keeps them.

## Capability

All features require editing at least one post type shown in the admin, so a role limited to pages or a custom post type is included. Seeing which screen someone else is on also needs `list_users`, through the `view_presence_location` meta capability. Network views need `manage_network` by default.

## Stale-screen detection

Warns users when an admin screen they are viewing has been modified by someone else.

Classic admin screens that save via `POST` and redirect (like Settings or `post.php`) are covered automatically.

Custom JS-driven screens (like Gutenberg settings panels or custom plugin screens) can opt in by bumping the screen revision after a successful background save:

```js
// After a successful REST or AJAX save:
if ( window.wp?.presence?.markScreenStale ) {
	wp.presence.markScreenStale( 'options/my-custom-plugin-settings' );
}
```

For a screen to be *watched* in the first place, it needs a screen key. Core screens resolve their own, and custom screens supply one via the [`wp_presence_current_screen_key`](#wp_presence_current_screen_key) filter.

## Maintainers

- [@josephfusco](https://github.com/josephfusco)
- [@i-am-chitti](https://github.com/i-am-chitti)

Sponsored by the [Core team](https://make.wordpress.org/core/). Updates posted on [make.wordpress.org/core](https://make.wordpress.org/core/) with the tag `#presence-api`.

## Support

Questions and bug reports: [GitHub Issues](https://github.com/WordPress/presence-api/issues).

Discussion: [#feature-presence-api](https://wordpress.slack.com/archives/feature-presence-api) on WordPress Slack
