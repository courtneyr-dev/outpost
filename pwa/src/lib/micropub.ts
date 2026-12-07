/**
 * Micropub client for the Outpost PWA.
 *
 * Implements the browser side of posting via Micropub
 * (https://micropub.spec.indieweb.org/):
 *   1. Discovery — GET the user's "me" URL, find the micropub endpoint via
 *      Link header or HTML <link rel="micropub">. Reuses the parse helpers
 *      from indieauth.ts since the discovery shape is identical.
 *   2. Post — POST form-encoded body to the micropub endpoint with the
 *      bearer token, parse the Location header for the URL of the new post.
 *
 * Form-encoded vs JSON: B1 uses form-encoded (`h=entry&content=...`). It's
 * the simplest valid Micropub request and most servers accept it. JSON
 * Micropub (richer microformat shapes for replies/photos) lands when
 * Phase C's modes need it.
 *
 * MicropubEnvironment follows the B0a-locked injectable env pattern so
 * unit tests stub `fetch` deterministically without touching globals.
 */

import { parse_link_header, parse_html_endpoints } from './indieauth';
import { is_safe_http_url } from './url-validation';

export interface MicropubEnvironment {
	fetch: typeof fetch;
}

const default_env: MicropubEnvironment = {
	fetch: globalThis.fetch.bind(globalThis),
};

export class MicropubError extends Error {
	constructor(
		message: string,
		public readonly code:
			| 'discovery_failed'
			| 'no_endpoint'
			| 'post_failed'
			| 'no_location'
			| 'invalid_location'
			| 'unauthorized',
		/** HTTP status when the server answered; absent when fetch itself threw. */
		public readonly status?: number,
	) {
		super(message);
		this.name = 'MicropubError';
	}
}

export type PostFailureKind =
	| 'expired_sign_in'
	| 'forbidden'
	| 'server_error'
	| 'not_accepted'
	| 'no_endpoint'
	| 'bad_link'
	| 'unknown';

export interface PostFailure {
	kind: PostFailureKind;
	/** Plain composer copy. Never carries the code, the status, or the server's body. */
	message: string;
}

const POST_FAILURE_MESSAGES: Record<PostFailureKind, string> = {
	expired_sign_in: "Your sign-in expired, so this wasn't posted. Everything you entered is still here. Sign in again, then post it.",
	forbidden: "Your site didn't let this sign-in create posts, so this wasn't posted. Everything you entered is still here. About › Diagnostics shows what this sign-in can do.",
	server_error: "Your site had a problem and didn't post this. Everything you entered is still here, so you can try again.",
	not_accepted: "Your site didn't accept this post. Everything you entered is still here; check it and try again.",
	no_endpoint: "Outpost couldn't find where your site accepts posts, so this wasn't posted. Everything you entered is still here, so you can try again.",
	bad_link: "Your site answered, but its reply didn't include a link Outpost can use. Check your site before posting again, in case this is already there.",
	unknown: "Something went wrong and this wasn't posted. Everything you entered is still here, so you can try again.",
};

/**
 * Turn a failed submit into composer copy (implementation brief section 7):
 * an expired sign-in (401), a refusal (403) and a server failure (5xx) each
 * get their own message, and none of them shows the code, the HTTP status or
 * the server's body. Callers log the error itself for debugging.
 */
export function describe_post_failure(err: unknown): PostFailure {
	let kind: PostFailureKind = 'unknown';
	if (err instanceof MicropubError) {
		if (err.code === 'unauthorized' || err.status === 401) {
			kind = 'expired_sign_in';
		} else if (err.status === 403) {
			kind = 'forbidden';
		} else if (err.status !== undefined && err.status >= 500) {
			kind = 'server_error';
		} else if (err.code === 'no_endpoint' || err.code === 'discovery_failed') {
			kind = 'no_endpoint';
		} else if (err.code === 'no_location' || err.code === 'invalid_location') {
			kind = 'bad_link';
		} else {
			kind = 'not_accepted';
		}
	}
	return { kind, message: POST_FAILURE_MESSAGES[kind] };
}

/**
 * The composer modes' catch handler for a failed submit: logs the raw error
 * (the diagnostics stay in the console), asks the shell for a fresh sign-in
 * on a 401, and returns the plain message to show.
 */
