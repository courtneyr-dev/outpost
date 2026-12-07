# Post Kinds mood vocabulary fixtures

Response bodies for `GET /wp-json/post-kinds-indieweb/v1/moods`, the route
Post Kinds for IndieWeb adds in PKIW #211 (1.8.2-rc.1). The contract is
`docs/integrations/mood-labels.md` in that repo.

- `moods-en_US.json`: "Mood label spelling" set to English (United States).
- `moods-en_GB.json`: set to English (United Kingdom).

Labels and variants copy `PKIW\Mood_Vocabulary::definitions()` and
`EN_GB_VARIANTS` on the `feature/spelling-preferences` branch. `version` is
the md5 of `[spelling, locale, moods]`, as PKIW computes it. Outpost treats
`version` as opaque.

The PWA tests (`pwa/src/lib/pkiw-moods.test.ts`,
`pwa/src/components/modes/life-mode.test.tsx`) and the PHP stub
(`mood-vocabulary-stub.php`) read these files, so both sides test against one
copy of the response.

## Comic card marker

`comic-strip-stub.php` defines an empty `PKIW\Comic_Strip`. Every Post Kinds
release that builds the `post-kinds-indieweb/comic-card` from a Micropub
`read-of` entry ships that class, so Outpost treats it as the comics marker
(`Outpost_Post_Kinds_Adapter::supports_comics()`). Tests load the stub only in
a separate process.

## Game reference and play session doubles

`game-ref-stub.php` defines `PKIW\Game_Ref`, `PKIW\Play_Session` and
`PKIW\Integrations\Games_Collector` with fixed answers for the Games
Collector contract's synthetic fixtures: two BoardGameGeek URLs (FX-W1
`9000001`, FX-W2 `9000002`) and three readable catalog records (FX-C1 to
FX-C3, `9000101` to `9000103`). The play-session tests
(`tests/unit/PlaySessionEndpointTest.php`) load it in a separate process,
with `../wp-rest-post-meta-fields-stub.php` recording the meta write.

The share-source tests (`tests/unit/SourceGameShareTest.php`,
`tests/unit/GameSharePrefillTest.php`) use the same double. Its table also
holds FX-W1 with `www.` and a slug, FX-W3 (`bgg:boardgameexpansion:9000003`),
FX-W5 (`rpggeek:rpgitem:9000005`) on rpggeek.com and as an `rpgitem` page on
boardgamegeek.com, and a `boardgameversion` page (`9000006`), with the
citation URL Post Kinds gives for each provider.
