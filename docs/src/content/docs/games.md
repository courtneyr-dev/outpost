---
title: Log and collect games
description: "Log a game you played from Outpost, add it to your Games Collector catalog as a draft, and save wishes and acquisitions from a shared game page."
---

Outpost logs games through Post Kinds for IndieWeb, and Post Kinds talks to Games Collector. Outpost never writes a catalog record itself: it asks Post Kinds, which creates Games Collector drafts. This page describes Outpost at commit `5a0e329f`, with Post Kinds at `10bb4cb0` and Games Collector 2.0.0.

## What you see with each plugin

Outpost asks your site which companions are active each time the composer loads, and shows only what the site supports.

| Active on your site | What the Play and Game composers offer |
| --- | --- |
| Outpost only | Play and Game posts publish as notes, without session fields or game lookups. A shared BoardGameGeek or RPGGeek page opens the Bookmark picker. |
| Outpost and Post Kinds | **Look it up** (BoardGameGeek and RAWG), session fields, the review step, and the Wishlist and Acquisition picker for a shared game page. |
| Outpost, Post Kinds and Games Collector 2.0.0 | Everything above, plus **Search my library** for games in your catalog and **Add to collection** after a lookup pick. Adding works once catalog writes are on in Post Kinds; until then the panel shows Post Kinds' reason. |