export function report_post_failure(err: unknown, onSignInExpired?: () => void): string {
	const failure = describe_post_failure(err);
	if (typeof console !== 'undefined') console.warn('Outpost: post failed', err);
	if (failure.kind === 'expired_sign_in') onSignInExpired?.();
	return failure.message;
}

export interface PostNoteParams {
	content: string;
	accessToken: string;
	micropubEndpoint: string;
}

/**
 * Form-encodable h-entry properties. Add fields here as composer modes
 * need them; everything is optional so each mode populates only what it
 * needs.
 *
 * Per the Micropub spec, array-valued properties (like `category`) get
 * encoded with `[]` suffix in the form body; scalars are plain key=value.
 */
export interface HEntryProperties {
	'post-status'?: 'draft';
	content?: string;
	name?: string;
	summary?: string;
	'in-reply-to'?: string;
	'like-of'?: string;
	'repost-of'?: string;
	'bookmark-of'?: string;
	'follow-of'?: string;
	'listen-of'?: string;
	'watch-of'?: string;
	'read-of'?: string;
	'play-of'?: string;
	location?: string;
	rsvp?: 'yes' | 'no' | 'maybe' | 'interested';
	/** Photo URL — string for single-photo posts, string[] for galleries. */
	photo?: string | string[];
	/**
	 * Per David Shanske's Micropub plugin convention. Parallel array to `photo`
	 * when `photo` is an array; otherwise a string.
	 */
	'mp-photo-alt'?: string | string[];
	/**
	 * Video URL — string (single video per post) or string[] (rare). Per the
	 * Micropub spec's standard `video` property: a URL the post embeds or
	 * references. Outpost emits this from the Doing-variant snapshot picker
	 * (URL paste only — no client-side upload pipeline) and from the Recipe
	 * mode's optional cover video. Server-side downstream (the Shanske
	 * Micropub plugin) handles the URL as-is; rendering plugins (Post Kinds,
	 * theme templates) decide what to do with it.
	 */
	video?: string | string[];
	category?: string[];
	'mp-syndicate-to'?: string[];
	/** Optional permalink slug. Native Micropub spec property. */
	'mp-slug'?: string;
	/** Outpost-specific: WordPress Post Format. Bridge maps to wp_set_post_format. */
	'mp-post-format'?: string;
	/** Outpost-specific: Yoast focus keyphrase. Bridge writes _yoast_wpseo_focuskw postmeta. */
	'mp-yoast-focuskw'?: string;
	/** Outpost-specific: XFN relationships for the in-reply-to / target URL. */
	'mp-xfn'?: string[];
	/** Outpost-specific: target URL for the XFN rels. */
	'mp-xfn-target'?: string;
	/** Outpost-specific: WP category names (auto-create new ones via the bridge). */
	'mp-categories'?: string[];
	/** Read kinds (Post Kinds): to-read | reading | finished. */
	'read-status'?: 'to-read' | 'reading' | 'finished';
	/**
	 * Author / artist / director / etc. h-card name. Shipped as a flat string
	 * and Post Kinds normalizes it server-side. For richer authorship (URL,
	 * photo), Post Kinds also reads the target URL's mf2.
	 */
	author?: string;
	/**
	 * Publication name (mf2 p-publication). Set by source-preview pre-fill
	 * for Phase F adapters: "Spotify" / "YouTube" / "Goodreads" / etc. Post
	 * Kinds renders this as the citation source in Listen/Watch/Read templates.
	 */
	'p-publication'?: string;
	/** 1–5 rating for Read / Watch / Listen / Play. Some IndieWeb sites use
	 *  1–10; Outpost defaults to 1–5 because it matches more downstream
	 *  rendering plugins out of the box. */
	rating?: string;
	/** Mood: textual description of the author's mood at posting time. */
	mood?: string;
	/** Weather: textual description of weather conditions. */
	weather?: string;
	/** Exercise: textual description of activity. */
	exercise?: string;
	/** Eat: name/description of food (Post Kinds: `eat-of`). */
	'eat-of'?: string;
	/** Drink: name/description of beverage (Post Kinds: `drink-of`). */
	'drink-of'?: string;
	/** Wish target URL (Post Kinds: `wish-of` — canonical; replaces the
	 *  earlier `wishlist-of` spelling, which the Post Kinds bridge keeps
	 *  as a compat alias). */
	'wish-of'?: string;
	/** Tag target URL (Post Kinds: `tag-of`). */
	'tag-of'?: string;
	/** Jam track URL (Post Kinds: `jam-of` — a jam is a deliberate
	 *  "this is my track right now" highlight, distinct from a listen log). */
	'jam-of'?: string;
	/** Favorite target URL (Post Kinds: `favorite-of`). */
	'favorite-of'?: string;
	/** Acquisition target URL or item name (Post Kinds: `acquisition-of`). */
	'acquisition-of'?: string;
	/** Craft: what was made — name or project URL (Post Kinds: `craft-of`). */
	'craft-of'?: string;
	/** Question: the question being asked (Post Kinds: `p-question`). */
	question?: string;
	/** Sleep: textual sleep log, e.g. duration or quality (Post Kinds: `p-sleep`). */
	sleep?: string;
	/** Trip: textual journey description (Post Kinds: `p-trip`). */
	trip?: string;
	/** Itinerary: scheduled trip legs as text (Post Kinds: `p-itinerary`). */
	itinerary?: string;
	/** Event start — ISO 8601 / datetime-local value (h-event `dt-start`). */
	start?: string;
	/** Event end — ISO 8601 / datetime-local value (h-event `dt-end`). */
	end?: string;
	/** Review: URL of the reviewed item (flattened h-review `p-item`). */
	item?: string;
	/**
	 * Audio URL — same paste-only contract as `video`: submitted verbatim,
	 * downstream rendering (Post Kinds, theme templates) decides embedding.
	 */
	audio?: string;
	/**
	 * Explicit Post Kinds kind slug (vendor property, mirrors the plugin's
	 * `pkiw-promote`). Sent only when the Post Kinds companion is active —
	 * see `pkiw_kind_hint()` in composer-config.ts. Lets property-ambiguous
	 * kinds (issue vs. reply, content-only quote, game vs. play) classify
	 * correctly; the receiving bridge validates and falls back to property
	 * inference on unknown values.
	 */
	'pkiw-kind'?: string;
	/** Recipe: list of ingredients (Schema.org / h-recipe `ingredient`). */
	ingredient?: string[];
	/** Recipe: list of instruction steps. */
	instructions?: string[];
	/** Recipe: serving yield (e.g. "4 servings"). */
	yield?: string;
	/** Recipe: total cooking time in ISO 8601 duration (e.g. "PT45M"). */
	duration?: string;
	/**
	 * Venue / place name paired with `location`. Outpost-controlled
	 * extension property (`mp-` namespace per the Micropub spec). The
	 * Outpost Micropub bridge persists this as `_outpost_place_name`
	 * post meta so themes can render "📍 at <venue>" alongside any
	 * post — note, reply, photo, mood, recipe, etc.
	 *
	 * For Doing-tab Checkin posts, the venue name continues to map to
	 * h-entry `name` (the post's primary identity) rather than this
	 * sibling property — see listen-mode.tsx for the routing.
	 */
	'mp-place-name'?: string;
	/**
	 * Comic details Post Kinds' comic card reads from a `read-of` entry
	 * sent with `pkiw-kind: comics`. Dates are `YYYY-MM-DD`.
	 */
	'mp-series'?: string;
	'mp-volume'?: string;
	'mp-issue-number'?: string;
	'mp-publisher'?: string;
	'mp-started-at'?: string;
	'mp-finished-at'?: string;
	/**
	 * Cover image URL and its alt text for kinds whose card shows a cover
	 * (comics). Unlike `photo`, the Micropub plugin doesn't download it into
	 * the media library.
	 */
	'mp-cover-image'?: string;
	'mp-cover-image-alt'?: string;
}

