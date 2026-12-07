/**
 * Add-to-collection client.
 *
 * Calls Outpost's `/wp-json/outpost/v1/collection` routes, which hand the
 * request to Post Kinds for IndieWeb's catalog writer on the server. Outpost
 * writes no catalog record and maps no game metadata: the game reference
 * goes to Post Kinds as the composer holds it, and Post Kinds sanitizes it.
 *
 * Idempotency (Games Collector contract §1 rule 4): every write carries a
 * client UUID made once, when the person confirms. A double confirm, a
 * retry after `pkiw_catalog_busy` and an offline-queue replay all send that
 * same UUID, so Post Kinds returns the record the first call made.
 *
 * Transport matches `media-lookup.ts`: a form-encoded body with the token in
 * `access_token` (for hosts that strip the Authorization header), the header
 * too, and `credentials: 'omit'`.
 */

export const COLLECTION_ENDPOINT = '/wp-json/outpost/v1/collection';
export const COLLECTION_STATUS_ENDPOINT = '/wp-json/outpost/v1/collection/status';

/** Facts Post Kinds' writer accepts, by its own names. */
export const COLLECT_FACTS = ['min_players', 'max_players', 'age', 'min_time', 'max_time'] as const;
export type CollectFact = (typeof COLLECT_FACTS)[number];

/** A game reference as the composer holds it. Post Kinds sanitizes it. */
export type GameRefInput = Record<string, unknown>;

/** The game a person may add, as its host composer passes it. */
export interface CollectGame {
	title: string;
	gameRef: GameRefInput;
	facts?: Partial<Record<CollectFact, number>>;
}

/** One write, with the client UUID that keys it. Stored as-is in the offline queue. */
export interface CollectRequest {
	clientUuid: string;
	title: string;
	gameRef: GameRefInput;
	facts: Partial<Record<CollectFact, number>>;
	newCopy: boolean;
}

export type CollectResult = { status: 'created' | 'existing' | 'match'; postId: number };

export type CollectionStatus =
	| { available: true }
	| { available: false; code: string; message: string };

/** Where the per-tab activity key and client UUIDs live. */
export type CollectionStorage = Pick<Storage, 'getItem' | 'setItem'>;

export interface CollectionEnvironment {
	fetch: typeof fetch;
	randomUUID?: () => string;
	/** Defaults to the tab's sessionStorage, when the browser allows it. */
	storage?: CollectionStorage | null;
}

const default_env = (): CollectionEnvironment => ({
	fetch: globalThis.fetch.bind(globalThis),
});

export class CollectionError extends Error {
	constructor(
		message: string,
		/** Server error code, `fetch_failed` for a network failure, or `match`. */
		public readonly code: string,
		/** Whether another attempt with the same UUID may succeed. */
		public readonly retryable: boolean,
		public readonly status?: number,
		/** The catalog record a `match` points to. */
		public readonly postId?: number,
	) {
		super(message);
		this.name = 'CollectionError';
	}
}

/** True for a failure that never reached the server. */
export function is_collection_network_error(err: unknown): boolean {
	return err instanceof CollectionError && err.code === 'fetch_failed';
}

/**
 * A new RFC 4122 version 4 UUID. Uses `crypto.randomUUID()` where the
 * browser has it, and `crypto.getRandomValues()` otherwise.
 */
