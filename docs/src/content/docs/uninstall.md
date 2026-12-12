---
title: Uninstall
description: "How to deactivate and delete Outpost, what its uninstaller removes, and what stays on your site."
---

How to remove Outpost from your site, what the uninstaller cleans up, and what it leaves behind. Your posts are never touched — anything Outpost published is a standard WordPress post and stays on your site.

## Deactivate the plugin

1. In wp-admin, go to **Plugins → Installed Plugins**.
2. Find **Outpost** and select **Deactivate**.

Deactivation is reversible. It deletes one thing: the iOS Shortcut's application password, because the rule that limits it to the Shortcut works only while Outpost is active. After reactivating, create a new Shortcut password under **Settings → Outpost iOS Shortcut** and paste it into the Shortcut. Deactivate or delete Outpost from the Plugins screen, not by removing its folder over SFTP or a file manager: removing the folder skips that cleanup, and the Shortcut password then works like any other application password until you revoke it under Users → Profile → Application Passwords. Deactivation also flushes WordPress's rewrite rules, so `/post` stops serving the composer; reactivating restores it.

## Delete the plugin

1. With Outpost deactivated, select **Delete** on the Plugins screen.
2. Confirm the deletion.

WordPress removes the plugin files and runs Outpost's uninstall script.

## What the uninstaller removes — and what it doesn't

When you delete Outpost 1.1.1, its uninstaller removes the following data from your site or each site in a multisite network.

- **Outpost options:** settings, destination API keys, the generated encryption key, Bridgy silo choices, Telegraph settings, and the `/post` rewrite bookkeeping.
- **Per-person data:** encrypted service credentials, the iOS Shortcut application password Outpost created (other application passwords stay), legacy iOS Shortcut tokens, Light, Dark, or System choices, token overrides, and dismissed-notice markers.
- **Outpost's own post meta:** syndication targets and recorded syndication links, POSSE retry state, manual-share and Bridgy logs, Telegraph page links, XFN relationship choices, and check-in place names.
- **Cached data** (transients) and any scheduled syndication retries.

The uninstaller also removes the style source (`outpost_appearance_source`) and the site’s appearance version marker (`outpost_appearance_schema`). Before deleting Outpost, [disconnect your accounts](/outpost/privacy-and-data/#disconnect-a-service) and check each provider for remaining access.

It never removes your posts or media, image alt text, featured images, categories, activity details attached to posts, or another plugin's data. For example, a Yoast focus keyphrase Outpost saved on your behalf stays with the post. [Privacy and data](/outpost/privacy-and-data/#what-uninstalling-removes) lists every option and meta key with its purpose.

## Remove the app from your phone

Before removing the home screen icon, review any queued posts. Publish or dismiss them, then clear the site’s storage on each device. Deleting the plugin on your site can’t clear your browser storage.

## Expected result

After deletion, `/post` returns your theme's 404 page, the Outpost settings screens are gone from wp-admin, and every post you published is still there.
