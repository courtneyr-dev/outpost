# Changelog

All notable changes to Outpost are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Outpost adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- All five abilities declare `open_world`, the annotation WordPress 7.3 adds, as false. None of them contacts another site: `outpost/manual-share` prepares a share for your device to send, and `outpost/capture-syndication` saves a link you give it.

### Fixed

- The four bookmarklet cards on the Outpost admin screen can be translated. Their names (Reply, Like, Repost, Bookmark) and descriptions stayed in English in every language.
- A cover block with a YouTube or Vimeo background keeps its video in the copy sent to Kit and Beehiiv. On WordPress 7.2 the video's address was missing.
- The Outpost sidebar and the pending syndication reminder appear in the block editor on WordPress 6.5. Their script needs `react-jsx-runtime`, which WordPress added in 6.6, so WordPress 6.5 left the script out.
- The Reply, Like and Repost bookmarklets open the composer with their own type selected, and the page's title and selected text arrive with its address. All of them opened as Bookmark with only the address.
- "Copy source" on the Outpost admin screen goes back to its label after two quick clicks. It stayed on "Copied!" until the page was reloaded.
- The Reply form clears its title after a post is saved offline. The old title stayed in the form and went out with the next post.
- Outpost treats malformed fields in Oura, WHOOP and Polar records as missing. A list in the distance field used to add a meter to a workout. Outpost also rejects sign-in responses that lack a text access token and ignores invalid refresh tokens and expiry values.

## [1.1.0] - 2026-12-10

### Added

