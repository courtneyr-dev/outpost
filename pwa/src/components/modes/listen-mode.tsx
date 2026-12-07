import { useEffect, useRef, useState } from 'preact/hooks';
import {
	report_post_failure,
	type HEntryProperties,
	type MicropubEnvironment,
} from '../../lib/micropub';
import { process_photo, PhotoError } from '../../lib/photo';
import {
	geocode,
	geo_uri,
	GeocodeError,
	type GeocodeResult,
} from '../../lib/geocode';
import { GeocodePicker } from '../geocode-picker';
import { MediaLookup } from '../media-lookup';
import { lookup_media, type MediaLookupResult, type MediaLookupEnvironment } from '../../lib/media-lookup';
import {
	save_play_session,
	validate_play_session,
	type PlayPlayer,
	type PlaySessionEnvironment,
	type PlaySessionPayload,
	type PlaySessionValidation,
} from '../../lib/play-session';
import { PlayReview, PlaySessionFields } from '../play-session-panel';
import { AddToCollection } from '../add-to-collection';
import { collection_activity, type CollectionEnvironment } from '../../lib/collection';
import type { OfflineQueueEnvironment } from '../../lib/offline-queue';
import { describe_public_play } from '../../lib/play-review';
import { is_network_error } from '../../lib/offline-queue';
import { ExternalLink } from '../external-link';
import {
	MediaPicker,
	all_entries_have_alt,
	type MediaEntry,
} from '../media-picker';
import { is_safe_http_url, is_safe_location_value } from '../../lib/url-validation';
import type { StoredToken } from '../../lib/token-store';
import { pkiw_kind_hint, type ComposerConfig, type PostKindSlug } from '../../lib/composer-config';
import { post_or_queue } from '../../lib/post-or-queue';
import { mark_posted_once } from '../../lib/install-prompt-state';
import { useMoreOpen } from '../../lib/composer-prefs';
import { peek_share_target, consume_share_target } from '../../lib/share-target';
import type { DoingVariant } from '../../lib/share-target';
import { fetch_source_preview, PreviewError, type PreviewEnvironment } from '../../lib/preview';
import { VoiceButton } from '../voice-button';
import { Drawer } from '../drawer';
import { draft_text, read_draft, useDraft } from '../../lib/drafts';
import { DraftStatus } from '../draft-status';
import { useRevealError } from '../../lib/use-reveal-error';
import { PublishButton } from '../publish-button';
import {
	MorePanel,
	useMorePanelValues,
	merge_more_values,
} from '../more-panel';

/**
 * Doing group — life-tracking posts that point at media, places, and
 * activities.
 *
 * Fifteen sub-modes under one tab, picked via radio, plus Comic when the
 * site's Post Kinds builds comic cards. Three shapes:
 *   - URL-anchored: Listen (listen-of), Watch (watch-of), Read and Comic
 *     (read-of), Play/Game (play-of), Jam (jam-of), Review (item), Video (video),
 *     Audio (audio) — target URL required, optional title/creator/rating.
 *   - Person-primary: Eat (eat-of), Drink (drink-of), Exercise
 *     (exercise), Craft (craft-of) — the what-was-it input is the primary
 *     property, optional venue URL/geo pin as `location`.
 *   - Composite: Checkin (location + place name) and Event (name +
 *     start/end datetimes + optional venue).
 *
 * Companion gating: these post kinds are most useful when Post Kinds for
 * IndieWeb is active (it adds proper post-type rendering). Without Post
 * Kinds, the posts still go through Micropub but render as generic notes.
 * Outpost doesn't currently runtime-detect Post Kinds at the PWA level —
 * the tab is always visible. C3b can add a "requires Post Kinds" notice
 * when companion detection is wired client-side.
 */

export interface ListenModeProps {
	token: StoredToken;
	micropubEnv?: MicropubEnvironment;
	composerConfig?: ComposerConfig;
	/** Called when a post fails because the sign-in expired (401), so the shell can offer Sign in again. */
	onSignInExpired?: () => void;
	/** Injectable environment for the metadata lookup (tests pass a stub). */
	mediaLookupEnv?: MediaLookupEnvironment;
	/** Injectable environment for the play-session save (tests pass a stub). */
	playSessionEnv?: PlaySessionEnvironment;
	/** Injectable environment for the source preview (tests pass a stub). */
	previewEnv?: PreviewEnvironment;
	/** Injectable environment for add-to-collection (tests pass a stub). */
	collectionEnv?: CollectionEnvironment;
	/** Injectable offline queue for add-to-collection (tests pass a stub). */
	collectionQueueEnv?: OfflineQueueEnvironment;
}

type Variant =
	| 'listen'
	| 'watch'
	| 'read'
	| 'comics'
	| 'play'
	| 'game'
	| 'jam'
	| 'checkin'
	| 'eat'
	| 'drink'
	| 'exercise'
	| 'craft'
	| 'event'
	| 'review'
	| 'video'
	| 'audio';

type VariantProperty =
	| 'listen-of'
	| 'jam-of'
	| 'watch-of'
	| 'read-of'
	| 'play-of'
	| 'location'
	| 'eat-of'
	| 'drink-of'
	| 'exercise'
	| 'craft-of'
	| 'item'
	| 'video'
	| 'audio';

/** Comic card properties, sent only when non-empty. */
type ComicDetailProperty =
	| 'mp-series'
	| 'mp-volume'
	| 'mp-issue-number'
	| 'mp-publisher'
	| 'mp-started-at'
	| 'mp-finished-at';

/**
 * Per-variant feature flags drive conditional rendering and submit-payload
 * shape. Adding a feature is a row-level edit on VARIANTS rather than another
 * `variant === 'x'` branch in JSX — keeps the form rendering uniform.
 */
interface VariantConfig {
	label: string;
	property: VariantProperty;
	/** Post Kinds kind slug this variant maps to (sent as `pkiw-kind`
	 *  when the Post Kinds companion is active). Game maps to `play` —
	 *  it's a label difference, not a distinct kind. */
	kind: PostKindSlug;
	targetLabel: string;
	contentLabel: string;
	submitLabel: string;
	/** Whether the target URL is required. Eat/Drink may be context-free. */
	targetRequired: boolean;
	/** Show the per-kind primary input (artist for listen/jam, director for
	 *  watch, author for read, food/drink for eat/drink, place for checkin). */
	personLabel?: string;
	/** Short name the publish hint uses when the person field is the
	 *  required one and its label is a question. Defaults to personLabel. */
	personName?: string;
	/** Property the personLabel maps to in the Micropub payload. */
	personProperty?: 'author' | 'name';
	/** Show the read-status dropdown (Read kind only). */
	hasReadStatus?: boolean;
	/** Show the rating input (media-consumption kinds). */
	hasRating?: boolean;
	/** Show the title input (Watch primarily). */
	hasTitle?: boolean;
	/** Show the OpenStreetMap geocode lookup (Checkin and Eat/Drink). */
	hasGeocode?: boolean;
	/** Offer an optional user-attached photo. Every Doing kind takes one
	 *  except `video`, whose payload is the linked video itself. */
	hasPhoto?: boolean;
	/** Show the start / end datetime inputs (Event only). */
	hasStart?: boolean;
	hasEnd?: boolean;
	/** Show Series, Volume, Issue number, Publisher, Started and Finished,
	 *  sent as the `mp-*` properties Post Kinds' comic card reads. */
	hasComicDetails?: boolean;
	/** Send a looked-up or source-preview cover as `mp-cover-image` (plus
	 *  alt text) instead of `photo`. The Micropub plugin downloads every
	 *  `photo` into the media library; Post Kinds reads the cover URL. */
	coverAsCoverImage?: boolean;
	/** Post Kinds capability the server must report in
	 *  `composerConfig.postKinds` before the picker offers this variant. */
	requiresPostKinds?: keyof NonNullable<ComposerConfig['postKinds']>;
	/** Post Kinds metadata lookup category. When set, the mode shows the
	 *  one-tap MediaLookup search that fills title/creator/cover from Post
	 *  Kinds' lookup APIs. Eat/Drink/Exercise have no catalog to search. */
	lookup?: 'video' | 'book' | 'music' | 'game' | 'venue';
}

/** Human label for the MediaLookup search input, per lookup category. */
function lookup_label(category: NonNullable<VariantConfig['lookup']>): string {
	switch (category) {
		case 'video':
			return 'Look up a movie or show';
		case 'book':
			return 'Look up a book';
		case 'music':
			return 'Look up an album or track';
		case 'game':
			return 'Look up a game';
		case 'venue':
			return 'Look up a place';
	}
}