export interface SyndicationTarget {
	uid: string;
	name: string;
}

export interface PostHEntryParams {
	properties: HEntryProperties;
	accessToken: string;
	micropubEndpoint: string;
}

export interface PostNoteResult {
	draftEditUrl?: string;
	/**
	 * ID of the created post, from Outpost's `X-Outpost-Post-Id` header.
	 * Present only when the server is Outpost's own site and the user can
	 * edit the post; the play composer sends session details to it.
	 */
	postId?: number;
	/**
	 * URL of the created post, parsed from the Micropub server's `Location`
	 * response header. Per the Micropub spec the server MUST return Location
	 * on success — but some plugin configurations omit it on edge cases
	 * (multi-photo galleries against David Shanske's WP Micropub plugin
	 * have surfaced this). Treated as a non-fatal omission: the post still
	 * succeeded (we got 201/202), so the UI should announce success and
	 * skip the "view your post" link rather than fail loudly.
	 */
	location?: string;
}

/**
 * Discover the micropub endpoint for a "me" URL.
 *
 * First-wins semantics matching indieauth.ts's discover_endpoints:
 *   - Link: header beats <link rel> beats <a rel>
 *   - Multiple `rel` values within one link element each map to the URL
 */
export async function discover_micropub_endpoint(
	me: string,
	env: MicropubEnvironment = default_env,
): Promise<string> {
	let response: Response;
	try {
		response = await env.fetch(me, {
			method: 'GET',
			redirect: 'follow',
			headers: { Accept: 'text/html' },
			// Omit cookies. Outpost's API calls are bearer-authenticated; sending
			// the wp-admin cookie alongside trips WordPress's REST nonce check
			// (rest_cookie_check_errors), which silently unsets the bearer-resolved
			// user and cascades into a Micropub 403.
			credentials: 'omit',
		});
	} catch (err) {
		throw new MicropubError(
			'discover_micropub_endpoint: fetch threw — ' +
				(err instanceof Error ? err.message : String(err)),
			'discovery_failed',
		);
	}

	if (!response.ok) {
		throw new MicropubError(
			'discover_micropub_endpoint: fetch failed with status ' + String(response.status),
			'discovery_failed',
			response.status,
		);
	}

	const link_header = response.headers.get('link') ?? response.headers.get('Link');
	const from_header = link_header ? parse_link_header(link_header) : {};

	const html = await response.text();
	const from_html = parse_html_endpoints(html);

	const micropub_endpoint = from_header['micropub'] ?? from_html['micropub'];
	if (!micropub_endpoint) {
		throw new MicropubError(
			'discover_micropub_endpoint: no micropub endpoint found for ' + me,
			'no_endpoint',
		);
	}

	return micropub_endpoint;
}