- Documentation: a [Log and collect games](https://courtneyr-dev.github.io/outpost/games/) page on the docs site covers playing, collecting and sharing games with Post Kinds and Games Collector. Docs only; no code change.
- A Daymark settings tab, shown only while Daymark is active, picks the app for each entry point and one sender for each network both apps reach. The admin bar launcher, the installed app and the share target each take Outpost, Daymark or both; Daymark for the share target drops `share_target` from Outpost's manifest, and Daymark for both the install and the share target stops linking the manifest, whose URL still answers. A network where a helper Daymark manages (ATmosphere for Bluesky, Share on Mastodon) meets an enabled Bridgy Publish chip takes Outpost, the helper or hold. On every post published from Outpost, Outpost strips a Bridgy target for a network given to the helper or held, its own chip or one Syndication Links advertises (`micropub-mastodon-bridgy`), before the Micropub plugin checks it, and holds the helper for a network given to Outpost or held, ticked chip or not, through the helper's own control: ATmosphere's `atmosphere_disabled` meta or the `share_on_mastodon_enabled` filter. A post written in Daymark keeps the helpers picked for it there. Every choice starts unset, which keeps today's behavior, and nothing changes without Daymark. New filters: `outpost_pwa_manifest`, `outpost_pwa_installable` and `outpost_bridgy_publish_silo_offered`.
- A "Syndication links" section on the settings screen picks who prints a post's copy links when Daymark is active too (`outpost_receipt_renderer`). "Separate" (the default) keeps both lists as before. "Outpost" takes Daymark's "Also on" line off that post and prints each copy once in Outpost's list, with `data-outpost-sources` naming where it was recorded (`outpost`, `daymark`, or `daymark:<plugin>`). A list that holds Daymark's links drops `hidden` and reads "Also on:" with the links joined by " · ", so readers still see them. "Daymark" hands Outpost's links to Daymark through `daymark_plugin_copies` and leaves out only the ones Daymark's line prints. Either plugin falls back to printing its own wherever the other one doesn't print, such as archives, posts that aren't Marks, sites running the Syndication Links plugin, or sites that turn Outpost's list off. Switching writes no post meta. Without Daymark, every value prints Outpost's list unchanged. Uninstall deletes the option.

## [1.0.30] - Unreleased

### Fixed

- Leaving "More options" open no longer opens it in all six composer modes on the next visit. Every mode is mounted at once, and each kept its own copy of the saved preference, so five hidden drawers stayed open and locked page scrolling: Home couldn't scroll on a phone. The drawer now opens only in the mode on screen, and opening or closing it in one mode applies to all of them.
- Text typed in the last 600 ms before a reload, a closed tab, or switching away from the app is now kept in the draft. Drafts save 600 ms after typing stops, and a page that was leaving dropped the pending save. The composer now writes it as soon as the page hides.

## [1.0.29] - Unreleased

### Added

- Two non-public write abilities for the WordPress Abilities API, `outpost/manual-share` and `outpost/capture-syndication`. Each has its own switch (`outpost_ability_manual_share`, `outpost_ability_capture_syndication`), off by default, under the settings screen's "Agent abilities" section; a switch reads as on only for `true`, `1` and `"1"`. The permission check runs the switch first, then the same credential gate as the matching write routes (a cookie session needs a REST nonce, a token needs the `create` or `update` scope), then `edit_post` on an existing post; no route permission filter applies. Both default to `dry_run`, which writes nothing and stays on for `"true"`, `"1"` and `1`; only `false`, `0`, `"0"` or `"false"` writes. Manual share reports `written` only when the share log gained an entry. Capture keeps the REST route's order (URL check, share-log entry, platform-mismatch warning, dry run, write) and trims its input as the route does. Uninstall deletes both options.

### Security

- WordPress.org review T11 items deferred from 1.0.28 (#342):
  - Preview, geocode, media lookup, composer-config, syndicate-targets and appearance routes need a `create` or `update` token; a token with only `read`, `profile` or `draft` is refused (F-56). Outpost's PWA asks for `create profile update media`, so it's unaffected. The read abilities keep their own scopes.
  - The composer's Content Security Policy reads filtered directives case-insensitively, keeps the first copy, always sets `default-src`, `frame-ancestors`, `object-src` and `base-uri`, strips loosening tokens from `script-src`, and removes `script-src-elem` and `script-src-attr` (F-58).
  - Link-preview fetches through `Og_Inbound::fetch()` read at most 5 MB and accept only HTML (F-59). Listen mode sends a cover only when it's an HTTP(S) URL (F-55).
  - The Perfmatters defang list accepts only `perfmatters_*` hooks (F-60). Admin notices match Outpost's five page slugs only (F-64).
  - Uninstall deletes every `outpost_settings_{tab_id}` option (F-61), and settings and appearance saves sanitize keys where they read them (F-62).
  - A photo-inbox record from a pre-1.0.28 service worker gets an id, so two records received in the same millisecond no longer look identical.

## [1.0.28] - Unreleased

### Security

- WordPress.org review T11 remediation, kept at 1.0.28:
  - After a 401, the composer no longer repeats a Micropub query with the access token in the URL (the 1.0.12 fallback). It shows its sign-in-again message instead, and no request URL carries the token (F-45). On a host that strips the Authorization header, media-endpoint and syndication-target discovery now fail until the host passes the header through, as the documentation's sign-in fixes describe.
  - Signing out clears shared content waiting for Use or Discard, in the tab, in any other open tab (through a share epoch in localStorage; a review left open there closes as expired) and in the service worker's share inbox, before it reports success, and reads each slot back; if a share can't be removed, sign-out says so and keeps the person signed in. Signing in clears anything left from an earlier session, so a share that arrived while signed out is discarded at the next sign-in (F-46).
  - The eight `outpost_*_permission` filters can only refuse. They run after the credential and capability checks pass and start from `true`, and a request with no credential and no logged-in user is refused before any filter runs, so a filter can no longer admit an anonymous request (F-47).
  - Syndication sends only a published post without a password, at scheduling and again at every attempt, retries included. A post made private, drafted, trashed or password-protected before it goes out stops with the non-retrying reason `post_not_public`, and Kit, Beehiiv, Buttondown and Write.as each refuse it on their own too. Only `post` is syndicated unless the new `outpost_posse_post_types` filter adds a type, so pages no longer are (F-48).
  - `_outpost_posse_failures` and `_outpost_posse_in_flight` appear in REST responses only with `context=edit`, and both meta keys sanitize on save (F-49).
  - The fetch-recent endpoint passes card payloads through only after checking them: at most five registered `post-kinds-indieweb/` blocks with their declared scalar attributes, existing terms of registered taxonomies, and a date at noon (F-43).
  - Fetch-recent responses carry dates, not clock times: `fetched_at` is the day, no Oura, Polar or WHOOP item puts a start or creation time in post meta, and an item without an id gets a keyed `wp_hash()` id instead of an `md5()` of its start time (F-44).
  - Requests that carry a stored provider token or a syndication API key, Telegraph's included, follow no redirect and read at most 5 MiB (F-54).
  - Telegraph's `syndicate()` repeats the publish hook's checks (Telegraph on, a published post of an allowed type, no password, no skip flag) and sends nothing otherwise.
  - A settings save always needs `manage_options`; the capability a tab sets through `outpost_settings_tabs` can only add to it. The Appearance save checks its nonce and capability at the top of its own handler.
  - The fetch-recent route no longer returns a provider's `post_meta`, and the editor picker no longer applies it.
- Posts sent to Telegraph, Kit, Beehiiv, Buttondown and Write.as, and the manual-share caption, use the title the site prints: Post Kinds' safe title (`pkiw_get_safe_title()`, Post Kinds 1.9.0+). A check-in with a hidden location no longer sends its stored "Checked in at <venue>" title off the site (#242).

### Added

- A Comic variant under Doing that sends a Post Kinds comic card: `read-of` with `pkiw-kind: comics`, creators, series, volume, issue number, publisher, started and finished dates, read status and rating. It shows only when the site's Post Kinds builds the comic card (`postKinds.comics` in the composer config, from `\PKIW\Comic_Strip`). A cover from the shared link goes out as `mp-cover-image`, never as `photo` (#243).
- With Post Kinds active, the editor's Oura picker inserts a Post Kinds sleep card with the night's duration, files the post under the sleep kind and dates it at noon of the night. No bedtime, wake time or clock time reaches the card, the content or the meta (#260).
- With Post Kinds active, the editor's Polar picker inserts a Post Kinds exercise card with the activity, distance and duration and files the post under the exercise kind. The card keeps distance and duration private until its author opts in; the start time and calories stay out of the card, the content and the meta (#259).

### Changed

- The manual-share status badge escapes each part as it prints it, with no `phpcs:ignore` (F-50).
- Nominatim requests identify as `Outpost/<version> WordPress plugin (+https://wordpress.org/plugins/outpost-mobile-publishing/)` instead of naming the site (F-51).
- The POT includes the block-editor sidebar's strings from `build/index.js` (F-52).
- `.distignore` leaves out source maps, `README.md`, `playwright.config.ts` and `webpack.config.js`, so the site deploy matches the WordPress.org package (F-53).
- readme: External services says what Telegraph receives (the author name and URL, and the site's name and address at account creation) and that connecting Polar sends the WordPress user ID as its member ID. The offline FAQ, which repeated the description, is gone.

### Fixed

- The composer shell opts out of page optimizers on its own routes: Perfmatters, WP Rocket, Autoptimize and LiteSpeed Cache no longer rewrite its stylesheets or scripts into inline loaders its CSP blocks. The CSP is unchanged, and every other page keeps its optimizers (#320).
- A stored share whose tab isn't a composer mode no longer opens a blank composer; the saved start screen opens instead (#323).
- The Appearance settings preview draws the composer's two-row tab group with the composer's own rules, in both day and night previews (#324).

## [1.0.27] - Unreleased

### Security

- WordPress.org review T10 remediation (Phase 3 Waves 1 to 3), kept at 1.0.27:
  - Share intake holds shared content for an explicit Use or Discard; photo shares are size- and type-limited before they're stored.
  - Cookie-authenticated REST requests fail closed without a valid nonce; preview binds a client-supplied `source_id` to the URL.
  - Fetch-recent accepts only first-party wp-admin sessions; connected Notion content reaches only the Outpost PWA client.
  - Offline queued posts are bound to the exact account that queued them; sign-out clears the sign-in before removing queued posts.
  - The preview fetcher refuses IANA special-purpose ranges, 6to4, Teredo, and IPv6 multicast, and caps responses at 5 MiB in the transport.
  - The Test fetch-recent provider and the WireMock rewriter are no longer shipped; logging is debug-only and carries no secrets.
  - Stored API keys are never rendered into settings forms and are kept unless explicitly replaced or removed.
  - Shared URLs are validated as URLs; query values are read as narrow scalars; the Appearance notice no longer reflects URL text.
- The iOS Shortcut authenticates with a core WordPress Application Password that Outpost creates with a fixed `app_id` (`Outpost_IOS_Shortcut_App_Password`). Core's `wp_authenticate_application_password_errors` hook limits that password to the resolved `/outpost/v1/shortcut` route; Outpost no longer hooks `determine_current_user` or `rest_authentication_errors` for it. `Outpost_IOS_Shortcut_Token` and `Outpost_IOS_Shortcut_Token_Authenticator` are removed, and legacy plaintext tokens are purged once on `init`, the first request after upgrade. Deactivating Outpost deletes its Shortcut application passwords, and on multisite the password needs Outpost network-activated. The settings page shows a new password once and stores nothing; uninstall deletes only Outpost's application passwords.
- Removed the composer-config `rest_authentication_errors` override (`allow_anonymous_for_self()`, priority 999). Another plugin's REST gate now stands on that route like any other.

### Removed

- The retired cookie-only `/post/shortcut` rewrite route and `Outpost_Shortcut_Controller`, which no client could pass and which read `php://input` with `json_decode()`.

### Changed

- The encryption-key notice renders only where `outpost_is_notice_screen()` allows (Plugins screens and Outpost pages), keeps its dismissal across versions (one key per reason), links to the public settings docs instead of an unregistered admin page, and uses its own `outpost_dismiss_key_notice` query key instead of core's `action`.
- `outpost.php` declares `Requires Plugins: indieauth, micropub`, so core enforces the dependencies.
- The preview fetcher's `curl_setopt( CURLOPT_RESOLVE )` DNS pin carries an inline `phpcs:ignore` with its reason, and `phpcs.xml.dist` no longer excludes the sniff for that file, so `composer lint` matches Plugin Check.
- readme: External services covers the media-lookup services and cover-image hosts; the Threads terms link points at the Threads Terms of Use; Source Code documents `src/` and `npm run build:wp`; Preact's MIT license ships in `THIRD-PARTY-LICENSES.txt`.
- The seven composer modes use two rows of native buttons instead of a scrolling tab strip (#316).
- More options opens and closes even when a page optimizer blocks Outpost's stylesheet (#317).
- Publish errors appear next to Publish, and Outpost accepts photos up to 50 MB before resizing them (#318).
- Posts keep only the default category Outpost sets instead of also keeping WordPress's fallback category (#319).
- The service worker's share intake accepts photos up to the same 50 MB per-file cap as the composer; the 50 MB total and the bounded body read are unchanged.

### Added

- Added three public, read-only WordPress abilities: `outpost/get-syndicate-targets`, `outpost/get-share-status`, and `outpost/get-composer-config`. They reuse the REST payload builders without applying REST permission filters, bearer-token scopes, or the composer-config route's rate-limit transient (#321).

### Fixed

- Keyboard focus rings follow night and system modes.
- Opening More options no longer locks page scroll when the stylesheet is blocked.

## [1.0.26] - 2026-11-10

### Security

- Removed `wp_set_current_user()` from the bearer-auth trait. `authenticate_bearer_token()` and `resolve_token_user()` are gone: permission callbacks check the user WordPress resolved plus the token scope, and never switch users or write `$_SERVER['HTTP_AUTHORIZATION']`. A token in a JSON body authenticates nothing, matching the Micropub spec (#306).
- Preview, composer-config and appearance requests from the PWA send a form-encoded `access_token` with `credentials: 'omit'`, the shape geocode, media lookup and moods already use (#306).

### Fixed

- Geocode decodes the Nominatim body in `parse_results()`, which fails closed on invalid JSON, non-lists, depth over 16 and bodies over 1 MB, and keeps only places with numeric, in-range coordinates (#306).
- The JSON-LD reader on the preview path and the Shortcut payload reader check `json_last_error()` (#306).
- The share target reads its `url` field through `wp_kses()` before any `preg_match()`, and the manifest echo adds `JSON_HEX_TAG|AMP|APOS|QUOT` (#306).
- `WporgReviewGuardsTest` fails the build on a `wp_set_current_user()` call, any `JSON_UNESCAPED_*` flag, an echoed `wp_json_encode()` without the hex flags, or a superglobal passed whole to a helper (#306).

## [1.0.25] - 2026-11-08

### Added

- **Home launcher.** Outpost opens to a Home screen with six cards (Post, Reply, Photo, Doing, Life, Recipe), a compact connection line, and an About row. Each card opens its existing composer tab. A card says "Unsent draft" when that tab holds saved text. Under the cards, "Everything each tab can post" lists every variant from the composer's own tables. Decision: `docs/decisions/session-pwa-ui-home.md`.
- **← Home** link at the foot of every tab, About included. It sits in the page flow, so it never covers Publish or a focused field. Going Home keeps everything typed or attached in every tab.
- **Default start screen** in About › Preferences and the Preferences sheet: Home (the default), Post, Reply, Photo, Doing, Life, Recipe, or About. Stored per person in the `outpost_start_screen` user meta through `/wp-json/outpost/v1/appearance/tokens` (`start_screen`), so it follows the person to every device. A share-sheet, bookmarklet, or iOS Shortcut launch still opens the tab its content belongs in, and changing the preference never moves someone off the screen they're on.
- About is organized as Connection, Preferences, Help and documentation, and Project. Preferences holds the start screen, Light / Dark / System, Outpost Default / Use Site Theme, and **Reset preferences**. Help adds a "Sharing and shortcuts" link; Project adds version and credits.

### Changed

- **Sign out** moved from the Post form, where it sat beside the publish button, to About › Connection as "Sign out of this device", with a note on what it removes.
- The header's settings button and its sheet are named **Preferences**, matching About › Preferences.
- `/appearance/tokens` validates every preference in a request before writing any, so one bad value no longer stores the valid ones beside it.
- **Compact type pickers.** Doing's 15 types and Reply's 11 wrap as content-sized tiles, so every type stays visible in about half the height (Doing at 390 px: 576 → 268 px). Post's five styles are one row of icon-and-label tiles from 360 px.
- **Publish at the end of every form.** Each composing tab ends with a full-width publish button with the variant's own label ("Post article") and a line above it naming the required fields that are still empty ("Still needed: Title and Body."). A disabled button no longer has a dashed outline.
- The header stays on one row from 375 px (119 → 70 px tall at 390 px). The selected Light / Dark / System option is a tint with an ink ring instead of the orange fill, so Publish is the one orange control on screen. Two new tokens carry it, `--outpost-segment-bg-selected` and `--outpost-segment-fg-selected`; Use Site Theme derives them with a 4.5:1 check.

### Fixed

- Uninstall now removes the `outpost_appearance_source` user meta and the `outpost_appearance_schema` option that 1.0.24 added, along with the new `outpost_start_screen`.
- Two preference changes made before the composer re-rendered (for example, start screen and then appearance) kept only the second.

## [1.0.24] - 2026-11-08

### Added

- **Outpost Default design and a per-person style source.** The composer ships the approved paper, violet, and orange design (light) and a violet dark scheme. Each person picks **Outpost Default** or **Use Site Theme** in the composer's new Settings sheet or on wp-admin → Outpost → Appearance, independent of **Light / Dark / System**. Decision: `docs/decisions/session-pwa-ui-appearance.md`, which amends the Hard Contract.
- Header with the outline signpost (canonical icon geometry), wordmark, connected site, a Light / Dark / System shortcut, and a settings button.
- About now starts with the site, connection state, Micropub and IndieAuth status, and version from runtime data, then help links, redacted diagnostics, and the existing guides behind disclosures.
- A choice made offline applies on the device and is sent on the next successful contact; the sheet says when a choice is saved only on the device.
- **Drafts survive a reload and a fresh sign-in.** Each mode saves its unsent text to the device 600 ms after typing stops: title and body, reply target and content, the Doing, Life, and Recipe fields, and each photo's alt text and caption (photos themselves are added again; their descriptions fill back in, in order). Drafts reopen only for the same signed-in `me`, never post on their own, clear after a publish or when the post is queued offline, and clear on sign-out. "Draft saved" appears only after the device accepts the write; when storage is blocked or full, the composer says it can't keep drafts and keeps working. The expired-sign-in notice now says unsent text stays.

### Changed

- People who used Outpost before 1.0.24 keep Use Site Theme until they choose otherwise; new installs and people added later start on Outpost Default + System.
- Use Site Theme now reaches the installed PWA: the shell prints the person's resolved tokens for cookie sessions, a boot script applies the device's cached appearance before first paint, and `/wp-json/outpost/v1/appearance/tokens` accepts the PWA's bearer token and answers `no-store`.
- The resolver derives the component tokens the composer reads and checks every final pair (text, muted text, button label, link, borders, focus, logo) against WCAG 2.2 AA. It reads semantic Global Styles colors first, no longer treats a `primary` slug as body text, keeps dark surfaces for themes without a dark variation, and invalidates its cache on Site Editor palette edits.
- Field Notes treatments keep their public `--plain` opt-outs but draw the flat approved design: display-italic tabs, boxed fields, native radios, and a flat primary button. Variant pickers are wrapping 44px tiles; the tab strip shows an overflow cue and keeps the selected tab in view; the body field no longer forces 18rem.
- Composer-config errors distinguish an expired sign-in (401) from a permission limit (403) and an unreachable site.

### Fixed

- Text fell back to the browser serif: `structure.css` read `--outpost-font-body`, `--outpost-font-heading`, and `--outpost-font-mono`, which no token file defined.
- Saving the mode a person already had returned 400 "Invalid mode_preference".
- Closing a drawer could leave focus inside it; a closed drawer is now inert.
- Disabled buttons used opacity, which lowered contrast against unknown surfaces; they use tokens now.

## [1.0.23] - 2026-09-24

### Changed

- The encryption-key notice's dismissal handler checks `manage_options` before it reads the `action` query argument; the read was already sanitized and compared to a constant, so this is a review-legibility change with no behavior change.

### Fixed (Accessibility — WCAG 2.2 AA source review)

- Night mode never overrode `--outpost-error-fg`/`-bg`/`-border`, so the over-limit character counter and the offline-queue "Last try:" error rendered at roughly 1:1 contrast on the dark surface. Added night and system-dark token overrides (`#f2c4b8` fg / `#4a221b` bg / `#e07a66` border) in both `pwa/src/styles/tokens.css` and `styles/outpost-tokens.css`.
- The day/system-light focus ring (`--outpost-focus-ring-color: #fb8500`) cleared only 2.38:1 against the day background. Changed to `#241c4a` in the day/system-light token block (both token files); night keeps the orange ring, which already clears 3:1 on the dark surface. `.outpost-input:focus` in `structure.css` now adds a `box-shadow` halo (`var(--outpost-surface-bg)`, not a hardcoded white — the B6 lint bans hex fallbacks in `structure.css`) so the ring reads clearly regardless of adjacent surfaces.
- Day chip-pressed styling put white text on the orange press color (2.48:1). `--outpost-chip-fg-pressed` in the day/system-light block is now `#241c4a`, which also fixes the same contrast on the geocode/media-lookup result buttons that inherit it via `--outpost-chip-active-fg`.
- Night `--outpost-input-border` (`#3a322c`) gave roughly 1.3:1 field-boundary contrast; changed to `#8b7d6e` in night and system-dark blocks.
- Night tab text on the washi-tape strip read at 3.62:1 against `--outpost-tape`; lowered the tape alpha from 0.75 to 0.35 in night and system-dark blocks (the hex-recolor alternative would have violated the B6 no-hex-in-`structure.css` lint).
- Retargeted the Field Notes radio-art selectors in `structure.css` from the `<label class="outpost-radio">` wrapper to its child `input[type="radio"]` — the previous selectors sized the whole label as a 1.25rem box and could never match `:checked` (that pseudo-class doesn't apply to a `<label>`), so the day/night/system radio artwork never rendered as checked and squeezed the option's text.
- `ConnectionBanner` and the per-mode `.outpost-error`/`.outpost-status` live regions (note/reply/photo/listen/life/recipe) now stay permanently mounted and only their text content changes; a `--empty` modifier class collapses the box to zero visual space. Toggling `hidden`/`display: none` to reveal a live region is unreliable for assistive tech (notably iOS VoiceOver), which can miss the region going from removed-from-tree to present-with-text in one step.
- `structure.css`'s day radio-art bug (above) was paired with the same live-region pattern already flagged in 1.0.22's connection-banner fix; both are now consistent.
- Added a shared `ExternalLink` component (`pwa/src/components/external-link.tsx`) that appends a visually-hidden "(opens in new tab)" hint, and switched every `target="_blank"` link to it. The "posted to" / silo-syndication links that previously showed the raw URL as their only accessible text now show descriptive text ("View published post", "View source page", "View syndicated post").
- `bookmarklet-list.tsx`: removed an `aria-label` on the bookmarklet link that silently replaced its visible text with different wording (WCAG 2.5.3 Label in Name); added `aria-describedby` pointing at a paragraph with the drag/copy instructions instead. Also dropped a `role="list"` on a `<div>` of `<article>` cards that had no corresponding `role="listitem"` children.
- `Drawer` accepts a new `idPrefix` prop. Every composer mode's "More options" drawer shared the literal title "More options", and since all mode panels render eagerly (toggled via `hidden`, not unmounted), every mode produced the exact same `id="outpost-drawer-title-more-options"` — a duplicate-id bug that left `aria-labelledby` pointing at whichever drawer instance matched first in the DOM. Each mode now passes a distinct prefix (`outpost-note`, `outpost-reply`, etc.).
- `media-picker.tsx` and `photo-mode.tsx`: a freshly-picked photo's thumbnail `alt` used to read "Photo N (alt text not yet entered)" to a screen reader before the user had written real alt text. It now uses the entry's actual `alt` value and sets `aria-hidden` while that's empty — the adjacent required alt-text field already conveys the state.
- `includes/class-pwa-shell.php` served a static `<title>Outpost</title>` with no page heading anywhere in the composer. Added a visually-hidden `<h1>Outpost composer</h1>` above the tab list in `composer-tabs.tsx`, and `document.title` now updates to `${mode.label} – Outpost` when the active tab changes.
- `composer-tabs.tsx`: removed `tabIndex={0}` from tabpanels, which already contain focusable content and don't need to be a tab stop themselves; changed the composer-config error `<aside>`'s `role="alert"` to `role="status"` (its content isn't urgent enough to interrupt, and it renders unconditionally rather than only on a state transition).

## [1.0.22] - 2026-09-23

### Security

- The offline queue no longer stores the access token. Through 1.0.21 each queued post carried a plaintext copy of the IndieAuth token in the `outpost-queue` IndexedDB store for as long as it waited, beside the AES-GCM-encrypted copy in the token store. `enqueue()` no longer writes one, and replay reads the token from the encrypted store (`read_token()`) for each entry as it sends. A row queued by 1.0.21 or earlier loses its `accessToken` field the next time replay claims or saves it. Replay refuses, before any request and without automatic retries, an entry whose `me` origin differs from the signed-in site's, so one account's token never reaches another account's site, and an entry with no `me` at all ("queued by an older version with no site recorded; re-create this post"). With no token stored, an entry waits with "sign in again". Signing out removes only the token: the queue stays, and posts waiting when a token expired send on the first replay after signing back in to the same site.
- The eight REST controllers that authenticate with `Outpost_Bearer_Auth` (preview, media lookup, geocode, syndicate targets, composer config, manual-share status, syndication capture, manual share) check the IndieAuth token's scope. Read routes accept `create`, `update` or `read`. Routes that write need `create` or `update`: `POST /manual-share/capture`, `/manual-share/dismiss-reminder`, `/manual-share/snooze-all`, `/manual-share/intent/log`, and `/manual-share/intent`, which writes an audit-log entry.
  - A request is a bearer request when it carries a token in the Authorization header (matched anywhere in the header, as IndieAuth matches it), a token in the `access_token` body parameter, or a non-empty IndieAuth token response (`indieauth_get_response()`), which covers every token IndieAuth verified. Which code resolved the current user no longer matters.
  - A bearer request with no scope list (IndieAuth inactive, or another `determine_current_user` authority resolved the token) is refused.
  - A cookie session with a valid REST nonce skips the scope check: core's `$wp_rest_auth_cookie` flag set, a logged-in user, and a `wp_rest` nonce that verifies. Core never sets that flag for a user IndieAuth resolved from a token, so an IndieAuth-verified token always meets the check.
  - A user who passes `edit_posts` but whose token scope doesn't cover the route gets 403; every other refusal stays 401. IndieAuth's `map_meta_cap` grants `edit_posts` only to tokens carrying `create` or `draft`, so a real token with neither fails the capability check first and gets 401. In practice the 403 is a `draft`-only token.
  - `Outpost_Request_Headers::authorization()` falls back to `getallheaders()`, matching the header name case-insensitively, when `$_SERVER` has no Authorization value. The iOS Shortcut token authenticator reads the header through the same method, so on a host that exposes Authorization only through `getallheaders()` it now sees the Shortcut's token too; its pattern and route scoping are unchanged.
- `/oauth/{provider}/start`, `/disconnect` and `/verify` refuse every bearer request. They required `manage_options`, which IndieAuth's `map_meta_cap` never restricts, so an administrator's token of any scope could start, disconnect or verify a service connection. A cookie session with a valid REST nonce is unaffected.
- `POST /post/shortcut`, the cookie-session iOS Shortcut route, requires `edit_posts` and a valid `outpost_shortcut` nonce in the form-encoded `_wpnonce` field. No client is issued that nonce, so the route is closed; a logged-in user it refuses gets 403, anyone else 401. `/wp-json/outpost/v1/shortcut`, authenticated by the Shortcut's own token, is the supported path and is unchanged.
- Telegraph never syndicates a password-protected post. `maybe_syndicate_on_publish()` returns before any other check when `post_password` is set. Before, with Telegraph enabled, publishing a protected post sent its content to a public telegra.ph page.
- Preview fetches connect to the address the SSRF guard vetted. The guard resolved each hop's host and curl resolved it again at connect time, so a DNS answer that changed in between (DNS rebinding) could serve the fetch from an address the guard never saw. Each hop now pins curl to the vetted IP with `CURLOPT_RESOLVE`, through a one-shot `http_api_curl` action removed after the request; the entry uses the lower-cased host, as Requests sends it. The pin has no effect when the curl extension is unavailable (Requests falls back to `fsockopen`) or when `WP_PROXY_HOST` routes the request through a proxy; the guard's per-hop check still runs there.

### Fixed

- The connection banner (`/post/`) showed "You're offline" and "Data Saver is on" on an online desktop load. Visibility ran through a `prop-for-that` sample of `navigator.onLine`/the Network Information API into `--live-online`/`--live-net-save-data` custom properties, read by `@container style()` queries in `structure.css` — but those container-style queries never matched in the browsers tested, so both messages painted regardless of state. `ConnectionBanner` now listens to `online`/`offline` window events and the connection's `change` event directly and toggles the native `hidden` attribute on each message; CSS keeps only the `[hidden]` display rule and the token-based paint. `index.tsx` no longer registers the unused `--live-*` properties.

### Changed

- Bearer clients of the eight routes above need a token with `create` or `update` to write. A `draft`-only token is refused on all eight, as is a bearer token IndieAuth didn't issue. Outpost's composer requests `create profile update media` and is unaffected.
- The cookie-session `POST /post/shortcut` route is closed; use `/wp-json/outpost/v1/shortcut`.
- Posts queued offline by 1.0.21 or earlier drop their stored token and send with the current sign-in. Entries queued for another site, or with no site (queued by 1.0.15 or earlier), are refused and stay in the queue until dismissed.
- New `Outpost_Url_Guard::resolve_safe_ip( string $host ): ?string` returns the address the guard vetted (a literal IP, or the first resolved address once every resolved address passes), or null when the host is blocked or doesn't resolve. `host_is_blocked()` is now a wrapper around it.

## [1.0.21] - 2026-09-21

### Security

- `GET`/`POST /wp-json/outpost/v1/composer-config` could be read as a logged-in cookie user with no REST nonce, cross-origin, whenever an earlier `rest_authentication_errors` callback had already set an error — the iOS Shortcut authenticator's out-of-scope 401 (priority 10), a hardening plugin's blanket gate, or any bearer-validation error. Core's `rest_cookie_check_errors` (priority 100) runs its nonce check and its `wp_set_current_user( 0 )` demotion only when it is the first filter to see an error; an earlier error short-circuits it, leaving the wp-admin cookie user current with no nonce ever verified. The route's priority-999 opt-out (`allow_anonymous_for_self()`) then cleared that error and served the response, defeating WordPress's cookie-nonce CSRF defense on this route. Whitelisting only `rest_cookie_invalid_nonce` missed the gap, because that error is never the one raised in this path. The data is low-value (companion status, category and tag names, the Bridgy host map, composer settings) and the route is read-only, but the CSRF-defense bypass is real. `allow_anonymous_for_self()` now refuses to clear any error for a logged-in request that lacks a valid `wp_rest` nonce, so a nonce-less cookie session is never revived; the guard returns the chain's existing result, so it only preserves a decision already made. The legitimate PWA flow authenticates with a bearer token and `credentials: 'omit'` (no cookie), so it is unaffected. New `Outpost_Request_Headers::rest_nonce()` resolves the nonce the way core does — `_wpnonce` first, then the `X-WP-Nonce` header.

## [1.0.20] - 2026-09-21

### Fixed

- 1.0.19 fixed `%XX` loss for a bare URL in the share-target `url` field. Every other inbound share field still went through `sanitize_text_field()` or `sanitize_textarea_field()`, and both delete `%XX` octets: `Check this out https://example.com/a%20b/caf%C3%A9?q=hello%20world` reached `find_url_in_text()` as `…/ab/caf?q=helloworld`. Fixed in:
  - `Outpost_Share_Target_Controller::read_payload()`: the `text` and `title` fields (Android share sheets put the link in `text`), and the `url` field when it holds a text blob (the iOS quote-plus-link shape), which 1.0.19 left on `sanitize_text_field()`.
  - `Outpost_Shortcut_Controller::handle_request()`: the JSON `url`, `shared_text`, and `title`.
  - `Outpost_IOS_Shortcut_REST_Controller`: the `sanitize_callback` for `url` (was `sanitize_textarea_field`), `shared_text`, and `title`.
- A `<` that never closes, followed by a link with a query string (`I <3 this https://example.com/?a=1&b=2`), reached the composer as `?a=1&amp;b=2`. Core's `wp_pre_kses_less_than()` runs the rest of the string through `esc_html()`. This happened with or without `%XX` in the link.

### Changed

- New `Outpost_Source_Detector::sanitize_shared_text()` and `sanitize_shared_url()`; all three entry points use them. `sanitize_shared_text()` is `wp_check_invalid_utf8()` then `wp_kses( $value, array() )`, restores the `&amp;`, `&#039;`, and `&quot;` that `wp_kses()` wrote (none of the three can form a tag; `&lt;` and `&gt;` stay encoded), and collapses control characters and whitespace. `sanitize_shared_url()` applies the 1.0.19 split: `esc_url_raw( …, array( 'http', 'https' ) )` for one bare URL, the text path for a blob.
- `wp_strip_all_tags()` was tried and rejected. On WordPress 7.1 it keeps `%XX` but returns `I` for `I <3 this https://example.com/a%20b`: everything after the unclosed `<` goes, link included.
- In `read_payload()` each `$_POST` / `$_GET` read sits directly inside `wp_kses( wp_unslash( … ), array() )`, behind an `is_string()` check. `wp_kses()` and `esc_url_raw()` are a fatal `TypeError` on an array (`?text[]=`). Both helpers return `''` for a non-string; a REST `sanitize_callback` replaces core's type check, so an array reaches it.

### Tests

- New `tests/helpers/CoreSanitizerMocks.php`: WP_Mock models of `sanitize_text_field()`, `sanitize_textarea_field()`, `wp_kses()`, `wp_check_invalid_utf8()`, and `esc_url_raw()`. The models delete `%XX` and throw `TypeError` on a non-string, as core does. `CoreSanitizerMocksTest` holds them to output recorded from WordPress 7.1.
- New `ShortcutControllerTest` and `IosShortcutRestControllerTest` (neither controller had unit coverage); the REST test runs the `sanitize_callback`s the route registers. New share-target cases for `text`, `title`, and the `url` blob over POST and GET. Cases cover `%20`, `%C3%A9`, a link inside a sentence, `<3` before the link, tags, control characters, invalid UTF-8, and array-valued input on every path. 90 new tests.
- `tests/bootstrap.php` gains a `WP_REST_Server` stub for the method constants route registration reads.

## [1.0.19] - 2026-09-21

WordPress.org plugin review, round T9.

### Fixed

- `Outpost_Share_Target_Controller::read_payload()` ran the shared `url` field through `sanitize_text_field()`, which strips `%XX` octets: `https://example.com/a%20b/caf%C3%A9?q=hello%20world` reached the composer as `https://example.com/ab/caf?q=helloworld`. A value that is one bare http(s) URL now goes through `esc_url_raw()`; a text blob holding a link (the iOS share shape) keeps the text path and `extract_url_from_payload()` still finds the link. Each `$_POST`/`$_GET` read sits directly inside its sanitizer, and the `pick_string()` helper that took a whole superglobal is gone.

### Security

- `wp_set_current_user()` call sites drop from five to one.
  - `Outpost_IOS_Shortcut_Token_Authenticator` hooks `determine_current_user` at priority 20 and returns the token's user id; WordPress sets the user, as it does for application passwords. The callback keys on the resolved REST route, so it fails closed on the `WP::init()` pass and resolves on the pass `WP_REST_Server::serve_request()` triggers. `rest_authentication_errors` still returns 401 for the token on any other route, and now also returns 401 when the request already runs as a different user.
  - `Outpost_OAuth_Controller::handle_callback()` no longer switches users. `Outpost_Credentials_Store::set()` and `after_token_exchange()` already took the state's user by id.
  - `Outpost_Preview_Endpoint` and `Outpost_Geocode_Endpoint` carried byte-identical copies of `Outpost_Bearer_Auth`; both now use the trait. The trait keeps the one remaining call, with the reason in its docblock: the PWA's token rides in a JSON body on header-stripping hosts, which IndieAuth's `determine_current_user` callback does not read, and core's `rest_cookie_check_errors()` zeroes a cookie user with no nonce before the permission callback runs.
- `Outpost_Bearer_Auth::bearer_token()` reads a body token from `WP_REST_Request::get_body_params()` / `get_json_params()`. The `$_POST` read, the `php://input` read, and the `json_decode()` are gone. Permission callbacks on the eight bearer routes take the `WP_REST_Request`. A query-string `access_token` is never read.
- `Outpost_Request_Headers::server_string()` returns `sanitize_text_field( wp_unslash( ... ) )` for every `$_SERVER` read, Authorization included. An RFC 6750 `b64token` passes through `sanitize_text_field()` unchanged, so only a malformed header is altered.
- `render_manifest()` calls `wp_json_encode()` with no flags (was `JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT`).

### Tests

- New: `OAuthControllerCallbackTest` (the controller had no coverage), `RequestHeadersServerStringTest`, three share-target cases, four iOS authenticator cases, a JSON-body and a query-string case for the bearer trait, and a manifest escaping case. The iOS authenticator suite asserts `wp_set_current_user()` is never called.

## [1.0.18] - 2026-09-14

### Fixed

- The built PWA bundle matches `pwa/src` again. The #218 merge carried source-only changes to `pwa/src/lib/pkiw-moods.ts` (token in the POST body only, no `_t` timestamp query), but the shipped `build/pwa/assets/index-BfrhogFQ.js` still sent `Authorization: Bearer` and `_t=`. It also re-added the unreferenced 1.0.16 bundle `index-EkfbTLS8.js` and its source map. The bundle is rebuilt and both stale files are gone.

## [1.0.17] - 2026-09-13

### Added

- Life > Mood suggests Post Kinds' mood labels through a native `<datalist>` on the existing field. `pwa/src/lib/pkiw-moods.ts` reads `/wp-json/post-kinds-indieweb/v1/moods` (PKIW #207, #211), so labels follow Post Kinds' "Mood label spelling" setting and Outpost keeps no mood list or spelling map. The route is GET-only and IndieAuth reads a token only from the Authorization header or a POST body, so the request is a POST with the token in the body and `?_method=GET`, which keeps it working on hosts that strip the header. The field stays free text, and the typed or picked text is sent unchanged as Micropub `mood`.
- The last good response is kept in `localStorage` (`outpost.pkiw.moods`) and replaced when its `version` changes. The composer asks again on load and on `online`, and a composer opened offline shows the stored copy. A 401, 403, 404 or off-contract response clears the copy and shows no suggestions; a network error or 5xx keeps it. Neither shows an error.
- `Outpost_Post_Kinds_Adapter::mood_vocabulary()` returns `\PKIW\Mood_Vocabulary::get_moods()` for server-rendered surfaces, or an empty list when that class is missing.

## [1.0.16] - 2026-09-13

### Fixed

- A post submitted from a composer opened offline now queues. Every mode discovered the Micropub endpoint before the step that queues on a network failure and kept the endpoint only in component state, so a fresh offline page failed with `discovery_failed` and kept nothing. All six modes now submit through `pwa/src/lib/post-or-queue.ts`: the last discovered endpoints are stored per signed-in `me` URL, and a post queued before any discovery finds its endpoint when it replays.
- Photo, Doing and Recipe posts queue offline with their photos. The processed image bytes wait in the `outpost-queue` IndexedDB entry and upload when it replays; each photo's URL is written to the entry as soon as it uploads, so a retry never uploads it twice.
- The queue badge re-reads the queue whenever any tab writes it (a window event in the same tab, a `BroadcastChannel` for the others). It used to read only on mount and on `online`, so a newly queued post stayed invisible until a reload.
- Two open composers no longer publish the same queued post twice. `flush()` claims each entry with a 120-second lease inside one IndexedDB readwrite transaction before replaying it.
- A queued post that fails with a network error, a 5xx, 408 or 429 retries after 5, 15, 45 and 120 seconds; a 4xx waits for Retry all now. A replay whose 2xx response carried a rejected `Location` is removed instead of kept, which would have posted it again. The badge also replays on mount when the browser is online.
- The composer-config notice clears without a reload. The fetch retries after 2, 5, 15, 30 and 60 seconds and again on `online`, and a network or server failure offers Try again; "Sign out + back in" appears only for a 401 or 403.
- The service worker caches same-origin scripts and stylesheets the shell prints from outside the plugin (network-first), such as a theme's appearance bridge, so a shell opened offline keeps the site's light or dark preference.

## [1.0.15] - 2026-09-13

### Added

- `outpost_shell_style_handles` and `outpost_shell_script_handles` filters so a site integration can paint the composer shell (the shell prints only its own handles).
- The composer shell body now carries the stored appearance mode class (`outpost-mode-day|night|system`, filterable through `outpost_shell_mode_class`); the tokens already keyed on it, but the class was never printed.

## [1.0.14]

_Moved from readme.txt (T10-S3-12); no release date was recorded._

* Fixed: photo captions now appear under the photo. 1.0.13 saved them to the image in your media library, but WordPress only shows a caption that was typed into the block itself, so nothing appeared on the post. Captions written in Outpost, or edited later in the media library, now show wherever the image does. A caption you typed directly into a block still wins.

## [1.0.13]

_Moved from readme.txt (T10-S3-12); no release date was recorded._

* Added: a caption for each photo, separate from its alt text and from the post title. Alt text says what an image is for someone who cannot see it; a caption is the line everyone reads under the photo. Captions are optional, start empty, and are saved as the image's caption in your media library, so the block editor and your theme both read the same value.

## [1.0.12]

_Moved from readme.txt (T10-S3-12); no release date was recorded._

* Security: the composer sent your Micropub access token in the query string when it looked up the media endpoint and your syndication targets, on every host and every time. Query strings are written to server access logs, to any proxy or CDN in front of the site, and into cache keys, so a live token with permission to post was being recorded in places it should never appear. The token now travels in the Authorization header, and only falls back to the query string after a 401, which is what a host that strips that header looks like. Found in internal review.
* Security: the Micropub bridges wrote a post's featured image, place name, categories, post format, focus keyphrase, and XFN values without checking that the acting user could edit that post. The bridges run on update as well as create, and the Micropub plugin resolves the target post from a URL in the request while checking only a site-wide capability, so an Author could set those values on posts and pages belonging to Editors and Administrators. The bridges now check edit_post on the target before writing anything. Found in internal review.
* Security: creating a new category through Micropub now requires manage_categories. Any user who could post was able to create terms in the site's primary taxonomy, which WordPress otherwise reserves. Assigning existing categories is unchanged.
* Security: POSSE syndication now checks that the user who triggered a post's transition to published can edit it. The check authorized the post's author rather than the acting user, so someone who could flip another author's post into published could syndicate content they could not edit. Scheduled posts and WP-CLI, which have no acting user, are unaffected.
* Security: Telegraph syndication is now off unless the `outpost_telegraph_enabled` option is set. Its publish hook was registered unconditionally, so with the plugin merely active, publishing any post sent that post to api.telegra.ph — which creates a public copy of it — and the first publish also registered a Telegraph account carrying the site's name and address. There was no setting to turn it off and no chip to enable, contrary to what this readme described. Consent is now checked both where the hook is registered and inside the handler. Found in internal review.
* Fixed: if OUTPOST_ENCRYPTION_KEY was defined in wp-config.php but was not exactly 32 raw bytes — what happens when the base64 string is pasted without base64_decode() — Outpost ignored it and used the key stored in the database, while the notice warning that the key is in the database was suppressed because the constant was defined. The site owner who took the trouble to move the key got no signal that it had not moved. The notice now reports the wrong-length constant and says how to fix it.
* Security: seven REST endpoints accepted a request that carried a logged-in cookie and any non-empty access_token in the body, without the REST nonce WordPress requires for cookie authentication. Token validation was delegated to the determine_current_user filter, which is core's whole user-resolution chain, so the cookie validators on it re-authenticated the session core had deliberately dropped. Token resolution now runs with the cookie and application-password validators unhooked, so only a real token can authenticate. Found in internal review.
* Security: the preview fetcher's address guard classified IPv6 addresses from their text form, so an internal address written in its expanded form (0:0:0:0:0:ffff:127.0.0.1) was not recognized as the internal address its compressed form (::ffff:127.0.0.1) already blocked. Any user who can write a post could make the site fetch a loopback, private, or cloud-metadata address and read the response. Addresses are now classified from their packed bytes, so every spelling of an address gets one verdict. Found in internal review.
* Changed: "Tested up to" is declared only in readme.txt. It was also present in the plugin header, where it is not a supported field and can override the readme value.
* Removed: the unused Apple Music enrichment path. It shipped an iTunes Lookup API call that no code reached, so the plugin no longer contacts Apple at all.
* Removed: the Sefaria and SuttaCentral link sources. Outpost no longer recognizes those hosts or suggests a Quote post for them; pasted links from either site are handled by the generic page reader like any other URL.
* Removed: three classes that shipped without a runtime path — the Ravelry and Ride With GPS URL-paste sources, whose authenticated preview branch was never built, and a duplicate RSS inbound extractor superseded by the one the source registry dispatches. Pasted Ravelry and Ride With GPS links keep the generic page preview they already had.
* Changed: External services documents the Kit broadcast URL recorded on a post and the iCloud Shortcuts installer link, and explains that the built-in list of recognized link hosts is matched locally and contacts nothing.
* Changed: the WHOOP entry links the API terms of use and their privacy and security section, both on developer.whoop.com, alongside the privacy policy itself. whoop.com refuses automated clients, so the policy link cannot be machine-checked; the developer-site links can be.
* Fixed: the PWA web app manifest pointed its five icons at /wp-content/plugins/outpost/, the folder name used before the plugin was renamed. On any install the icons 404'd, so the install prompt and home-screen icon fell back to a generic placeholder. The manifest now builds those URLs from the plugin's own location.
* Fixed: the Playground blueprint activated outpost/outpost.php, a path that no longer exists after the rename.

## [1.0.11] - 2026-09-02

### Added

- Default categories and default tags in Composer defaults (wp-admin → Outpost). The composer's More options open with them pre-selected on every post, so the site's choice, not WordPress's Settings → Writing default category, is what an untagged post gets; the user can still change them per post. The Micropub bridge applies the defaults to a post that named none (the composer with the pickers cleared, the iOS Shortcut, another client), replacing only WordPress's fallback category and never a category the request chose. Empty settings behave exactly as before.

## [1.0.10] - 2026-09-02

### Fixed

- Sharing a photo from the phone's share sheet lands on the Photo tab. The manifest's Web Share Target was GET-only, which cannot carry files, so Android never offered Outpost for a picture, and a photo sent through the iOS Shortcut opened the default tab. The target is now a Level 2 POST that accepts image files: the service worker keeps the picture on the device in an IndexedDB inbox and opens the composer on the Photo tab with it attached, and a photo POST that reaches PHP without a worker still opens the Photo tab. The About tab, the docs, and both readmes add a second iOS Shortcut, **Photo to Outpost**, that keeps Images as its type and opens `/post/?mode=photo`.

## [1.0.9] - 2026-09-02

### Fixed

- The Bridgy suggestion chip sent a hard-coded `https://brid.gy/publish/<silo>` uid that most Micropub endpoints never advertise, so liking or replying to an X or Mastodon URL failed with `400 Unknown mp-syndicate-to targets`. The chip now resolves to one of the endpoint's own `?q=syndicate-to` targets (exact uid first, then the Bridgy-backed target for that silo, as Syndication Links names them) and stays hidden when there is none, so nothing the endpoint did not offer is ever sent. The suggested target no longer appears twice in the More panel.

### Changed

- The share-sheet directions (About tab, docs, both readmes) gain a sixth step: adding **Post to Outpost** to the share sheet's Favorites through **Edit Actions…** so it sits near the top.

## [1.0.8] - 2026-09-02

### Changed

- The About tab's share-sheet directions, rewritten after a real attempt exposed two traps: the first action's **Nowhere** must become **Share Sheet**, and the action to add is **Open URLs**, not *Share* (which only reopens the share sheet). The steps now include inserting **Shortcut Input** from the variable bar, renaming via the title, and a test step, and link to the full walkthrough in the documentation. The About tab's "Outpost itself" section now links to the documentation site.

## [1.0.7] - 2026-09-02

### Fixed

- The wp-admin sidebar showed two identical "Outpost" top-level menus on either side of core's Settings: the settings screen registered its own top-level menu. It now registers as the **Settings** submenu of the single Outpost menu, alongside Appearance and OAuth Connections. Its slug and `admin.php?page=outpost-settings` URL are unchanged.

## [1.0.6] - 2026-09-01

### Added

- The About tab now documents how to add Outpost to your device's system share sheet. Android and desktop Chromium register Outpost as a Web Share Target automatically once it is installed as an app; iPhone/iPad (iOS Safari has no Web Share Target API) get a Shortcut-based setup, pointing at the wp-admin **Settings → Outpost iOS Shortcut** page and a works-today manual Shortcut that opens `/post/share-target` with the shared item.

## [1.0.5] - 2026-09-01

### Fixed

- Companion options (Yoast keyphrase, categories, tags, XFN) failed to load in the composer on managed-WP hosts that strip the `Authorization` header (GoDaddy), showing "Couldn't load companion options / your sign-in may have expired" even after signing out and back in. The `composer-config` endpoint read the bearer token only from the header, so on those hosts it received no token; at 1.0.3 the request had authenticated via the wp-admin cookie, which the 1.0.4 CSRF fix (correctly) removed. `composer-config` now authenticates through `Outpost_Bearer_Auth` — the same path the media-lookup endpoint uses — reading the token from the header or, when it is stripped, the Micropub-spec `access_token` request body. The client POSTs the token in the body with no cookie, so the token no longer appears in the query string (and thus not in access logs, referrers, or CDN cache keys), and the endpoint is authenticated purely by the token. The 1.0.4 composer-config CSRF fix is unchanged and re-verified.

## [1.0.4] - 2026-09-01

### Added

- Photo attachment on every Doing kind except video and on Recipe posts, with the first photo set as the post's featured image (`outpost_set_featured_image` filter to opt out).

### Security (REST route resolution — composer-config nonce CSRF closed)

`Outpost_Composer_Config_Endpoint::allow_anonymous_for_self()` decided which request it was scoping by matching `REQUEST_URI`, while WordPress dispatches on the resolved `rest_route` query var. A cookie-authenticated request carrying a bogus nonce and `?rest_route=` pointing at another endpoint therefore lost REST nonce protection (reproduced: a `_method=DELETE` sent through the composer-config path deleted a post; the same request through the plain path returned 403). Route scoping now goes through one helper, `Outpost_Request_Headers::is_rest_route()`, which reads the route WordPress actually resolved, compares it exactly, and fails closed; the composer-config opt-out never clears core's `rest_cookie_invalid_nonce` error. The same helper now backs the media-lookup bearer path (its global `determine_current_user` shim is gone; authentication runs inside the route's own permission callback) and the iOS Shortcut authenticator. Regression-tested in unit and real-dispatch integration tests.

### Security (preview fetch: internal-address ceiling and generic errors)

`wp_safe_remote_get()` blocks loopback and RFC 1918 but not link-local `169.254.0.0/16` (cloud metadata), CGNAT `100.64.0.0/10`, or any IPv6 form. The new `Outpost_Url_Guard` rejects those, including IPv4-mapped IPv6, for a literal host and for every resolved A/AAAA answer, and the preview fetch follows redirects itself, re-validating each hop. Failures return one generic error with no transport detail or resolved address.

### Security (preview HTML: allowlist sanitizer)

The regex blacklist that scrubbed fetched HTML was bypassable (`<svg/onload>`, unquoted `href=javascript:`, `formaction=`, mixed-case and entity-encoded handlers). It is replaced by a `wp_kses` allowlist keeping only the title and microformats markup the Reply preview reads; script and style blocks are removed with their contents.

### Security (Outpost routes render only from a matched rewrite rule)

`outpost_route` is a public query var, so `/?outpost_route=sw` returned the service worker on any URL. `Outpost_Route_Handler::dispatch()` now requires WordPress to have matched one of Outpost's own rewrite rules and derives the renderer from that rule, never from the raw query var. The manifest and service worker send `Cache-Control: no-cache, must-revalidate` and `X-Content-Type-Options: nosniff`.

### Security (Notion page cache scoped per user)

`Outpost_Source_Notion::fetch_page()` read a transient keyed on the page id before checking credentials, so one user's private page could be returned to another. Credentials are now checked first, and the cache key carries the page id, the user id, and a truncated SHA-256 of that user's token, so a reconnect invalidates it and no raw token is stored in a key.

### Security (Micropub bridges write only to the actor's own attachments)

The Micropub dependency re-parents any locally resolvable media URL to the new post without a capability check. Outpost's alt-text and featured-image bridges now require the attachment to be parented to this post and `current_user_can( 'edit_post', $attachment )` before writing. An upstream report is prepared for the dependency.

### Fixed

- Photo alt text survives the Micropub pipeline. Micropub appends each photo's canonical URL to `photo`, and index-pairing overwrote every real alt with the empty duplicate; pairs now dedupe by URL, first non-empty alt wins.
- The tracked `build/pwa/` bundle is rebuilt from source. The committed bundle was still the 1.0.3 build, so the Recipe and Doing photo pickers were absent from the shipped shell.
- `uninstall.php` now removes everything Outpost writes — options, the encryption key, encrypted credentials, iOS Shortcut tokens, owned post meta, transients, and the POSSE cron — on single-site and every multisite site, through a testable `Outpost_Uninstaller`. Posts, attachments, alt text, featured images, Yoast keys, and category terms are never touched.
- `.prettierrc.js` is now `.prettierrc.cjs` so it loads under `"type": "module"` and `format:check` runs.

### Changed

- readme External services: Tumblr removed (no reachable share path); the Bridgy entry names `brid.gy`, `bsky.brid.gy`, and `fed.brid.gy`; each OAuth service lists the hosts contacted and when data is sent.

## [1.0.3] - 2026-08-30

### Security (URL length cap enforced on the preview and share/shortcut validators)

The plugin's input contract length-caps bookmarklet/share/shortcut URLs at 2048 characters. That cap was enforced only on the manual-share writeback path; the inbound preview validator (`Outpost_Preview_Endpoint::validate_url`) and the share/shortcut URL check (`Outpost_Source_Detector::is_http_url`) validated scheme and host but not length. Both now reject over-length URLs before any parse or fetch — `validate_url` returns a `url_too_long` 400, `is_http_url` returns false — closing the gap against the documented contract. The private-network half of that contract was already enforced downstream by `wp_safe_remote_get`. Regression-tested in `tests/unit/PreviewEndpointTest.php` and `tests/unit/SourceDetectorTest.php`.

## [1.0.2] - 2026-08-30

### Security (iOS Shortcut token scope enforcement hardened against a request-routing parser differential)

The iOS Shortcut bridge issues an admin (`manage_options`) a long-lived bearer token whose threat model depends on one guarantee: it authenticates only `POST /wp-json/outpost/v1/shortcut` and returns 401 on every other REST route. `Outpost_IOS_Shortcut_Token_Authenticator::request_targets_shortcut_endpoint()` decided that scope by substring-matching the raw `REQUEST_URI`. WordPress does not route on the URI — it routes on the resolved `rest_route` query var, which `$_GET`/`$_POST` override ahead of the `/wp-json/` permalink rewrite. The two diverge, so a holder of a leaked token could smuggle `rest_route=/outpost/v1/shortcut` into a decoy position while WordPress dispatched, e.g., `/wp/v2/users` — authenticating an arbitrary REST route as the admin (a parser-differential scope bypass, the same class fixed in composer-config's `allow_anonymous_for_self`). The gate now keys on the route WordPress actually resolved (`$GLOBALS['wp']->query_vars['rest_route']`), compared exactly, and fails closed when no route is resolved. Reproduced end-to-end against WordPress 7.1 (a leaked token returned the full `wp/v2/users?context=edit` admin dump before the fix, 401 after) and pinned by three regression tests covering the decoy-key, route-override, and legitimate-override cases. Found in internal security review; no evidence of exploitation, and the plugin is not yet distributed on WordPress.org.

## [1.0.1] - 2026-08-29

### Security (Composer-config endpoint now requires edit_posts — Subscriber read access closed)

The WordPress.org plugin review team flagged the composer-config REST endpoint (`GET /wp-json/outpost/v1/composer-config`): its permission callback fell back to `is_user_logged_in()`, so a logged-in user without `edit_posts` — a Subscriber — could read composer configuration and companion-plugin status. The 1.0.0 hardening pass consolidated every other REST route onto a capability-only gate and missed this one. The fallback is gone; the endpoint now gates solely on `current_user_can( 'edit_posts' )`, matching the other composer routes, and stays filterable through `outpost_composer_config_permission` for sites that deliberately open it. Unit tests pin the Subscriber denial, and a new integration test asserts the 403 plus the absence of handler side effects (no rate-limit transient, no `outpost_bridgy_host_map` run) for Subscriber and anonymous callers, with an editor positive control calibrating both probes.

### Documentation (readme names the compiled-asset source and build steps)

The distribution zip ships the composer as compiled JavaScript (`build/pwa/`) without its TypeScript source. Per the plugin directory's human-readable-code guideline, `readme.txt` now carries a Source Code section naming the public repository, the `pwa/src/` source directory, and the exact build commands (`npm install`, `npm run build`, Node 20.10+).

### Fixed (Pending-syndication reminder was invisible to every block-editor user)

`Outpost_Pending_Syndication_Notice` hooked only `admin_notices`. WordPress prints that output inside `.wrap.hide-if-js.block-editor-no-js` — the no-JS fallback container — so on the post editor screen the reminder rendered with a computed height of 0 inside a `display: none` parent. It reached classic-editor users and nobody else.

The notice now hooks `enqueue_block_editor_assets` as well, attaching the pending platforms as an inline payload on the editor bundle; the bundle raises a `core/notices` notice with a link to the composer. The classic-editor `admin_notices` markup is unchanged, and `maybe_render()` bails on block-editor screens rather than emitting markup nobody can see. Regression-tested in `tests/unit/PendingSyndicationNoticeTest.php`, which pins both surfaces.

## [1.0.0] - 2026-07-20

First stable release. Rolls up the 0.1.x pre-release line (entries through 0.1.114 below) plus the pre-launch security hardening. WordPress floor 6.5, tested on WordPress 7.0.1, PHP 8.2+. Plugin Check (plugin_repo + security) clean on the distribution.

### Security (Geocode endpoint no longer honors an unvalidated bearer header — anonymous Nominatim proxy closed)

The geocode endpoint (`GET /wp-json/outpost/v1/geocode`) accepted any request that merely carried an `Authorization: Bearer` header — or an `access_token` in the body — without validating the token against a real user. An anonymous caller could use the endpoint as an open proxy to Nominatim. The permission callback now treats the bearer token as an input to authentication, not an allow-leg: it hands the token to IndieAuth's `determine_current_user` validation and gates solely on `current_user_can('edit_posts')` against the resolved user. A bogus token resolves to no user and is rejected with 401. The `is_user_logged_in()` and bearer-presence OR-legs are gone, so a logged-in non-editor no longer opens the geocoder either. Regression tests reproduce the bypass and guard the legitimate bearer and cookie editor paths.
### Security (Validated bearer authentication consolidated across remaining REST endpoints)

Manual-share, manual-share-status, syndicate-targets, and syndication-capture now use one shared helper that resolves header or body bearer tokens through `determine_current_user` before gating solely on `current_user_can( 'edit_posts' )`. Media-lookup keeps its route-specific body-token reinjection filter and now uses the same capability-only gate. Bare bearer headers and unvalidated body tokens no longer authorize any of these five endpoints.

### Security (Preview endpoint no longer honors an unvalidated bearer header — anonymous SSRF closed)

The server-side mf2 preview endpoint (`POST /wp-json/outpost/v1/preview`) accepted any request that merely carried an `Authorization: Bearer` header — or an `access_token` in the body — without validating the token against a real user. An anonymous caller could send `Authorization: ****** and drive arbitrary server-originated fetches of external hosts (an open fetch/preview proxy and reachability probe). `wp_safe_remote_get` still blocked private/loopback targets, but the auth gate itself was bypassable. The permission callback now treats the bearer token as an input to authentication, not an allow-leg: it hands the token to IndieAuth's `determine_current_user` validation (restoring a header-stripped token from the Micropub-spec body first, for GoDaddy) and gates solely on `current_user_can('edit_posts')` against the resolved user. A bogus token resolves to no user and is rejected with 401. The `is_user_logged_in()` and bearer-presence OR-legs are gone, so a logged-in non-editor no longer opens the fetcher either. Six new regression tests reproduce the exploit and guard the legitimate bearer/cookie editor paths.
### Security (Share-target and shortcut dispatch require a resolved user)

The `/post/share-target` and `/post/shortcut` controllers gated on `is_user_logged_in() || has_bearer_header()`, where `has_bearer_header()` accepted any `Authorization: Bearer` header without validating it — an anonymous request with a bare bearer passed the gate. Dropped the presence-only bearer path; the gate now requires a resolved user. A cookie session or an IndieAuth-validated header both still authorize. Regression-tested that a bare bearer no longer dispatches.

### Security (Telegraph tokens now encrypted at rest)

Telegraph access tokens move from plain user meta into the encrypted credentials store (`Outpost_Credentials_Store`, provider `telegraph`) — the last credential the plugin still stored unencrypted. Tokens written by earlier versions migrate automatically on first use; the plaintext copy is deleted only after the encrypted write succeeds. Unit-tested (encrypted read, migration, no plaintext residue).

### Fixed (phantom-post investigation closed — root cause upstream)

The 0.1.107 "phantom post" reports (Follow/Eat/Drink/Weather said "Posted" while creating nothing) are explained: Micropub 2.5.0 and earlier answered failed post inserts with a success status and no Location header, and the composer correctly treated the 2xx as success. Micropub 2.5.1 (released 2026-07-08) returns the real error code, which the composer already surfaces via its existing error path. Outpost now shows a dismissible admin notice when the active Micropub plugin predates 2.5.1, and the composer keeps its hedged "check your site" copy for success responses without a Location.

### Fixed (Streaming listens no longer duplicate the album art below the card)

Posting a listen with both a streaming URL (Spotify/YouTube/Apple Music…) and a looked-up album returned a clean player card — plus the lookup's cover art duplicated in a stray gallery beneath it (once as the remote image, once sideloaded). Post Kinds oEmbeds the streaming URL into a player that already shows the artwork, so the composer now suppresses the separately looked-up cover when the target is a recognized streaming host. Non-streaming targets keep the cover as before. The Spotify player itself is gated by a site's cookie-consent tooling, not by Outpost.

OUTPOST_VERSION: 0.1.113 → 0.1.114.

### Fixed (Media lookup authenticates on GoDaddy — send the token form-encoded)

The one-tap media lookup kept returning "The lookup was rejected. Sign out and back in to refresh your token." on GoDaddy even after signing out and back in. Root cause: the client sent the request as a JSON body, but PHP only auto-populates `$_POST` for form-encoded requests, and IndieAuth's `get_token_from_request()` reads the token exclusively from `$_POST['access_token']`. On managed-WP hosts that strip the `Authorization` header, that left the request anonymous and the internal Post Kinds dispatch 403'd. The `Authorization`-header reinjection shipped in 0.1.112 (#117) couldn't cover the gap on its own — it depended on reading `php://input`, which WordPress's REST stack has already consumed by the time `determine_current_user` runs. The fix mirrors the proven `micropub.ts` path: send the token as an `access_token` form field (`application/x-www-form-urlencoded`) so `$_POST` is always populated, with `credentials: 'omit'` to avoid the cookie/nonce collision. The reinject stays as header-path defense-in-depth for hosts that do forward the header.

OUTPOST_VERSION: 0.1.112 → 0.1.113.

### Added (One-tap media metadata lookup in the composer)

Every media Doing mode (Watch, Read, Listen, Jam, Play, Game, Checkin) gains a "Look it up" search that fills the title, creator, cover art, and — when the provider returns one — a canonical URL, from Post Kinds for IndieWeb's lookup APIs (TMDB, OpenLibrary, MusicBrainz, BoardGameGeek/RAWG, Foursquare/Nominatim). It's the same data behind Post Kinds' "Fetch from TMDB" button, surfaced inside the PWA for every media kind; Watch adds a Movie/TV toggle. Because managed-WP hosts (GoDaddy) strip the `Authorization` header, the lookup goes through a same-site proxy at `/wp-json/outpost/v1/lookup` that dispatches to Post Kinds internally via `rest_do_request` — the bearer rides in the request body and the logged-in cookie authenticates the dispatch. Music/book/game/venue only return results once their API keys are set in Post Kinds → API Connections; the composer shows "not configured" as a friendly hint rather than an error. The whole feature is hidden when Post Kinds is not active. Referenced poster URLs pass through as `u-photo` verbatim (not uploaded to the media library). New `outpost_media_lookup_kind_map` and `outpost_media_lookup_permission` filters. 53 new tests (28 PHP endpoint, 15 client lib, 10 component, 4 mode-wiring).

OUTPOST_VERSION: 0.1.110 → 0.1.111.

### Added (Promote-to-main-archive toggle in the composer More panel)

When Post Kinds for IndieWeb is active, the composer's More panel shows a "Promote to main archive" toggle. It sends the Micropub `pkiw-promote` property, which the plugin maps to the `pkiw_promote` meta — so a post whose kind is normally stream-only (checkin, listen, etc.) can be pushed onto the main archive at creation, the same override the WP editor toggle writes. Hidden when Post Kinds is not active.

OUTPOST_VERSION: 0.1.108 → 0.1.109.

### Fixed (Doing-tab fields are variant-scoped; honest no-link success copy)

Found by the 2026-07-02 Tier 2 exhaustive pass. (1) Shared Doing-tab state leaked across variants: a stale rating from Listen re-validated on Drink (phantom "Rating must be a number between 1 and 5." on a variant with no rating field), a stale video URL would submit from variants without the video field, and stale alt-less media could disable submit on variants without the picker. Rating validation now gates on `hasRating`; media + video state scopes to `hasGeocode` variants for validation, upload, payload, and submit-enable. Two ListenMode regression tests (335 total). (2) The bare "Posted successfully." message (2xx without a Location header) now reads "Posted, but the server did not return a link. Check your site to confirm it published." in all five modes — the Tier 2 pass proved that shape can mean a phantom post (Follow/Eat/Drink/Weather created nothing server-side; investigation open).

OUTPOST_VERSION: 0.1.106 → 0.1.107.

### Fixed (variant switch clears the status banner)

Switching the variant radio in Reply, Doing, and Life modes now resets the success/error banner to idle. Previously a "Posted…" banner from one variant lingered across the switch and read as the new variant's result — the 2026-07-02 UX retest mistook a lingering Listen success for a Checkin one (the checkin never submitted; its submit is correctly gated on a location value). New ReplyMode regression test (post → banner shown → switch variant → banner hidden). UX-TESTS.md F4 rewritten to match Checkin's location-required design, F4b added for the banner reset.

OUTPOST_VERSION: 0.1.105 → 0.1.106.

### Fixed (Micropub client accepts any 2xx as success)

`post_h_entry` and `upload_media` rejected any status other than 201/202, so a bare 200 — observed on GoDaddy managed WP where the gateway rewrites the origin status — surfaced a `post_failed` banner even though the post published, inviting duplicate resubmits (found by the 2026-07-02 UX test pass: Bookmark, Photo, Listen, Checkin). Both now accept any 2xx; a 2xx without a Location header stays the existing soft success. Docs: UX-TESTS.md D1 corrected to the nine shipping Reply variants (adds Tag, Issue).

OUTPOST_VERSION: 0.1.104 → 0.1.105.

### Changed (PR #104 — PWA media affordances for Doing-variant snapshots)

MediaPicker shared component lands in `pwa/src/components/media-picker.tsx` — file upload + alt-text discipline (mirrors PhotoMode contract) + single optional video URL paste. Wired into Checkin / Eat / Drink / Exercise variants of Listen-mode. New `MediaEntry` type with `all_entries_have_alt` helper. 20 new vitest tests; full PWA suite at 330 tests.

`post_format_for_variant` narrowed for snapshot variants: Checkin and Exercise now return null instead of `'status'`. Combined with PFBT's apply-once + audit-always semantics (post-formats-for-block-themes PR #4 v2.3.0), format becomes content-driven for snapshot variants — Checkin with photos becomes image/gallery, Checkin with a video URL becomes video, Checkin with neither becomes status. Outpost stops over-claiming format authority over content-shaped posts.

OUTPOST_VERSION: 0.1.102 → 0.1.103.

### Changed (PR #103 — C1 coordination: mark PFBT format-manual after apply_post_format)

`apply_post_format` now calls `PFBT_Format_Detector::mark_as_manual()` after applying either an explicit `mp-post-format` value or an inferred format. Closes coordination contract C1 with PFBT v2.3.0+: PFBT's re-enabled auto-detection on `save_post` no longer overrides Outpost's choice on subsequent saves. PFBT_Format_Detector stub added to `tests/bootstrap.php`. 3 new unit tests.

OUTPOST_VERSION: 0.1.101 → 0.1.102.

### Reverted (v0.1.61 readability CSS pass)

User feedback: the v0.1.61 styling pass lost the previous design's button-like aesthetic on the radio variant picker and the comfortable theme-token-driven layout. Reverted `pwa/src/styles/structure.css` to its v0.1.59 baseline. The earlier design — `flex-wrap` variant picker with transparent borders that highlight only when checked, the original spacing, the original heading sizes — is back.

The title-field JSX work from v0.1.61 stays (Note/Reply/Listen-mode/Life all gained title inputs); only the structural CSS reverted.

OUTPOST_VERSION: 0.1.61 → 0.1.62.

### Improved (form readability + title field on every post kind)

The composer's form layout had compressed spacing that made fields hard to scan: labels jammed against inputs, char counter crashing into the textarea, drawer headings inheriting hero-sized theme defaults, fieldset borders showing browser default styles. Restructured `pwa/src/styles/structure.css`:

- **Form-row gap** widened from 0.5rem to 0.875rem so each label/input pair has visible separator space from the next.
- **Labels** now `display: block` with a `0.25rem` bottom margin — pairs them visually with the input below while the wider form-row gap separates pairs from each other.
- **Card title** specificity bumped (`.outpost-card .outpost-card__title`) so theme `h2` rules with single-class specificity can't enlarge it back to a hero size. Same fix for `.outpost-drawer .outpost-drawer__title`.
- **Variant picker** rebuilt with `display: block` on the fieldset (flex/grid containers misbehave with `<legend>` across browsers); legend gets its own line above radios. Each radio gets a visible border so the group reads as a button bar instead of inline text.
- **Char counter** repositioned with negative top margin so the digit doesn't crash into the textarea bottom edge; small bottom margin pads it from the next form row.
- **Help text** got a negative top margin so it sits tighter to the input it describes (the form-row gap was too loose for in-context help).

### Added (title field on every post kind)

Per user directive: "All posts from Outpost should have a field for a title, even if that doesn't display on the front of site." Every Outpost post kind now sends an h-entry `name` (which becomes WordPress `post_title`) when the user fills the field. Empty titles still allowed; this just makes the field exist everywhere it didn't before.

- **Note tab** — title input now visible for all 5 variants (Note / Status / Aside / Article / Quote), not just Article. Article keeps `required`; the others mark `(optional)`.
- **Reply tab** — new optional title input above the URL field for all 9 variants.
- **Listen-mode** — `hasTitle: true` extended to Listen / Read / Play / Game / Jam (Watch already had it). Checkin / Eat / Drink unchanged: those have a primary input (place name / food / drink) that already serves as the post's identity, so a separate title would be redundant.
- **Life-mode** — new optional title input above the primary value for all 3 variants (Mood / Weather / Exercise).
- **Photo / Recipe** — already had title fields; unchanged.

WordPress relies on `post_title` for the admin list, search, RSS, and many third-party plugins. Posts without titles render as "(no title)" in those surfaces. Outpost now emits a title whenever the user provides one, regardless of post kind. The theme's rendering of post_title on the front-end is the theme's call.

OUTPOST_VERSION: 0.1.60 → 0.1.61.

### Added (Venue name field paired with OSM coordinates on every post kind)

Per user request — extending v0.1.59's "OSM picker on every kind" so every option also has an always-visible venue name input. The two halves of a location are now collected separately:

- **Venue name** (always visible) — free-text input. User types whatever the venue is called: "the gym", "my kitchen", "Big Bend National Park". No OSM lookup required to use it.
- **OSM coordinates** (collapsed, optional) — same disclosure-driven OSM Nominatim lookup as before. When the user picks a result, the venue name input auto-fills with the OSM `display_name` (still editable, e.g., to shorten "Big Bend National Park, Brewster County, Texas, USA" to just "Big Bend").

These two fields are independent: a user can add just a venue name (no coordinates), just coordinates (no venue), or both. Both reset on successful post.

**Wire format:**
- Coordinates → `location: geo:lat,lon` (RFC 5870, unchanged from v0.1.59).
- Venue name → new `mp-place-name` Outpost-controlled custom property (`mp-` namespace per Micropub spec extension convention).

**Server-side persistence:** `Outpost_Micropub_Bridges::apply_place_name()` writes `_outpost_place_name` post meta on `after_micropub`. Themes can read this directly to render "📍 at <venue>" alongside any post — note, reply, photo, mood, recipe, etc. The corresponding meta is deleted when the property arrives empty so a venue tag can be removed by a subsequent edit.

**Doing-tab Checkin/Eat/Drink unchanged** — those variants continue to use h-entry `name` (Checkin) and `eat-of`/`drink-of` (Eat/Drink) as their primary location-bearing properties because location IS the post's identity there, not a metadata tag. Listen-mode's other 6 variants (listen/watch/read/play/game/jam) plus all of Note / Reply / Photo / Life / Recipe use the new venue + mp-place-name pattern.

3 new PHPUnit cases for the bridge (write meta, delete meta on empty, no-op when property absent). 128 PHP tests / 172 vitest tests pass.

OUTPOST_VERSION: 0.1.59 → 0.1.60.

### Added (OpenStreetMap location picker on every post kind)

Mobile composing wants to attach a location to any post kind, not just Checkin/Eat/Drink. Extracted the geocode UI into `pwa/src/components/geocode-picker.tsx` (a reusable collapsible `<details>` widget) and dropped it into Note, Reply, Photo, Listen-mode (the 6 non-`hasGeocode` variants), Life, and Recipe. The Doing tab's Checkin/Eat/Drink variants keep their bespoke inline UI because location is the post's primary property there.

- Picker is always optional and starts collapsed. When the user picks a result, the search UI replaces itself with a compact "📍 Tagged at: <name>" summary and a Clear button.
- On submit, picked location adds `location: geo:lat,lon` (RFC 5870) to the h-entry. Empty when no pick.
- Per-mode: state cleared on successful post + on offline-queue enqueue.

### Fixed (deep audit remediation: security / a11y / perf / WP.org compliance)

After the user merged v0.1.58, six review agents ran in parallel (security pen-test, full WCAG 2.1 AA audit, performance, WP.org compliance, test coverage gap, architecture). All criticals fixed in this patch.

**Security — Critical fixes:**
- **Bearer-token-in-URL leak** — `pwa/src/lib/preview.ts` no longer puts the access token in the URL query string. Token now lives in the JSON body (Micropub spec compliant). Same managed-WP-host stripping fallback works without leaking tokens through web-server access logs, browser history, and Cloudflare cache keys. Server reads `access_token` from the request body. (CWE-598 / CWE-532.)
- **Composer-config substring-match smuggle** — `Outpost_Composer_Config_Endpoint::allow_anonymous_for_self()` now path-anchored. Previously an attacker could craft a URI like `/wp-json/wp/v2/users?bypass=/wp-json/outpost/v1/composer-config` to disable `rest_authentication_errors` for sensitive routes. Path is now parsed and compared exactly.
- **Composer-config anonymous-by-default → require auth** — payload aggregates plugin enumeration + taxonomy + Bridgy host map; default-open made plugin-version recon trivial. Now requires `current_user_can('edit_posts') || is_user_logged_in() || has_bearer_header()`. The `outpost_composer_config_permission` filter still allows opt-in anonymous access for build-time pre-fetch.
- **`outpost_geocode_user_agent` filter CRLF injection** — return value now validated (≤256 chars, no `\r\n\0`); falls back to default if hostile. (CWE-93.)
- **`outpost_companion_adapters` arbitrary class instantiation** — restricted to class names matching `Outpost_*_Adapter` regex. Belt-and-suspenders with the existing `is_subclass_of('Outpost_Companion_Base')` check; closes class-name allowlist sidestep through a hostile filter. (CWE-470.)
- **`outpost_csp` baseline preservation** — filter can no longer drop or weaken `default-src 'self'`, `frame-ancestors 'none'`, `object-src 'none'`, or `base-uri 'self'`. If a filter drops a required directive, the safe default is re-appended. (CWE-693.)
- **Geocode rate-limit secondary counter** — primary counter uses filterable `client_ip()`, but a hostile `outpost_geocode_client_ip` filter returning `uniqid()` per call would defeat throttling. New secondary counter keyed on raw `REMOTE_ADDR` that no filter can touch, with a higher cap to allow legitimate NAT traffic. (CWE-307.)
- **`OUTPOST_TRUST_FORWARDED_HEADERS` opt-in** — geocode + composer-config endpoints now default to `REMOTE_ADDR` for IP keying. CDN headers (`CF-Connecting-IP`, `X-Forwarded-For`) honored only when the constant is defined in `wp-config.php`. Without opt-in, attackers on non-CDN deployments can't spoof per-request to dodge the rate limit.
- **`me`-mismatch in IndieAuth callback** — `pwa/src/lib/auth-flow.ts` now verifies the authorization-server-attested `me` resolves to the same origin as the user-input `me`. New `AuthFlowError` code `me_mismatch`. Without this check, a hostile auth endpoint could issue a token claiming authority over a different identity. (CWE-287.)
- **Service worker honors `Cache-Control: no-store`** — `network_first()` now skips caching responses with `no-store`. Previously the auth-callback URL with consumed `code` could enter the SW cache and replay on back-button. (CWE-525.)
- **`is_safe_location_value` regex tightened** — no longer accepts `geo:lat,lon;param=value` parameter syntax. `geo_uri()` only emits the bare form, so the parameter branch was a future-renderer XSS sink with no current caller.

**Accessibility — Critical/Major fixes:**
- **Drawer focus trap** — `pwa/src/components/drawer.tsx` now traps Tab/Shift-Tab inside the modal. Without it, keyboard users tabbing forward from the last interactive element inside the drawer reached content underneath the scrim and silently exited the modal.
- **Live regions persistent in note/reply/photo modes** — same fix v0.1.58 applied to listen/life/recipe; previously the older modes still conditionally mounted their `role="alert"` and `aria-live="polite"` containers, which iOS VoiceOver misses. Now persistent containers with `hidden` toggling.
- **Drawer `aria-labelledby` ID collision** — title ID derived from drawer title text so multiple drawers (More options + Queue) can coexist without `id` duplication breaking AT label resolution.
- **Eat/Drink primary input required signaling** — visible `(required)` marker + `required` attribute on the food/drink-name input when `targetRequired: false`. AT and sighted users now know which field is required.
- **Article title (required) marker** — visible `(required)` span added; previously sighted users had no visual cue that `<input required>` was required since the browser tooltip is suppressed by mobile virtual keyboards.
- **`novalidate` on all 6 mode forms** — prevents iOS Safari's native validation bubbles from competing with Outpost's persistent live-region error display.
- **Removed `opacity` reductions on functional informational text** (`.outpost-card__lede`, `.outpost-char-counter`, `.outpost-term-picker__count`, `.outpost-new-chip span`, `.outpost-queue-inspector__source`, `.outpost-queue-banner__error`, `.outpost-geocode-result__coords`, `.outpost-geocode-attribution`, `.outpost-required`). Opacity reduction lowers contrast against unknown theme backgrounds below WCAG 1.4.3 4.5:1; visual de-emphasis now via `font-size` only.
- **Geocode result focus indicator** — explicit `outline: 2px solid` so focus stays visible even when the theme doesn't define `--outpost-result-bg-hover`. (WCAG 2.4.7 / 1.4.11.)
- **Manifest `orientation: "portrait"` → `"any"`** — locking installed PWAs to portrait violates WCAG 1.3.4.

**Performance — Critical/Major fixes:**
- **Photo blob URL leak** — `pwa/src/components/modes/photo-mode.tsx` cleanup useEffect captured `entries` at mount (empty array). 5 picked photos × abandon-and-tab-switch leaked ~20 MB of File-backed blob URL until page unload. Now tracked via `useRef` so cleanup sees the current list at unmount.
- **VoiceButton tear-down storm** — `pwa/src/components/voice-button.tsx` rebuilt the SpeechRecognition instance on every parent render because the effect dependency was `[onTranscript]` and callers passed inline arrows. Mid-utterance dictation cut off on iOS audio-session restart. Now the callback lives in a ref and the effect runs once per component lifetime.
- **Drop redundant `?ver=` on hashed bundle URLs** — Vite content-hashes JS+CSS filenames already; the version query was forcing re-fetch on every plugin version bump (and Outpost has shipped 60+ versions in active development). Token CSS still uses `?ver=` because it has a stable filename.

**WP.org compliance — Submission blockers:**
- **`readme.txt` Stable tag** — was 0.1.0 vs actual 0.1.58. Now matches.
- **`readme.txt` Tags** — 7 tags (cap is 5); trimmed to `indieweb, micropub, posse, pwa, syndication`.

**Architecture — Hard Contract:**
- **Drawer scrim color tokenized** — `pwa/src/styles/structure.css:.outpost-drawer-scrim` now uses `var(--outpost-scrim, rgba(0,0,0,0.5))`. Previous hardcoded `rgba(2, 48, 71, 0.5)` violated the Hard Contract by forcing a brand-violet scrim regardless of theme. New `--outpost-scrim` token added to both `pwa/src/styles/tokens.css` and `styles/outpost-tokens.css` (token parity check passes).

**Stale geocode results across variant switch** — `listen-mode.tsx` clears the geocode picker state when the variant changes; previously switching from Checkin to Listen and back showed the old result list.

OUTPOST_VERSION: 0.1.58 → 0.1.59.

### Fixed (multi-dimensional review remediation across security / a11y / perf)

Ran a four-agent parallel review of the v0.1.57 Post Kinds expansion (security, performance, accessibility, code quality). Several intersecting findings — particularly the Eat/Drink "submit always disabled" bug — were caught by both code-review and accessibility audits from different angles. All criticals and majors fixed in this patch.

**Critical** — Eat/Drink submit was unreachable:
- `pwa/src/components/modes/listen-mode.tsx` — `can_submit` was hardcoded to `!!target_url.trim()` and the URL `<input>` had a static `required` attribute. For variants where `targetRequired: false` (Eat / Drink), the food/drink name field is the required signal. Both gates now consult `config.targetRequired`. Without this fix, every Eat or Drink post was silently blocked at the browser-validation layer; AT users got no announcement of why.

**Major** — iOS VoiceOver missed live-region announcements:
- `listen-mode.tsx`, `life-mode.tsx`, `recipe-mode.tsx` — the `<div role="alert">` and `<p aria-live="polite">` were conditionally mounted only when status changed. iOS VoiceOver doesn't reliably announce content injected into a region that didn't pre-exist. Now rendered as persistent containers with `hidden` toggling visibility; announcements fire reliably across AT pairings.

**Major** — Geocode endpoint security hardening:
- `includes/class-geocode-endpoint.php` — IP rate limit split into authed (20/min) and unauthed (5/min). Bearer-presence-only callers can't burn the higher quota even if they spoof headers.
- `client_ip()` no longer trusts `CF-Connecting-IP` / `X-Forwarded-For` by default. New `OUTPOST_TRUST_FORWARDED_HEADERS` constant in wp-config.php opts in for sites legitimately behind a CDN. Without the opt-in, attackers on non-CDN deployments can't spoof per-request to dodge the rate limiter.
- Same hardening mirrored to `class-composer-config-endpoint.php`'s `client_ip()`.
- Filterable via new `outpost_geocode_client_ip` for custom proxy setups.
- HTTP timeout 5 s → 3 s, matching `class-preview-endpoint.php`. Faster failure on slow networks.

**Major** — Required-field signaling no longer reduces contrast:
- `pwa/src/styles/structure.css` — `.outpost-required` no longer applies `opacity: 0.75`. Opacity reduction was at risk of dropping informational text below WCAG 1.4.3 4.5:1 against arbitrary theme backgrounds. Visual de-emphasis now done via `font-size` only.

**Minor** — Geo URI regex tightened:
- `pwa/src/lib/url-validation.ts` — `is_safe_location_value` no longer accepts `geo:lat,lon;param=value` parameter syntax. Outpost's `geo_uri()` only emits the bare `geo:lat,lon` form, so the parameter branch was a future-renderer XSS sink with no current caller. Closed.

**Minor** — Recipe duration step:
- `recipe-mode.tsx` — duration `<input type="number">` step changed from 5 to 1. The 5-minute increment broke users who wanted to enter 7 minutes via the stepper widget and confused screen readers ("step 5"). Submit handler still rounds via `Math.round`.

**Minor** — Geocode result focus indicator:
- `structure.css` — explicit `outline: 2px solid var(--outpost-focus, currentColor)` on `.outpost-geocode-result:focus-visible`. Previously focus visibility depended on the theme defining `--outpost-result-bg-hover`; missing token meant invisible focus. WCAG 2.4.7 / 1.4.11.

**Minor** — Tab list horizontal scroll:
- `structure.css` — 7 tabs were wrapping to two rows on 360 px phones, breaking the visual tab→panel connection. Now `flex-wrap: nowrap; overflow-x: auto; scroll-snap-type: x proximity`. Single horizontal-scroll row, snap-aligned per tab.

**Minor** — Stale geocode results across variant switch:
- `listen-mode.tsx` — `useEffect` clears `geo_query` / `geo_results` / `geo_error` on variant change. Previously, switching from Checkin to Listen and back showed the old result list.

### Added (test coverage for `minutes_to_iso8601_duration`)

- `pwa/src/components/modes/recipe-mode.test.tsx` — 9 vitest cases covering zero, negative, NaN, Infinity, sub-hour, exactly-one-hour, whole hours, mixed hours+minutes, fractional rounding. The function is small but the branches are easy to break in a refactor.

### Outstanding (deferred to next session)

The reviews surfaced larger refactors not done tonight:
- **Hook extraction (`usePostSubmitter`)** — life/recipe/listen/reply/note all reproduce ~40 lines of submit-handler boilerplate. Not done because the extraction is non-trivial and the current code works. ~200 duplicated lines across 5 files.
- **`HEntryProperties` discrimination** — currently a 30-field flat bag with no shape constraints. Worth typing as `HEntryBase & (NoteShape | ReplyShape | RecipeShape | …)` once Phase F companion adapters start touching properties.
- **Component tests for `LifeMode` and `RecipeMode`** — the duration helper is now tested but the form components themselves aren't. The reply-mode test pattern is the template.
- **Eat/Drink `location` collision sanity check** — the eat post puts food name in `eat-of` and venue URL in `location`. Confirm with one staging post per kind that Post Kinds renders this without conflict against existing checkin patterns.
- **`personLabel` / `personProperty` rename** — the metaphor stretches at Eat/Drink ("What did you eat?"). A discriminated union for the primary input shape (`{ kind: 'author'|'place'|'subject', label }`) would read more honestly.

OUTPOST_VERSION: 0.1.57 → 0.1.58.

### Added (12 Post Kinds parity additions across 3 tabs + 2 new tabs)

Outpost now covers the full breadth of the Post Kinds plugin's vocabulary. Every kind that maps cleanly to a single h-entry shape has a UI; the structural ones (Recipe) get their own form.

**Doing tab — extended from 5 variants to 9:**
- New: **Game** (sibling of Play, distinct post-kind label).
- New: **Jam** (sibling of Listen, distinct post-kind label).
- New: **Eat** — Post Kinds `eat-of` (food name); optional venue URL or `geo:lat,lon`.
- New: **Drink** — Post Kinds `drink-of` (drink name); same optional location shape.
- Existing variants gained per-kind fields: **Listen / Jam → Artist**, **Watch → Director**, **Read → Author + Reading status (To read / Currently reading / Finished) + Rating**, **Play / Game → Rating**, **Listen / Watch / Read / Jam → Rating** (1–5 numeric).

**Reply tab — extended from 6 variants to 9:**
- New: **Wishlist** — `wishlist-of` (item URL).
- New: **Tag** — `tag-of` (URL being tagged); pairs with categories.
- New: **Issue** — `issue-of` (project URL); content required.

**New "Life" tab — content-only post kinds:**
- **Mood** → h-entry `mood`.
- **Weather** → h-entry `weather`.
- **Exercise** → h-entry `exercise`.

Each variant takes a primary text field (the property value) plus an optional `content` body. No URL; these are personal-state posts. Tab uses the same WAI-ARIA tabs / radio-variant pattern as Doing.

**New "Recipe" tab — structured h-recipe form:**
- Title (required), Ingredients (required, one per line → array), Instructions (required, one per line → array), Yield, Total time (entered as minutes, posted as ISO 8601 duration `PT45M`), Notes/story.
- `minutes_to_iso8601_duration` helper handles minute → ISO conversion client-side because Post Kinds + h-recipe themes expect ISO format.

**Composer-tabs structure:** 5 tabs → 7 tabs (added Life and Recipe before About). All keyboard navigation, roving tabindex, wrap-around still work; tests updated to assert the seven-tab order. `ModeId` union extended; `QueueEntry.source` extended with `'life'` and `'recipe'` so offline-queue replays survive a tab restart.

**HEntryProperties additions:** `read-status`, `author`, `rating`, `mood`, `weather`, `exercise`, `eat-of`, `drink-of`, `wishlist-of`, `tag-of`, `issue-of`, `ingredient` (string array), `instructions` (string array), `yield`, `duration`. All optional; existing posts unaffected.

**Listen-mode VariantConfig refactored** to a feature-flag table (`hasReadStatus`, `hasRating`, `hasTitle`, `hasGeocode`, `personLabel`, `personProperty`, `targetRequired`). Adding a future variant is now a single VARIANTS row plus a one-line VARIANT_ORDER append; the form renderer is uniform.

**Bundle impact:** 90.66 KB → 103.09 KB JS; 26.99 KB → 29.43 KB gzipped. +2.4 KB gzipped for two new mode components plus the variant-config expansions. Within the 40 KB Phase C budget.

OUTPOST_VERSION: 0.1.56 → 0.1.57.

### Added (Photo title + body, Watch title + body, Checkin OSM lookup)

Three field-level enhancements to the Photo, Watch, and Checkin post kinds based on Post Kinds plugin parity. The h-entry properties Outpost was sending didn't include `name` (title) for these kinds, even though most actual posts on the IndieWeb want one.

- **Photo and gallery posts** — new "Title" input above the existing caption field. Maps to h-entry `name`. Caption field's label changed from "Caption" to "Body" since it's the longer narrative text now that there's a title above it.
- **Watch variant in the Listen-group tab** — new "Title" input below the URL field (e.g., "The Bear S2E3"). Maps to h-entry `name`. Body label updated for consistency.
- **Checkin variant — OpenStreetMap Nominatim lookup.** New `<details>` panel under the place name field with a search input. Type a query (e.g., "big bend national park"), tap Search, pick a result. The URL field auto-fills with a `geo:lat,lon` URI per RFC 5870, the place name fills with the OSM display name. Both editable before posting.

### Added (`/wp-json/outpost/v1/geocode` REST endpoint)

Server-side proxy to Nominatim that handles the parts a browser can't:

- Sets a descriptive `User-Agent` per Nominatim usage policy (browsers can't customize this; the policy effectively requires server-side proxying).
- Caches results in transients keyed by query, 24-hour TTL (Nominatim asks for aggressive client caching).
- Per-user / per-IP rate limit at 20 req/min — tighter than `/preview` because Nominatim's own policy is 1 req/sec.
- `User-Agent` is filterable via `outpost_geocode_user_agent` so site admins can add a contact email.
- Permission shape mirrors `/preview`: bearer-or-cookie auth with `outpost_geocode_permission` filter override.
- Response shape: `{ results: [{ lat, lon, displayName, type }], cached: bool, attribution: string }`. Attribution string ("Data © OpenStreetMap contributors") is rendered in the result list per OSM licensing.

### Added (`is_safe_location_value` URL validator + `geo_uri` helper)

The Checkin variant accepts both http(s) URLs and `geo:lat,lon` URIs. New `is_safe_location_value` in `pwa/src/lib/url-validation.ts` wraps the existing http check and adds an RFC 5870 regex match. New `geo_uri(lat, lon)` helper in `pwa/src/lib/geocode.ts` produces 5-decimal-place URIs (~1.1 m precision).

OUTPOST_VERSION: 0.1.55 → 0.1.56.

### Fixed (Tolerate missing Location header on Micropub success)

After v0.1.54 unblocked posting, smoke-testing the multi-photo gallery surfaced a different bug: the WordPress Micropub plugin returned 201 Created but no `Location` response header for the gallery post. Outpost was throwing `no_location` and rendering a failure banner even though the post was on the server. The Micropub spec says servers MUST return `Location` on success, but the spec violation isn't worth losing a successful post over.

- **`PostNoteResult.location`** — now optional (`location?: string`). When the server returns 201/202 without a `Location` header, `post_h_entry` returns `{}` instead of throwing.
- **All four mode files** (note, reply, photo, listen) — render "Posted successfully." without a clickable link when `result.location` is missing. Conditional spread on `setStatus({ kind: 'posted', ... })` to satisfy `exactOptionalPropertyTypes`.
- **`upload_media`** still throws `no_location` on missing Location — uploads MUST return the URL because subsequent `post_h_entry` calls reference it via the `photo` property. There's no graceful fallback for that path.
- **Test updated** to assert the new `{}` shape on missing Location instead of the old throw. 163 tests still passing.

OUTPOST_VERSION: 0.1.54 → 0.1.55.

### Fixed (Send access_token in body/query as well as the Authorization header)

After v0.1.53 the cookie was gone from Micropub requests but the 403 persisted. The remaining suspect is the `Authorization` header itself: some managed-WP hosts (GoDaddy among them on certain configurations) don't forward `HTTP_AUTHORIZATION` to PHP via Apache's `mod_rewrite`. When that happens, `$_SERVER['HTTP_AUTHORIZATION']` is empty, the IndieAuth plugin sees no bearer, and Micropub returns the same `forbidden / Unauthorized` shape — indistinguishable from auth failures with other root causes.

The Micropub spec explicitly allows the bearer in either the `Authorization` header OR an `access_token` form/query parameter. Sending both is belt-and-suspenders; servers that get both prefer the header (per spec) and ignore the body copy.

- **`post_h_entry`** — `access_token` appended to the URL-encoded body.
- **`upload_media`** — `access_token` appended to the multipart `FormData`.
- **`discover_media_endpoint`, `discover_syndication_targets`** — `access_token` query parameter alongside the `q=` parameter.
- The `Authorization: Bearer …` header still rides along on every request, so the fix is non-destructive: header-stripping hosts get the body; non-stripping hosts ignore the body copy.

OUTPOST_VERSION: 0.1.53 → 0.1.54.

### Fixed (Omit cookies on Outpost's bearer-authenticated fetches)

The v0.1.52 scope fix didn't resolve the Micropub 403. Web Inspector capture revealed the actual cause: when the user is logged into wp-admin in the same Safari, every same-origin fetch from `/post/` carries the `wordpress_logged_in_*` cookie alongside the `Authorization: Bearer …` header. WordPress core's `rest_cookie_check_errors` detects the cookie session, requires an `X-WP-Nonce` header (which Outpost doesn't have — bearer auth doesn't use nonces), errors out, and the cookie-path failure cascades into unsetting the bearer-resolved user. By the time the Micropub plugin calls `is_user_logged_in()`, no user is set, and it returns `{"error":"forbidden","error_description":"Unauthorized"}` with status 403.

Quill posts succeeded all along because Quill is at `quill.p3k.io` — cross-origin, so the cookie never tagged along. Same Outpost code, different origin, different result.

- **`pwa/src/lib/micropub.ts`** — added `credentials: 'omit'` to all five fetch calls (`discover_micropub_endpoint`, `post_h_entry`, `discover_media_endpoint`, `discover_syndication_targets`, `upload_media`). Bearer is the only auth signal Outpost needs; cookies were never wanted there.
- **`pwa/src/lib/indieauth.ts`** — same treatment for `discover_endpoints` and `exchange_code_for_token`. Sign-in already worked for users not currently logged in to wp-admin; the fix prevents a future regression for the dual-auth case.
- The two intentional `credentials: 'include'` cases stay (`composer-config.ts`, `preview.ts`) — those endpoints accept cookie auth as a deliberate fallback.

OUTPOST_VERSION: 0.1.52 → 0.1.53.

### Fixed (Add `profile` to the IndieAuth default scope)

After v0.1.51 the bundle loaded cleanly but Micropub still returned 403 on every post attempt. Quill (an independent IndieAuth client) posted successfully against the same staging install at the same time, proving IndieAuth + Micropub plugins were healthy. Comparing tokens revealed the gap: Quill requested `create profile update media` and got a fully-resolved token; Outpost requested `create update media` (no `profile`) and the WordPress IndieAuth plugin couldn't fully resolve the bearer to a `WP_User`, so the Micropub plugin's `mp-author` resolution rejected the request as forbidden.

- **`pwa/src/lib/auth-flow.ts` `DEFAULT_SCOPE` is now `'create profile update media'`.** Matches Quill's working request shape; `profile` lets the IndieAuth plugin's `authenticate` filter materialise the full user identity from the bearer.
- The `scope` parameter on `begin_login()` is still overridable, so callers (and future settings UI) can request a narrower or broader scope.
- After deploy, users must sign out + back in via the orange banner button to mint a fresh token with the `profile` scope. Old tokens stay valid for endpoints that don't need full identity resolution but will keep failing Micropub posts until rotated.

OUTPOST_VERSION: 0.1.51 → 0.1.52.

### Fixed (Bundle CSS + JS URLs gain `?ver=OUTPOST_VERSION` cache-bust)

After v0.1.50 fixed the auth issue, the composer rendered with iOS native defaults instead of brand styling — the bundled CSS file (`index-CHHfkJsk.css`) was either not loading or returning a corrupted cached response. Cloudflare's edge cache had locked onto a stale cache entry for the file's hashed URL.

- **`<link rel="stylesheet">` (bundle CSS), `<link rel="modulepreload">`, and `<script type="module" src="…">` (bundle JS) all now have `?ver=OUTPOST_VERSION` appended.**
- Vite content-hashes filenames already, but the version query adds a second invalidation axis (full URL uniqueness): every plugin version forces edge caches to re-fetch from origin even if the content hash hasn't changed.
- Same trick already applied to the server-rendered `outpost-tokens.css` link in v0.1.46. Now consistent across all asset URLs the shell emits.

OUTPOST_VERSION: 0.1.50 → 0.1.51.

### Fixed (Override `rest_authentication_errors` for the composer-config route)

Direct visit to the composer-config URL on staging returned `{"code":"rest_forbidden","data":{"status":401}}` even after making the endpoint anonymous-readable. Diagnosis: a security plugin (Wordfence / "Disable REST API" / a `functions.php` snippet) had added a global `rest_authentication_errors` filter that rejects any anonymous REST request site-wide, **before** the per-route permission_callback gets called.

- **`Outpost_Composer_Config_Endpoint::allow_anonymous_for_self()`** — runs at filter priority 999 (after every other plugin's hook) and clears any error result when the request URI is for the composer-config route. Strictly scoped: never affects `rest_authentication_errors` decisions for any other endpoint.
- Detects both standard URI shapes: `/wp-json/outpost/v1/composer-config` AND legacy `?rest_route=/outpost/v1/composer-config`.
- Other plugins' hardening of `/wp-json/wp/v2/users` and similar sensitive routes stays intact — we only opt out for the one route we own.
- Filterable indirectly via `outpost_composer_config_permission` if a site needs to lock the composer-config back down.

OUTPOST_VERSION: 0.1.49 → 0.1.50.

### Changed (Composer-config endpoint now anonymous-readable)

After several rounds of auth fallbacks (cookie credential, is_user_logged_in fallback, bearer-header presence, query-string token) the staging environment continued to return errors despite the bearer being valid for actual posting via Micropub. The auth complexity wasn't worth the security benefit because the payload itself is non-sensitive.

- **`/wp-json/outpost/v1/composer-config` is now readable anonymously.** Payload is companion plugin status, public taxonomy terms (already exposed in `/?taxonomy=...` archives and `/wp-json/wp/v2/categories`), the Bridgy host map (a public spec), the XFN spec list (a public spec), and site-wide composer settings. Equivalent to what WordPress's own `/wp-json/wp/v2/types` and `/wp-json/wp/v2/categories` expose anonymously by default.
- **Filter `outpost_composer_config_permission` still works** for sites that want to restore auth gating. Filter receives `$allow = true` and any callback returning `false` denies the request.
- **Rate limiting now keys on user-id when logged in, IP when anonymous.** Prevents anonymous abuse without depending on auth. IP detection honors `CF-Connecting-IP` (Cloudflare) and `X-Forwarded-For` (other CDNs), falling back to `REMOTE_ADDR`. Still 600 req/min/key.
- **`has_bearer_header()` helper deleted** — no longer needed since we don't gate on bearer presence anymore.
- The preview endpoint (`/wp-json/outpost/v1/preview`) keeps its existing auth (logged-in OR bearer-present) because it scrapes user-supplied URLs and anonymous access there could be abused for SSRF reconnaissance.

### Fixed (Per-request timestamp cache-bust + rate limit bump)

The staging environment has a known limitation — the GoDaddy/Cloudflare partnership only exposes a "Purge Everything" button for the production cache, not for the staging mirror. So when staging Cloudflare caches an error response (e.g. a stale 429), it stays cached until natural TTL expires. The fix has to come from the client side.

- **Every composer-config and preview request now appends `_t=<Date.now()>` to the URL**, alongside the `_o_token` query param. Each request gets a unique URL → Cloudflare cache miss every time → request always reaches origin. Critical for environments where the edge cache can't be purged independently of production.
- **Rate limit raised from 300/min to 600/min** (10/sec sustained). The earlier limits were too tight for active debugging cycles. 600/min still blocks pathological abuse — that's a sustained 10 req/sec, no real user produces that pattern.

### Added (Cache-layer documentation + wp-cli flush script)

- **`docs/CACHE-LAYERS.md`** — comprehensive doc covering the four-layer cache stack on managed-WP hosts (object cache → CSS/JS minifier → page cache → CDN edge). Symptom-to-layer table. Order to flush in (innermost outward — outer repopulates from inner; wrong order means flushed inner gets re-staled). Defensive patterns Outpost uses (per-user `Cache-Control: no-store`, asset versioning via `?ver=`, SW cache-name versioning, no inline-script nonces).
- **`bin/flush-caches.sh`** — wp-cli script that runs every available cache flush in inner-to-outer order: object cache → transients → Outpost rate-limit transients → rewrite rules → Perfmatters → WP Rocket → Autoptimize → LiteSpeed → GoDaddy MWP → WP Engine. Cloudflare API purge runs at the end when `CLOUDFLARE_ZONE_ID` + `CLOUDFLARE_API_TOKEN` env vars are set; otherwise skipped (use the GoDaddy admin UI for that layer).
- Each cache-flush command is wrapped so missing optional plugins don't fail the script — only real failures (DB unreachable, etc.) surface. Idempotent; safe to run repeatedly.
- Usage: `bin/flush-caches.sh` for local; `bin/flush-caches.sh --url=https://example.com` for remote via wp-cli aliases or SSH.

### Fixed (Diagnosed + fixed three Cloudflare-edge issues from staging Web Inspector)

Web Inspector triage revealed three concrete problems that the rate of debugging refreshes amplified.

- **Composer-config rate limit raised from 60/min/user to 300/min/user.** Debug refreshes + auth-callback redirects + share-target intake reloads can stack 60 calls in a minute easily; 300 (5/sec sustained) is still defensive against pathological abuse but stops blocking real use.
- **CSP nonce mismatch under edge caching → SW registration moved out of the inline `<script>`.** Cloudflare caches the shell HTML body while CSP regenerates per request — the cached nonce in the inline tag stops matching the per-request CSP header, so the inline script gets blocked. The fix: move SW registration into the bundled `index.tsx` (which loads via `<script type="module" src="…">` and matches CSP `script-src 'self'`). Inline `<script>` is gone from the shell. CSP now reads `script-src 'self'` (no nonce — no inline scripts to nonce).
- **Cloudflare auto-minified `outpost-tokens.css` was serving stale values** (file `4204941ad64d.outpost-tokens.min.css`). The shell's `<link>` to the token file now appends `?ver=OUTPOST_VERSION`. Cloudflare treats query-string-distinct URLs as separate cache entries, so each plugin version forces a fresh fetch and the auto-minifier regenerates the bundle with current values. Solves the "buttons appearing orange because token file is stuck on a previous build" symptom.

OUTPOST_VERSION: 0.1.45 → 0.1.46.

### Fixed (DS polish — outer margins, primary-button hardening, header collapse)

- **`.outpost-composer` now has outer padding** (1rem inline + 1rem block-start) and `max-inline-size: 40rem` centered. Content no longer hugs the viewport edge on mobile, and reads at a comfortable measure on desktop.
- **`.outpost-button` (primary)**: explicit hard-coded russian-violet (`#241c4a`) and white (`#ffffff`) as ultimate fallbacks at the end of the var() chain. Defends against service-worker caches serving stale `outpost-tokens.css` from the brief DS-1 neutral-defaults era — the token chain still resolves first; the literal is the safety net for edge-cached clients. Same for `.outpost-button--secondary` (prussian-blue text, glaucous border).
- **`.outpost-composer__header:empty { display: none }`** — the empty header row above the tab strip (when the queue is empty and `QueueBadge` returns null) no longer reserves vertical space.

### Fixed (Phase H hotfix 4 — query-string token fallback for managed-WP hosts)
- **Client now sends the bearer via `?_o_token=<token>` query param AND via the standard `Authorization` header** for both composer-config and preview endpoints. Managed-WP hosts (GoDaddy, certain WP Engine configs) strip the `Authorization` header before it reaches PHP, which is why bearer-only auth has been failing on Courtney's staging despite the bearer being valid.
- **Server reads from `$_GET['_o_token']` as a fallback** in the `has_bearer_header()` permission gate. Sanitized via `is_string` check; the value is only used as a presence signal (we don't validate the token's authenticity, same trade-off as hotfix 3).
- The query-string token is annotated with `phpcs:ignore WordPress.Security.NonceVerification.Recommended` because the request itself isn't mutating state — it's a permission-gate signal, not a CSRF-relevant action.

### Fixed (Phase H hotfix 3 — accept bearer-header presence as a third auth path)
- Even after relaxing the permission check to accept any logged-in user, the IndieAuth plugin's bearer translation isn't firing for Outpost-namespaced routes on Courtney's staging install AND the user has no wp-admin cookie session in iPhone Safari. Three auth paths now valid: `current_user_can('edit_posts')` (cookie or full bearer translation) OR `is_user_logged_in()` (some IndieAuth setups translate to user_id but don't pass cap through) OR **the request carries an `Authorization: Bearer <token>` header** (this branch unblocks the iPhone-bearer-only case).
- Security trade-off: we don't validate the bearer ourselves. The composer-config payload is non-sensitive (companion plugin status, public taxonomy terms, site settings — same info wp-admin shows to any read-cap user). The preview endpoint already rate-limits (30 req/min) and applies SSRF defenses + Content-Type allowlist + script stripping on output, so unverified bearer access is bounded. If the bearer is genuinely invalid, the user can't post via Micropub anyway, so reading composer-config gets them nothing useful.
- Filterable via `outpost_composer_config_permission` and `outpost_preview_permission` for sites that want to enforce stricter checks (e.g. always require `edit_posts`).
- Reads from `$_SERVER['HTTP_AUTHORIZATION']` AND `REDIRECT_HTTP_AUTHORIZATION` (FastCGI configs strip the standard header on some hosts).

### Fixed (Phase H hotfix 2 — relaxed permission on Outpost REST endpoints)
- **Permission check on `/wp-json/outpost/v1/composer-config` and `/wp-json/outpost/v1/preview` now accepts any logged-in user**, not just `edit_posts`. The composer-config payload is non-sensitive (companion plugin status, public taxonomy terms, the Bridgy host map, the XFN spec list, site-wide settings — same info `wp-admin/plugins.php` shows to anyone with `read` cap), and the preview endpoint already rate-limits + sanitizes output.
- Two paths now pass: `current_user_can('edit_posts')` (cookie auth or full IndieAuth bearer translation) OR `is_user_logged_in()` (some IndieAuth plugin builds translate the bearer to user_id but don't pass through the `edit_posts` cap; this fallback catches them).
- Filterable via `outpost_composer_config_permission` and `outpost_preview_permission` for site admins who want stricter (or more permissive — e.g. anonymous in dev) behavior.
- This unblocks the "Couldn't load companion options" banner on iPhone Safari, where the user has a valid IndieAuth bearer but no wp-admin cookie session and the plugin's `determine_current_user` filter doesn't cover Outpost-namespaced routes.

### Fixed (Phase H hotfix — cookie-credential fallback for Outpost REST endpoints)
- **`fetch_composer_config` and `fetch_preview` now send `credentials: 'include'`** so wp-admin login cookies authenticate the request when the IndieAuth plugin's bearer-to-user translation hasn't fired for our Outpost-namespaced routes. Same-origin only — never leaks cookies cross-origin.
- Diagnosis: the WordPress IndieAuth plugin's `determine_current_user` filter is path-scoped on some installs (covers `/wp-json/micropub/*` but not `/wp-json/outpost/*`). When the plugin doesn't translate the bearer for our routes, `current_user_can('edit_posts')` returns false and the endpoint 401s — even with a valid token. Cookie fallback works because the user is logged into wp-admin in the same browser.
- Two paths now authenticate the request: bearer (when IndieAuth's middleware covers the route) AND cookie (when admin session is active). Both succeed with `current_user_can`. Failure happens only when neither is available — which is also the only case where the user genuinely shouldn't be authenticated.

### Added (Session H — site settings + onboarding intro)

- **`Outpost_Settings`** — site-wide preferences via the WordPress Settings API. Single option `outpost_settings` (array) covering:
  - `bridgy_auto_suggest` (bool, default true) — whether the composer surfaces the "Suggested (from target URL)" Bridgy chip when reply target host matches a known silo.
  - `default_post_variant` (string, default 'article', enum 'note'/'status'/'aside'/'article'/'quote') — which variant the Post tab opens to on every fresh composer load.
  - `default_post_format_inference` (bool, default true) — controls the C5 Post-Format auto-inference bridge (declared but not yet wired into the bridge's gate; F2 stretch).
- **Settings form rendered on the existing Outpost admin page** (Tools → Outpost menu) below the bookmarklet generator, separated by `<hr>`. Capability gate: `manage_options`. Sanitized via `Outpost_Settings::sanitize` (variant whitelisted; checkboxes coerced to bool; unknown values fall back to defaults).
- **Composer-config endpoint** now returns `siteSettings: { bridgyAutoSuggest, defaultPostVariant }`. TypeScript `ComposerConfig` extended with the `SiteSettings` interface.
- **NoteMode honors `siteSettings.defaultPostVariant`** as the initial variant, with precedence: share-target intake > site-admin default > hard-coded 'article'.
- **MorePanel honors `siteSettings.bridgyAutoSuggest`** — when false, the Bridgy auto-suggest chip never renders even on matching hosts.
- **Onboarding intro card** added to the install-prompt page (rendered when IndieAuth or Micropub is missing). Welcomes the user with what Outpost is + a one-paragraph POSSE primer before the "Install [plugin]" call to action. Inline CSS in the page (no Vite bundle, since the bundle isn't available pre-install).

### Added (Session C2b — multi-photo gallery support)

- **PhotoMode now accepts multiple photos.** `<input type="file" multiple>` lets the user pick a batch in one tap. Each picked file becomes a `PhotoEntry` in a list with its own thumbnail, alt-text textarea, decorative toggle, remove button, and reorder controls. Picking again appends — doesn't replace — so the user can build a gallery from multiple picker invocations.
- **Per-photo alt text** required by default. Each entry's submit gates on either a non-empty alt or an explicit Decorative toggle. Decorative entries submit `alt=""` per the WCAG / Hard Contract convention for purely-visual images.
- **Reorder via Move up / Move down buttons** at the array boundaries. Drag-and-drop on mobile is finicky and inconsistent across browsers; explicit buttons work everywhere and have clear `aria-label`s for screen readers.
- **Submit pipeline**: every photo goes through `process_photo` (canvas downscale + EXIF strip + JPEG re-encode) in sequence before any upload starts, so a failing photo doesn't leave half-uploaded media stranded. Each processed blob then uploads to the Micropub media endpoint sequentially with progress reported as `Uploading N of M…` in the submit-button label. Then a single `post_h_entry` posts with `photo[]` (array of media URLs in gallery order) + `mp-photo-alt[]` (parallel alt-text array).
- **Single-photo posts retain the string shape** for `photo` and `mp-photo-alt` (back-compat with sites that don't yet handle array form).
- **`HEntryProperties.photo` and `mp-photo-alt` types extended** to `string | string[]`.
- **Auto-format inference** (already in the C5 bridge) picks `image` for single photos, `gallery` for arrays length > 1. No bridge changes needed.
- New CSS surfaces: `.outpost-photo-list`, `.outpost-photo-list__item` (responsive 2-col → 3-col grid at ≥ 40 rem), `.outpost-photo-list__thumb`, `.outpost-photo-list__fields`, `.outpost-photo-list__actions`.
- Mode title flips between "Photo" and "Gallery" based on entry count. Submit button label flips between "Post photo" and "Post gallery."

### Changed (Session DS-3b — queue badge + visible config-error banner)

- **Queue banner replaced with `QueueBadge`** in the composer header. Compact button showing count of queued offline posts; tap to open a Drawer with per-entry retry/dismiss controls. Per Design System Section 5.26. Auto-flush triggers (browser `online` event + first mount) preserved from the prior banner. The full-width banner above the tab strip is gone.
- **`pwa/src/components/queue-banner.tsx` deleted** — replaced by `queue-badge.tsx`.
- **New `outpost-composer__header` row** above the tab strip — right-aligned, hosts the queue badge + future global affordances (settings, account info).
- **Visible config-error banner** when `fetch_composer_config` fails. Distinguishes `unauthorized` (token expired — most common cause of "I can't see Yoast / categories / tags / XFN options") from `fetch_failed` (network unreachable). Includes a "Sign out + back in" button that calls `clear_token()` + reloads. Replaces the previous silent `console.warn` so users have a clear path to recovery instead of wondering why companion-gated fields disappeared.

### Changed (Session DS-3a — drawer pattern for More options)

- **`pwa/src/components/drawer.tsx`** — Drawer primitive per Design System 4.9 + 5.25. Slides up from the bottom of the viewport. Used by every composing mode for the More options pull-out (was a `<details>` panel inline).
- **Drawer behavior**: scrim covers the page and taps it to close; Esc closes; focus moves into the drawer on open (first focusable element) and returns to the trigger on close; body scroll locks while open. ARIA: `role="dialog"`, `aria-modal="true"`, `aria-labelledby` points at the header title. Slide animation gates on `prefers-reduced-motion: no-preference` — instant when reduced-motion is on.
- **MorePanel internal change**: dropped the outer `<details>`/`<summary>` wrapper. The panel now renders its content directly so the Drawer (which already handles open/close + animation + scrim) doesn't double-wrap.
- **Each mode** (Post, Reply, Photo, Doing) gains a `[More options]` button in the form-actions row. Tap to open the drawer with the existing chip-pickers, Yoast field, XFN picker, and syndication chips. Mode-specific behavior preserved (Reply passes `xfnTargetUrl`, Listen does too).
- New CSS surfaces: `.outpost-drawer-scrim`, `.outpost-drawer`, `.outpost-drawer__header`, `.outpost-drawer__title`, `.outpost-drawer__body`. Both transition rules gate on `prefers-reduced-motion`.
- **Deferred to DS-3b**: Toast region for post-publish success messages (currently still inline), queue badge in composer header (currently still a full-width banner).

### Changed (Session DS-2 — brand palette restored + logical-property audit + char counter)

- **Brand palette restored under the DS-1 taxonomy.** DS-1 briefly shipped fully-neutral defaults (transparent / currentColor / Canvas) per the strictest reading of the design law. That made the composer "disappear" but stripped the link/button visual identity on real-world deploys. This commit restores Courtney's brand colors as the working out-of-box defaults under the new DS-1 token names — themes can still override every token, and structural tokens (space, radius, shadow, animation) stay aligned.
- **Verified WCAG ratios on the brand palette**: prussian-blue text on white = 13:1, white on russian-violet = 13:1, prussian-blue on light-orange = 9:1, cerulean focus on white = 7:1.
- **Logical-property audit on `pwa/src/styles/structure.css`.** Every `padding-{top,bottom,left,right}` → `padding-{block,inline}-{start,end}`. Every `margin-*` likewise. Every `border-{top,bottom}` → `border-block-{start,end}`. RTL layouts mirror automatically without an `html[dir="rtl"]` selector chain. Comment-block references to physical properties (e.g. the safe-area-inset-bottom note) stay as-is.
- **Char counter component** (`pwa/src/components/char-counter.tsx`) per Design System 5.27. Renders below textareas. `aria-live="polite"` for changes, threshold-gated announcements (only narrates when ≤50 chars remaining, then on each integer change down to 0; over-limit announces "N over the limit"). Counts codepoints (`[...value].length`), not bytes — emoji + non-BMP chars count correctly. Visible character count updates every keystroke; the polite live region updates only at thresholds so screen readers don't drown the user.
- **Char counter integrated** into Note + Reply textareas. Limit comes from syndication selection: when `mp-syndicate-to[]` includes the Bridgy → Twitter publish target, limit = 280. Otherwise no limit shown (just the count).
- New CSS surfaces: `.outpost-visually-hidden` (standard sr-only recipe — used by the char counter live region and other ARIA-only labels), `.outpost-char-counter`, `.outpost-char-counter--over`.
- Status palette filled in per the DS-1 spec: `--outpost-success-{bg,fg,border}` (soft green band, prussian-blue text 9:1+), `--outpost-warning-border` and `--outpost-info-border` get visible color values (selective-yellow and cerulean) instead of the previous `currentColor` fallback.

### Added (Session G — security headers + rate limit on composer-config)

Phase G's first batch: security headers on the composer shell + per-user rate limit on the config endpoint. Token storage doc + URL validation are already in good shape from prior phases (B0a #9, B2 SSRF defenses, `is_safe_http_url` covers Reply / Doing / Photo paths); this commit adds the perimeter hardening.

- **Content-Security-Policy** on every HTML response from `Outpost_PWA_Shell::send_html_header()`. Directive set:
  - `default-src 'self'`
  - `script-src 'self' 'nonce-<per-request>'` — Vite outputs plain ES modules (no eval); the one inline script (SW registration) gets a per-request UUID nonce.
  - `style-src 'self' 'unsafe-inline'` — the shell has inline critical CSS; bundled CSS is from 'self'.
  - `img-src 'self' data: blob: https:` — photo previews use blob URLs; uploaded media URLs come from the user's media endpoint and can be cross-origin.
  - `connect-src 'self' https:` — Micropub endpoint discovery and the user's "me" URL fetch can be cross-origin.
  - `font-src 'self' data:`
  - `frame-src 'none'`, `frame-ancestors 'none'` — clickjacking + iframe-embed defense.
  - `form-action 'self'`, `base-uri 'self'`, `object-src 'none'`, `upgrade-insecure-requests`.
- **Filter `outpost_csp`** lets sites extend (e.g. allow analytics origin, embed CDN). Signature: `(string[] $directives, string $nonce) => string[]`.
- **`X-Frame-Options: DENY`** — same intent as `frame-ancestors 'none'` for older browsers.
- **`X-Content-Type-Options: nosniff`** — prevents MIME-confusion attacks.
- **`Referrer-Policy: strict-origin-when-cross-origin`** — leaks only the origin (not full URL) on cross-origin requests.
- **`Permissions-Policy`** on the shell:
  - `microphone=(self), camera=(self)` — D4 voice and Photo file picker need these; same-origin only.
  - `geolocation=(), payment=(), usb=(), midi=(), magnetometer=(), gyroscope=(), accelerometer=()` — disabled. Composer never uses them; a compromised dependency can't quietly turn them on.
- **Per-user rate limit on `/wp-json/outpost/v1/composer-config`** — 60 req/min/user (more permissive than preview's 30/min since composer mounts pull on every fresh load). Returns 429 with `Retry-After: 60` on exceed. Transient-keyed by user ID per the preview-endpoint pattern.
- **Test bootstrap** gains `wp_generate_uuid4` stub so PWAShellTest's render assertions resolve the per-request nonce without network ceremony.

### Added (Session F — companion adapter classes + registry)

Phase F formalizes the C5 bridges into the adapter contract A1 #4 specified. The bridges in `class-micropub-bridges.php` keep their behavior; the new adapters provide the inventory + capability listing the composer + admin code can ask against.

- **Seven concrete adapters**, one per optional companion plugin Outpost knows about — each in its own file under `includes/companions/`:
  - `Outpost_Post_Kinds_Adapter` — capability slugs for each Post Kind (`post-kinds.listen`, `post-kinds.watch`, `post-kinds.read`, `post-kinds.play`, `post-kinds.checkin`, `post-kinds.like`, `post-kinds.repost`, `post-kinds.bookmark`, `post-kinds.rsvp`, `post-kinds.follow`, `post-kinds.quotation`)
  - `Outpost_Post_Formats_Adapter` — `post-formats.format`, `post-formats.inference`
  - `Outpost_XFN_Adapter` — `xfn.relationships`
  - `Outpost_Syndication_Links_Adapter` — `syndication.chips`
  - `Outpost_Yoast_Adapter` — `yoast.focus-keyphrase`
  - `Outpost_ActivityPub_Adapter` — `activitypub.federate` (passive marker; downstream POSSE plugins consume the same posts)
  - `Outpost_Accessibility_Checker_Adapter` — `accessibility-checker.report`
- **`Outpost_Companion_Registry`** — single source of truth for which adapters Outpost knows about. `all()` returns one instance per default adapter class; `active()` filters to those whose underlying plugin is currently active; `all_active_capabilities()` aggregates capability slugs across active adapters with de-duplication + alphabetical sort.
- **Filter `outpost_companion_adapters`** lets future plugins or site-config code register additional adapter classes without forking core. The registry validates each candidate is a string class name pointing at an `Outpost_Companion_Base` subclass; bogus entries get silently dropped.
- Per-request instance cache: `get($class)` returns the same instance on repeat calls so consumers can compare by reference. `reset_for_tests()` is a test-only hook.
- **`tests/unit/CompanionRegistryTest.php`** — 6 PHPUnit tests covering `all()` returns 7 default adapters, `get()` caches, adapter shape (file/label/capabilities) for Post Kinds + XFN + Yoast, `all_active_capabilities()` de-dup + sort. PHPUnit 118 → 124.

### Changed (Session DS-1 — Outpost Design System v1.0 token taxonomy)

The Outpost Design System v1.0 (drafted by Courtney) is now authoritative. This commit adopts the token system. Component refactors land in DS-2.

- **`styles/outpost-tokens.css` rewritten** to the full DS taxonomy (~75 tokens across surface, input, button-primary/secondary/ghost, tab, chip, card, status, focus, type, space, radius, shadow, animation). All defaults are **neutral fallbacks** (`transparent`, `inherit`, `currentColor`, `Canvas`) per the design law: "plugin owns layout, theme owns paint." The composer renders correctly against any host theme without forcing colors.
- **Hard break from prior brand-default behavior**: tokens previously shipped Courtney's russian-violet/prussian-blue palette as defaults, which violated the Hard Contract by forcing paint. Brand colors now belong in the active theme (or a site-level CSS override), not in plugin defaults. Theme integration cookbook in design-system Section 8.
- **`pwa/src/styles/tokens.css`** — bundled mirror of the server-rendered tokens. Vite dev mode resolves tokens before the server-rendered file is fetched. Per design-system Section 9.
- **`bin/check-tokens-parity.mjs`** — Node script that verifies the two token files have identical declarations. Wired into `npm run build` (build fails if parity drifts) and `npm run check:tokens` for ad-hoc.
- **`pwa/src/styles/structure.css`** imports tokens.css at the top so the bundle has tokens available before any structural CSS rule resolves.
- **Compatibility aliases** at the bottom of both token files: `--outpost-border`, `--outpost-radius`, `--outpost-focus`, `--outpost-text-muted`, `--outpost-primary-{bg,fg,border}`, `--outpost-chip-active-{bg,fg}` resolve to the new taxonomy. Existing component CSS keeps working without simultaneous edits. Aliases will be removed in v0.3.0 once components migrate fully (DS-2/DS-3).
- **What's deferred to DS-2**: logical-property audit (RTL via `padding-inline-start` etc.), z-index scale scoped to `.outpost-shell`, focus-management consistency (always `:focus-visible` + `outline`, never `box-shadow`), reduced-motion gates around every transition, drawer pattern for the More pull-out, toast region, queue badge, char counter, citation card spec.

### Added (Session E1 — bookmarklet generator + admin page)
- **New top-level Outpost menu in wp-admin** (`Outpost_Admin_Page`, `final`, static-only). Hosts the bookmarklet generator. Capability gate: `manage_options`. Icon: `dashicons-share-alt2`. Menu position 76.
- **Bookmarklet generator** outputs ready-to-drag `javascript:` URLs for each Reply variant: Reply, Like, Repost, Bookmark. Each bookmarklet body grabs `location.href`, `document.title`, and `window.getSelection()`, encodes them, and opens `/post/share-target?variant=<variant>&url=…&title=…&text=…` in a new tab.
- The admin page presents each bookmarklet as a draggable button, a description, and a copy-able source-code textarea. Plus a "How it works" section and an "iOS Shortcut alternative" pointing users at A2HS + the system Share sheet (since Mobile Safari can't drag to bookmarks bar).
- **`pwa/src/lib/share-target.ts`** parses the `variant` query param when present and tags the data with `replyVariant`. Type extended: `ReplyVariant = 'reply' | 'like' | 'repost' | 'bookmark' | 'rsvp' | 'follow'`.
- **ReplyMode honors the `replyVariant`** field on share-target intake — the variant picker opens to the bookmarklet's chosen variant. So clicking "Outpost: Like" on any page lands the user in Reply mode → Like variant with the URL pre-filled.
- All strings translatable via the `outpost` text domain. Output escaped per the Security Trinity (`esc_html__`, `esc_attr`, `esc_url`, `esc_textarea`, `esc_js`).

### Added (Session E2 — Bridgy auto-suggest)
- **Composer-config endpoint** now returns a `bridgyHostMap` of host → `{name, uid}` pairs. Default map covers Twitter / X (`brid.gy/publish/twitter`), Mastodon (`fed.brid.gy/`) for major instances (mastodon.social, mas.to, fosstodon.org, mastodon.online, indieweb.social), GitHub (`brid.gy/publish/github`), and Bluesky (`bsky.brid.gy/`).
- **Filter `outpost_bridgy_host_map`** lets sites add hosts (e.g. their own Mastodon instance, custom Bridgy variants) without forking. Filter signature: `apply_filters('outpost_bridgy_host_map', array<string, array{name: string, uid: string}>)`.
- **MorePanel detects when the Reply / Doing target URL host matches** a bridgyHostMap entry. When it does, the matching publish target appears as a separate "Suggested (from target URL)" syndication chip, **pre-checked by default**. The user can uncheck it; the next time they paste a different URL or clear the field, the auto-suggest follows.
- The auto-suggest is structurally distinct from the user's Micropub-configured `?q=syndicate-to` chips so the user can see WHY the chip appeared (it's contextual to the target URL, not their site config).
- The chip's UID is sent as part of `mp-syndicate-to[]` on submit; downstream the Micropub plugin POSTs to that URL after creating the post, and Bridgy reads the post via webmention and reposts it on the silo.

### Added (Session E0 — Web Share Target)
- **Outpost is now a Web Share Target.** When the user shares text + URL from another app (iOS Share sheet, Android Sharesheet), the OS surfaces Outpost as a destination. Tapping Outpost lands the shared content in the right composer mode pre-filled.
- **Manifest `share_target` action** at `/post/share-target` (GET, application/x-www-form-urlencoded). Accepts `title`, `text`, and `url` params per the Web Share Target spec.
- **Routing rule** for shared content (per the C5e design defaults):
  - `text + url` → Reply tab (target = url, content = text). The classic "share an article with my comment" flow.
  - `url only` → Reply tab (target = url). Bookmark/Like/Repost prep.
  - `text only` → Post tab, Note variant (content = text).
  - `title + text` → Post tab, Article variant (name = title, content = text).
  - empty params → composer opens normally.
- **`pwa/src/lib/share-target.ts`** — small intake module. `parse_share_target(search)` extracts and tags the data; `stash_share_target(data)` persists to sessionStorage; `peek_share_target()` reads without clearing; `consume_share_target()` reads and clears.
- **One-shot semantics**: `peek` then `consume` so multiple modes can race-mount in parallel without one draining the other's data. Only the tagged-target mode actually clears.
- **`/post/share-target` route handler** in `index.tsx`: parse params, stash, then `location.replace('/post/')` so the URL bar reads cleanly and a refresh doesn't re-trigger the intake.
- ComposerTabs reads `peek_share_target()` on mount to set the initial active tab to the share target's destination (Post or Reply), so the user lands on the right tab without a manual switch.

### Added (Session D4 — voice input on every textarea)
- **`pwa/src/components/voice-button.tsx`** — round mic button that drops next to every content textarea (Post body, Reply content, Doing content, Photo caption). Tap to start dictation, tap again to stop. While recording, the button switches to a stop icon and pulses (respects `prefers-reduced-motion`) so the user has visible feedback that audio is being captured. Uses the standard Web Speech API (`SpeechRecognition` / `webkitSpeechRecognition`).
- **Per-textarea integration**: each mode's content textarea sits below a `.outpost-textarea-row` flex container that pairs the label with the mic button. Transcripts append to existing content with a leading space when the existing content doesn't already end in whitespace, so successive dictations don't run together.
- **No punctuation post-processing.** Web Speech engines vary on how they emit commas, periods, and capitalization; we keep what the engine returns. Per the C5e design-defaults conversation.
- **Browser-support feature-detect**: the button hides entirely when neither `SpeechRecognition` nor `webkitSpeechRecognition` is on `window`. Firefox doesn't ship Web Speech; iOS Safari 16.4+, Chrome, Edge, Samsung Internet do.
- **Language**: uses `navigator.language` (falls back to `en-US`). User's system locale is the right default for first-tap.
- New CSS surfaces: `.outpost-textarea-row`, `.outpost-voice-button`, `.outpost-voice-button--recording`. The pulse animation is a `@keyframes outpost-voice-pulse` with a `prefers-reduced-motion: reduce` override.

### Added (Session D3 — Add-to-Home-Screen install prompt)
- **`pwa/src/components/install-prompt.tsx`** — small banner above the composer that surfaces the A2HS prompt once the user has shown intent (one successful post). Two flows:
  - **Android Chrome / Edge / Samsung Internet**: listens for `beforeinstallprompt`, prevents the default mini-infobar, captures the deferred event, and surfaces an "Install" button that calls `prompt()` on tap.
  - **iOS Safari**: no programmatic A2HS exists, so the banner shows static instructions ("Tap the Share button, then Add to Home Screen") with a single Got it button.
- **`pwa/src/lib/install-prompt-state.ts`** — localStorage helpers: `mark_posted_once()`, `has_posted()`, `mark_install_dismissed()`, `was_install_dismissed()`, `is_running_standalone()`, `is_ios_safari()`. Wraps localStorage in try/catch so private-browsing mode (where `setItem` throws) is a no-op rather than a crash.
- **All four composing modes** call `mark_posted_once()` on successful post — this is the trigger the prompt watches for.
- **Once-only dismiss**: tapping "Not now" / "Got it" sets `outpost.install_dismissed=1` and the banner never reappears for that device. Standalone-mode detection (`matchMedia('(display-mode: standalone)')` + iOS `navigator.standalone`) ensures the prompt never shows when the user is already running the installed PWA.
- New token defaults: `--outpost-info-bg` (pale sky-blue) and `--outpost-info-fg` (prussian-blue) so the install prompt has visible styling without forcing colors. Distinct from the queue banner's warning palette so the two don't look like the same alert.

### Fixed (D1 hotfix — Yoast keyphrase field needs a visible border)
- Wrapped the Yoast focus keyphrase label + input in a `<fieldset class="outpost-field-group">` so the field has an unambiguous border around the whole group, matching the visual weight of the XFN and Syndication picker fieldsets that sit beside it. New `.outpost-field-group` class is generic — future single-control bordered groups can reuse it.

### Added (Session D1 — offline queue + queue banner + auto-flush)
- **`pwa/src/lib/offline-queue.ts`** — IndexedDB-backed FIFO queue for posts that fail because the network is down. Public API: `enqueue`, `list`, `remove`, `flush`, `is_network_error`. Schema: a single auto-keyed `outpost_queue` object store of `QueueEntry` records (`source`, `properties`, `accessToken`, `micropubEndpoint`, `createdAt`, `attempts`, `lastError?`). Same B0a-locked injectable env pattern as the other clients.
- **`pwa/src/components/queue-banner.tsx`** — surfaces queued posts above the tab strip. Shows entry count + "Retry now" button + per-entry source + excerpt + last-error tooltip + per-entry "Dismiss". Only renders when the queue is non-empty (invisible during normal use). Auto-flushes on the browser's `online` event and on first mount.
- **All four composing modes** (Post, Reply, Photo, Doing) wire offline queueing into their submit handlers. The pattern: post_h_entry runs in an inner try/catch; on `is_network_error` failure the request is enqueued with `source: 'note'|'reply'|'photo'|'listen'`, status flips to `'queued'`, the form clears, and a friendly "Saved for later — Outpost will post this when you're back online" message replaces the error text. Non-network errors (auth, validation, 4xx/5xx) still surface as before.
- **Photo handling caveat**: only the post_h_entry call is queueable. The media upload happens in an earlier phase that needs network to complete; if that fails, the user sees the error and can retry once they're online. Once the upload succeeds and the post_h_entry call fails, the queued entry has the uploaded media URL embedded — replays don't re-upload.
- **`--outpost-warning-bg` and `--outpost-warning-fg` token defaults** in `styles/outpost-tokens.css` — pale-cream + prussian-blue, soft enough to read as informational not alarming.
- **`pwa/src/lib/offline-queue.test.ts`** — 12 vitest tests covering enqueue/list/remove round-trip, insertion-order preservation, flush draining, flush retry-state persistence on failure, and `is_network_error` classification across MicropubError codes + plain TypeError + non-network errors. Vitest 151 → 163.

### Added (Session D0 — real service worker with offline caching)
- **New About tab** at the right end of the tab strip — informational content for users who land on the composer not knowing what POSSE is or which IndieWeb specs Outpost speaks. Sections: what Outpost posts (only the standard `post` post type, not Pages or CPTs without server-side filter routing), POSSE explanation with the four-bullet "why it matters" set, IndieWeb specs Outpost speaks (Micropub, IndieAuth, h-entry, h-card, h-cite, microformats2, Webmention) with links to each, XFN with links to gmpg.org/xfn and the 1.1 spec, Post Formats with the auto-inference mapping table + WordPress documentation links, companion-plugin descriptions, and a link to the Outpost source on GitHub. All external links open in new tabs with `rel="noopener noreferrer"`.
- **Tab rename: "Note" → "Post".** The combined writing tab now reads "Post" since it covers all post-style writing (Note / Status / Aside / Article / Quote variants). Tab id stays `note` so existing analytics, tests, and any future deep-links don't move. The five-mode tab strip is now: Post · Reply · Photo · Doing · About.
- **Article is now the default variant** in the Post tab and moved to first in the variant order. The user explicitly requested deliberate writing as the default surface — the Article variant shows the Title + tall body composer when the tab opens. Note / Status / Aside / Quote still available as one-tap radios. (Earlier user-stated preference for short-form remains served — those variants are still adjacent to the default.)
- New CSS surfaces: `.outpost-about` (heading rhythm), `.outpost-spec-list` (responsive dl/dt/dd grid that becomes two-column at ≥ 40 rem viewport).

### Added (Session D0 — real service worker with offline caching)
- The service worker is no longer a no-op stub. `Outpost_PWA_Shell::render_service_worker()` now emits a real worker that caches the PWA shell + bundled assets so the composer loads on a cold device with no connection.
- **Cache name includes `OUTPOST_VERSION`** (e.g. `outpost-0.1.24`). The activate handler deletes any cache that doesn't match the current version, so plugin updates land cleanly without users having to clear their browser data.
- **Strategies by URL pattern**:
  - Shell HTML (`/post/`, `/post/auth/callback`, `/post/share-target`) → network-first, cache fallback. Updates ride in fast; offline loads from cache.
  - Bundled JS / CSS / sourcemaps under `build/pwa/assets/` → cache-first (Vite's content-hashed filenames mean any new bundle is a new URL).
  - Token CSS (`styles/outpost-tokens.css`) and SVG icons (`assets/icons/...`) → cache-first.
  - Manifest (`/post/manifest.json`) → network-first, cache fallback.
  - Outpost REST endpoints (`/wp-json/outpost/v1/...`) → bypass entirely. composer-config is per-user; preview is per-request. Never cached.
- **PRECACHE_URLS seeded on install**: shell, manifest, token CSS, both icons. Uses `cache.addAll()` with a catch-all so a single 404 (e.g. token CSS not yet deployed) doesn't fail the whole install — the fetch handler fills the cache lazily anyway.
- The SW controls `/post/*` clients (scope locked per A0 #6) but a controlled client's same-origin fetches go through the SW regardless of URL — so plugin assets at `/wp-content/.../build/pwa/...` are interceptable even though they live outside `/post/`.
- Last-ditch fallback: when the network is down AND the requested URL isn't cached AND the shell isn't cached either, the SW returns a 503 plain-text "Outpost is offline" response. Phase D1 will replace this with a proper offline composer screen + the queued-post UI.

### Fixed (C5d hotfix — disclosure triangle missing on Categories/Tags)
- The native `<details>` triangle (▶ closed / ▼ open) was hidden because `display: flex` on the `<summary>` element drops the `::marker` pseudo-element in WebKit and Chromium. Now uses a plain block summary with the count rendered as an inline span. Triangles match the More options panel.

### Changed (Session C5d follow-up — collapsible chip pickers)
- **Categories and Tags pickers are now collapsible.** Each one is a native `<details>`/`<summary>` (zero-JS, full keyboard support, screen-reader friendly). Closed by default so the More options panel stays compact. The summary line shows " — N selected" when any are picked, so you can see state without expanding.
- New CSS: `.outpost-term-picker__summary`, `.outpost-term-picker__count`, `.outpost-term-picker__body`. The picker wrapper drops its old `<fieldset>`/`<legend>` for `<details>`/`<summary>` since the disclosure widget covers the grouping semantics.

### Changed (Session C5d — visible chip picker for categories/tags)
- **Categories and Tags now use a chip picker** instead of an autocomplete textbox. Existing terms render as toggleable checkbox chips so the user sees every option at a glance — no need to start typing before suggestions appear (which is how HTML5 `<datalist>` works on every browser, and was the source of "I don't see existing categories"). Tap to include/exclude.
- **New-term creation is now a deliberate action.** A separate input + "Add" button below the chip list. Typing alone doesn't create a new term; you have to tap Add (or press Enter inside the field). Newly-added names appear as removable "(new)" pills with a different visual treatment so the user sees they're creating something — discourages accidental tag/category sprawl.
- Friction added on purpose: the explicit Add step makes it obvious the user is creating a new term, while still keeping creation possible when needed. Mirrors the design intent that the WordPress.org consumers of this plugin shouldn't accidentally produce hundreds of one-off tags.
- New CSS surfaces: `.outpost-term-picker`, `.outpost-chip-list`, `.outpost-chip-list--new`, `.outpost-new-chip`, `.outpost-term-picker__add`.
- Internal: extracted a `TermPicker` sub-component shared between the Categories and Tags fields. The data model (`MorePanelValues.categories: string[]` and `tags: string[]`) didn't change — just the rendering.

### Fixed (Session C5c hotfix — categories/tags suggestions surfacing)
- `get_terms()` in the composer-config endpoint now uses `hide_empty => false`. Was `true`, which excluded categories/tags that exist but haven't been applied to a post yet — on a fresh site or one with reorganized content, the user wouldn't see existing terms as suggestions and would be retyping them by hand.
- Composer-config response gains explicit `Cache-Control: private, no-store, max-age=0` header. Defense in depth against managed-WP edge caches (GoDaddy gateway, Varnish, nginx FastCGI) serving one user's response to another. Bearer auth already makes the response per-request, but the header is free.

### Added (Session C5c — Note + Article merge with Quote variant + categories/tags autocomplete)

#### Tab merge
- **Article tab merged into Note** as a fifth variant. The composer tab strip drops from 5 to 4 (Note · Reply · Photo · Doing) — each tab gains ~25% touch surface on mobile. Internally consistent with the Reply tab (6 variants) and Doing tab (5 variants) — every multi-shape post-kind in Outpost now lives under a single tab.
- **Five Note variants**: Note (default — auto-infer format) · Status (`mp-post-format=status`) · Aside (`mp-post-format=aside`) · Article (title + body, `mp-post-format=standard`) · Quote (`mp-post-format=quote`).
- The Article variant reveals a Title input (required) and bumps the textarea to 12 rows / 18 rem min-height for long-form writing. The other four variants stay at 4-5 rows.
- Submit button label and heading both adapt per variant ("Post note" / "Post status" / "Post aside" / "Post article" / "Post quote").
- `pwa/src/components/modes/article-mode.tsx` deleted — its title-field logic moved into note-mode.tsx.

#### Categories & tags autocomplete
- **Composer-config endpoint** extended with `existingCategories` and `existingTags` — both arrays of `{slug, name}` pairs from `get_terms()`. Capped at 200 entries each, sorted by usage count (most-used first), `hide_empty => true` so only terms the user has actually applied to posts surface as suggestions.
- **MorePanel** Categories field replaced with **two** autocomplete fields: Categories and Tags. Both use HTML5 `<datalist>` for native zero-JS autocomplete (works with screen readers, browser-managed keyboard navigation). User types comma-separated values; existing terms are suggested; new ones can be typed and create-on-the-fly.
- **Tags** send via Micropub's standard `category[]` property — David Shanske's Micropub plugin already maps that to `post_tag` taxonomy by default.
- **Categories** send via Outpost-specific `mp-categories[]` property; `Outpost_Micropub_Bridges::apply_categories()` looks up each name (then slug) in the `category` taxonomy, reuses existing terms, and creates new ones via `wp_insert_term`. Append-mode preserves any categories the Micropub plugin already assigned. Runs unconditionally — `category` is core WordPress, no companion gating needed.

### Changed (Session C5c)
- `OUTPOST_VERSION` bumped to `0.1.19` per A2 #16.
- `composer-tabs.tsx`: ModeId union drops 'article'; ArticleMode import removed; modes array drops to 4 entries.
- `composer-tabs.test.tsx`: tab-list assertion updated to 4 labels; wrap-around tests target index 3 instead of 4.
- `pwa/src/lib/micropub.ts`: `HEntryProperties.mp-categories?: string[]` added.
- `tests/unit/MicropubBridgesTest.php` adds 4 tests for the apply_categories handler covering no-op paths, existing-term reuse, and new-term creation.

### Added (Session C5b — Note Status/Aside variants + Listen XFN wiring)
- **Note mode variant picker.** Three radios at the top of the Note tab: Note (default — auto-infer), Status (forces `mp-post-format=status`), Aside (forces `mp-post-format=aside`). Status and Aside are the two most-common short-post styles for mobile composing; the variant picker brings them one tap away instead of buried in the More pull-out's Post Format dropdown. Each variant updates the heading, the submit-button label, and (when the bridge applies) the WordPress Post Format on the resulting post. The More pull-out's explicit Post Format selector still wins precedence — variants set the default, the More panel overrides.
- **XFN picker on every URL input.** The Doing tab (Listen / Watch / Read / Play / Checkin) now passes its target URL through to MorePanel as `xfnTargetUrl`, so when Link Extension for XFN is active the relationship picker appears for those URLs too. Reply mode already had this in C5; Listen was the missing surface. Photo and Article modes don't take URL inputs, so XFN doesn't apply.

### Changed (Session C5b)
- `OUTPOST_VERSION` bumped to `0.1.18` per A2 #16.
- `note-mode.tsx` adds a `Variant` type (`'note' | 'status' | 'aside'`) and `VARIANTS` table mirroring the Reply-mode pattern. Submit handler conditionally adds `mp-post-format` to the base h-entry properties before merge_more_values runs.
- `listen-mode.tsx` passes `xfnTargetUrl={trimmed_target_url || null}` to MorePanel and threads the URL into merge_more_values for the bridge.

### Added (Session C5 — More pull-out + companion bridges)
- **Composer-config REST endpoint** at `/wp-json/outpost/v1/composer-config` (`Outpost_Composer_Config_Endpoint`, `final`, static-only). GET-only. Returns the active/inactive/absent status of every optional companion plugin Outpost knows about (Post Kinds, Post Formats for Block Themes, Link Extension for XFN, Syndication Links, Yoast SEO, ActivityPub, Accessibility Checker), the resolved Post Format list (theme-declared subset or full spec list, null when Post Formats is absent), and the canonical XFN value list per gmpg.org/xfn/11. `show_in_index => false` per the AI Engine CVE-2025-11749 vulnerability class.
- **Micropub bridges** (`Outpost_Micropub_Bridges`, `final`, static-only). Hooks `after_micropub` at priority 20 to map three Outpost-namespaced properties to companion-plugin storage:
  - `mp-post-format` → `wp_set_post_format()` (validates against `get_post_format_slugs()`).
  - `mp-yoast-focuskw` → postmeta `_yoast_wpseo_focuskw` (sanitized text, length-capped at 191 chars to match Yoast's UI cap).
  - `mp-xfn` + `mp-xfn-target` → postmeta `_outpost_xfn` (JSON-encoded `{target, rels}`; rels validated against the XFN spec allowlist).
  Each bridge no-ops when its companion plugin is not active — extra Micropub properties never error, just silently don't apply.
- **POSSE-aware Post Format auto-inference.** When the user posts via Outpost and doesn't explicitly pick a format in the More pull-out, the bridge infers one from h-entry signals using the same rules Post Kinds for IndieWeb uses for kind taxonomy: `like-of`/`repost-of`/`bookmark-of` → `link`; single `photo` → `image`, multiple `photo` → `gallery`; `listen-of` → `audio`; `watch-of` → `video`; `in-reply-to` → `status`; `name` (article) → `standard`; content-only post → `status` if ≤ 280 chars else `standard`. Both Post Kinds and Post Formats then carry consistent classification — downstream POSSE plugins (Bridgy, ActivityPub variants, Mastodon Autopost) get whichever taxonomy they're wired for.
- **`OUTPOST_ACCESSIBILITY_CHECKER_PLUGIN_FILE` constant** + detection in `Outpost_Companion_Detector::is_accessibility_checker_active()` + entry in `optional_companions()`. Equalize Digital's Accessibility Checker plugin scans posts on save_post automatically; Outpost only needs to know it's active to surface a "View accessibility report" link in the success message of every mode.
- **`pwa/src/lib/composer-config.ts`** — client wrapper for the new REST endpoint. `fetch_composer_config(accessToken, env?)` returns the typed `ComposerConfig` shape with companions, postFormats, xfnRels. `ComposerConfigError` discriminates `unauthorized` / `fetch_failed` / `invalid_response`. Same B0a-locked injectable env pattern as the other clients.
- **`pwa/src/lib/micropub.ts`** extended with `discover_syndication_targets(micropub_endpoint, access_token, env?)` — queries `?q=syndicate-to` per Micropub spec, returns `SyndicationTarget[]` (uid + name pairs). Empty array when no targets configured.
- **`HEntryProperties` interface** extended with `mp-slug?`, `mp-post-format?`, `mp-yoast-focuskw?`, `mp-xfn?: string[]`, `mp-xfn-target?`.
- **`pwa/src/components/more-panel.tsx`** — collapsible `<details>` panel rendered below each mode's main form. Native expand/collapse (zero-JS, full keyboard support, screen-reader friendly). Always-on fields: Categories (free-text comma-split → `category[]`), Slug (`mp-slug`). Companion-gated fields: Post Format selector ("Auto (from post kind)" default), Yoast focus keyphrase, XFN relationship picker (only when both XFN plugin active AND a target URL is set), Syndication targets (lazy-loaded on endpoint discovery via `?q=syndicate-to`). `merge_more_values()` exported helper merges values into HEntryProperties using the conditional-spread pattern (B0a #4) so undefined never lands on optional fields.
- **All five modes** (Note, Reply, Photo, Doing, Article) wired to render `<MorePanel>` and merge its values into the post properties on submit. Reply mode passes its `target_url` as `xfnTargetUrl` so the XFN picker only shows once a target is set.
- **Accessibility Checker post-publish report link.** Every mode's success message ("Posted to …") appends "View accessibility report" linking to `<location>?edac_view=1` when the plugin is detected. The actual scan happens automatically on save_post — Outpost just surfaces the link.

### Changed (Session C5)
- `OUTPOST_VERSION` bumped to `0.1.17` per A2 #16.
- `composer-tabs.tsx` fetches the composer config once on mount via `useEffect` and threads it down to each mode through props. Failure is non-fatal (logged via `console.warn` only) — modes still render their main forms; only the More pull-out hides until config arrives.
- `pwa/src/styles/structure.css` adds `.outpost-more-panel`, `.outpost-more-panel__summary`, `.outpost-more-panel__body`, `.outpost-checkbox`, `.outpost-xfn-picker`, `.outpost-syndication-picker`. All structural; paint via `var(--outpost-*, fallback)` per the Hard Contract.
- `outpost.php`: registers the new endpoint + bridges at file-load time (parallel to the existing Preview Endpoint registration).

### Tests
- `tests/unit/MicropubBridgesTest.php` — 22 PHPUnit tests covering `infer_post_format` for every h-entry signal, `scalar` property reading (form-encoded vs JSON Micropub), `has_property` truthiness, and `extract_properties` form/JSON shapes.
- `tests/unit/ComposerConfigEndpointTest.php` — 7 PHPUnit tests covering the permission check + `resolve_post_formats` (null when absent/inactive, theme subset when declared, full list when no subset, filters non-string values).
- `tests/unit/CompanionDetectorTest.php` — extended for Accessibility Checker (data provider, named-wrapper assertion, optional_companions count).
- `pwa/src/lib/composer-config.test.ts` — 7 vitest tests covering parse/validate of valid response, 401/403 → `unauthorized`, 500 → `fetch_failed`, fetch-rejects → `fetch_failed`, wrong-shape → `invalid_response`, ComposerConfigError instanceof.
- `composer-tabs.test.tsx` updated to pass a never-resolving `composerConfigEnv` so the new `useEffect` doesn't hit the real network in tests.

### Added (Session C4 — Article mode)
- `pwa/src/components/modes/article-mode.tsx` — replaces the C0 stub. Long-form posts: title (`name` property) + body (`content`). Both fields required (a titled h-entry without body content has nothing to publish; an h-entry without a title is a Note). Same status-state machine as Note / Reply / Photo / Listen. Tall textarea (12 rows / 18 rem min-height) for comfortable mobile writing. Help text notes that markdown and HTML pass through as-is — your site renders them via its own filters (Jetpack Markdown, WP-Markdown, or plain `wpautop`).
- `pwa/src/styles/structure.css` adds `.outpost-textarea--tall` modifier (18 rem min-height for long-form writing) and `.outpost-help` (smaller-font muted help text under fields).

### Changed (Session C4)
- `OUTPOST_VERSION` bumped to `0.1.16` per A2 #16.
- `composer-tabs.tsx`: Article tab now passes `token` and `micropubEnv` to the real `ArticleMode` component (was a stub).
- **Tab rename: "Listen" → "Doing".** The Doing tab still hosts five sub-modes (Listen / Watch / Read / Play / Checkin); the tab label changes to fit all five umbrellas in plain English. Tab id stays `listen` so analytics, tests, and any future deep-links don't move. The sub-variant labels (Listen / Watch / Read / Play / Checkin) are unchanged inside the Doing tab.

### Added (Session C3 — Listen group)
- `pwa/src/components/modes/listen-mode.tsx` — replaces the C0 stub. Five sub-modes under one tab via radio picker: Listen (`listen-of`), Watch (`watch-of`), Read (`read-of`), Play (`play-of`), Checkin (`location`). Each variant has its own target-input label, content-textarea label, and submit-button label. Checkin adds an extra optional Place-name field that posts as `name`. None require text content; all require a target URL. Same status-state machine as Note/Reply/Photo (`idle` → `discovering-endpoint` → `posting` → `posted` | `error`).
- `HEntryProperties` interface in `micropub.ts` extended with `'listen-of'?: string`, `'watch-of'?: string`, `'read-of'?: string`, `'play-of'?: string`, `location?: string`.

### Changed (Session C3)
- `OUTPOST_VERSION` bumped to `0.1.15` per A2 #16.
- `composer-tabs.tsx`: Listen tab now passes `token` and `micropubEnv` to the real `ListenMode` component (was a stub).
- Companion gating note: these post kinds render best with Post Kinds for IndieWeb active. Without it, posts still go through Micropub but render as generic notes. Outpost doesn't runtime-detect Post Kinds at the PWA level yet — the Listen tab is always visible. Phase F can add a "requires Post Kinds" notice when client-side companion detection lands.

### Added (Session A3 — Visual polish)
- `styles/outpost-tokens.css` — server-rendered CSS custom-property defaults mapped to Courtney's palette. Russian-violet primary buttons (white text, 13:1 contrast), prussian-blue body text on white (13:1), cerulean focus ring (7:1 against white, passes WCAG 3:1 for non-text), light-orange error backgrounds with ut-orange borders. Verified WCAG AA across all interactive surfaces.
- `assets/icons/outpost-icon.svg` and `outpost-icon-maskable.svg` — branded geometric icon (russian-violet rounded square + ut-orange ring + center dot, evokes a satellite/transmitter). Maskable variant adds extra padding for Android adaptive-icon safe zone.
- `<link rel="icon">` and `<link rel="apple-touch-icon">` in the shell head pointing at the SVG icon. Modern Chrome + iOS Safari 18+ both support SVG for these positions.
- Manifest icons updated to reference the SVG files (`type: image/svg+xml`, `sizes: any`, `purpose: any` and `maskable`).
- `theme-color` meta tag set to russian-violet (`#241c4a`) — tints the URL bar in Chrome and the standalone-mode chrome on Android. Manifest's `theme_color` matches.
- `apple-mobile-web-app-status-bar-style` switched to `black-translucent` (was `default`); paired with `padding-top: env(safe-area-inset-top)` on body in the inline critical CSS so content doesn't hide behind the iOS status bar in standalone mode.

### Changed (Session A3)
- `OUTPOST_VERSION` bumped to `0.1.14` per A2 #16.
- The `outpost-tokens.css` file is enqueued via a server-rendered `<link rel="stylesheet">` BEFORE the bundled CSS so theme overrides (placed at higher specificity, e.g. on `body` in the active theme's stylesheet) win the cascade.
- All paint properties in the bundled `pwa/src/styles/structure.css` already reference these tokens with `var(--outpost-*, fallback)` per the Hard Contract — A3 just provides the defaults the falls back to.

### Added (Session C2 — Photo posting)
- `pwa/src/lib/photo.ts` — `process_photo(file, options)` validates MIME (JPEG/PNG/WebP/GIF/AVIF; SVG explicitly excluded), checks size cap (10 MB default), loads the image, downscales to 2048 on the long edge via canvas, and re-encodes as JPEG at quality 0.9. Side effect: EXIF metadata (including GPS coordinates) is stripped — no path for it to survive the canvas round-trip. `PhotoError` discriminates `unsupported_type` / `too_large` / `load_failed` / `encode_failed`.
- `pwa/src/lib/micropub.ts` extended with `discover_media_endpoint(micropub_endpoint, access_token)` (queries `?q=config` to find the media endpoint) and `upload_media({blob, filename, accessToken, mediaEndpoint})` (POSTs multipart/form-data, parses Location).
- `pwa/src/components/modes/photo-mode.tsx` — replaces the C0 stub. File picker (camera + library on iOS), live preview, required alt-text input, optional caption. Pipeline: process_photo → discover endpoints (cached) → upload → post h-entry with `photo` + `mp-photo-alt`.
- `HEntryProperties` interface gains `photo?: string` and `'mp-photo-alt'?: string` (David Shanske's Micropub plugin convention for photo alt text).
- `pwa/src/lib/photo.test.ts` — 17 vitest tests covering MIME allowlist (5 accepted, 5 rejected including SVG and HEIC), `scale_to_fit` (already-fits / landscape / portrait / square / aspect-ratio precision), and `process_photo` validation paths (unsupported MIME, oversized files, PhotoError instanceof). Vitest 124 → 144.

### Changed (Session C2)
- `OUTPOST_VERSION` bumped to `0.1.13` per A2 #16.
- `composer-tabs.tsx`: Photo tab now passes `token` and `micropubEnv` to the real `PhotoMode` component (was a stub).
- `structure.css`: added `.outpost-photo-preview` (constrains preview height to 24rem so portrait phone photos don't blow out the card) and `.outpost-required` (small italic-style label modifier for "(required)" notes).

### Added (Session C1c — RSVP + Follow variants)
- Two more variants under the Reply tab: RSVP (h-entry with `in-reply-to` event URL + `rsvp` value yes/no/maybe/interested) and Follow (h-entry with `follow-of` person/feed URL).
- RSVP gets a second radio group ("Response") that appears only when RSVP is selected — Yes / No / Maybe / Interested. The chosen value is added as the `rsvp` property on submission.
- `HEntryProperties` interface in `micropub.ts` extended with `'follow-of'?: string` and `rsvp?: 'yes' | 'no' | 'maybe' | 'interested'`.
- `reply-mode.test.tsx` updated for 6-variant order; new tests for Follow URL-only and RSVP picker show/hide. Vitest 122 → 124.

### Changed (Session C1c)
- `OUTPOST_VERSION` bumped to `0.1.12` per A2 #16.
- VARIANT_ORDER now includes `'rsvp'` and `'follow'`. The Reply tab's radio group has 6 options.

### Added (Session C1b — Like, Repost, Bookmark variants under the Reply tab)
- `pwa/src/components/modes/reply-mode.tsx` extended with a 4-way variant picker. `VARIANTS: Record<Variant, VariantConfig>` table maps each id to its target property name (`in-reply-to`, `like-of`, `repost-of`, `bookmark-of`), required-content boolean, and per-variant labels (target-input label, content-textarea label, submit button label, preview-intro string). Single `<fieldset>` + `<legend>` + 4 `<label>`-wrapped radios at the top of the form; selecting a variant switches the heading, labels, submit button, and target h-entry property.
- `pwa/src/components/modes/reply-mode.test.tsx` — 7 new component-level vitest tests (first mode-component test in the suite). Covers radio order/default-Reply/heading-updates-on-change/submit-label-updates/Reply-requires-content/Like-only-requires-URL/target-input-label-per-variant. Vitest 115 → 122.
- `pwa/src/styles/structure.css` adds `.outpost-variant-picker`, `.outpost-radio`, and `:has(input:checked)` selected-state styling. Modern `:has()` selector (iOS Safari 15.4+ / Chrome 105+) gives parent-state styling without JS.

### Changed (Session C1b)
- `OUTPOST_VERSION` bumped to `0.1.11` per A2 Locked Decision #16.
- Reply mode now defaults to the Reply variant; tab label stays "Reply" as the umbrella for all 4 kinds. Submit button label is dynamic per variant ("Post reply" / "Post like" / "Post repost" / "Post bookmark").
- Bundle: 36.38 KB JS / 12.34 KB gzipped (was 35.23 / 11.97 at v0.1.10 — +0.37 KB gzipped for the picker + table data + 3 additional submit paths). 31% of the 40 KB Phase C budget.

### Added (Session B2 + C1 — server-side preview endpoint + Reply mode)
- **B2: `Outpost_Preview_Endpoint`** at `/wp-json/outpost/v1/preview` — POST `{ url }` returns `{ html, finalUrl, contentType }`. `final`, static-only. SSRF defenses: scheme allowlist (http/https), `wp_safe_remote_get` (auto-blocks loopback + private networks), 3-second timeout, 5 MB response-size cap, Content-Type allowlist (text/html + application/xhtml+xml), per-user rate limit 30/minute via transient. Response sanitization strips `<script>`, `<iframe>`, `<object>`, `<embed>`, event handlers, `javascript:`/`data:` URLs. `show_in_index => false` keeps the endpoint out of the public REST route index. Permission via IndieAuth plugin's bearer-token-to-WP-user translation; `current_user_can( 'edit_posts' )` works for both cookie and bearer auth.
- **`pwa/src/lib/preview.ts`** — client wrapper for the B2 endpoint. `fetch_preview({ url, accessToken })` validates the URL client-side, POSTs with the bearer token, parses the response, extracts the page `<title>` via regex with entity decoding (no DOM/innerHTML dependency). `PreviewError` discriminates `unauthorized`, `invalid_url`, `unsupported_content_type`, `rate_limited`, `server_error`, `fetch_failed`.
- **`pwa/src/components/modes/reply-mode.tsx`** — replaces the C0 stub. URL input + optional "Show preview" button (fetches citation context) + reply textarea + submit. Posts via `post_h_entry` with `content` and `in-reply-to`. Same status-state machine as NoteMode (`idle` → `fetching-preview` | `discovering-endpoint` | `posting` → `posted` | `error`).
- **`tests/unit/PreviewEndpointTest.php`** — 18 PHPUnit tests via WP_Mock covering URL validation (empty / javascript / data / file / no-host paths plus accepted http(s)), Content-Type validation (html / xhtml / json / image / pdf), and HTML stripping (script tags, iframes, event handlers, `javascript:` href, preserving safe anchors). Uses reflection to invoke private static methods.
- **`pwa/src/lib/preview.test.ts`** — 17 vitest tests covering `extract_title` (normal / whitespace / entities / case-insensitive / null cases) and `fetch_preview` (URL validation, Authorization header, status code mapping, success path, error paths, instanceof check).
- **Test surface bump:** PHPUnit 59 → 77 (1 skipped). Vitest 98 → 115.
- **Test bootstrap stubs added:** `WP_Error` and `WP_REST_Request` minimal class stubs in `tests/bootstrap.php`, plus `is_wp_error()` and `wp_parse_url()` function stubs. Real WP supplies these; unit tests need stubs.

### Changed (Session B2 + C1)
- **`pwa/src/lib/micropub.ts` extended** — new `post_h_entry({ properties: HEntryProperties, accessToken, micropubEndpoint })` is the general-purpose Micropub poster. `HEntryProperties` interface enumerates supported h-entry fields (content, name, summary, in-reply-to, like-of, repost-of, bookmark-of, category, mp-syndicate-to). Arrays get `[]` suffix per Micropub spec. `post_note` is now a thin wrapper calling `post_h_entry({ properties: { content } })`.
- **`outpost.php`**: requires `class-preview-endpoint.php` and calls `Outpost_Preview_Endpoint::register()` to hook `rest_api_init`. `OUTPOST_VERSION` bumped to `0.1.10` per A2 #16.
- **`pwa/src/components/composer-tabs.tsx`**: Reply tab now renders the real `ReplyMode` component (was a stub). Conditional spread for optional `micropubEnv` per the Locked Decision pattern.
- **`pwa/src/styles/structure.css`**: added `.outpost-citation` for the preview card in Reply mode (border + padding via theme tokens with `currentColor` fallback).
- **Bundle**: 35.23 KB JS / 11.97 KB gzipped (was 30.71 / 10.84 at v0.1.9 — +1.13 KB gzipped for B2 client + Reply mode + `post_h_entry` refactor). 30% of the 40 KB Phase C budget.

### Added (Session C0 — Phase C kickoff: tab framework + Note mode plugged in)
- `pwa/src/components/composer-tabs.tsx` — WAI-ARIA tabs scaffold (`role="tablist"` + `role="tab"` + `role="tabpanel"`, roving tabindex, automatic activation on arrow-key navigation, Home/End jumps, wrap-around at ends). `aria-label="Composer modes"` on the tablist. Closes A11Y-CHECKLIST Phase C focus-management forward gate.
- `pwa/src/components/modes/note-mode.tsx` — Note mode plugged into the tab framework. Functionally identical to B1's NoteForm; heading shifts from `<h1>` (page-level) to `<h2>` (panel-level under the tablist). State persists across tab switches because all panels render eagerly with `hidden` toggling visibility.
- `pwa/src/components/modes/reply-mode.tsx`, `photo-mode.tsx`, `listen-mode.tsx`, `article-mode.tsx` — placeholder cards naming which Phase C session lands the real implementation (Reply at C1, Photo at C2, Listen group at C3, Article at C4). Honest WIP indicator.
- `pwa/src/components/composer-tabs.test.tsx` — 12 vitest tests covering: 5 tabs render with correct labels; Note selected by default; only active panel is visible; aria-controls / aria-labelledby pairing; click selection; ArrowRight / ArrowLeft / Home / End keyboard nav; wrap-around at both ends; non-handled keys don't change selection.
- `pwa/src/styles/structure.css` — `.outpost-composer`, `.outpost-tablist`, `.outpost-tab` (selected variant + focus state with negative outline-offset so it doesn't clip on the bottom border), `[role="tabpanel"][hidden]` fallback. All paint via theme tokens with neutral fallbacks per the Hard Contract.

### Changed (Session C0)
- `OUTPOST_VERSION` bumped to `0.1.9` per A2 Locked Decision #16.
- `pwa/src/index.tsx`: App mounts `ComposerTabs` instead of `NoteForm` for the authenticated composer route.
- Bundle: 30.71 KB JS / 10.84 KB gzipped (was 27.88 / 10.00 at v0.1.8 — +0.84 KB gzipped for the tab framework + 4 stub components + tab CSS). 27% of the 40 KB Phase C bundle budget.

### Removed (Session C0)
- `pwa/src/components/note-form.tsx` — replaced by `modes/note-mode.tsx`. Same component logic; new file path matches the per-mode-file convention.

## [0.1.8] — 2026-05-01

This release consolidates a 7-skill audit cycle (`/wordpress-testing`, `/wordpress-pro`, `/wordpress-security`, `/wordpress-performance`, `/wordpress-plugin-core`, `/wordpress-accessibility`, `/wordpress-org-compliance`) plus the wordpress-performance-best-practices follow-up. Six concrete shipped improvements: CI workflow, URL-scheme validation hardening, modulepreload + critical layout CSS, `uninstall.php` hygiene, `<html lang>` site-locale fix, plus six durable forward-looking checklists (security, performance, accessibility, A3 token requirements, smoke tests, plugin-core cleanup enumeration). Outpost is end-to-end functional: sign in via IndieAuth, post a note via Micropub, see the new post URL — verified on iPhone Safari with desktop Safari Web Inspector.

### Added (WordPress.org compliance — wordpress-org-compliance audit)
- CLAUDE.md gains a "WordPress.org Compliance" section locking the no-trialware, no-license-key, no-paid-tier policy. Includes the adapter-behavior corollary for Phase F: integrations may detect paid companions and surface their features, but Outpost's own functionality must never be gated by whether a user has the paid version of any companion.
- Explicit rejection list for future contributions (Pro tier, license keys, time-limited trials, per-post quotas, adapter logic that disables Outpost when a free companion is present but a paid one isn't).
- No code change; audit found no violations to fix. Outpost is GPL v2-or-later, single-tier, fully functional out of the box.

### Added (Accessibility — wordpress-accessibility audit)
- `docs/accessibility/A11Y-CHECKLIST.md` — WCAG 2.1/2.2 Level AA per-surface audit. Status at v0.1.8 documents what's already correct (semantic landmarks, single `<h1>` per surface, `<label for>` ↔ `<input id>` association, `aria-labelledby` on cards, `aria-live="polite"` on AuthCallback transient states, `role="alert"` on error blocks, real `<button>`/`<a>`/`<input>` elements, 44px touch targets, focus rings). Forward-looking gates for A3 contrast verification, Phase C composer-mode focus management (WAI-ARIA tabs pattern), Phase D reduced-motion + offline announcements, Phase G axe-core CI job, Phase J real-device screen reader testing matrix.
- `docs/A3-REQUIREMENTS.md` extended with **A3-4** — token defaults must verify at WCAG 4.5:1 contrast. Documents the theme contract corollary (themes that override Outpost tokens must themselves meet 4.5:1).

### Changed (Accessibility)
- `<html lang>` in `render_shell()`, `render_install_prompt()`, and `render_host_unmet_prompt()` now reflects the WordPress site locale via `get_locale()` (with `_` → `-` substitution for BCP 47 format). Previously hardcoded `"en"` regardless of site language. Closes WCAG 3.1.1 Language of Page.
- `tests/bootstrap.php` adds a `get_locale()` stub returning `'en_US'` for unit tests (the SUT now references the function at file-load time via the shell render paths).

### Added (Plugin-core hygiene — wordpress-plugin-core audit)
- `uninstall.php` — runs once when an admin clicks "Delete" on the plugin (after deactivation). Clears `outpost_rewrite_version` (the only persistent option Outpost stored at v0.1.6, added by A2's flush guard). Forward-looking comments mark where future cleanup belongs as B2 / Phase F / Phase H surfaces add their own persistent state, including a multisite iteration pattern.
- `phpcs.xml.dist` and `phpstan.neon.dist` extended to include `uninstall.php` in lint + analyze scope.

### Added (Security hardening — wordpress-security follow-up audit)
- `pwa/src/lib/url-validation.ts` — `is_safe_http_url(value)` rejects malformed URLs and any scheme other than `http://` / `https://`. Closes two attack vectors:
  - **User-input `me` URL** (typed into LoginScreen) is now validated in `auth-flow.ts:begin_login` before reaching `fetch()`. Pasting `javascript:alert(1)` produces a clear inline error rather than failing opaquely.
  - **Micropub-returned Location header** (rendered as `<a href>` in NoteForm) is now validated in `micropub.ts:post_note` before returning. A compromised endpoint or MitM that injects `javascript:` / `data:` Location can't get a clickable link rendered. New `MicropubError` code: `invalid_location`.
- `pwa/src/lib/url-validation.test.ts` — 20 tests covering accepted schemes (http/https), rejected schemes (javascript, data, file, mailto, ws, wss, ftp, mixed-case javascript), and rejected malformed input (empty, whitespace, plain text, relative paths, bare hostname, protocol-relative).
- 8 new tests added to `auth-flow.test.ts` and `micropub.test.ts` covering the validation paths. Vitest total: 58 → 86.

### Added (between-session tooling)
- `.github/workflows/ci.yml` — CI gate for every push to `main` and every PR. Three jobs: `lint-php` (PHPCS + PHPStan), `test-php` matrix across PHP 8.2 / 8.3 / 8.4 (PHPUnit unit suite), `test-js` (TypeScript strict typecheck + Vitest + production-build smoke). Composer + npm caches keyed on lockfile hashes; concurrency group cancels in-flight runs on the same branch when a new commit lands; `permissions: contents: read` only.
- `docs/security/PHP-SURFACE-CHECKLIST.md` extended with three cross-cutting patterns from the wordpress-security audit: object-injection avoidance (`json_decode` over `unserialize`), path-traversal validation (`realpath()` + base-directory check), inline JS / `data-*` attribute escaping context.
- README badges (CI status, latest release, license) and v0.1.4 status line.

### Changed (Security hardening)
- `OUTPOST_VERSION` bumped to `0.1.5` per A2 Locked Decision #16: the JS bundle change ships new validation behavior on `/post/`, which counts as deployable behavior even though no PHP shifted.
- `pwa/src/lib/auth-flow.ts:begin_login` validates `me` before discovery; throws a descriptive Error on non-http(s).
- `pwa/src/lib/micropub.ts:post_note` validates the response Location header; throws `MicropubError('invalid_location')` on non-http(s).
- `MicropubError`'s `code` union extended: `'discovery_failed' | 'no_endpoint' | 'post_failed' | 'no_location' | 'invalid_location'`.
- Bundle: 27.88 KB JS / 10.00 KB gzipped (was 27.58 / 9.88 — +0.3 KB for the validator + its call sites).

### Changed (between-session tooling)
- `phpstan.neon.dist`: `node_modules/` exclude path marked optional (`(?)`) so PHPStan tolerates absence in the lint-php CI job (which only runs `composer install`, not `npm install`).

## [0.1.4] — 2026-05-01

This release consolidates Sessions A1 + A2 (foundation → routes/shell), B0a + B0b (build pipeline → IndieAuth login), and B1 (Micropub client → note posting). The plugin is functional end-to-end on staging: open `/post/`, sign in with IndieAuth, post a note via Micropub, see the new post URL. v0.1.0 was the scaffold; v0.1.4 is the first version that actually posts.

### Tooling (between-session work)
- `docs/SMOKE-TESTS.md` — durable test plan covering B0b + B1 sign-off across the device matrix (Android Chrome, iPhone Safari, iOS Chrome) with platform-specific DevTools setup and stage-by-stage verification including the AES-GCM IV-freshness check.
- `docs/A3-REQUIREMENTS.md` — three follow-ups discovered during the B0b smoke test: apple-touch-icon link, status-bar-style tuning, icon-192.png + icon-512.png assets.
- `phpcs.xml.dist` — WordPress-Extra ruleset pinned to PHP 8.2+ and WP 6.5+, locks the i18n text_domain to `"outpost"`. Excludes `WordPress.Files.FileName.InvalidClassFileName` (Outpost convention is `includes/class-{thing}.php` without the redundant slug prefix).
- `phpstan.neon.dist` + `phpstan-bootstrap.php` — Level 6 static analysis with `szepeviktor/phpstan-wordpress`. Bootstrap mirrors outpost.php's constant block so analysis sees `OUTPOST_*` when scanning files in isolation. `treatPhpDocTypesAsCertain: false` keeps the runtime PHP-version check from being marked redundant.
- Defensive `esc_html()` on `_doing_it_wrong()` messages in `outpost.php` and `class-pwa-shell.php`. The messages reach Query Monitor's panel which renders HTML.
- Suppressions with rationale: `class-pwa-assets.php` `file_get_contents` (local build artefact, not HTTP), `class-pwa-shell.php` enqueue rules (the shell IS the entire HTML document; `wp_head`/`wp_footer` aren't called).

### Added (Session B1 — Micropub client + note-posting form)
- `pwa/src/lib/micropub.ts` — `discover_micropub_endpoint(me)` reuses `parse_link_header` and `parse_html_endpoints` from `indieauth.ts`; `post_note({content, accessToken, micropubEndpoint})` POSTs `h=entry&content=...` form-encoded with the bearer token, parses the Location header for the new post URL. Handles 201 Created and 202 Accepted as success. `MicropubError` discriminates failure paths (`discovery_failed`, `no_endpoint`, `post_failed`, `no_location`).
- `pwa/src/components/note-form.tsx` — minimal note-posting Preact form. Replaces `ComposerPlaceholder` from B0b. Discovers micropub endpoint on first post (cached in component state for the session), shows discovering / posting / posted / error states with `aria-live` regions, surfaces the new post URL as a clickable link.
- `pwa/src/lib/micropub.test.ts` — 13 vitest tests covering Link-header / HTML-link-rel / first-wins discovery, network errors, 404s, 201 + 202 success cases, 4xx with body, missing Location header, lowercase Location header (HTTP/2 convention), fetch rejection, and `MicropubError` instanceof.
- `pwa/src/styles/structure.css` — added `.outpost-textarea` (multi-line input geometry, same fallback pattern as `.outpost-input`) and `.outpost-form-actions` (button row layout). All paint goes through `var(--outpost-*, theme-fallback)` per the Hard Contract.

### Changed (Session B1)
- `outpost.php`: `OUTPOST_VERSION` bumped to `0.1.4` per A2 Locked Decision #16 (any deployable behaviour change moves the version).
- `package.json`: bumped to `0.1.4` to match.
- `pwa/src/index.tsx`: `App` mounts `NoteForm` instead of `ComposerPlaceholder` for the authenticated composer route.

### Removed (Session B1)
- `pwa/src/components/composer-placeholder.tsx` — replaced by `note-form.tsx`. Git history preserves the original (commit `0cc82c9` introduced it; this commit removes it).

### Added (Session B0b — login screen + auth-callback + PHP manifest reader)
- `includes/class-pwa-assets.php` — `final`, static-only `Outpost_PWA_Assets`. Reads `build/pwa/.vite/manifest.json` (cached per request), resolves `entry_url()` and `entry_css_urls()` to plugin-URL + hashed asset paths. Fails gracefully (null / empty array) when manifest missing or invalid. `override_paths_for_tests()` substitutes a temp filesystem path + fake URL prefix for unit tests.
- `pwa/src/lib/auth-flow.ts` — `begin_login(me, client_id, redirect_uri, scope?)` and `handle_callback(query, client_id, redirect_uri)`. State persists in sessionStorage. `AuthFlowError` with discriminating `code` (`state_mismatch`, `missing_state`, `exchange_failed`, `no_code`). Always clears sessionStorage in `finally` so partial flow doesn't poison retries.
- `pwa/src/components/login-screen.tsx` — single-form Preact component with the `me` URL field defaulting to `location.origin + '/'`. Surfaces discovery errors inline.
- `pwa/src/components/auth-callback.tsx` — handles the IndieAuth callback on mount, redirects on success via `location.replace` (so the back button doesn't replay the consumed code), renders a "Start over" affordance on error.
- `pwa/src/components/composer-placeholder.tsx` — logged-in state for B0b, shows `me` + scope and a "Sign out" button. Phase C replaces with the actual composer modes.
- `pwa/src/styles/structure.css` — minimal structural CSS for B0b's three surfaces. Every paintable property goes through `var(--outpost-*, neutral-fallback)` per the Hard Contract. A3 will relocate tokens to a server-rendered file.
- `pwa/src/index.tsx` — `App` component with mount logic that branches on `detect_route` and token state. `mount(root, props)` exported for testability; auto-mount runs on import only when `#outpost-root` exists.
- `tests/unit/PWAAssetsTest.php` — 7 PHP unit tests covering missing/unreadable/invalid/valid manifest states plus the per-request cache assertion.
- `pwa/src/lib/auth-flow.test.ts` — 7 vitest tests covering happy-path exchange, all four error codes, and 4xx token-endpoint responses.
- 7 new tests bring vitest total to 45 → 52; PHP unit total to 51 → 58.

### Changed (Session B0b)
- `outpost.php`: `OUTPOST_VERSION` bumped to `0.1.2`. New `require_once` for `class-pwa-assets.php`.
- `includes/class-pwa-shell.php` `render_shell()`: emits `<script type="module">` for the entry plus `<link rel="stylesheet">` for any associated CSS chunks, both via `Outpost_PWA_Assets`. Skips both tags entirely when the manifest is missing.
- `.gitignore`: `build/` ignore changed to `build/*` (ignore contents) plus `!build/pwa/` exception so the bundle ships via the staging rsync. `.vite/` anchored to project root with a leading slash so the production manifest at `build/pwa/.vite/manifest.json` is tracked while the dev-server cache stays ignored.
- `docs/STAGING-DEPLOY.md`: added "The `npm run build` deploy ritual" section documenting the build-then-commit-then-bump sequence and the symptom of forgetting (empty `<main>` on staging).
- `build/pwa/` is now tracked in git. Initial bundle: 25 KB JS (9.28 KB gzipped) + 1.81 KB CSS (0.55 KB gzipped) + manifest.

### Added (Session B0a — PWA build pipeline + IndieAuth client + token store)
- `vite.config.ts`, `tsconfig.json`, `vitest.config.ts` — build + typecheck + test configuration. Vite runs in manifest mode (`build.manifest: true`) so `build/pwa/.vite/manifest.json` maps source paths to hashed output filenames; B0b reads the manifest from PHP. TypeScript at strict ceiling: `strict + noUncheckedIndexedAccess + exactOptionalPropertyTypes + noImplicitOverride + noImplicitReturns`. Vitest runs in happy-dom for DOM-touching tests.
- `pwa/src/index.tsx` — entry stub with `detect_route(pathname)` that maps `/post/`, `/post/share-target/*`, and `/post/auth/callback/*` to discriminated route values. Reads `location.pathname` because the PHP shell hard-codes `data-outpost-route="composer"` for all three paths.
- `pwa/src/lib/indieauth.ts` — IndieAuth client. `discover_endpoints()` parses Link header then HTML `<link rel>` then `<a rel>`. `parse_link_header()` and `parse_html_endpoints()` exposed for tests. `generate_pkce()` returns 32-byte verifier + SHA-256 challenge, both base64url. `generate_state()` returns CSRF-token bytes. `build_authorization_url()` produces the spec-compliant redirect URL with PKCE params. `exchange_code_for_token()` POSTs the code + verifier and returns the bearer token. All functions take an injectable `IndieAuthEnvironment { fetch, crypto, random }` defaulting to globals.
- `pwa/src/lib/token-store.ts` — encrypted IndexedDB token storage. AES-GCM 256-bit with non-extractable `CryptoKey` persisted via structured clone. `write_token()`, `read_token()`, `clear_token()` all take an injectable `TokenStoreEnvironment { indexedDB, crypto }`. Threat model documented in the file's docblock: defeats DevTools inspection, does not defeat same-origin XSS.
- 38 unit tests across `pwa/src/index.test.ts`, `pwa/src/lib/indieauth.test.ts`, `pwa/src/lib/token-store.test.ts`. Cover Link-header parsing edge cases (multi-rel, first-wins), PKCE determinism with stubbed random, code-exchange success + 4xx + missing-token paths, IDB round-trip + clear + key persistence + IV randomness assertion.

### Changed (Session B0a)
- `package.json`: replaced `@vitejs/plugin-preact` (non-existent package — A0 hallucination) with `@preact/preset-vite ^2.10.0`. Added `@types/node ^22.0.0` (config-file `__dirname`), `happy-dom ^15.0.0` (vitest env), `fake-indexeddb ^6.0.0` (token-store tests). Bumped npm package version to `0.1.1` to match `OUTPOST_VERSION`.
- `includes/class-pwa-shell.php` `send_html_header()`: prepends `nocache_headers()` before the Content-Type header. Defends against managed-WP page caches (Varnish/nginx FastCGI) serving an authenticated user's install-prompt or auth-callback HTML to another user. Manifest and SW responses keep their existing cache semantics.

### Added (Session A2 — /post/* route handler + PWA shell)
- `Outpost_Route_Handler` (`includes/class-route-handler.php`) — `final`, static-only class that owns the five `/post/*` rewrite rules. Registers `outpost_route` query var, hooks `init` for rule registration, and dispatches on `template_redirect`. Public `rules()` returns the rule table so tests and downstream code can iterate it without poking at WP internals. Order is upstream-first: `manifest.json` and `sw.js` register before the `/post/?$` catch-all so they never get hijacked.
- `Outpost_PWA_Shell` (`includes/class-pwa-shell.php`) — `final`, static-only renderer. `render()` branches on `outpost_is_ready()`: `render_shell()` emits the composer envelope HTML (empty body in A2 — Phase C lands the modes); `render_install_prompt()` consumes `first_unsatisfied()` + `outpost_dependency_presentation()` to render install/activate UI for the absent or inactive blocker. `render_manifest()` emits a PWA manifest JSON with scope `/post/`; `render_service_worker()` emits a no-op SW stub that handles `install` and `activate` events so the registration script in the shell succeeds.
- `outpost_dependency_presentation($plugin_file): ?array` in `outpost.php` — the shared label/wp.org-slug source consumed by both the admin notice path and the PWA install-prompt page. Filterable via `apply_filters('outpost_dependency_presentation', $map)` — future chain extensions and third-party integrations register through the filter without editing core.
- Filter hook `outpost_dependency_presentation` documented in the helper's docblock.
- `tests/unit/RouteHandlerTest.php` — 7 tests covering the rule-table shape, query-var registration, `register_rewrite_rules()` calling `add_rewrite_rule` once per entry, and dispatch routing each query-var value to the correct shell method.
- `tests/unit/PWAShellTest.php` — 5 tests covering: composer-shell HTML when ready, install-prompt HTML when IndieAuth is absent, filter-driven label override, manifest JSON shape with `/post/` scope, and SW stub with at least one event listener.
- `tests/unit/DependencyPresentationTest.php` — 5 tests covering known-file lookups, unknown-file `null` return, filter-driven entry override, and filter-driven new-entry registration for future chain extensions.
- `tests/integration/RouteHandlerIntegrationTest.php` — stubbed via `markTestSkipped` until wp-env lands. Top-of-file comment documents the assertions the wp-env-backed test will make (Content-Type per route, query-var dispatch, register_activation_hook side effects).
- Static-state-leak workaround in `PWAShellTest::setUp()` and `DependencyPresentationTest::setUp()`: WP_Mock 1.x's `Filter::$filtersWithAnyArgs` is a class-level static that `flush()` doesn't clear; reflection-based reset prevents `withAnyArgs()` in one test from poisoning `apply_filters()` calls in the next.

### Changed (Session A2)
- `outpost.php`: `outpost_render_admin_notices()` now consumes `outpost_dependency_presentation()` instead of an inline associative map. The `_doing_it_wrong()` guard moved with it — the helper returns `null` for unknown files and the consumer surfaces the gap. Activation hook now registers rewrite rules eagerly before flushing so `/post/*` works immediately after activation. Deactivation only flushes; rules drop naturally on the next request.
- `tests/bootstrap.php`: stubs the file-load-time WordPress functions outpost.php calls (`add_action`, `add_filter`, `register_activation_hook`, `register_deactivation_hook`, `plugin_dir_path`, `plugin_dir_url`, `plugin_basename`, `wp_json_encode`, `_doing_it_wrong`) and now `require`s outpost.php so unit tests can call procedural helpers (`outpost_dependency_presentation`, `outpost_is_ready`) directly.

### Fixed (Session A2 — staging verify follow-up)
- `outpost_maybe_flush_rewrite_rules()` (`outpost.php`): version-pinned rewrite-rule flush on `init` priority 11. Without this, an in-place plugin update (rsync deploy) leaves the previous version's rewrite_rules option cached, and `/post/*` falls through to WP's canonical-redirect path. Discovered during the A2 staging verify when `/post/` redirected to a blog post whose slug contained "post". Compares `OUTPOST_VERSION` against the stashed `outpost_rewrite_version` option and flushes once on mismatch.
- `Outpost_PWA_Shell::halt()` and an `OUTPOST_TESTING_PWA_SHELL` test-bootstrap constant: every render method calls `halt()` after writing the response so WordPress doesn't continue past `template_redirect` and render the theme template on top of our output. Symptom before the fix: `/post/manifest.json` returned the JSON immediately followed by 280KB of theme HTML. The constant lets unit tests skip the `exit` so `ob_start` can still capture output.
- `Outpost_Route_Handler::init()` hooks `dispatch` on `template_redirect` at priority 1 (was default 10). `redirect_canonical` is at priority 10 and registered earlier in WP's `default-filters.php`, so a same-priority handler loses the race and the request gets 302'd into a trailing-slash variant before our handler sees it.
- Service worker URL changed from `/post/sw.js` to `/post/sw` (no extension). Most managed-WP hosts configure nginx to short-circuit `.js` requests with a static-file lookup before WordPress runs, so the previous URL returned nginx 404. Stripping the extension keeps the request in WP's hands. Rule pattern updated to `^post/sw/?$`; registration script in the shell updated to match.
- `OUTPOST_VERSION` bumped to `0.1.1`. The rewrite-rule table changed shape (SW pattern), and per A2 Locked Decision #11 the version-pinned flush guard only fires on a version mismatch. The plugin header `Version` annotation matches.

### Added (Session A1 — Companion detector + adapter base)
- `Outpost_Companion_Detector` — `final`, static-only class wrapping companion-plugin state detection. Methods: `status($file)`, `dependency_chain()`, `optional_companions()`, `first_unsatisfied()`, plus eight named wrappers (`is_indieauth_active()` through `is_activitypub_active()`).
- `Outpost_Companion_Base` — abstract base every Phase F adapter extends. Abstract: `file()`, `label()`, `capabilities()`. Final concrete: `status()`, `is_active()`. The composer code branches on capability slugs, never on adapter class identity.
- Six optional companion file-path constants in `outpost.php`: `OUTPOST_POST_KINDS_PLUGIN_FILE`, `OUTPOST_POST_FORMATS_PLUGIN_FILE`, `OUTPOST_LINK_EXTENSION_XFN_PLUGIN_FILE`, `OUTPOST_SYNDICATION_LINKS_PLUGIN_FILE`, `OUTPOST_YOAST_PLUGIN_FILE` (file `wp-seo.php`, not the slug), `OUTPOST_ACTIVITYPUB_PLUGIN_FILE`. The two required chain entries (`OUTPOST_INDIEAUTH_PLUGIN_FILE`, `OUTPOST_MICROPUB_PLUGIN_FILE`) move into a labelled "Required chain (upstream-first)" block alongside them.
- `tests/unit/CompanionDetectorTest.php` — 13 test methods, including a data-provider matrix that asserts each of the eight companion file paths against all three states (`active`, `inactive`, `absent`). Yoast's slug-vs-file mismatch is captured as test data.
- `tests/bootstrap.php` — PHPUnit bootstrap that mirrors `outpost.php`'s constant block instead of `require_once`'ing the bootstrap (which would call WP hooks at file-load time). Loads the detector and adapter-base classes for the unit suite.
- `phpunit.xml.dist` — PHPUnit 9.6 config with `failOnRisky`, `failOnWarning`, `convert*ToExceptions` strict flags. Two test suites: `unit` and `integration`.
- `_doing_it_wrong()` guard on the presentation-map silent-drop branch in `outpost_render_admin_notices()`. Surfaces missing map entries via Query Monitor's `doing_it_wrong` panel even when `WP_DEBUG=false`.

### Changed (Session A1)
- `outpost.php` refactored to thin procedural shims: `outpost_companion_plugin_status()`, `outpost_indieauth_status()`, `outpost_micropub_status()` now delegate to the detector class. The shims preserve backwards compat for early call sites; new code calls `Outpost_Companion_Detector::*` directly.
- `outpost_is_ready()` now calls `Outpost_Companion_Detector::first_unsatisfied()` instead of hard-coding the chain order. Future chain extensions propagate automatically.
- `outpost_render_admin_notices()` collapsed onto `first_unsatisfied()` plus a small co-located presentation map. Removed the per-state hand-written branches; the same `outpost_render_dependency_notice()` helper now handles every dependency.
- `composer.json`: added `10up/wp_mock ^1.0`. PHPUnit pinned to `^9.6` (was `^10.5`) for WP_Mock's Mockery compat window. Test PSR-4 namespaces split into `Outpost\Tests\Unit\` and `Outpost\Tests\Integration\`.

### Changed (Session A0 follow-up — already shipped)
- Gate detects IndieAuth status as the most-upstream dependency, ahead of Micropub. Discovered during Session A0 staging test: the WordPress.org Micropub plugin hard-requires IndieAuth at its own preflight, so a Micropub-active-but-IndieAuth-missing environment looks `is_plugin_active()`-true but has no Micropub endpoints registered. Notices now surface IndieAuth → Micropub → ready in upstream-first order.

## [0.1.0] — 2026-05-01

### Added
- Initial plugin scaffold (Session A0).
- Plugin bootstrap (`outpost.php`) with header metadata, requirements check (WP 6.5+, PHP 8.2+), and hybrid Micropub gate.
- `outpost_micropub_status()` helper returns `'active'`, `'inactive'`, or `'absent'` for the three observable states of the required Micropub companion.
- Admin notice that adapts to the Micropub status: install link when absent, activation link when inactive, silence when active.
- Directory tree per the plugin's architectural plan (Section 9.1 of the design prompt).
- Development tooling: PHPCS, PHPStan, PHPUnit, Vite, TypeScript, Preact, ESLint, Prettier, Playwright, vite-plugin-pwa.
- Project metadata: `CLAUDE.md`, `README.md`, `readme.txt` with Credits section naming prior art.

### Notes
- This release does not yet include the PWA shell, composer modes, REST endpoints, or service worker. Those land in subsequent sessions per the build plan.

[Unreleased]: https://github.com/courtneyr-dev/outpost/compare/v0.1.8...HEAD
[0.1.8]: https://github.com/courtneyr-dev/outpost/compare/v0.1.4...v0.1.8
[0.1.4]: https://github.com/courtneyr-dev/outpost/compare/v0.1.0...v0.1.4
[0.1.0]: https://github.com/courtneyr-dev/outpost/releases/tag/v0.1.0