export function new_client_uuid(env: Pick<CollectionEnvironment, 'randomUUID'> = {}): string {
	if (env.randomUUID) return env.randomUUID();
	const c = globalThis.crypto;
	if (typeof c.randomUUID === 'function') return c.randomUUID();
	const bytes = c.getRandomValues(new Uint8Array(16));
	bytes[6] = (bytes[6]! & 0x0f) | 0x40;
	bytes[8] = (bytes[8]! & 0x3f) | 0x80;
	const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
	return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

const ACTIVITY_KEY = 'outpost-collect-activity';
const UUID_KEY_PREFIX = 'outpost-collect-uuid:';

function storage_of(env: Pick<CollectionEnvironment, 'storage'>): CollectionStorage | null {
	if (env.storage !== undefined) return env.storage;
	try {
		return typeof globalThis.sessionStorage === 'undefined' ? null : globalThis.sessionStorage;
	} catch {
		return null;
	}
}

function read_item(store: CollectionStorage | null, key: string): string | null {
	try {
		return store?.getItem(key) ?? null;
	} catch {
		return null;
	}
}

function write_item(store: CollectionStorage | null, key: string, value: string): void {
	try {
		store?.setItem(key, value);
	} catch {
		// Private mode or a full quota: the value lives for this mount only.
	}
}

/**
 * The activity a composer is writing, as a key: kept in the tab's
 * sessionStorage, so a reload before the play posts keeps it. `fresh`
 * starts the next activity, after a post.
 */
export function collection_activity(env: Pick<CollectionEnvironment, 'randomUUID' | 'storage'> = {}, fresh = false): string {
	const store = storage_of(env);
	if (!fresh) {
		const kept = read_item(store, ACTIVITY_KEY);
		if (kept) return kept;
	}
	const value = new_client_uuid(env);
	write_item(store, ACTIVITY_KEY, value);
	return value;
}

/**
 * The client UUID for one game in one activity (#390 review P3-2). Made at
 * the first confirm and kept in sessionStorage, so a remount or a reload
 * sends the same key and the writer returns the first draft, even for a
 * game with no IDs, which the writer never matches by title. Facts aren't
 * part of the key. Two tabs still make two keys.
 */
export function client_uuid_for(
	me: string,
	activity: string,
	game: Pick<CollectGame, 'title' | 'gameRef'>,
	env: Pick<CollectionEnvironment, 'randomUUID' | 'storage'> = {},
): string {
	const store = storage_of(env);
	const key = UUID_KEY_PREFIX + JSON.stringify([me, activity, game.title, game.gameRef]);
	const kept = read_item(store, key);
	if (kept && /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(kept)) return kept;
	const value = new_client_uuid(env);
	write_item(store, key, value);
	return value;
}

/** Build the write for a confirmed game. The caller makes the UUID once and reuses it. */
export function collect_request(game: CollectGame, clientUuid: string, newCopy = false): CollectRequest {
	const facts: Partial<Record<CollectFact, number>> = {};
	for (const name of COLLECT_FACTS) {
		const value = game.facts?.[name];
		if (typeof value === 'number' && Number.isInteger(value) && value > 0) facts[name] = value;
	}
	return { clientUuid, title: game.title, gameRef: game.gameRef, facts, newCopy };
}

async function send(
	url: string,
	body: URLSearchParams,
	accessToken: string,
	env: CollectionEnvironment,
): Promise<Response> {
	body.append('access_token', accessToken);
	try {
		return await env.fetch(url + '?_t=' + String(Date.now()), {
			method: 'POST',
			credentials: 'omit',
			headers: {
				Authorization: 'Bearer ' + accessToken,
				'Content-Type': 'application/x-www-form-urlencoded',
				Accept: 'application/json',
			},
			body: body.toString(),
		});
	} catch (err) {
		throw new CollectionError(
			'Could not reach the site: ' + (err instanceof Error ? err.message : String(err)),
			'fetch_failed',
			true,
		);
	}
}

async function read_json(response: Response): Promise<Record<string, unknown>> {
	try {
		const json: unknown = await response.json();
		return json !== null && typeof json === 'object' ? (json as Record<string, unknown>) : {};
	} catch {
		return {};
	}
}

/**
 * Ask whether a write could run now. Read-only: the server checks Post
 * Kinds' gates and writes nothing.
 */
export async function collection_status(
	accessToken: string,
	env: CollectionEnvironment = default_env(),
): Promise<CollectionStatus> {
	const response = await send(COLLECTION_STATUS_ENDPOINT, new URLSearchParams(), accessToken, env);
	const json = await read_json(response);
	if (!response.ok) {
		throw error_from(response.status, json);
	}
	if (json['available'] === true) return { available: true };
	return {
		available: false,
		code: typeof json['code'] === 'string' ? json['code'] : 'unavailable',
		message:
			typeof json['message'] === 'string' && json['message'] !== ''
				? json['message']
				: 'Adding games to the collection is not available on this site.',
	};
}

/**
 * Send one write. Resolves with Post Kinds' answer: `created`, `existing`
 * (the UUID's first record) or `match` (the work is already in the catalog;
 * nothing was written). Throws CollectionError otherwise.
 */
export async function add_to_collection(
	request: CollectRequest,
	accessToken: string,
	env: CollectionEnvironment = default_env(),
): Promise<CollectResult> {
	const body = new URLSearchParams();
	body.append('client_uuid', request.clientUuid);
	body.append('title', request.title);
	body.append('game_ref', JSON.stringify(request.gameRef));
	for (const name of COLLECT_FACTS) {
		const value = request.facts[name];
		if (value !== undefined) body.append(`facts[${name}]`, String(value));
	}
	if (request.newCopy) body.append('new_copy', 'true');

	const response = await send(COLLECTION_ENDPOINT, body, accessToken, env);
	const json = await read_json(response);
	if (!response.ok) throw error_from(response.status, json);

	const status = json['status'];
	const postId = json['postId'];
	if (
		(status === 'created' || status === 'existing' || status === 'match') &&
		typeof postId === 'number' &&
		Number.isInteger(postId) &&
		postId > 0
	) {
		return { status, postId };
	}
	throw new CollectionError('The site answered in a form Outpost does not recognize.', 'bad_response', false, response.status);
}

function error_from(status: number, json: Record<string, unknown>): CollectionError {
	const code = typeof json['code'] === 'string' ? json['code'] : 'http_' + String(status);
	const message =
		typeof json['message'] === 'string' && json['message'] !== ''
			? json['message']
			: 'The site returned ' + String(status) + '.';
	// Busy means another request holds the same key: send the same UUID again.
	// 501 is a closed gate (Post Kinds or its writer missing), not a blip.
	const retryable =
		code === 'pkiw_catalog_busy' || (status >= 500 && status !== 501) || status === 408 || status === 429;
	return new CollectionError(message, code, retryable, status);
}