/**
 * Post an h-entry to the micropub endpoint with arbitrary properties.
 *
 * Body shape: form-encoded. `h=entry` is added automatically. Each property
 * value becomes a key in the form body; arrays get `[]` suffix per the
 * Micropub spec (`category[]=tag1&category[]=tag2`).
 *
 * The server responds with 201 Created or 202 Accepted per the spec, and a
 * Location header pointing at the new post. Any other 2xx (bare 200 from a
 * status-rewriting gateway) is also treated as success.
 *
 * Used by Note (content only), Reply (content + in-reply-to), and future
 * modes that build richer h-entry shapes (Like, Repost, Bookmark, RSVP,
 * Follow, Article).
 */
export async function post_h_entry(
	params: PostHEntryParams,
	env: MicropubEnvironment = default_env,
): Promise<PostNoteResult> {
	const is_draft = params.properties['post-status'] === 'draft';
	const body = new URLSearchParams();
	body.append('h', 'entry');

	for (const [key, value] of Object.entries(params.properties)) {
		if (value === undefined || value === null) continue;
		if (Array.isArray(value)) {
			for (const item of value) {
				body.append(key + '[]', item);
			}
		} else {
			body.append(key, value);
		}
	}

	// Belt-and-suspenders: per the Micropub spec the access_token can be sent
	// either in the Authorization header OR in an access_token form parameter.
	// Some hosts (Apache without HTTP_AUTHORIZATION forwarding, certain WAFs)
	// strip the Authorization header before WP sees it; sending both means the
	// body parameter is a fallback if the header is dropped. Servers that
	// receive both prefer the header (per spec) and ignore the body copy.
	// A draft save goes to the same-origin REST endpoint, so it sends the
	// token in the header only.
	if (!is_draft) body.append('access_token', params.accessToken);

	let response: Response;
	try {
		response = await env.fetch(params.micropubEndpoint, {
			method: 'POST',
			...(is_draft ? { redirect: 'error' } : {}),
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded',
				Authorization: 'Bearer ' + params.accessToken,
				Accept: 'application/json',
			},
			body: body.toString(),
			credentials: 'omit',
		});
	} catch (err) {
		throw new MicropubError(
			'post_h_entry: fetch threw — ' +
				(err instanceof Error ? err.message : String(err)),
			'post_failed',
		);
	}

	// Any 2xx is success. The spec says 201/202, but real deployments return
	// bare 200 with the post created — observed 2026-07-02 on GoDaddy managed
	// WP, where the gateway can rewrite the origin status (Bookmark / Photo /
	// Listen / Checkin all "failed" with 200 while the posts published).
	// Rejecting 200 makes users resubmit and create duplicates.
	if (!response.ok) {
		const error_text = await safe_read_text(response);
		throw new MicropubError(
			'post_h_entry: micropub endpoint returned ' +
				String(response.status) +
				(error_text ? ' — ' + error_text : ''),
			'post_failed',
			response.status,
		);
	}

	// Outpost's server adds this header whenever Micropub created a draft,
	// including an ordinary submit from a user who can't publish.
	const edit_url = response.headers.get('X-Outpost-Draft-Edit');
	const post_id_header = response.headers.get('X-Outpost-Post-Id') ?? '';
	const post_id = /^[1-9][0-9]{0,18}$/.test(post_id_header) ? Number(post_id_header) : 0;
	const draft: PostNoteResult = {
		...(edit_url &&
		is_safe_http_url(edit_url) &&
		new URL(edit_url).origin === new URL(params.micropubEndpoint).origin
			? { draftEditUrl: edit_url }
			: {}),
		...(Number.isSafeInteger(post_id) && post_id > 0 ? { postId: post_id } : {}),
	};
	if (is_draft) return draft;

	const location = response.headers.get('location') ?? response.headers.get('Location');
	if (!location) {
		// Spec violation but the post did succeed (we got a 2xx). Soft-fail:
		// caller renders a generic "posted" success without a link. See
		// PostNoteResult docblock for context on which servers omit Location.
		return draft;
	}

	// Defense in depth: a compromised Micropub endpoint or MitM could return
	// a `javascript:` / `data:` / `file:` Location, which the UI would then
	// render as a clickable <a href>. Validate the scheme before surfacing.
	if (!is_safe_http_url(location)) {
		throw new MicropubError(
			'post_h_entry: micropub returned an unsafe Location URL: ' + location,
			'invalid_location',
		);
	}

	return { location, ...draft };
}