Post Kinds controls whether catalog writes are on, and that switch has no settings screen yet. See [Add a game to your collection in Post Kinds](https://courtneyr-dev.github.io/post-kinds-for-indieweb/games-collector/#add-a-game-to-your-collection).

## Who owns which data

- **Games Collector** owns your catalog: one `gc_game` post per copy you own.
- **Post Kinds for IndieWeb** owns each play, wish, acquisition and review, the game reference stored with it, and the session details. It's the only plugin that creates catalog records, and only as drafts.
- **Outpost** owns capture: the composer, the share target and the offline queue. It sends posts through Micropub and asks Post Kinds for the rest.

Publishing a play, wish or acquisition never changes your catalog. The full table is on the [Post Kinds Games Collector page](https://courtneyr-dev.github.io/post-kinds-for-indieweb/games-collector/#who-owns-which-data).

## Set up BoardGameGeek

Outpost has no BoardGameGeek token of its own. Every game lookup goes through Post Kinds, so set the token once in Post Kinds under **Reactions → API Connections**, on the **BoardGameGeek** card. Leave Games Collector's `GC_BGG_API_TOKEN` unset. The steps are in [Set up BoardGameGeek in Post Kinds](https://courtneyr-dev.github.io/post-kinds-for-indieweb/games-collector/#set-up-boardgamegeek).

## Log a game you played

1. Open the **Doing** tab and switch to **Play** (or **Game**).
2. Pick the game one of three ways:
   - **Search my library** lists games in your catalog. Picking one says "Linked to your library copy. The post will show you own this game." **Unlink library copy** removes the link.
   - **Look it up** searches BoardGameGeek and RAWG. A play picked this way names the game and makes no claim that you own it. Two known lookup gaps: BoardGameGeek search labels an expansion as a board game, so Post Kinds saves a picked expansion as `bgg:boardgame`, and RAWG's cache can return the answer for a different RAWG search. Both are tracked follow-ups in Post Kinds.
   - Paste the game's BoardGameGeek, RPGGeek or RAWG address.
3. Fill in **Session (optional)**: **Date played**, **Minutes played**, **Session label** and, with **Add player**, each player's name and score.
4. Select **Post play** (**Post game** in Game). The composer opens the review, headed **Review before posting**, which lists what **Goes public** and what **Stays private**. Select **Edit** to change something.
5. Select the same button again to post.

Players and scores stay private: only people who can edit the post see them. Outpost sends them in a second request after the post is created, never in the Micropub post itself. If that second request fails, the composer keeps your players and library link and offers **Save session details again**, which resends the session as it was when you confirmed.

A library pick links your copy only after Post Kinds returns that game's address. If it can't, the composer says "Nothing was linked." and the play stays unlinked.

While your site supports session details, Play and Game posts skip the offline queue, because a queued Micropub post would lose the session. If the connection drops after you post, the composer says it can't tell whether the play posted. Check your site before posting again.

## Add a game to your collection

With Games Collector active, **Add to collection** shows above the review step after you pick a game with **Look it up**. It doesn't show for a library pick, since that game is already in your catalog, or for an address you paste or type.

1. Select **Add to collection**.
2. Confirm "Add “*title*” to your collection as a draft?".
3. Outpost says "Added “*title*” to your collection as draft record *number*."

Review and publish the draft in Games Collector. For a BoardGameGeek game, Post Kinds fills the player range, age and play time from its own BoardGameGeek lookup. If that lookup fails, nothing is written and the panel says why.

If your catalog already has a record with the same BoardGameGeek ID, nothing is written. You get **Link to the existing record** first. A match also tells you the record's post ID when that record is private; see [Post Kinds privacy and syndication](https://courtneyr-dev.github.io/post-kinds-for-indieweb/games-collector/#privacy-and-syndication). To own two copies, add the game again and select **Confirm new copy**.

Offline, confirming saves the request: "Saved. “*title*” will be added when you're back online." A double tap, a retry or an offline replay sends the same request, so you get one draft.

Known gaps:

- A game without a BoardGameGeek ID (RPGGeek, RAWG or Steam) has no duplicate check, so a second tab, or a title edit before you confirm, can make a second draft.
- **Link to the existing record** fails while that record is a draft, because Post Kinds links only published records. Publish it in Games Collector, then link.
- The two **Look it up** gaps carry over: an expansion picked from BoardGameGeek search goes to Post Kinds labeled as a board game, and a RAWG pick can carry another search's cached details into the draft's title. Check the draft before you publish it.

## Save a wish or acquisition from a game page

Share a BoardGameGeek or RPGGeek game page to Outpost. The Reply tab opens with two choices: **Wishlist** (selected) and **Acquisition**.

Outpost then saves a game reference with the page's ID and no catalog link, so the post says nothing about owning the game and adds nothing to your catalog.

Known gaps:

- The picker has no **Review** choice. To review a game, open **Doing → Review** and type the game's address.
- A share doesn't set an expansion's base game or a classification such as RPG, because the page doesn't say. Edit the post in WordPress to add them.
- BoardGameGeek version pages (`boardgameversion`) open the Bookmark picker.

## Privacy

- Player names and scores never travel in Micropub, and only people who can edit the post see them.
- The review step lists what goes public before you post.
- **Add to collection** remembers one request ID per game in your browser's session storage, so a reload reuses it. Closing the tab clears it.
- Queued collection requests wait in the offline queue with your other queued posts; see [Privacy and data](/outpost/privacy-and-data/).

Post Kinds decides what visitors and feeds see of a game. Read [Post Kinds privacy and syndication](https://courtneyr-dev.github.io/post-kinds-for-indieweb/games-collector/#privacy-and-syndication).

## Turn off or remove

- **Turn off catalog writes in Post Kinds:** **Add to collection** shows the reason and adds nothing. Logging plays still works.
- **Deactivate Games Collector:** **Search my library** and **Add to collection** go away. Plays keep their game reference.
- **Deactivate Post Kinds:** the composers fall back to plain Play and Game posts, and shared game pages open the Bookmark picker.
- **Delete Outpost:** Outpost stores no game data of its own. Game references and session details belong to Post Kinds and stay. See [Uninstall](/outpost/uninstall/).

## For developers

Every route needs a sign-in token with a composer scope (or a cookie session with the REST nonce) and `edit_posts`.

### POST /wp-json/outpost/v1/play-session

- Body: `id` (the post) and `session`: JSON with `game` (`url`, `title`, `year`, `cover_url`, `picked`, `catalog_post_id`), `date`, `minutes`, `label`, `players`.
- Answers: `saved`, `match`, `catalog`. Errors: 400 `invalid_session`, `invalid_catalog`, `outpost_catalog_mismatch`; 403 `outpost_play_unavailable`; 500 `outpost_play_session_failed`; 501 `outpost_play_session_unsupported`.

### POST /wp-json/outpost/v1/collection/status

- Body: none.
- Answers: `available`, `code`, `message`: the writer's first closed gate, or 501 `post_kinds_inactive`.

### POST /wp-json/outpost/v1/collection

- Body: `client_uuid`, `title`, `game_ref`, optional `facts`, `new_copy`.
- Answers: 201 `created`, 200 `existing` or 200 `match`. Errors: 400 `invalid_client_uuid`, `invalid_game_ref`, `invalid_facts`; 502 `collection_facts_unavailable` or `catalog_writer_error` (a writer reply in an unexpected shape); 501 `post_kinds_inactive`; the writer's 409 and 403 codes unchanged.

### POST /wp-json/outpost/v1/lookup

- Body: for `play` and `game`: `q`, plus `source`, `type`, `id`.
- Answers: forwards to Post Kinds' `/lookup/game`. `source`, `type` and `id` pass only while that route offers `local`. Outpost sends `q`, empty for an ID lookup.

`play-session` keeps `catalog` only when Post Kinds returns the record as readable and that record holds one of the game's IDs; anything else answers `outpost_catalog_mismatch` and writes nothing. It writes `_pkiw_game_ref` and the session keys through core's REST meta handling.

The composer config reports `postKinds.playSession` when Post Kinds can store sessions and `postKinds.gameLibrary` when its lookup offers `local` (`includes/class-composer-config-endpoint.php:382`, `406`). A Micropub create returns `X-Outpost-Post-Id` to a user who can edit the post.

`Outpost_Game_Share_Prefill` runs on `after_micropub` at priority 40, after Post Kinds sets the kind. It writes a game reference for a new wish (`wish-of`, `wishlist-of`), acquisition (`acquisition-of`) or review (`item`) that cites a game page, with `match: id` and `catalog: null`.

Where the code differs from the plan: the game share sources list a review mode (`includes/sources/class-source-game-base.php:74-75`), but the Reply tab offers only Wishlist and Acquisition, so a shared page can't start a review.

The game-flow end-to-end tests run against a Post Kinds and Games Collector stand-in, not the real plugins, and use Guidepup's virtual screen reader, not NVDA, JAWS, VoiceOver or TalkBack.
