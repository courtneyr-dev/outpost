---
title: Common tasks
description: "How-to recipes for everyday Outpost work: notes, replies, photos, bookmarklets, offline posting, life-tracking services, and syndication checks."
---

Step-by-step recipes for the things you'll do most often with Outpost. All of these assume the setup in [Getting started](/outpost/getting-started/) is done.

## Post a note

1. Open the composer at `/post/` (or tap your home-screen icon).
2. Choose the Note variant if the Post tab opened elsewhere.
3. Write your text — Note mode also supports voice input.
4. Review the syndication chips: configured destinations are on by default; tap to turn any off.
5. Tap post and follow the link in the success message to your new post.

![Outpost on a phone with the Note style selected and More options open on the Send to list of syndication destinations](../../assets/screenshots/frontend-composer-note-mode.png)

## Reply to (or like, repost, bookmark) a page

1. In the composer, switch to the **Reply** tab and pick the response type: Reply, Like, Favorite, Repost, Bookmark, RSVP, Follow, Wishlist, Tag, Acquisition, or Issue.
2. Paste the URL you're responding to. The composer shows the target's context.
3. Add your commentary (Reply and Bookmark), then post. The published post links back to the source with the right microformats (in-reply-to, like-of, repost-of).

![Reply mode on a phone with its eleven types as wrapping tiles, a target URL in In reply to, and a reply being written](../../assets/screenshots/frontend-composer-reply-mode.png)

Faster paths so you don't paste URLs by hand:

- **From your phone's share sheet:** see [Share to Outpost from your phone](#share-to-outpost-from-your-phone) below.
- **From a desktop browser:** use bookmarklets (next task).

## Share to Outpost from your phone

Send a link, some text, or a photo into the composer from any app through your phone's share sheet. The setup differs by platform.

### Android, and desktop Chrome or Edge

1. Install Outpost as an app: open the browser menu and choose **Install app** (or **Add to Home Screen**).
2. Outpost now appears in the share sheet — there's nothing else to set up.
3. Share from any app and pick **Outpost**. The composer opens already filled in.

What each kind of share becomes:

- A link → a **Reply**, with the link as the target.
- A link plus selected text → a **Reply**, with the text as your reply.
- Plain text → a **Note**.
- A title and text (some apps send both) → an **Article**.
- A photo → the **Photo** tab, with the picture already attached. Add alt text and post.

### iPhone and iPad

iOS Safari doesn't support the Web Share Target API, so a web app can't join the share sheet by itself. Build a small Shortcut instead. It needs no token and opens the composer so you can review before posting.

The **Settings → Outpost iOS Shortcut** page in wp-admin is meant to offer a ready-made Shortcut that posts without opening the composer. In 1.0.24 its link isn't published yet, so use these steps.

1. Open the **Shortcuts** app and tap **+** to make a new Shortcut.
2. The first action reads *Receive … from Nowhere*. Tap **Nowhere** and choose **Share Sheet** — that's what makes the shortcut appear when you share. Then tap the types (it starts as *Images and 18 more*), clear them, and pick **URLs** and **Text**. (On older iOS this is the **Show in Share Sheet** toggle under the ⓘ details instead.)
3. Search for the action named **Open URLs** — not *Share*, which only reopens the share sheet — and add it. In its URL field type `https://your-site.example/post/share-target?url=` and, with the cursor at the end, tap **Shortcut Input** in the variable bar above the keyboard, so the field reads `…share-target?url=[Shortcut Input]`. Sharing plain text rather than a link? Use `?text=` in place of `?url=`.
4. Tap the shortcut's name at the top, choose **Rename**, and call it **Post to Outpost**.
5. Test it: open any page in Safari, tap **Share**, and pick **Post to Outpost**. The composer opens on Reply with that link as the target.
6. Move it up the list: scroll to the bottom of the share sheet, tap **Edit Actions…**, tap the green **+** next to **Post to Outpost** to add it to Favorites, then drag it to the top with the **≡** handle and tap **Done**. It now sits near the top every time you share.

"Post to Outpost" now appears in your share sheet. Choosing it opens the composer prefilled, using the sign-in you already have in the app.

**Photos, too.** The share sheet only offers a Shortcut that accepts the kind of thing you're sharing, so pictures get a second one. Make it exactly like the first, but keep **Images** as the accepted type and set its **Open URLs** action to `https://your-site.example/post/?mode=photo` with nothing after it (no Shortcut Input). Name it **Photo to Outpost**. Sharing a photo from your library then opens the composer on the Photo tab; pick the picture there and add alt text.

The composer's **About** tab has the same directions, with your site's address already filled in, under **Post from anywhere: share sheet and bookmarklets**.

## Add the bookmarklets to your browser

Outpost generates one bookmarklet per response type — Reply, Like, Repost, Bookmark — each pre-built with your site's URL. They're in two places: wp-admin → **Outpost** (the first Outpost menu), and the composer's **About** tab under **Post from anywhere: share sheet and bookmarklets**, which lists the same four with a copy button.

Install them the way your device handles bookmarks:

- **Desktop browsers:** drag the bookmarklet link to the bookmarks bar.
- **iPhone Safari:** long-press the link and choose **Add Bookmark**.
- **Android Chrome:** long-press the link, choose **Copy link**, then save it as a new bookmark.
- **Anywhere else:** use the **Copy source** button in **About › Help and documentation › Post from anywhere** and paste the `javascript:` link wherever your device manages bookmarks.

On any web page, open a bookmarklet to launch the composer with that page's URL, title, and your selected text pre-filled.

## Post a photo

