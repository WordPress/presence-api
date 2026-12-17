# Presence for WooCommerce Orders

A proof of concept for [#917](https://github.com/WordPress/presence-api/issues/917): a separate plugin that needs Presence API and WooCommerce, and builds on the Presence API's public functions the way any other plugin would.

WooCommerce already locks an order while someone edits it, but nothing tells you when an order changes while you have it open, such as a status change from the Orders list, and clicking Update puts the old status back.

The plugin adds two things to an order's edit screen, for anyone who can edit orders:

- **Who else is on the order.** Beside the "Edit order" heading, their avatars ringed in each person's color and a name, like "Sam Manager" or "Sam Manager and 2 others", with HPOS on or off. Every name shows on hover and is read out to screen readers.
- **A warning when the order changes.** Any save of the order, such as a status change from the Orders list or a payment, marks the open order's screen stale, and Presence API's notice names who saved it, with HPOS on or off.

## Playground

[![Launch Presence for WooCommerce Orders](https://img.shields.io/badge/Launch-3858E9?style=for-the-badge&logo=wordpress&logoColor=white)](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/WordPress/presence-api/main/blueprint-woo-orders.json)

Opens an order with HPOS on. A Playground tab is one person, so a demo helper plays Sam Manager, who has the order open too. Its button changes the order's status as Sam, and the warning appears within seconds.

## Setup

`npm run env:start` makes it available without activating it, since WooCommerce isn't part of the shared environment. Install and activate WooCommerce, then activate it after Presence API.

`npm run test:e2e -- presence-woo-orders` installs WooCommerce, checks both features with two people, with HPOS on and then off, then uninstalls WooCommerce and its data.

## How it works

It calls only these Presence API functions and filters:

| Function or filter | Used for |
|---|---|
| `wp_presence_current_screen_key` | Giving an order's edit screen the key `wc/order/{id}`, with HPOS on or off |
| `wp_presence_bump_screen_revision()` | Marking that key stale on `woocommerce_update_order` |
| `wp_presence_exchange()` | Joining the order's room, `wc/order:{id}`, and reading who else is in it |

The room follows [Custom rooms](../../README.md#custom-rooms): the order screen sends its own Heartbeat key, `presence-woo-orders`, and the handler checks `edit_shop_orders` before it joins. Names and avatar URLs are set as text and attributes, never as HTML, and a closed tab drops off the list once its row expires.

Presence API lets anyone who edits any post type read or mark a plugin's screen key, so the plugin limits an order's to people with `edit_shop_orders`, in Heartbeat and on the `screen-revisions/stale` route.

With HPOS off the order is still a post, but its screen takes `wc/order/{id}` instead of Presence API's `post/{id}`, which credits a save to whoever last clicked Update, so a status change from the Orders list would name the wrong person, or not warn them at all.