/**
 * Post a note (h-entry with content only). Thin wrapper around
 * `post_h_entry` for backward compatibility with B1 callers.
 */
export async function post_note(
	params: PostNoteParams,
	env: MicropubEnvironment = default_env,
): Promise<PostNoteResult> {
	return post_h_entry(
		{
			properties: { content: params.content },
			accessToken: params.accessToken,
			micropubEndpoint: params.micropubEndpoint,
		},
		env,
	);
}

async function safe_read_text(response: Response): Promise<string> {
	try {
		return await response.text();
	} catch {
		return '';
	}
}

/**
 * Run a Micropub `?q=` query with the bearer in the Authorization header.
 *
 * The token never goes in the URL. The Micropub spec allows a GET query to
 * carry it as an `access_token` parameter, but a query string is logged by the
 * origin, by any reverse proxy or CDN in front of it, and is part of the cache
 * key. A 401 means the site refused this token (expired, revoked, or a host
 * that strips the header), so it raises `unauthorized` and the person signs in
 * again; it is never retried.
 */
async function micropub_query(
	micropub_endpoint: string,
	query: string,
	access_token: string,
	env: MicropubEnvironment,
	context: string,
): Promise<Response> {
	const separator = micropub_endpoint.includes('?') ? '&' : '?';
	const url = micropub_endpoint + separator + 'q=' + encodeURIComponent(query);

	let response: Response;
	try {
		response = await env.fetch(url, {
			method: 'GET',
			headers: {
				Authorization: 'Bearer ' + access_token,
				Accept: 'application/json',
			},
			credentials: 'omit',
		});
	} catch (err) {
		throw new MicropubError(
			context + ': fetch threw — ' + (err instanceof Error ? err.message : String(err)),
			'discovery_failed',
		);
	}

	if (response.status === 401) {
		throw new MicropubError(
			context + ': the site no longer accepts this sign-in (401).',
			'unauthorized',
			401,
		);
	}

	return response;
}

/**
 * Discover the Micropub media endpoint via `?q=config`.
 *
 * Per the Micropub spec, querying the micropub endpoint with `?q=config`
 * returns JSON that includes the media-endpoint URL. The bearer token is
 * required (the response is per-user).
 */