const VARIANTS: Record<Variant, VariantConfig> = {
	listen: {
		label: 'Listen',
		property: 'listen-of',
		targetLabel: 'Track or album URL',
		kind: 'listen',
		contentLabel: 'Optional comment',
		submitLabel: 'Post listen',
		hasPhoto: true,
		targetRequired: true,
		hasTitle: true,
		personLabel: 'Artist',
		personProperty: 'author',
		hasRating: true,
		lookup: 'music',
	},
	watch: {
		label: 'Watch',
		property: 'watch-of',
		kind: 'watch',
		targetLabel: 'Movie or show URL',
		contentLabel: 'Body (optional)',
		submitLabel: 'Post watch',
		hasPhoto: true,
		targetRequired: true,
		hasTitle: true,
		personLabel: 'Director (optional)',
		personProperty: 'author',
		hasRating: true,
		lookup: 'video',
	},
	read: {
		label: 'Read',
		property: 'read-of',
		kind: 'read',
		targetLabel: 'Book URL',
		contentLabel: 'Optional comment',
		submitLabel: 'Post read',
		hasPhoto: true,
		targetRequired: true,
		hasTitle: true,
		personLabel: 'Author',
		personProperty: 'author',
		hasReadStatus: true,
		hasRating: true,
		lookup: 'book',
	},
	comics: {
		// Post Kinds builds a comic card from a `read-of` entry carrying
		// `pkiw-kind: comics`. Only offered when the installed Post Kinds can
		// build it; an older one would set the term but render a read card.
		label: 'Comic',
		property: 'read-of',
		kind: 'comics',
		targetLabel: 'Comic URL',
		contentLabel: 'Optional comment',
		submitLabel: 'Post comic',
		hasPhoto: true,
		targetRequired: true,
		hasTitle: true,
		personLabel: 'Creators',
		personProperty: 'author',
		hasReadStatus: true,
		hasRating: true,
		hasComicDetails: true,
		coverAsCoverImage: true,
		requiresPostKinds: 'comics',
	},
	play: {
		label: 'Play',
		property: 'play-of',
		targetLabel: 'Game URL',
		contentLabel: 'Optional comment',
		submitLabel: 'Post play',
		hasPhoto: true,
		kind: 'play',
		targetRequired: true,
		hasTitle: true,
		hasRating: true,
		lookup: 'game',
	},
	game: {
		label: 'Game',
		// Per Post Kinds, Game and Play share the play-of property — they
		// render with different post-kind labels but the underlying h-entry
		// shape is identical.
		property: 'play-of',
		targetLabel: 'Game URL',
		contentLabel: 'Optional comment',
		submitLabel: 'Post game',
		hasPhoto: true,
		kind: 'play',
		targetRequired: true,
		hasTitle: true,
		hasRating: true,
		lookup: 'game',
	},
	jam: {
		// A jam is a deliberate "this is my track right now" highlight,
		// distinct from a listen log. Post Kinds' canonical property is
		// `jam-of` (the jam card's u-jam-of); the pkiw-kind hint keeps
		// classification correct either way.
		label: 'Jam',
		property: 'jam-of',
		kind: 'jam',
		targetLabel: 'Track URL',
		contentLabel: 'Why this track?',
		submitLabel: 'Post jam',
		hasPhoto: true,
		targetRequired: true,
		hasTitle: true,
		personLabel: 'Artist',
		personProperty: 'author',
		hasRating: true,
		lookup: 'music',
	},
	checkin: {
		label: 'Checkin',
		property: 'location',
		kind: 'checkin',
		targetLabel: 'Location URL or geo:lat,lon',
		contentLabel: 'Optional note',
		submitLabel: 'Post checkin',
		hasPhoto: true,
		targetRequired: true,
		personLabel: 'Place name (optional)',
		personProperty: 'name',
		hasGeocode: true,
		lookup: 'venue',
	},
	eat: {
		// Post Kinds maps Eat to `eat-of` (food name string), with optional
		// location URL/coords as a sibling property. The "target URL" here is
		// the optional venue — the food-name input is the post's primary
		// content.
		label: 'Eat',
		property: 'eat-of',
		kind: 'eat',
		targetLabel: 'Venue URL or geo:lat,lon (optional)',
		contentLabel: 'Optional note',
		submitLabel: 'Post meal',
		hasPhoto: true,
		targetRequired: false,
		personLabel: 'What did you eat?',
		personName: 'Food',
		personProperty: 'name', // posted as eat-of via property mapping below
		hasGeocode: true,
	},
	drink: {
		label: 'Drink',
		property: 'drink-of',
		kind: 'drink',
		targetLabel: 'Venue URL or geo:lat,lon (optional)',
		contentLabel: 'Optional note',
		submitLabel: 'Post drink',
		hasPhoto: true,
		targetRequired: false,
		personLabel: 'What did you drink?',
		personName: 'Drink',
		personProperty: 'name',
		hasGeocode: true,
	},
	exercise: {
		// Exercise lives in Doing (not Life) because its primary axis is
		// activity-as-event, with optional location/venue much like a
		// Checkin. The activity name maps to the `exercise` h-entry
		// property; the optional location URL/geo URI maps to `location`.
		label: 'Exercise',
		property: 'exercise',
		kind: 'exercise',
		targetLabel: 'Venue URL or geo:lat,lon (optional)',
		contentLabel: 'How did it feel? (optional)',
		submitLabel: 'Post exercise',
		hasPhoto: true,
		targetRequired: false,
		personLabel: 'What activity?',
		personName: 'Activity',
		personProperty: 'name', // routed to `exercise` via the eat/drink-shaped branch below
		hasGeocode: true,
	},
	craft: {
		// Post Kinds: `craft-of` — making something by hand (knitting,
		// woodworking, 3D printing). The thing made is the primary input,
		// same person-primary shape as Eat/Drink/Exercise; the optional
		// URL is where it happened (or a geo: pin).
		label: 'Craft',
		property: 'craft-of',
		kind: 'craft',
		targetLabel: 'Location URL or geo:lat,lon (optional)',
		contentLabel: 'Notes (optional)',
		submitLabel: 'Post craft',
		hasPhoto: true,
		targetRequired: false,
		personLabel: 'What did you make?',
		personName: 'Project',
		personProperty: 'name', // routed to `craft-of` via the person-primary branch below
		hasGeocode: true,
	},
	event: {
		// Post Kinds event: h-entry with `name` (event name), `start`/`end`
		// datetimes, and optional `location`. The property below only
		// receives the optional venue URL/geo pin — the event branch in the
		// submit handler owns the rest of the routing.
		label: 'Event',
		property: 'location',
		kind: 'event',
		targetLabel: 'Venue URL or geo:lat,lon (optional)',
		contentLabel: 'Event details (optional)',
		submitLabel: 'Post event',
		hasPhoto: true,
		targetRequired: false,
		personLabel: 'Event name',
		personProperty: 'name',
		hasGeocode: true,
		hasStart: true,
		hasEnd: true,
	},
	review: {
		// Post Kinds review: the reviewed item's URL rides in `item`
		// (flattened h-review p-item), with `name` and a 1–5 `rating`.
		label: 'Review',
		property: 'item',
		kind: 'review',
		targetLabel: 'Item URL',
		contentLabel: 'Your review',
		submitLabel: 'Post review',
		hasPhoto: true,
		targetRequired: true,
		hasTitle: true,
		hasRating: true,
	},
	video: {
		// Post Kinds video: a video-centric post. URL paste only (same
		// contract as the snapshot variants' video field) — the URL is
		// posted verbatim as the standard `video` property.
		label: 'Video',
		property: 'video',
		kind: 'video',
		targetLabel: 'Video URL',
		contentLabel: 'Optional description',
		submitLabel: 'Post video',
		targetRequired: true,
		hasTitle: true,
	},
	audio: {
		// Post Kinds audio: an audio-centric post (voice memo, episode).
		// URL paste only, posted verbatim as the standard `audio` property.
		label: 'Audio',
		property: 'audio',
		kind: 'audio',
		targetLabel: 'Audio URL',
		contentLabel: 'Optional description',
		submitLabel: 'Post audio',
		hasPhoto: true,
		targetRequired: true,
		hasTitle: true,
	},
};

const VARIANT_ORDER: Variant[] = [
	'listen',
	'watch',
	'read',
	'comics',
	'play',
	'game',
	'jam',
	'checkin',
	'eat',
	'drink',
	'exercise',
	'craft',
	'event',
	'review',
	'video',
	'audio',
];

/**
 * Variant labels in picker order; Home lists them as the tab's inventory.
 * Variants that depend on a Post Kinds capability are left out, because
 * Home can't promise them on every site.
 */
export const DOING_VARIANT_LABELS: readonly string[] = VARIANT_ORDER.filter(
	(id) => !VARIANTS[id].requiresPostKinds,
).map((id) => VARIANTS[id].label);

/** Variants the picker offers on this site, in picker order. */
function available_variants(config: ComposerConfig | undefined): Variant[] {
	return VARIANT_ORDER.filter((id) => {
		const capability = VARIANTS[id].requiresPostKinds;
		return !capability || config?.postKinds?.[capability] === true;
	});
}

function is_variant(value: unknown): value is Variant {
	return typeof value === 'string' && (VARIANT_ORDER as string[]).includes(value);
}

function is_read_status(value: unknown): value is '' | 'to-read' | 'reading' | 'finished' {
	return value === '' || value === 'to-read' || value === 'reading' || value === 'finished';
}

type Status =
	| { kind: 'idle' }
	| { kind: 'discovering-endpoint' }
	| { kind: 'processing-photo' }
	| { kind: 'uploading-photo'; current: number; total: number }
	| { kind: 'posting' }
	| { kind: 'posted'; location?: string; sessionWarning?: string }
	| { kind: 'queued' }
	| { kind: 'error'; message: string };