1. In the composer, switch to Photo mode.
2. Upload from your camera roll.
3. Enter alt text — it's required; the post won't submit without a description of the image.
4. Add any caption text and post.

The first photo on a post also becomes its featured image, unless the post already has one. Site owners can turn that off with the `outpost_set_featured_image` filter.

![Photo mode with an uploaded image and the required alt text field](../../assets/screenshots/frontend-composer-photo-mode.png)

## Log something you're listening to, watching, or reading

Works best with the Post Kinds for IndieWeb in Block Themes companion plugin: the "Look it up" search requires it, and without it these entries publish as generic notes instead of proper post kinds.

1. Switch to the Listen, Watch, Read, Checkin, or Play mode.
2. Use the "Look it up" search to find the album, film, book, venue, or game — it fills the title, creator, and cover art from Post Kinds' lookup services (MusicBrainz, TMDB, Open Library, Foursquare/Nominatim, BoardGameGeek/RAWG). Watch mode has a Movie/TV toggle.
3. Attach a photo if you like — every Doing kind except Video accepts one, and the first photo becomes the post's featured image.
4. Add your note or rating and post.

To log a board game session, link your own copy, or add a game to your Games Collector catalog, see [Log and collect games](/outpost/games/).

If lookup says a source is "not configured," add the relevant API key in Post Kinds under Reactions → API Connections — music, book, game, and venue search only work once their keys are set there.

## Post a recipe

1. Switch to Recipe mode.
2. Enter the title, the ingredients, and the steps.
3. Attach a photo if you have one — it becomes the post's featured image.
4. Post. The recipe publishes as an h-recipe, and with the Post Kinds companion active it's classified as the recipe kind.

## Write an article

1. On the **Post** tab, choose **Article**.
2. Enter a title and the body text.
3. Tap **Post article**.

The article publishes through Micropub like every other post, with a title and the Standard post format. For long pieces with images, headings, and layout, write in the block editor instead; anything you post from Outpost opens there for editing later.

## Get your draft back after a reload

You don't need to do anything. Each tab saves its unsent text to your device about half a second after you stop typing, and "Draft saved" appears under the form. When you reload, reopen the app, or sign in again as the same site, the text comes back with "Draft restored from this device. Nothing posts until you post it."

What's kept: titles and body text, reply targets, the Doing, Life, and Recipe fields, and each photo's alt text and caption. Photos themselves aren't kept: add them again, and their descriptions fill back in, in order.

Going to Home and back keeps everything too: Home marks a tab that holds a draft with "Unsent draft".

A draft clears when you post it, when the post goes into the offline queue, or when you sign out (**About › Connection › Sign out of this device**). If your browser blocks storage or it's full, the composer says "This device can't keep drafts right now. Copy anything you want to keep." and keeps working without drafts.

## Choose which screen Outpost opens to

1. Tap **Preferences** (the gear at the top right), or open **About › Preferences**.
2. Under **Default start screen**, pick Home, Post, Reply, Photo, Doing, Life, Recipe, or About.

The choice saves to your site and applies the next time you launch Outpost, on any device. It doesn't move you off the screen you're on. Sharing to Outpost still opens the tab that content belongs in. From any tab, **← Home** at the bottom of the screen goes back to Home.

## Change which variant the composer opens to

1. Go to wp-admin → Outpost (first menu) and scroll to the Settings section.
2. Set **Default Post variant** (Article, Note, Status, Aside, or Quote) and save. See [Settings](/outpost/settings/#composer-defaults).

![Composer defaults form with Default Post variant, Bridgy auto-suggest, and Auto Post-Format inference fields](../../assets/screenshots/admin-settings-composer-defaults.png)

## Confirm a post syndicated

- In wp-admin → **Posts**, Outpost adds a syndication status column to the post list. It's the quickest check.
- In the post's HTML, Outpost adds a `u-syndication` link for each copy inside `<div class="outpost-syndication-links" hidden>`. Readers don't see it; Bridgy and other IndieWeb tools read it. To show the links, style `.outpost-syndication-links` in your theme. To stop Outpost adding them, return `false` from the `outpost_render_syndication_links` filter.

![Posts list showing the Outpost syndication status column](../../assets/screenshots/admin-syndication-column.png)

## Post while offline

Just post — if the network is down, the draft queues on your device and Outpost submits it automatically when the connection returns. The queue shows pending entries with retry and dismiss controls. Signing out doesn't clear the queue: once you sign back in to the same site, Retry all now in the queue sends the waiting posts. A post queued for a different site, or one an older version queued with no site recorded, stays in the queue with an error you can dismiss.

![Composer showing the offline connection banner and a 1 queued badge above the Post tab](../../assets/screenshots/frontend-offline-queue.png)

## Connect a life-tracking service

1. Go to wp-admin → Outpost (first menu) → OAuth Connections.
2. Click Connect next to the provider (Oura, WHOOP, Polar, Notion, Ride With GPS, Ravelry — as available) and approve access on the provider's site.
3. Back in WordPress, the provider shows as connected.
4. In the block editor, open the **Outpost** sidebar and choose **Add from connected platforms** to pull a recent workout, sleep session, or recovery into the post. Oura, WHOOP, and Polar Flow feed this picker; Ravelry and Ride With GPS connect but aren't used by any feature yet. The phone composer doesn't have the picker.

If the picker stops listing items from a service, disconnect and reconnect it: tokens aren't refreshed automatically in 1.0.24.

## Troubleshoot a post that didn't appear

See [Troubleshooting](/outpost/troubleshooting/) — start with "The composer said it posted, but there's no post."