export async function discover_media_endpoint(
	micropub_endpoint: string,
	access_token: string,
	env: MicropubEnvironment = default_env,
): Promise<string> {
	const response = await micropub_query(
		micropub_endpoint,
		'config',
		access_token,
		env,
		'discover_media_endpoint',
	);

	if (!response.ok) {
		throw new MicropubError(
			'discover_media_endpoint: ' + String(response.status) + ' from config query',
			'discovery_failed',
			response.status,
		);
	}

	const json = (await response.json()) as { 'media-endpoint'?: string };
	const media_endpoint = json['media-endpoint'];
	if (!media_endpoint || typeof media_endpoint !== 'string') {
		throw new MicropubError(
			'discover_media_endpoint: config response did not include a media-endpoint.',
			'no_endpoint',
		);
	}
	return media_endpoint;
}

/**
 * Discover the user's configured syndication targets via `?q=syndicate-to`.
 *
 * Per the Micropub spec, querying the micropub endpoint with
 * `?q=syndicate-to` returns JSON of the form:
 *
 *   { "syndicate-to": [ { "uid": "https://...", "name": "Display name" }, ... ] }
 *
 * Returns the empty array when no targets are configured; throws
 * MicropubError when the query itself fails.
 */
export async function discover_syndication_targets(
	micropub_endpoint: string,
	access_token: string,
	env: MicropubEnvironment = default_env,
): Promise<SyndicationTarget[]> {
	const response = await micropub_query(
		micropub_endpoint,
		'syndicate-to',
		access_token,
		env,
		'discover_syndication_targets',
	);

	if (!response.ok) {
		throw new MicropubError(
			'discover_syndication_targets: ' +
				String(response.status) +
				' from syndicate-to query',
			'discovery_failed',
		);
	}

	const json = (await response.json()) as { 'syndicate-to'?: unknown };
	const raw = json['syndicate-to'];
	if (!Array.isArray(raw)) {
		return [];
	}
	const targets: SyndicationTarget[] = [];
	for (const entry of raw) {
		if (entry && typeof entry === 'object') {
			const candidate = entry as { uid?: unknown; name?: unknown };
			if (typeof candidate.uid === 'string' && typeof candidate.name === 'string') {
				targets.push({ uid: candidate.uid, name: candidate.name });
			}
		}
	}
	return targets;
}

export interface UploadMediaParams {
	blob: Blob;
	filename: string;
	accessToken: string;
	mediaEndpoint: string;
}

export interface UploadMediaResult {
	location: string;
}

/**
 * Upload a media blob (photo) to the Micropub media endpoint.
 *
 * Multipart/form-data with `file` field. The endpoint responds with 201
 * Created and a Location header pointing at the uploaded media URL.
 */
export async function upload_media(
	params: UploadMediaParams,
	env: MicropubEnvironment = default_env,
): Promise<UploadMediaResult> {
	const form = new FormData();
	form.append('file', params.blob, params.filename);
	// Same belt-and-suspenders auth as post_h_entry — body fallback in case
	// the Authorization header is being stripped by the host's web server.
	form.append('access_token', params.accessToken);

	let response: Response;
	try {
		response = await env.fetch(params.mediaEndpoint, {
			method: 'POST',
			headers: {
				Authorization: 'Bearer ' + params.accessToken,
				Accept: 'application/json',
			},
			body: form,
			credentials: 'omit',
		});
	} catch (err) {
		throw new MicropubError(
			'upload_media: fetch threw — ' + (err instanceof Error ? err.message : String(err)),
			'post_failed',
		);
	}

	// Any 2xx is success — same gateway-rewrites-201-to-200 tolerance as
	// post_h_entry. Unlike posting, upload still hard-requires the Location
	// header below (without it there is no file URL to attach).
	if (!response.ok) {
		const error_text = await safe_read_text(response);
		throw new MicropubError(
			'upload_media: media endpoint returned ' +
				String(response.status) +
				(error_text ? ' — ' + error_text : ''),
			'post_failed',
			response.status,
		);
	}

	const location = response.headers.get('location') ?? response.headers.get('Location');
	if (!location) {
		throw new MicropubError(
			'upload_media: media endpoint response is missing the Location header',
			'no_location',
		);
	}
	if (!is_safe_http_url(location)) {
		throw new MicropubError(
			'upload_media: media endpoint returned an unsafe Location URL: ' + location,
			'invalid_location',
		);
	}

	return { location };
}