/**
 * Drain the share-target stash only when this Doing tab is the
 * intended target. Mirrors the F6 / Phase E0 pattern used by Note
 * and Reply modes so the stash isn't drained by an unrelated tab.
 *
 * F7 Spotify → variant='listen', F15 YouTube → variant='watch',
 * F16 Goodreads / Readwise → variant='read', etc. The url+content
 * are pre-populated from the share payload so the user lands on the
 * right Doing variant with the URL already in u-listen-of /
 * u-watch-of / u-read-of (per-variant routing inside ListenMode's
 * submit handler).
 */
function consume_share_target_for_doing(): {
	variant?: DoingVariant;
	url?: string;
	content?: string;
	sourceId?: string;
} {
	const data = peek_share_target();
	if (!data || data.tab !== 'listen') return {};
	consume_share_target();
	const out: { variant?: DoingVariant; url?: string; content?: string; sourceId?: string } = {};
	if (data.doingVariant) out.variant = data.doingVariant;
	if (data.url) out.url = data.url;
	if (data.content) out.content = data.content;
	if (data.sourceId) out.sourceId = data.sourceId;
	return out;
}

/**
 * Map Doing-tab variant → WordPress post format. Used by `mp-post-format`
 * so the Post Formats for Block Themes companion classifies the post when
 * Outpost can decide unambiguously from the variant choice alone.
 *
 *   - listen / jam       → audio (always audio — track, album, podcast)
 *   - watch              → video (always video)
 *
 * Variants whose format depends on attached media (Checkin / Eat / Drink /
 * Exercise — may carry images / video / both / neither) intentionally
 * return null. Outpost leaves `mp-post-format` unset so PFBT_Format_Detector
 * (auto-detection re-enabled in PFBT v2.3.0+) decides from the post content
 * on save. Per coordination contract C1: when Outpost DOES set
 * `mp-post-format`, the Micropub bridge calls
 * `PFBT_Format_Detector::mark_as_manual()` so the detector respects
 * Outpost's choice on subsequent saves.
 *
 * Read / Play / Game are URL-anchored without a clean format mapping —
 * also null; user's More-panel selection or site default wins.
 */
function post_format_for_variant(variant: Variant): string | null {
	switch (variant) {
		case 'listen':
		case 'jam':
		case 'audio':
			return 'audio';
		case 'watch':
		case 'video':
			return 'video';
		default:
			return null;
	}
}

/** Streaming hosts WordPress/Post Kinds oEmbed into an inline player. */
const EMBEDDABLE_MEDIA_HOSTS = [
	'open.spotify.com',
	'spotify.link',
	'youtube.com',
	'youtu.be',
	'music.apple.com',
	'soundcloud.com',
	'bandcamp.com',
	'tidal.com',
	'deezer.com',
	'mixcloud.com',
];

/**
 * Whether a target URL points at a streaming provider that oEmbeds into a
 * player showing its own artwork. When it does, the composer suppresses the
 * separately looked-up cover so the art isn't duplicated beneath the card.
 */
function is_embeddable_media_url(url: string): boolean {
	let host: string;
	try {
		host = new URL(url).hostname.toLowerCase();
	} catch {
		return false;
	}
	return EMBEDDABLE_MEDIA_HOSTS.some((provider) => host === provider || host.endsWith('.' + provider));
}

