---
title: Privacy and data
description: "What Outpost 1.1.1 stores on your site and device, which services it contacts and what uninstalling removes."
---

Outpost stores posts and connected accounts on your WordPress site. Your browser keeps drafts and queued posts on your device. Deleting the plugin leaves published posts and copies on external services in place.

## Data stored in your WordPress database

### Options (site-wide)

- `outpost_settings`: the Composer defaults (default variant, default categories and tags, Bridgy auto-suggest, format inference).
- `outpost_settings_<tab>`: one option per Settings tab, for example `outpost_settings_api_keys`. Sensitive values are stored encrypted.
- `outpost_encryption_key`: a generated encryption key, stored only when the `OUTPOST_ENCRYPTION_KEY` constant isn't defined in `wp-config.php`. Defining the constant is the recommended setup; see [Settings → API Keys tab](/outpost/settings/#api-keys-tab).
- `outpost_rewrite_version`: bookkeeping for the `/post` rewrite rules.
- `outpost_appearance_schema`: records whether the site predates per-person style sources, so people who used Outpost before 1.0.24 keep Use Site Theme.
- `outpost_bridgy_silos_enabled`: which Bridgy destinations are on.
- `outpost_telegraph_enabled` and the `outpost_telegraph_*` author settings, when you use Telegraph.
- `outpost_creds_*`: encrypted credentials for services configured to share credentials across the site. By default, connected accounts use per-person storage.
- Transients for rate limiting and caching, all named `outpost_*` (for example `outpost_config_rl_*`, `outpost_geocode_*`, and `outpost_composite_*`).

### Post meta

Attached to individual posts as they're published or syndicated:

- Syndication records: `outpost_syndication_links` (also readable through the REST API by users who can edit the post), `_outpost_syndication_urls`, the POSSE target, failure, and retry records (`_outpost_posse_*`), `outpost_manual_share_log`, and `outpost_bridgy_publish_log`.
- Post context: `_outpost_xfn` (relationship choices) and `_outpost_place_name` (check-in place names).
- Telegraph page links and author overrides (`outpost_telegraph_*`) and the per-post `_outpost_skip_telegraph` switch.
- Activity details from connected services: when you add an item from the block editor's **Add from connected platforms** picker, the picker puts its details into the post, such as workout duration, distance, and sleep score, and also sends them as `_outpost_oura_*`, `_outpost_whoop_*`, or `_outpost_polar_*` post meta. Treat a post that uses them as publishing that health and activity data.

### User meta (per person)

- `outpost_appearance_source`: your style source, Outpost Default or Use Site Theme.
- `outpost_appearance_mode`: your Light, Dark, or System choice.
- `outpost_appearance_overrides`: any token overrides you set on the Appearance page.
- The iOS Shortcut's application password, stored by WordPress itself (hashed, in `_application_passwords` user meta) and tagged with Outpost's app ID. Outpost never stores the password. Versions before 1.0.27 stored a plaintext token in `outpost_ios_shortcut_token` (with `outpost_ios_shortcut_first_seen`); updating deletes both.
- `outpost_creds_*`: your OAuth and API credentials, encrypted with libsodium (`sodium_crypto_secretbox`). Telegraph tokens moved into this encrypted store in version 1.0.0; an older plaintext copy is migrated into it and deleted the first time the adapter runs.
- `outpost_dismissed_encryption_key_notice_*`: which version of the encryption-key notice you dismissed.

## Disconnect a service

In **OAuth Connections**, disconnect each account you no longer use. Outpost removes your local credentials. It also asks Oura, Polar and WHOOP to revoke access. If that request fails, local removal still proceeds. For Notion, Ride With GPS and Ravelry, disconnecting only removes local credentials. Check the connected apps in each provider’s account settings and revoke any remaining access there.

WordPress’s **Export Personal Data** and **Erase Personal Data** tools don’t disconnect your Outpost accounts. Outpost 1.1.1 doesn’t add a personal data exporter or eraser. Review posts, service connections and device storage separately.

## What uninstalling removes

When you delete Outpost from the Plugins screen, its uninstaller runs on each site in the network or on your single site. Outpost 1.1.1 removes the following data.

