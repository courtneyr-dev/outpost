=== Outpost Mobile Publishing ===

Contributors:      courane01
Tags:              indieweb, micropub, posse, pwa, syndication
Tested up to:      7.2
Stable tag:        1.1.4
License:           GPLv2 or later
License URI:       https://www.gnu.org/licenses/gpl-2.0.html
Requires at least: 6.5
Requires PHP:      8.2
Requires Plugins:  indieauth, micropub

Publish WordPress posts, replies and photos from your phone. Queue posts offline and share links from other apps with IndieAuth and Micropub.

== Description ==

Write at /post/ on your site. Share to selected services (POSSE).

* Modes: Post, Reply, Doing, Life, Photo (alt text required), and Recipe.
* Your drafts and offline queue stay on this device, under your account.
* Review Android and Apple Shortcut shares. Choose Use or Discard.

[Outpost guide](https://courtneyr-dev.github.io/outpost/).

= Abilities =

* No switch: `outpost/get-syndicate-targets` (`edit_posts`), `outpost/get-share-status` (existing-post `edit_post`), `outpost/get-composer-config` (`edit_posts`).
* Switches default off; capability is existing-post `edit_post`: `outpost/manual-share` (`outpost_ability_manual_share`) and `outpost/capture-syndication` (`outpost_ability_capture_syndication`).

== Installation ==

1. Activate IndieAuth and Micropub, then Outpost.
2. On your phone, open /post/, sign in with your site address and add it to your home screen.

Optional integrations include Post Kinds for IndieWeb, Syndication Links, Post Formats for Block Themes, Link Extension for XFN and Yoast SEO.

== Frequently Asked Questions ==

= Sign-in fails on my host =

Check whether your host strips the Authorization header Micropub needs.

= Does it work when WordPress is in a subdirectory? =

No. WordPress must serve `/post/` and `/wp-json/` at the domain root. Use any permalink setting except Plain.

== External services ==

Outpost publishes to your site. Your server recognizes link hosts locally. Fetching a preview contacts other sites.

Beehiiv, Buttondown, Kit and write.as are off by default. For each service, enable it and supply credentials. A developer must also set `_outpost_posse_targets` on the post before publication. The composer has no selector for these four services. When an eligible post becomes public, WordPress schedules delivery through WP-Cron. Password-protected posts are excluded. Telegraph has a separate site-wide switch.

* Telegraph: off unless the `outpost_telegraph_enabled` option is set; then api.telegra.ph receives the title, content, author name and URL for a public copy of eligible published posts. Password-protected posts and posts marked to skip Telegraph are excluded; the first use creates a Telegraph account from your site's name and address and stores its token. [Terms](https://telegram.org/tos), [Privacy](https://telegram.org/privacy)
* Beehiiv (api.beehiiv.com) receives your API key, publication ID, subject and HTML with a link to the original post. Outpost requests confirmed status. [Terms](https://www.beehiiv.com/tou), [Privacy](https://www.beehiiv.com/privacy)
* Buttondown (api.buttondown.email) receives your API key, subject, Markdown body and original URL. Outpost requests delivery by default. Select “Send as draft for manual review” to create a draft instead. [Terms](https://buttondown.com/legal/terms), [Privacy](https://buttondown.com/legal/privacy)
* Kit (api.convertkit.com) receives your v3 API secret, subject, HTML and original URL to create a broadcast draft. Outpost saves the app.kit.com broadcast URL on the post without fetching it. [Terms](https://kit.com/terms), [Privacy](https://kit.com/privacy)
* write.as receives your API token, title and Markdown with the original URL. Add a collection alias to publish to that blog or leave it blank for a standalone post. [Guidelines](https://write.as/guidelines), [Privacy](https://write.as/privacy)

Bridgy chips (brid.gy, bsky.brid.gy, fed.brid.gy) only add a syndication target to the post your site's Micropub endpoint receives; Outpost sends nothing to Bridgy. A webmention plugin on your site may notify Bridgy, as that plugin discloses.

Previews and searches:

* Previews fetch the linked page and may request its feed or send the URL to an oEmbed endpoint.
* oEmbed for Vimeo ([Terms](https://vimeo.com/terms), [Privacy](https://vimeo.com/privacy)), YouTube ([Terms](https://www.youtube.com/t/terms), [Privacy](https://policies.google.com/privacy)), Spotify ([Terms](https://www.spotify.com/legal/end-user-agreement/), [Privacy](https://www.spotify.com/legal/privacy-policy/)), and SoundCloud ([Terms](https://soundcloud.com/terms-of-use), [Privacy](https://soundcloud.com/pages/privacy)).
* Media lookups, through the Post Kinds companion: your search text goes to TMDB ([Terms](https://www.themoviedb.org/api-terms-of-use), [Privacy](https://www.themoviedb.org/privacy-policy)), Open Library ([Terms and privacy](https://archive.org/about/terms.php)), MusicBrainz and Cover Art Archive ([Terms](https://musicbrainz.org/doc/About/Data_License), [Privacy](https://metabrainz.org/privacy)), RAWG ([Terms](https://rawg.io/terms), [Privacy](https://rawg.io/privacy_policy)), BoardGameGeek ([Terms](https://boardgamegeek.com/terms), [Privacy](https://boardgamegeek.com/privacy)), or Foursquare ([Terms](https://foursquare.com/legal/terms), [Privacy](https://foursquare.com/legal/privacy)). Your browser loads cover images from those services' image hosts, which see your IP address.
* Nominatim (nominatim.openstreetmap.org): your place search. [Usage policy](https://operations.osmfoundation.org/policies/nominatim/), [Privacy](https://wiki.osmfoundation.org/wiki/Privacy_Policy)

When you connect an account, your site encrypts its token and sends it to that service for recent activity or Notion previews. Disconnect removes local credentials and requests revocation only from Oura, Polar and WHOOP. Check access at each provider. WordPress data erasure doesn’t disconnect accounts.

* Notion (api.notion.com): [Terms and privacy](https://www.notion.com/terms)
* Oura (cloud.ouraring.com, api.ouraring.com): [Terms](https://ouraring.com/terms-and-conditions), [Privacy](https://ouraring.com/privacy-policy)
* WHOOP (api.prod.whoop.com): [API terms](https://developer.whoop.com/api-terms-of-use/), [Privacy](https://www.whoop.com/privacy/)
* Polar (flow.polar.com, polarremote.com, www.polaraccesslink.com; connecting sends your WordPress user ID as its member ID): [Terms](https://www.polar.com/en/legal/terms-of-use), [Privacy](https://www.polar.com/en/legal/privacy-notice)
* Ride With GPS (ridewithgps.com): [Terms](https://ridewithgps.com/terms), [Privacy](https://ridewithgps.com/privacy)
* Ravelry (www.ravelry.com, api.ravelry.com): [Terms](https://www.ravelry.com/about/terms), [Privacy](https://www.ravelry.com/about/privacy)

Manual share (your site sends nothing; tapping a chip opens the service in your browser or app with the post's link and text, and for Pinterest its image URL):

* Facebook ([Terms](https://www.facebook.com/terms.php), [Privacy](https://www.facebook.com/privacy/policy/)), X ([Terms](https://x.com/en/tos), [Privacy](https://x.com/en/privacy)), Threads ([Terms](https://help.instagram.com/769983657850450), [Privacy](https://help.instagram.com/515230437301944)), Pinterest ([Terms](https://policy.pinterest.com/en/terms-of-service), [Privacy](https://policy.pinterest.com/en/privacy-policy)), Reddit ([Terms](https://redditinc.com/policies/user-agreement), [Privacy](https://www.reddit.com/policies/privacy-policy)), LinkedIn ([Terms](https://www.linkedin.com/legal/user-agreement), [Privacy](https://www.linkedin.com/legal/privacy-policy)), Instagram ([Terms](https://help.instagram.com/581066165581870), [Privacy](https://privacycenter.instagram.com/policy)), TikTok ([Terms](https://www.tiktok.com/legal/page/row/terms-of-service/en), [Privacy](https://www.tiktok.com/legal/page/row/privacy-policy/en)), Flickr ([Terms](https://www.flickr.com/help/terms), [Privacy](https://www.flickr.com/help/privacy))
* The iOS bridge has no published installer yet. A future installer would open www.icloud.com/shortcuts/ only on request. [Terms](https://www.apple.com/legal/internet-services/icloud/), [Privacy](https://www.apple.com/legal/privacy/)

Sign-in happens between your browser and your own site's IndieAuth endpoint; nothing goes to a third party.

== Source Code ==

The ZIP omits build inputs. Clone [Outpost](https://github.com/courtneyr-dev/outpost) and run `git checkout a2028f36a321b82221bb4b67701bf26b192989c5` for the 1.1.4 assets. With Node 22.13+ and npm 10+, run `npm ci`, then `npm run build:all`. It runs `npm run build:wp` (`src/` to `build/index.js`, `build/index.css` and `build/index-rtl.css`) and `npm run build` (`pwa/src/` to `build/pwa/`). See `THIRD-PARTY-LICENSES.txt` for Preact (MIT License, Copyright (c) 2015-present Jason Miller).

== Screenshots ==

1. Sign in with your site
2. Setup and bookmarklets
3. Connect six services
4. Color contrast warning
5. iOS Shortcut setup
6. Choose where to share
7. One post queued offline
8. Reply to a URL
9. Photo alt text

== Credits ==

Builds on IndieWeb Press This (Matthias Pfefferle, David Shanske, Ryan Barrett), the Micropub and IndieAuth plugins (David Shanske, Matthias Pfefferle), Bridgy (Ryan Barrett), and Preact (Jason Miller and contributors).

== Changelog ==

### Outpost 1.1

= 1.1.4 =

* **Connected accounts.** Outpost rejects replies without a text access token. [OAuth connection settings](https://courtneyr-dev.github.io/outpost/settings/#oauth-connections).
* **Health data.** Outpost skips malformed Oura, WHOOP and Polar fields.

= 1.1.3 =

* **Offline launch.** The first offline launch uses a cached appearance script and stylesheet.

= 1.1.2 =

* **Sharing.** Copy links respect passwords. Fixed ActivityPub galleries and draft loading. Revised the sharing and build instructions.

[Earlier releases](https://github.com/courtneyr-dev/outpost/blob/main/CHANGELOG.md)