export function ListenMode({
	token,
	micropubEnv,
	composerConfig,
	onSignInExpired,
	mediaLookupEnv,
	playSessionEnv,
	previewEnv,
	collectionEnv,
	collectionQueueEnv,
}: ListenModeProps) {
	const initial_share = consume_share_target_for_doing();
	// A share wins over an unsent draft, as in NoteMode.
	const [draft] = useState(() =>
		initial_share.variant || initial_share.url || initial_share.content
			? null
			: read_draft('listen', token.me),
	);
	const d = draft?.fields;
	const draft_variant = draft?.meta.variant;
	const draft_read_status = draft?.meta.readStatus;

	// The variant the person (or a draft or share) picked. A variant the site
	// can't offer yet falls back to Listen; the pick is kept, so a Comic
	// draft reopens on Comic once the composer config confirms support.
	const [picked_variant, setVariant] = useState<Variant>(
		initial_share.variant ?? (is_variant(draft_variant) ? draft_variant : 'listen'),
	);
	const variant_options = available_variants(composerConfig);
	const variant: Variant = variant_options.includes(picked_variant) ? picked_variant : 'listen';
	const [target_url, setTargetUrl] = useState(initial_share.url ?? draft_text(d?.target));
	// Source-id from share-target dispatch. It enables the "Fill in details
	// from this link" action and is passed through to the submission so
	// downstream filters (e.g., post-format inference) can see it.
	const [source_id] = useState(initial_share.sourceId ?? '');
	const [filling_details, setFillingDetails] = useState(false);
	// Cover URL + publication populated by the source preview.
	// User-invisible state — they round-trip into the h-entry submission
	// as `u-photo` and `p-publication` respectively.
	const [cover_url, setCoverUrl] = useState(draft_text(draft?.meta.cover));
	const [publication, setPublication] = useState(draft_text(draft?.meta.publication));
	// Unified per-variant primary input. The `personLabel` config decides
	// what the user sees ("Artist" / "Director" / "Author" / "Place name" /
	// "What did you eat?"). The submit handler below routes the value to
	// the appropriate h-entry property based on `personProperty`.
	const [person_name, setPersonName] = useState(draft_text(d?.person));
	const [watch_title, setWatchTitle] = useState(draft_text(d?.watchTitle));
	const [read_status, setReadStatus] = useState<'' | 'to-read' | 'reading' | 'finished'>(
		is_read_status(draft_read_status) ? draft_read_status : '',
	);
	// Event start/end — datetime-local values, submitted as h-event
	// `start`/`end`. Only read by the event branch (gated on hasStart /
	// hasEnd), so stale values never leak into other variants.
	const [event_start, setEventStart] = useState(draft_text(d?.eventStart));
	const [event_end, setEventEnd] = useState(draft_text(d?.eventEnd));
	const [rating, setRating] = useState(draft_text(d?.rating));
	// Comic details, read only when the variant has hasComicDetails.
	const [comic_series, setComicSeries] = useState(draft_text(d?.comicSeries));
	const [comic_volume, setComicVolume] = useState(draft_text(d?.comicVolume));
	const [comic_issue, setComicIssue] = useState(draft_text(d?.comicIssue));
	const [comic_publisher, setComicPublisher] = useState(draft_text(d?.comicPublisher));
	const [comic_started, setComicStarted] = useState(draft_text(d?.comicStarted));
	const [comic_finished, setComicFinished] = useState(draft_text(d?.comicFinished));
	const [content, setContent] = useState(initial_share.content ?? draft_text(d?.content));
	const [status, setStatus] = useState<Status>({ kind: 'idle' });
	// Play and Game (OUT-PLAY). `game_pick` records the lookup row the author
	// picked: its game URL, year and, for a library row, its catalog post ID.
	// The pick counts only while the Game URL field still holds `url`, so
	// typing another URL drops the ownership claim. Session fields and
	// players aren't kept in the local draft.
	const [game_pick, setGamePick] = useState<{
		url: string;
		year: string;
		catalogPostId: number | null;
	} | null>(null);
	const [resolving_game, setResolvingGame] = useState(false);
	// Why the last library pick linked nothing; cleared by the next pick or a typed URL.
	const [library_note, setLibraryNote] = useState<string | null>(null);
	// Bumped by every pick, unlink and typed game URL. A library pick's ID
	// lookup applies its answer only if nothing changed while it ran.
	const pick_seq = useRef(0);
	const [play_date, setPlayDate] = useState('');
	const [play_minutes, setPlayMinutes] = useState('');
	const [play_label, setPlayLabel] = useState('');
	const [players, setPlayers] = useState<PlayPlayer[]>([]);
	const [reviewing, setReviewing] = useState(false);
	// A play that posted but whose session didn't save. The form stays, and
	// the author can send the same session to the same post again.
	const [session_retry, setSessionRetry] = useState<{
		postId: number | null;
		session: PlaySessionPayload;
		location?: string;
	} | null>(null);
	const [retrying_session, setRetryingSession] = useState(false);
	// The activity this composer is writing, for add-to-collection's client
	// UUID. It survives a reload in this tab and changes after each post.
	const [collect_activity, setCollectActivity] = useState(() => collection_activity(collectionEnv ?? {}));
	const error_ref = useRef<HTMLDivElement>(null);
	useRevealError(error_ref, status.kind === 'error' ? status.message : null);
	const [endpoint, setEndpoint] = useState<string | null>(null);
	const [more_values, setMoreValues, resetMoreValues] = useMorePanelValues(composerConfig);
	const [more_open, setMoreOpen] = useMoreOpen();

	// Geocode-search state, used by checkin / eat / drink (any variant whose
	// config has `hasGeocode: true`).
	const [geo_query, setGeoQuery] = useState('');
	const [geo_results, setGeoResults] = useState<GeocodeResult[]>([]);
	const [geo_searching, setGeoSearching] = useState(false);
	const [geo_error, setGeoError] = useState<string | null>(null);
	const [geo_attribution, setGeoAttribution] = useState('');
	// Optional location picker for the non-hasGeocode variants (listen,
	// watch, read, play, game, jam). hasGeocode variants drive location
	// through the inline target_url + person_name flow above; the
	// "everywhere else" pattern matches the picker used in Note / Reply /
	// Photo / Life / Recipe — venue name + optional OSM coordinates.
	const [picked_location, setPickedLocation] = useState<GeocodeResult | null>(null);
	const [venue_name, setVenueName] = useState(draft_text(d?.venue));

	// User-attached media for the snapshot-shaped variants (Checkin / Eat /
	// Drink / Exercise — every variant whose config has hasGeocode: true).
	// Per Decision 1 of the 2026-05-13 locked-decisions doc, these variants
	// accept image attachments (file upload via the Micropub media endpoint,
	// same pipeline as PhotoMode) AND a single optional video URL paste (no
	// client-side upload — the URL gets posted verbatim as the `video`
	// h-entry property and downstream consumers handle embedding).
	const [media_entries, setMediaEntries] = useState<MediaEntry[]>([]);
	const [video_url, setVideoUrl] = useState(draft_text(d?.video));
	const saved_draft = useDraft({
		mode: 'listen',
		me: token.me,
		fields: {
			target: target_url,
			person: person_name,
			watchTitle: watch_title,
			eventStart: event_start,
			eventEnd: event_end,
			rating,
			comicSeries: comic_series,
			comicVolume: comic_volume,
			comicIssue: comic_issue,
			comicPublisher: comic_publisher,
			comicStarted: comic_started,
			comicFinished: comic_finished,
			content,
			video: video_url,
			venue: venue_name,
		},
		meta: { variant: picked_variant, readStatus: read_status, cover: cover_url, publication },
		restored: draft !== null,
	});
	// Media endpoint is discovered once per session and cached, matching
	// PhotoMode's pattern. Discovery only fires when the submit handler
	// actually needs to upload images.
	const [media_endpoint, setMediaEndpoint] = useState<string | null>(null);

	// Clear user-attached media when switching variants. A user picking a
	// photo for Checkin then switching to Listen would otherwise see the
	// photo "follow" the variant change, which is surprising — and Listen's
	// existing source-preview cover would conflict with it.
	useEffect(() => {
		setMediaEntries((current) => {
			for (const entry of current) {
				URL.revokeObjectURL(entry.preview_url);
			}
			return [];
		});
		setVideoUrl('');
	}, [variant]);

	// Stale geocode results from a previous variant would otherwise re-render
	// when the user comes back to a hasGeocode variant. Clear on switch.
	useEffect(() => {
		setGeoQuery('');
		setGeoResults([]);
		setGeoError(null);
	}, [variant]);

	// Fill Title / Artist / cover from the shared link's source, only when
	// the person asks (T10). A share or a link that lands here may come
	// from any page, so arrival prefills the visible fields but never sends
	// a request on the person's behalf. Best-effort: a failure leaves the
	// fields for the person to type.
	const handle_fill_from_link = async (): Promise<void> => {
		const url = target_url.trim();
		if (!source_id || !url || filling_details) return;
		setFillingDetails(true);
		try {
			const result = await fetch_source_preview(
				{ url, accessToken: token.accessToken, sourceId: source_id },
				...(previewEnv ? [previewEnv] : []),
			);
			const e = result.extracted;
			const name = e['p-name'] ?? e.name ?? '';
			const author = e['p-author'] ?? e.author ?? '';
			const photo = e['u-photo'] ?? e.photo ?? '';
			const pub = e['p-publication'] ?? e.publication ?? '';
			if (name && !watch_title) setWatchTitle(name);
			if (author && !person_name) setPersonName(author);
			if (photo) setCoverUrl(photo);
			if (pub) setPublication(pub);
		} catch (err) {
			if (typeof console !== 'undefined') {
				const code = err instanceof PreviewError ? err.code : 'unknown';
				console.warn('Outpost: source preview pre-fill failed (' + code + ')');
			}
		} finally {
			setFillingDetails(false);
		}
	};

	const handle_geocode_search = async (event?: Event): Promise<void> => {
		event?.preventDefault();
		const q = geo_query.trim();
		if (q.length < 2) return;
		setGeoSearching(true);
		setGeoError(null);
		setGeoResults([]);
		try {
			const response = await geocode({
				query: q,
				accessToken: token.accessToken,
			});
			setGeoResults(response.results);
			setGeoAttribution(response.attribution);
			if (response.results.length === 0) {
				setGeoError('No matches. Try a different search.');
			}
		} catch (err) {
			const message =
				err instanceof GeocodeError
					? err.code === 'rate_limited'
						? `Too many lookups — try again in ${String(err.retryAfter ?? 60)}s.`
						: err.message
					: err instanceof Error
						? err.message
						: 'Search failed';
			setGeoError(message);
		} finally {
			setGeoSearching(false);
		}
	};

	const handle_geocode_pick = (result: GeocodeResult): void => {
		// Fill the URL field with a geo: URI (RFC 5870). For Checkin we also
		// fill the place name from the OSM display name; for Eat/Drink we
		// leave the food/drink name alone (the user's already typed what
		// they're eating; the location is contextual).
		setTargetUrl(geo_uri(result.lat, result.lon));
		if (variant === 'checkin') {
			setPersonName(result.displayName);
		}
		setGeoResults([]);
		setGeoQuery('');
	};

	// Fill composer fields from a Post Kinds metadata lookup result. Variant-
	// aware: title-bearing kinds (watch/read/listen/jam/play/game) route the
	// title to the Title field and creator to the person input (artist /
	// director / author); Checkin has no Title field, so the result title is
	// the place name (person input). Cover art and a canonical URL (when the
	// provider returns one) fill too; an empty result.url keeps whatever the
	// user typed. The referenced poster URL is NOT uploaded to the media
	// library — it rides through as `u-photo` verbatim (Courtney's call).
	const handle_lookup_select = (result: MediaLookupResult): void => {
		const config_for_select = VARIANTS[variant];
		if (config_for_select.hasTitle) {
			if (result.title) setWatchTitle(result.title);
			if (result.creator) setPersonName(result.creator);
		} else if (result.title) {
			setPersonName(result.title);
		}
		if (result.cover) setCoverUrl(result.cover);
		if (result.url) setTargetUrl(result.url);
		if (play_flow) {
			pick_seq.current += 1;
			setResolvingGame(false);
			setLibraryNote(null);
			setGamePick({ url: (result.url || target_url).trim(), year: result.year, catalogPostId: null });
		}
		setStatus({ kind: 'idle' });
	};

	// A library row names a catalog record and, often, an untyped BGG ID.
	// Outpost doesn't type it: it asks Post Kinds for that provider's record
	// by ID through the same lookup proxy, and takes the game URL Post Kinds
	// returns. The pick links the library copy only once that URL is known.
	// Without an ID, or if the lookup fails, nothing is linked and the note
	// says so: a library link with no game URL would post a play of nothing.
	const handle_library_select = async (result: MediaLookupResult): Promise<void> => {
		if (!result.catalog) return;
		const catalog_post_id = result.catalog.postId;
		pick_seq.current += 1;
		const seq = pick_seq.current;
		if (result.title) setWatchTitle(result.title);
		setTargetUrl('');
		setGamePick(null);
		setLibraryNote(null);
		setStatus({ kind: 'idle' });
		const not_linked = `Couldn’t find the game link for record ${String(catalog_post_id)} in your library. Nothing was linked. Look the game up or paste its URL.`;
		if (!result.provider || !result.providerId) {
			setLibraryNote(not_linked);
			return;
		}

		setResolvingGame(true);
		let row: MediaLookupResult | undefined;
		try {
			const params = {
				kind: variant,
				source: result.provider,
				id: result.providerId,
				accessToken: token.accessToken,
			};
			const rows = mediaLookupEnv ? await lookup_media(params, mediaLookupEnv) : await lookup_media(params);
			row = rows.find((r) => is_safe_http_url(r.url));
		} catch {
			row = undefined;
		}
		if (seq !== pick_seq.current) return;
		setResolvingGame(false);
		if (!row) {
			setLibraryNote(not_linked);
			return;
		}
		setTargetUrl(row.url);
		if (row.cover && is_safe_http_url(row.cover)) setCoverUrl(row.cover);
		setGamePick({ url: row.url, year: row.year || result.year, catalogPostId: catalog_post_id });
	};

	// "Link to the existing record" from add-to-collection. The play links a
	// catalog record the way a library pick does, through Post Kinds'
	// `catalog` reference, which the play-session route checks again at save.
	// It links only a record Post Kinds' library lookup can read by post ID
	// (published, no password, readable by this person); a draft match can't
	// be linked, and the reason comes back instead.
	const link_catalog_record = async (postId: number): Promise<string | null> => {
		const url = target_url.trim();
		const seq = pick_seq.current;
		if (url === '') return 'This play has no game link yet. Nothing was linked.';
		const not_linked = `Record ${String(postId)} isn’t published in your library, so this play can’t link it. Nothing was linked.`;
		let rows: MediaLookupResult[];
		try {
			const params = { kind: variant, source: 'local', id: String(postId), accessToken: token.accessToken };
			rows = mediaLookupEnv ? await lookup_media(params, mediaLookupEnv) : await lookup_media(params);
		} catch {
			return `Couldn’t reach your library to check record ${String(postId)}. Nothing was linked.`;
		}
		if (seq !== pick_seq.current || url !== target_url.trim()) {
			return 'The game changed while linking. Nothing was linked.';
		}
		if (!rows.some((row) => row.catalog?.postId === postId)) return not_linked;
		pick_seq.current += 1;
		setGamePick({ url, year: game_pick?.year ?? '', catalogPostId: postId });
		return null;
	};

	const config = VARIANTS[variant];
	// The play composer: Post Kinds stores the game reference, session fields
	// and private players, and the author reviews before posting.
	const play_flow =
		(variant === 'play' || variant === 'game') && composerConfig?.postKinds?.playSession === true;
	const library_available = play_flow && composerConfig?.postKinds?.gameLibrary === true;
	const pick_active = play_flow && game_pick !== null && game_pick.url === target_url.trim();
	// A library copy counts only with a game URL beside it (fails closed).
	const linked_catalog_id = pick_active && game_pick?.url !== '' ? (game_pick?.catalogPostId ?? null) : null;
	// While a session retry waits, the form shows what the retry sends: the
	// game, the lookups and the session fields are locked (#389 review P2).
	const session_locked = session_retry !== null;
	// Add-to-collection, after a lookup pick that isn't a library copy yet.
	// Post Kinds reads the facts on the server; Outpost passes the game URL.
	const collect_game =
		library_available && pick_active && game_pick?.catalogPostId === null && !session_locked && watch_title.trim() !== ''
			? { title: watch_title.trim(), gameRef: { ids: [target_url.trim()] } }
			: null;
	const a11y_active = composerConfig?.companions['accessibility-checker'] === 'active';
	const trimmed_target_url_for_xfn = target_url.trim();

	// The play session a Confirm sends, built from current state. The review
	// step reads the same payload.
	const check_play_session = (): PlaySessionValidation =>
		validate_play_session({
			game: {
				url: target_url.trim(),
				title: watch_title.trim(),
				year: pick_active ? (game_pick?.year ?? '') : '',
				coverUrl: cover_url && is_safe_http_url(cover_url) ? cover_url : '',
				picked: pick_active,
				catalogPostId: linked_catalog_id,
			},
			date: play_date,
			minutes: play_minutes,
			label: play_label,
			players,
		});

	// The Micropub properties a submit sends, built from current state. The
	// play review step lists these same properties, so the review and what
	// Confirm publishes come from one builder.
	const build_listen_properties = (): HEntryProperties => {
		const trimmed_content = content.trim();
		const trimmed_url = target_url.trim();
		const trimmed_person = person_name.trim();
		const trimmed_watch_title = watch_title.trim();
		const trimmed_rating = rating.trim();
		const active_media = config.hasPhoto ? media_entries : [];
		const trimmed_video_url = config.hasGeocode ? video_url.trim() : '';
		const alt_values = active_media.map((e) => (e.decorative ? '' : e.alt.trim()));

		// Build the h-entry properties. Routing is variant-aware:
		//
		//   - URL-anchored (listen, watch, read, play, game, jam):
		//     target URL → config.property; person → personProperty
		//     (artist/director/author).
		//   - checkin: target URL → location; person → name (place).
		//   - eat / drink: person → eat-of/drink-of (the food/drink IS
		//     the post kind's primary property); target URL → location
		//     (optional venue).
		const base: HEntryProperties = {};

		if (variant === 'event') {
			// Event: person input is the event name; optional URL is the
			// venue (location); start/end ride as h-event datetimes. The
			// pkiw-kind hint below is what classifies it server-side.
			if (trimmed_person) {
				base.name = trimmed_person;
			}
			if (trimmed_url) {
				base.location = trimmed_url;
			}
			if (event_start) {
				base.start = event_start;
			}
			if (event_end) {
				base.end = event_end;
			}
		} else if (variant === 'eat' || variant === 'drink' || variant === 'exercise' || variant === 'craft') {
			// Body-shaped variants: the personLabel input is the post's primary
			// content (food / drink / activity), routed to config.property
			// (`eat-of` / `drink-of` / `exercise`). Optional target_url goes
			// to `location` as the venue/place where it happened.
			if (trimmed_person) {
				base[config.property] = trimmed_person;
			}
			if (trimmed_url) {
				base.location = trimmed_url;
			}
		} else {
			if (trimmed_url || !play_flow) {
				base[config.property] = trimmed_url;
			}
			// Watch's standalone title input maps to h-entry name.
			if (config.hasTitle && trimmed_watch_title) {
				base.name = trimmed_watch_title;
			}
			// Person input — checkin uses h-entry name, others use author.
			if (config.personProperty && trimmed_person) {
				if (config.personProperty === 'name' && !base.name) {
					base.name = trimmed_person;
				} else if (config.personProperty === 'author') {
					base.author = trimmed_person;
				}
			}
		}

		// Explicit Post Kinds kind (vendor property) — resolves the
		// property-ambiguous variants (game vs. play, jam, event) when
		// the companion is active; other servers never see it.
		const kind_hint = pkiw_kind_hint(composerConfig, config.kind);
		if (kind_hint['pkiw-kind']) {
			base['pkiw-kind'] = kind_hint['pkiw-kind'];
		}

		if (trimmed_content) {
			base.content = trimmed_content;
		}
		if (config.hasReadStatus && read_status !== '') {
			base['read-status'] = read_status;
		}
		if (config.hasRating && trimmed_rating !== '') {
			base.rating = trimmed_rating;
		}
		if (config.hasComicDetails) {
			const comic_details: [ComicDetailProperty, string][] = [
				['mp-series', comic_series],
				['mp-volume', comic_volume],
				['mp-issue-number', comic_issue],
				['mp-publisher', comic_publisher],
				['mp-started-at', comic_started],
				['mp-finished-at', comic_finished],
			];
			for (const [key, value] of comic_details) {
				const trimmed = value.trim();
				if (trimmed) {
					base[key] = trimmed;
				}
			}
		}
		// Photo property: user-attached uploads win over source-preview
		// cover. hasGeocode variants (Checkin / Eat / Drink / Exercise)
		// always have cover_url empty (no source-preview flow), so the
		// fallback only matters for URL-anchored variants like Listen /
		// Watch / Read where cover_url comes from Spotify/YouTube oEmbed.
		if (active_media.length > 0) {
			base['mp-photo-alt'] =
				alt_values.length === 1 ? alt_values[0]! : alt_values;
		} else if (
			cover_url &&
			// The Micropub plugin downloads `photo` with download_url(),
			// so only an http(s) cover leaves the composer (F-55).
			is_safe_http_url(cover_url) &&
			!is_embeddable_media_url(trimmed_url)
		) {
			// Skip the looked-up cover when the target is a streaming URL
			// (Spotify / YouTube / Apple Music …): Post Kinds oEmbeds the
			// URL into a player that already shows album art, so attaching
			// the cover too duplicated it as a stray gallery below the card.
			if (config.coverAsCoverImage) {
				// Post Kinds reads the cover URL; `photo` would be downloaded
				// into the media library by the Micropub plugin.
				base['mp-cover-image'] = cover_url;
				if (config.hasTitle && trimmed_watch_title) {
					base['mp-cover-image-alt'] = 'Cover of ' + trimmed_watch_title;
				}
			} else {
				base.photo = cover_url;
			}
		}
		// Video URL: paste-only (no client-side upload pipeline). Submitted
		// verbatim as the Micropub spec's standard `video` property;
		// downstream rendering (Post Kinds, theme templates) decides
		// embedding.
		if (trimmed_video_url) {
			base.video = trimmed_video_url;
		}
		if (publication) {
			base['p-publication'] = publication;
		}
		// Variant → WP post format. listen/jam → audio, watch → video,
		// checkin → status. Other variants leave mp-post-format unset
		// so the user's More-panel selection (or site default) wins.
		const auto_format = post_format_for_variant(variant);
		if (auto_format) {
			base['mp-post-format'] = auto_format;
		}
		// Picker-driven location for non-hasGeocode variants. hasGeocode
		// variants already wrote `location` (or eat-of/drink-of) above
		// from the inline UI; don't double-write.
		if (!config.hasGeocode && picked_location) {
			base.location = geo_uri(picked_location.lat, picked_location.lon);
		}
		// Venue name (from picker) on non-hasGeocode variants. For
		// hasGeocode variants the venue lives in person_name (mapped
		// to h-entry `name` for checkin or `eat-of`/`drink-of` for
		// eat/drink), so don't double-write.
		const trimmed_venue_name = venue_name.trim();
		if (!config.hasGeocode && trimmed_venue_name) {
			base['mp-place-name'] = trimmed_venue_name;
		}
		return merge_more_values(base, more_values, trimmed_url);
	};

	// Clear the composer after a post.
	const reset_form = (): void => {
		setTargetUrl('');
		setPersonName('');
		setWatchTitle('');
		setReadStatus('');
		setRating('');
		setComicSeries('');
		setComicVolume('');
		setComicIssue('');
		setComicPublisher('');
		setComicStarted('');
		setComicFinished('');
		setContent('');
		resetMoreValues();
		for (const entry of media_entries) {
			URL.revokeObjectURL(entry.preview_url);
		}
		setMediaEntries([]);
		setVideoUrl('');
		setGamePick(null);
		setLibraryNote(null);
		setPlayDate('');
		setPlayMinutes('');
		setPlayLabel('');
		setPlayers([]);
		setReviewing(false);
		setCollectActivity(collection_activity(collectionEnv ?? {}, true));
	};

	// Send the stored session to the play that already posted.
	const retry_session_save = async (): Promise<void> => {
		const pending = session_retry;
		if (!pending || pending.postId === null) return;
		setRetryingSession(true);
		try {
			await save_play_session(
				{ postId: pending.postId, accessToken: token.accessToken, session: pending.session },
				playSessionEnv,
			);
			setSessionRetry(null);
			reset_form();
			setPickedLocation(null);
			setVenueName('');
			setStatus({ kind: 'posted', ...(pending.location ? { location: pending.location } : {}) });
		} catch (err) {
			setStatus({
				kind: 'posted',
				...(pending.location ? { location: pending.location } : {}),
				sessionWarning:
					'The play is posted, but its session details still didn’t save: ' +
					(err instanceof Error ? err.message : String(err)),
			});
		} finally {
			setRetryingSession(false);
		}
	};

	const discard_session = (): void => {
		setSessionRetry(null);
		reset_form();
		setPickedLocation(null);
		setVenueName('');
	};

	const handle_submit = async (event: Event): Promise<void> => {
		event.preventDefault();
		// The play already posted; a second submit would post it twice.
		if (session_retry) return;
		const trimmed_url = target_url.trim();
		const trimmed_person = person_name.trim();
		const trimmed_watch_title = watch_title.trim();
		const trimmed_rating = rating.trim();

		// Eat/Drink can be context-free (just a food/drink name with no URL).
		// Checkin and the URL-anchored kinds still require something in the
		// target field. For Eat/Drink the food/drink input is the required
		// signal; for everything else the URL is.
		if (config.targetRequired) {
			// A play can name its game by title alone (a game with no IDs).
			if (!trimmed_url && !(play_flow && trimmed_watch_title)) return;
		} else if (!trimmed_person) {
			return; // Eat/Drink needs at least the food/drink name.
		}

		// URL validation only applies when a URL was actually entered.
		// Checkin and Eat/Drink accept geo:lat,lon URIs (from OSM lookup) as
		// well as http(s); the other variants are URL-only.
		if (trimmed_url) {
			const accepts_geo =
				variant === 'checkin' ||
				variant === 'eat' ||
				variant === 'drink' ||
				variant === 'exercise' ||
				variant === 'craft' ||
				variant === 'event';
			const url_ok = accepts_geo
				? is_safe_location_value(trimmed_url)
				: is_safe_http_url(trimmed_url);
			if (!url_ok) {
				const message = accepts_geo
					? 'Location must be http://, https://, or a geo:lat,lon URI.'
					: 'URL must be http:// or https://.';
				setStatus({ kind: 'error', message });
				return;
			}
		}

		// Event datetime sanity: when both ends are set, end must not
		// precede start. Values are datetime-local strings, which compare
		// correctly as strings within the same format.
		if ( config.hasStart && event_start && event_end && event_end < event_start ) {
			setStatus({ kind: 'error', message: 'Event end must not be before its start.' });
			return;
		}

		// Rating sanity: numeric, 1-5 inclusive. Empty is valid (no rating).
		// Gated by hasRating: shared component state can carry a stale rating
		// from a previous variant — the 2026-07-02 Tier 2 pass hit a Listen
		// rating error surfacing on Drink, which has no rating field.
		if (config.hasRating && trimmed_rating !== '') {
			const r = Number(trimmed_rating);
			if (!Number.isFinite(r) || r < 1 || r > 5) {
				setStatus({ kind: 'error', message: 'Rating must be a number between 1 and 5.' });
				return;
			}
		}

		// Scope each optional input to the variants that actually render it,
		// so values left over from another variant never validate or submit
		// here. Photos are offered on every Doing kind except `video`; the
		// video-URL field stays with the hasGeocode (snapshot) variants.
		const active_media = config.hasPhoto ? media_entries : [];
		const trimmed_video_url = config.hasGeocode ? video_url.trim() : '';

		// Alt-text discipline for user-attached photos. Mirrors PhotoMode's
		// rule: every entry must have alt text OR be marked decorative.
		if (active_media.length > 0 && !all_entries_have_alt(active_media)) {
			setStatus({
				kind: 'error',
				message:
					'Every photo needs alt text, or mark it decorative. Decorative photos submit empty alt to indicate they\'re purely visual.',
			});
			return;
		}

		// Video URL: optional, but if provided must be a safe http(s) URL.
		if (trimmed_video_url !== '' && !is_safe_http_url(trimmed_video_url)) {
			setStatus({ kind: 'error', message: 'Video URL must be http:// or https://.' });
			return;
		}

		// Play session: validate before anything leaves, then review first.
		let play_session: PlaySessionPayload | null = null;
		if (play_flow) {
			const checked = check_play_session();
			if (!checked.ok) {
				setReviewing(false);
				setStatus({ kind: 'error', message: checked.message });
				return;
			}
			if (!reviewing) {
				setReviewing(true);
				setStatus({ kind: 'idle' });
				return;
			}
			play_session = checked.payload;
		}

		let post_sent = false;
		try {
			// Process any user-attached photos: EXIF strip + canvas downscale +
			// JPEG re-encode, same pipeline as PhotoMode. post_or_queue uploads
			// them to the media endpoint and sends their URLs as `photo`, or
			// queues the processed bytes when the network is down.
			const processed_blobs: Blob[] = [];
			if (active_media.length > 0) {
				setStatus({ kind: 'processing-photo' });
				for (const entry of active_media) {
					const processed = await process_photo(entry.file);
					processed_blobs.push(processed.blob);
				}
			}
			const properties = build_listen_properties();

			const result = await post_or_queue(
				{
					source: 'listen',
					me: token.me,
					accessToken: token.accessToken,
					properties,
					photos: processed_blobs.map((blob, i) => ({
						blob,
						filename: `photo-${String(i + 1)}.jpg`,
					})),
					micropubEndpoint: endpoint,
					mediaEndpoint: media_endpoint,
					// The offline queue replays the Micropub post only; it would
					// drop the session, so a play reports the failure instead.
					...(play_session ? { queueable: false } : {}),
					onStage: (stage): void => {
						if (stage.kind === 'posting') post_sent = true;
						setStatus(
							stage.kind === 'uploading'
								? { kind: 'uploading-photo', current: stage.current, total: stage.total }
								: stage.kind === 'discovering'
									? { kind: 'discovering-endpoint' }
									: { kind: 'posting' },
						);
					},
				},
				micropubEnv,
			);
			if (result.micropubEndpoint) setEndpoint(result.micropubEndpoint);
			if (result.mediaEndpoint) setMediaEndpoint(result.mediaEndpoint);
			saved_draft.discard();
			if (result.kind === 'queued') {
				setStatus({ kind: 'queued' });
			} else {
				let session_warning = '';
				if (play_session) {
					if (result.postId) {
						try {
							await save_play_session(
								{ postId: result.postId, accessToken: token.accessToken, session: play_session },
								playSessionEnv,
							);
						} catch (err) {
							session_warning =
								'The play is posted, but its session details didn’t save: ' +
								(err instanceof Error ? err.message : String(err));
						}
					} else {
						session_warning =
							'The play is posted, but your site didn’t name the new post, so its session details weren’t saved.';
					}
				}
				setStatus({
					kind: 'posted',
					...(result.location ? { location: result.location } : {}),
					...(session_warning ? { sessionWarning: session_warning } : {}),
				});
				mark_posted_once();
				if (play_session && session_warning) {
					// Keep what the author typed, players and library link
					// included, so the session can be sent again.
					setSessionRetry({
						postId: result.postId ?? null,
						session: play_session,
						...(result.location ? { location: result.location } : {}),
					});
					setReviewing(false);
					return;
				}
				setPickedLocation(null);
				setVenueName('');
			}
			reset_form();
		} catch (err) {
			const message =
				err instanceof PhotoError
					? err.code + ': ' + err.message
					: play_session && is_network_error(err)
						? post_sent
							? 'The connection dropped before your site answered, so Outpost can’t tell whether the play posted. Check your site before you post it again. Plays don’t save offline while session details are on.'
							: 'Outpost couldn’t reach your site, so the play wasn’t posted. Plays don’t save offline while session details are on. Try again when you’re back online.'
						: report_post_failure(err, onSignInExpired);
			setReviewing(false);
			setStatus({ kind: 'error', message });
		}
	};

	const submitting =
		status.kind === 'discovering-endpoint' ||
		status.kind === 'processing-photo' ||
		status.kind === 'uploading-photo' ||
		status.kind === 'posting';
	const submit_label =
		status.kind === 'discovering-endpoint'
			? 'Finding endpoint…'
			: status.kind === 'processing-photo'
				? 'Preparing photos…'
				: status.kind === 'uploading-photo'
					? `Uploading ${String(status.current)} of ${String(status.total)}…`
					: status.kind === 'posting'
						? 'Posting…'
						: play_flow
							? 'Review ' + config.label.toLowerCase()
							: config.submitLabel;
	// Variant-aware enable: URL-anchored kinds (listen/watch/etc.) need a URL;
	// content-shaped kinds (eat/drink) need their primary text input. Without
	// this branch, eat/drink users with a food name typed in but no venue URL
	// see a permanently-disabled submit and a `required` browser-validation
	// block — caught by both the code review and a11y audit.
	//
	// hasGeocode variants with attached media also gate on alt-text discipline:
	// every photo must have alt text OR be marked decorative before submit
	// enables. This matches PhotoMode's contract.
	const base_can_submit = config.targetRequired
		? !!target_url.trim() || (play_flow && !!watch_title.trim())
		: !!person_name.trim();
	const media_complete =
		config.hasPhoto !== true ||
		media_entries.length === 0 ||
		all_entries_have_alt(media_entries);
	const can_submit = base_can_submit && media_complete;
	const missing: string[] = [];
	if (!base_can_submit) {
		missing.push(
			config.targetRequired
				? play_flow
					? config.targetLabel + ' or title'
					: config.targetLabel
				: (config.personName ?? config.personLabel ?? 'Details'),
		);
	}
	if (!media_complete) missing.push('Alt text for each photo');

	// What the review step lists as public: the same properties and session
	// payload Confirm sends, read by one formatter.
	const play_review_items = (): string[] => {
		const session = check_play_session();
		return describe_public_play(
			build_listen_properties() as Record<string, unknown>,
			session.ok ? session.payload : null,
			config.hasPhoto ? media_entries.length : 0,
		);
	};

	return (
		<section class="outpost-card" aria-labelledby="outpost-listen-mode-title">
			<h2 id="outpost-listen-mode-title" class="outpost-card__title">
				Doing
			</h2>
			<p class="outpost-card__lede">
				Share what you're listening to, watching, reading, playing, eating, and more.
			</p>

			<form class="outpost-form-row" onSubmit={handle_submit} novalidate>
				<fieldset class="outpost-variant-picker outpost-variant-picker--compact">
					<legend class="outpost-label">Type</legend>
					{variant_options.map((id) => (
						<label key={id} class="outpost-radio">
							<input
								type="radio"
								name="outpost-listen-variant"
								value={id}
								checked={variant === id}
								onChange={(): void => {
									setVariant(id);
									setReviewing(false);
									// A success/error banner belongs to the submission
									// that produced it. Left in place across a variant
									// switch it reads as "this variant posted" — the
									// 2026-07-02 UX pass mistook a lingering Listen
									// success for a Checkin one.
									setStatus({ kind: 'idle' });
								}}
								disabled={submitting}
							/>
							<span>{VARIANTS[id].label}</span>
						</label>
					))}
				</fieldset>

				<label class="outpost-label" for="outpost-listen-target">
					{config.targetLabel}
				</label>
				<input
					id="outpost-listen-target"
					class="outpost-input"
					// Variants whose target field can carry a `geo:` URI need
					// type="text" — browsers reject `geo:` for `type="url"`.
					// All hasGeocode variants accept geo (Checkin / Eat / Drink /
					// Exercise); URL-anchored variants stay type="url".
					type={config.hasGeocode ? 'text' : 'url'}
					value={target_url}
					onInput={(event): void => {
						pick_seq.current += 1;
						setResolvingGame(false);
						setLibraryNote(null);
						setTargetUrl((event.target as HTMLInputElement).value);
					}}
					placeholder={
						config.hasGeocode
							? 'https://example.com/place/ or geo:29.12,-103.24'
							: 'https://example.com/…'
					}
					inputMode="url"
					autoComplete="url"
					autoCapitalize="none"
					spellcheck={false}
					required={config.targetRequired}
					disabled={session_locked}
				/>
				{source_id && target_url.trim() && (
					<div class="outpost-form-actions">
						<button
							class="outpost-button outpost-button--secondary"
							type="button"
							onClick={(): void => {
								void handle_fill_from_link();
							}}
							disabled={submitting || filling_details || session_locked}
						>
							{filling_details ? 'Fetching…' : 'Fill in details from this link'}
						</button>
					</div>
				)}

				{library_available && (
					<div class="outpost-play-library">
						<MediaLookup
							idPrefix="outpost-listen-library"
							kind={variant}
							label="Search my library"
							source="local"
							initialQuery={watch_title}
							accessToken={token.accessToken}
							onSelect={(result): void => {
								void handle_library_select(result);
							}}
							disabled={submitting || resolving_game || session_locked}
							{...(mediaLookupEnv ? { env: mediaLookupEnv } : {})}
						/>
					</div>
				)}
				{/* Mounted for the whole play flow, so a screen reader hears each
				    change of text; a region inserted with its text is not
				    announced (WCAG 4.1.3). */}
				{play_flow && (
					<p
						class={`outpost-status${resolving_game || library_note || linked_catalog_id ? '' : ' outpost-status--empty'}`}
						role="status"
						aria-live="polite"
					>
						{resolving_game
							? 'Finding the game’s ID…'
							: linked_catalog_id
								? 'Linked to your library copy. The post will show you own this game.'
								: library_note}{' '}
						{!resolving_game && linked_catalog_id !== null && (
							<button
								type="button"
								class="outpost-button outpost-button--secondary"
								onClick={(): void => {
									pick_seq.current += 1;
									setGamePick(null);
								}}
								disabled={submitting || session_locked}
							>
								Unlink library copy
							</button>
						)}
					</p>
				)}

				{config.lookup && (
					<MediaLookup
						idPrefix={`outpost-listen-${variant}`}
						kind={variant}
						label={lookup_label(config.lookup)}
						initialQuery={watch_title || person_name}
						accessToken={token.accessToken}
						onSelect={handle_lookup_select}
						showTypeToggle={config.lookup === 'video'}
						disabled={submitting || session_locked}
						{...(mediaLookupEnv ? { env: mediaLookupEnv } : {})}
					/>
				)}

				{config.hasTitle && (
					<>
						<label class="outpost-label" for="outpost-listen-watch-title">
							Title (optional)
						</label>
						<input
							id="outpost-listen-watch-title"
							class="outpost-input"
							type="text"
							value={watch_title}
							onInput={(event): void =>
								setWatchTitle((event.target as HTMLInputElement).value)
							}
							disabled={submitting || session_locked}
							placeholder="e.g., The Bear S2E3"
						/>
					</>
				)}

				{config.hasStart && (
					<>
						<label class="outpost-label" for="outpost-listen-event-start">
							Starts (optional)
						</label>
						<input
							id="outpost-listen-event-start"
							class="outpost-input"
							type="datetime-local"
							value={event_start}
							onInput={(event): void =>
								setEventStart((event.target as HTMLInputElement).value)
							}
							disabled={submitting}
						/>
					</>
				)}

				{config.hasEnd && (
					<>
						<label class="outpost-label" for="outpost-listen-event-end">
							Ends (optional)
						</label>
						<input
							id="outpost-listen-event-end"
							class="outpost-input"
							type="datetime-local"
							value={event_end}
							onInput={(event): void =>
								setEventEnd((event.target as HTMLInputElement).value)
							}
							disabled={submitting}
						/>
					</>
				)}

				{config.personLabel && (
					<>
						<label class="outpost-label" for="outpost-listen-person">
							{config.personLabel}
							{!config.targetRequired && (
								<>
									{' '}
									<span class="outpost-required">(required)</span>
								</>
							)}
						</label>
						<input
							id="outpost-listen-person"
							class="outpost-input"
							type="text"
							value={person_name}
							onInput={(event): void =>
								setPersonName((event.target as HTMLInputElement).value)
							}
							disabled={submitting}
							required={!config.targetRequired}
						/>
					</>
				)}

				{config.hasReadStatus && (
					<>
						<label class="outpost-label" for="outpost-listen-read-status">
							Reading status
						</label>
						<select
							id="outpost-listen-read-status"
							class="outpost-input"
							value={read_status}
							onChange={(event): void =>
								setReadStatus(
									(event.target as HTMLSelectElement)
										.value as typeof read_status,
								)
							}
							disabled={submitting}
						>
							<option value="">Not specified</option>
							<option value="to-read">To read</option>
							<option value="reading">Currently reading</option>
							<option value="finished">Finished</option>
						</select>
					</>
				)}

				{config.hasRating && (
					<>
						<label class="outpost-label" for="outpost-listen-rating">
							Rating (1–5, optional)
						</label>
						<input
							id="outpost-listen-rating"
							class="outpost-input"
							type="number"
							min={1}
							max={5}
							step={1}
							inputMode="numeric"
							value={rating}
							onInput={(event): void =>
								setRating((event.target as HTMLInputElement).value)
							}
							disabled={submitting}
						/>
					</>
				)}

				{play_flow && (
					<PlaySessionFields
						date={play_date}
						minutes={play_minutes}
						label={play_label}
						players={players}
						disabled={submitting || session_locked}
						onDate={setPlayDate}
						onMinutes={setPlayMinutes}
						onLabel={setPlayLabel}
						onPlayers={setPlayers}
					/>
				)}

				{config.hasComicDetails && (
					<>
						<label class="outpost-label" for="outpost-listen-comic-series">
							Series (optional)
						</label>
						<input
							id="outpost-listen-comic-series"
							class="outpost-input"
							type="text"
							value={comic_series}
							onInput={(event): void =>
								setComicSeries((event.target as HTMLInputElement).value)
							}
							disabled={submitting}
						/>
						<label class="outpost-label" for="outpost-listen-comic-volume">
							Volume (optional)
						</label>
						<input
							id="outpost-listen-comic-volume"
							class="outpost-input"
							type="text"
							value={comic_volume}
							onInput={(event): void =>
								setComicVolume((event.target as HTMLInputElement).value)
							}
							disabled={submitting}
						/>
						<label class="outpost-label" for="outpost-listen-comic-issue">
							Issue number (optional)
						</label>
						<input
							id="outpost-listen-comic-issue"
							class="outpost-input"
							type="text"
							value={comic_issue}
							onInput={(event): void =>
								setComicIssue((event.target as HTMLInputElement).value)
							}
							disabled={submitting}
						/>
						<label class="outpost-label" for="outpost-listen-comic-publisher">
							Publisher (optional)
						</label>
						<input
							id="outpost-listen-comic-publisher"
							class="outpost-input"
							type="text"
							value={comic_publisher}
							onInput={(event): void =>
								setComicPublisher((event.target as HTMLInputElement).value)
							}
							disabled={submitting}
						/>
						<label class="outpost-label" for="outpost-listen-comic-started">
							Started (optional)
						</label>
						<input
							id="outpost-listen-comic-started"
							class="outpost-input"
							type="date"
							value={comic_started}
							onInput={(event): void =>
								setComicStarted((event.target as HTMLInputElement).value)
							}
							disabled={submitting}
						/>
						<label class="outpost-label" for="outpost-listen-comic-finished">
							Finished (optional)
						</label>
						<input
							id="outpost-listen-comic-finished"
							class="outpost-input"
							type="date"
							value={comic_finished}
							onInput={(event): void =>
								setComicFinished((event.target as HTMLInputElement).value)
							}
							disabled={submitting}
						/>
					</>
				)}

				{config.hasGeocode && (
					<>
						<details class="outpost-collapsible">
							<summary class="outpost-collapsible__summary">
								Look up on OpenStreetMap
							</summary>
							<div class="outpost-collapsible__body">
								<label
									class="outpost-label"
									for="outpost-listen-geocode-query"
								>
									Search a place
								</label>
								<div class="outpost-form-inline">
									<input
										id="outpost-listen-geocode-query"
										class="outpost-input"
										type="search"
										value={geo_query}
										onInput={(event): void =>
											setGeoQuery((event.target as HTMLInputElement).value)
										}
										onKeyDown={(event): void => {
											if (event.key === 'Enter') {
												event.preventDefault();
												void handle_geocode_search();
											}
										}}
										placeholder="e.g. Big Bend National Park"
										disabled={submitting || geo_searching}
									/>
									<button
										type="button"
										class="outpost-button outpost-button--secondary"
										onClick={(): void => {
											void handle_geocode_search();
										}}
										disabled={
											submitting ||
											geo_searching ||
											geo_query.trim().length < 2
										}
									>
										{geo_searching ? 'Searching…' : 'Search'}
									</button>
								</div>

								{geo_error && (
									<p class="outpost-status outpost-status--warn" role="alert">
										{geo_error}
									</p>
								)}

								{geo_results.length > 0 && (
									<>
										<ul class="outpost-geocode-results">
											{geo_results.map((result) => (
												<li
													key={`${String(result.lat)},${String(result.lon)}`}
												>
													<button
														type="button"
														class="outpost-geocode-result"
														onClick={(): void => handle_geocode_pick(result)}
														disabled={submitting}
													>
														<span class="outpost-geocode-result__name">
															{result.displayName}
														</span>
														<span class="outpost-geocode-result__coords">
															{result.lat.toFixed(4)},{' '}
															{result.lon.toFixed(4)}
															{result.type ? ` · ${result.type}` : ''}
														</span>
													</button>
												</li>
											))}
										</ul>
										{geo_attribution && (
											<p class="outpost-geocode-attribution">
												{geo_attribution}
											</p>
										)}
									</>
								)}
							</div>
						</details>
					</>
				)}

				{config.hasPhoto === true && (
					<MediaPicker
						entries={media_entries}
						onChange={setMediaEntries}
						disabled={submitting}
						idPrefix={`outpost-listen-${variant}-media`}
						emptyLabel="Attach a photo (optional)"
						nonEmptyLabel="Add more photos"
					/>
				)}

				{config.hasGeocode === true && (
					<>
						<label class="outpost-label" for="outpost-listen-video-url">
							Video URL (optional)
						</label>
						<input
							id="outpost-listen-video-url"
							class="outpost-input"
							type="url"
							value={video_url}
							onInput={(event): void =>
								setVideoUrl((event.target as HTMLInputElement).value)
							}
							placeholder="https://… (YouTube, Vimeo, direct .mp4)"
							inputMode="url"
							autoComplete="url"
							autoCapitalize="none"
							spellcheck={false}
							disabled={submitting}
						/>
					</>
				)}

				<div class="outpost-textarea-row">
					<label class="outpost-label" for="outpost-listen-content">
						{config.contentLabel}
					</label>
					<VoiceButton
						onTranscript={(text): void =>
							setContent((c) =>
								c.length > 0 && !/\s$/.test(c) ? c + ' ' + text : c + text,
							)
						}
						disabled={submitting}
					/>
				</div>
				<textarea
					id="outpost-listen-content"
					class="outpost-textarea"
					rows={3}
					value={content}
					onInput={(event): void =>
						setContent((event.target as HTMLTextAreaElement).value)
					}
					disabled={submitting}
				/>

				{!config.hasGeocode && (
					<GeocodePicker
						idPrefix="outpost-listen"
						accessToken={token.accessToken}
						picked={picked_location}
						onPick={setPickedLocation}
						onClear={(): void => setPickedLocation(null)}
						venueName={venue_name}
						onVenueChange={setVenueName}
						disabled={submitting}
					/>
				)}

				<DraftStatus state={saved_draft.state} />

				{composerConfig && (
					<Drawer
						open={more_open}
						onClose={(): void => setMoreOpen(false)}
						title="More options"
						idPrefix="outpost-listen"
					>
						<MorePanel
							token={token}
							composerConfig={composerConfig}
							values={more_values}
							onChange={setMoreValues}
							micropubEndpoint={endpoint}
							{...(micropubEnv ? { micropubEnv } : {})}
							xfnTargetUrl={trimmed_target_url_for_xfn || null}
							disabled={submitting}
							idPrefix="outpost-listen"
						/>
					</Drawer>
				)}

				{composerConfig && (
					<div class="outpost-form-actions">
						<button
							class="outpost-button outpost-button--secondary"
							type="button"
							onClick={(): void => setMoreOpen(true)}
							disabled={submitting}
						>
							More options
						</button>
					</div>
				)}

				{/* Persistent live regions stay mounted for iOS VoiceOver. */}
				<div
					ref={error_ref}
					class={`outpost-error${status.kind === 'error' ? '' : ' outpost-error--empty'}`}
					role="alert"
					aria-live="assertive"
				>
					{status.kind === 'error' ? status.message : ''}
				</div>

				<p
					class={`outpost-status${
						status.kind === 'posted' || status.kind === 'queued' ? '' : ' outpost-status--empty'
					}`}
					aria-live="polite"
				>
					{status.kind === 'posted' ? (
						<>
							{status.location ? (
								<>
									Posted to{' '}
									<ExternalLink href={status.location}>View published post</ExternalLink>
									{a11y_active && (
										<>
											{' · '}
											<ExternalLink href={`${status.location}?edac_view=1`}>
												View accessibility report
											</ExternalLink>
										</>
									)}
								</>
							) : (
								'Posted, but the server did not return a link. Check your site to confirm it published.'
							)}
							{status.sessionWarning ? ' ' + status.sessionWarning : ''}
						</>
					) : status.kind === 'queued' ? (
						"Saved for later. Outpost will post this when you're back online."
					) : (
						''
					)}
				</p>

				{collect_game && (
					<AddToCollection
						game={collect_game}
						me={token.me}
						accessToken={token.accessToken}
						onLink={link_catalog_record}
						activityKey={collect_activity}
						disabled={submitting}
						{...(collectionEnv ? { env: collectionEnv } : {})}
						{...(collectionQueueEnv ? { queueEnv: collectionQueueEnv } : {})}
					/>
				)}

				{session_retry ? (
					<div class="outpost-play-retry" role="group" aria-labelledby="outpost-play-retry-hint">
						<p class="outpost-hint" id="outpost-play-retry-hint">
							{session_retry.postId !== null
								? 'The play is posted. Its session details stay here so you can send them to that post again. Posting again would make a second play.'
								: 'The play is posted, but your site didn’t name the new post, so Outpost can’t attach these details. Add them to the post in WordPress, then discard them here.'}
						</p>
						<div class="outpost-form-actions">
							{session_retry.postId !== null && (
								<button
									type="button"
									class="outpost-button"
									onClick={(): void => {
										void retry_session_save();
									}}
									disabled={retrying_session}
								>
									{retrying_session ? 'Saving session details…' : 'Save session details again'}
								</button>
							)}
							<button
								type="button"
								class="outpost-button outpost-button--secondary"
								onClick={discard_session}
								disabled={retrying_session}
							>
								Discard session details
							</button>
						</div>
					</div>
				) : play_flow && reviewing ? (
					<PlayReview
						publicItems={play_review_items()}
						players={players}
						confirmLabel={submitting ? submit_label : config.submitLabel}
						busy={submitting || !can_submit}
						onEdit={(): void => setReviewing(false)}
					/>
				) : (
					<PublishButton
						idPrefix="outpost-listen"
						label={submit_label}
						disabled={submitting || !can_submit || resolving_game}
						missing={missing}
						busy={submitting}
					/>
				)}
			</form>
		</section>
	);
}