- Outpost options, including `outpost_appearance_schema`.
- Outpost user settings, including `outpost_appearance_source`, the start screen and saved service credentials.
- The syndication, POSSE, manual-share, Bridgy, Telegraph, XFN, and check-in post meta.
- All `outpost_*` transients and the scheduled syndication retries.

It leaves these behind:

- **Any `_outpost_oura_*`, `_outpost_whoop_*`, or `_outpost_polar_*` activity meta** on posts you created from connected services. It stays with those posts, like the posts themselves.
- Your posts, media, alt text, featured images, categories, and other plugins' data.

The [Uninstall](/outpost/uninstall/) page walks through it.

## External services contacted

Outpost contacts services through the features below. Enabling Telegraph affects eligible posts across the site.

- **Your own site:** all posting goes through your site's Micropub endpoint, and sign-in through your IndieAuth endpoint.
- **Bridgy:** brid.gy, fed.brid.gy, and bsky.brid.gy, through your site's Webmention plugin, when a Bridgy chip is on.
- **Publishing platforms:** Beehiiv, Buttondown, Kit and write.as receive post data when selected and enabled. Turning Telegraph on creates public copies of eligible posts on telegra.ph. Password-protected posts and posts marked to skip Telegraph stay off that service. Turning it off leaves existing copies in place.
- **Connected accounts**, when you connect them under OAuth Connections: Notion (api.notion.com), Oura (api.ouraring.com), WHOOP (api.prod.whoop.com), Polar Flow (polaraccesslink.com and polarremote.com), Ride With GPS (ridewithgps.com), and Ravelry (ravelry.com). Connecting Oura, WHOOP, or Polar Flow lets you pull health and activity data into WordPress.
- **Check-in location search:** when you search for a place, your site sends the search text to nominatim.openstreetmap.org unless it has cached results. It caches results for up to a day.
- **Link previews:** Outpost recognizes the host locally. Fetching a preview can contact the linked page, its feed or an oEmbed provider such as Spotify, YouTube, SoundCloud or Vimeo. Shared text and links can appear in the composer URL, browser history and server logs.
- **Media lookups:** Post Kinds for IndieWeb can send your search to external services. When your browser loads cover images, the image hosts receive your IP address.
- **Manual-share handoffs** (Facebook, X, Threads, Pinterest, Reddit, LinkedIn, Instagram, TikTok, Flickr): your site never contacts these. Tapping the chip opens the service's share page or app on your device with your post's link and text.

See **External services** in the readme.txt file that came with your version of Outpost for service names and policy links.

## Data stored on your device (browser)

The composer app keeps this in your browser, on each device you use:

- **Your sign-in token**, in IndexedDB, encrypted with a non-extractable AES-GCM key. Browser developer tools can't read it, though a script injected into the composer page could use it.
- **The offline queue**, in IndexedDB, **not encrypted**. It holds the full content of posts waiting to send. Since 1.0.22 a queued post holds no copy of your token; it sends with your current sign-in, and only to the site it was queued for. Signing out leaves the queue in place.
- **Unsent drafts**, in localStorage, **not encrypted**: titles, body text, reply targets, form fields, and photo alt text and captions, kept per signed-in site. Drafts clear when you post, when the post moves to the offline queue, and when you sign out. Photos themselves aren't stored.
- **Preferences**, in localStorage and sessionStorage: your appearance choice and in-progress screen state.
- **Cookies:** the composer writes none.

Anyone who can open the composer on an unlocked device can read its drafts and queued posts. Signing out clears drafts but not the queue; dismiss queued posts you don't want kept.

**Photos:** before upload, the composer redraws each photo, which removes its EXIF data, including the GPS location phone cameras record. It also scales large photos down and saves them as JPEG.

## What Outpost adds to your public pages

- **Syndication links:** for each copy of a post on another site, Outpost adds a `u-syndication` link inside `<div class="outpost-syndication-links" hidden>` at the end of the post content. Readers don't see it; Bridgy and other IndieWeb tools read it. The `outpost_render_syndication_links` filter turns it off.
- **The composer app at `/post`:** a standalone HTML page, plus a manifest and a service worker scoped to `/post/` only.

Outpost registers no blocks, shortcodes, widgets, custom post types, or taxonomies. Posts it creates are standard WordPress posts. With Auto Post-Format inference on, it can set a post's format.
