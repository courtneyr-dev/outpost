/**
 * Play session client: validates the play composer's session fields and
 * sends them to `POST /wp-json/outpost/v1/play-session` after Micropub
 * created the play.
 *
 * Players and scores never ride in the Micropub request. The Micropub plugin
 * stores every property it receives as an `mf2_<property>` meta row, and
 * `q=source` returns those rows to any valid token. This route writes them
 * as Post Kinds' private `_pkiw_play_players` meta instead, which Post Kinds
 * strips from REST for anyone who can't edit the post.
 *
 * Outpost maps no game metadata: the server asks Post Kinds to turn the game
 * URL into namespaced IDs and to confirm the picked catalog record.
 *
 * Transport matches `media-lookup.ts`: a form-encoded body with the token in
 * `access_token` (GoDaddy's Apache strips the Authorization header) and
 * `credentials: 'omit'` to keep a wp-admin cookie from demanding a nonce.
 */

export interface PlaySessionEnvironment {
	fetch: typeof fetch;
}

const default_env: PlaySessionEnvironment = {
	fetch: globalThis.fetch.bind(globalThis),
};

const ENDPOINT = '/wp-json/outpost/v1/play-session';

/** Longest session the server accepts, in minutes: one week. */
export const MAX_MINUTES = 10080;
const MAX_PLAYERS = 20;
const MAX_TEXT = 200;

export interface PlayPlayer {
	name: string;
	score: string;
}

/** The composer's session state, as typed. */
export interface PlaySessionDraft {
	game: {
		url: string;
		title: string;
		year: string;
		coverUrl: string;
		/** The author picked this game from lookup results (library or provider). */
		picked: boolean;
		/** Catalog record the author picked from the library, or null. */
		catalogPostId: number | null;
	};
	/** YYYY-MM-DD or ''. */
	date: string;
	/** Whole minutes as typed, or ''. */
	minutes: string;
	label: string;
	players: PlayPlayer[];
}

/** The JSON the play-session route reads. */
export interface PlaySessionPayload {
	game: {
		url: string;
		title: string;
		year: string;
		cover_url: string;
		picked: boolean;
		catalog_post_id: number | null;
	};
	date: string;
	minutes: number | null;
	label: string;
	players: PlayPlayer[];
}

export type PlaySessionValidation =
	| { ok: true; payload: PlaySessionPayload }
	| { ok: false; message: string };

export class PlaySessionError extends Error {
	constructor(
		message: string,
		public readonly code:
			| 'unauthorized'
			| 'unavailable'
			| 'invalid'
			| 'unsupported'
			| 'server_error'
			| 'fetch_failed',
	) {
		super(message);
		this.name = 'PlaySessionError';
	}
}

function is_real_date(value: string): boolean {
	const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
	if (!match) return false;
	const [year, month, day] = [Number(match[1]), Number(match[2]), Number(match[3])];
	const date = new Date(Date.UTC(year, month - 1, day));
	return date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day;
}

/**
 * Check the session before anything is sent. Post Kinds' sanitizers would
 * store `-30` minutes as `30` and a `true` name as `"1"`, so bad input stops
 * here with a message instead.
 */
export function validate_play_session(draft: PlaySessionDraft): PlaySessionValidation {
	const minutes_text = typeof draft.minutes === 'string' ? draft.minutes.trim() : '';
	let minutes: number | null = null;
	if (minutes_text !== '') {
		if (!/^[0-9]+$/.test(minutes_text) || Number(minutes_text) > MAX_MINUTES) {
			return {
				ok: false,
				message: `Minutes played must be a whole number from 0 to ${String(MAX_MINUTES)}.`,
			};
		}
		minutes = Number(minutes_text);
	}

	const date = typeof draft.date === 'string' ? draft.date.trim() : '';
	if (date !== '' && !is_real_date(date)) {
		return { ok: false, message: 'Enter the date as YYYY-MM-DD.' };
	}

	const label = typeof draft.label === 'string' ? draft.label.trim() : '';
	if (label.length > MAX_TEXT) {
		return { ok: false, message: `Keep the session label under ${String(MAX_TEXT)} characters.` };
	}

	const rows: unknown[] = Array.isArray(draft.players) ? draft.players : [];
	const players: PlayPlayer[] = [];
	for (const row of rows) {
		const r = (row ?? {}) as Record<string, unknown>;
		if (typeof r['name'] !== 'string' || typeof r['score'] !== 'string') {
			return { ok: false, message: 'Each player needs a name and a score written as text.' };
		}
		const name = r['name'].trim();
		const score = r['score'].trim();
		if (name.length > MAX_TEXT || score.length > MAX_TEXT) {
			return { ok: false, message: `Keep player names and scores under ${String(MAX_TEXT)} characters.` };
		}
		if (name === '' && score === '') continue;
		players.push({ name, score });
	}
	if (players.length > MAX_PLAYERS) {
		return { ok: false, message: `A session holds up to ${String(MAX_PLAYERS)} players.` };
	}

	const game = draft.game;
	const catalog =
		game.picked && typeof game.catalogPostId === 'number' && Number.isInteger(game.catalogPostId) && game.catalogPostId > 0
			? game.catalogPostId
			: null;

	return {
		ok: true,
		payload: {
			game: {
				url: game.url.trim(),
				title: game.title.trim(),
				year: game.year.trim(),
				cover_url: game.coverUrl.trim(),
				picked: game.picked,
				catalog_post_id: catalog,
			},
			date,
			minutes,
			label,
			players,
		},
	};
}

export interface SavePlaySessionParams {
	postId: number;
	accessToken: string;
	session: PlaySessionPayload;
}

/** Send the session to the play Micropub just created. Throws PlaySessionError. */
export async function save_play_session(
	params: SavePlaySessionParams,
	env: PlaySessionEnvironment = default_env,
): Promise<void> {
	const body = new URLSearchParams();
	body.append('id', String(params.postId));
	body.append('session', JSON.stringify(params.session));
	body.append('access_token', params.accessToken);

	let response: Response;
	try {
		response = await env.fetch(ENDPOINT + '?_t=' + String(Date.now()), {
			method: 'POST',
			credentials: 'omit',
			headers: {
				Authorization: 'Bearer ' + params.accessToken,
				'Content-Type': 'application/x-www-form-urlencoded',
				Accept: 'application/json',
			},
			body: body.toString(),
		});
	} catch (err) {
		throw new PlaySessionError(
			'Outpost couldn’t reach your site to save the session details. ' +
				(err instanceof Error ? err.message : String(err)),
			'fetch_failed',
		);
	}

	if (response.ok) return;

	let server_message = '';
	try {
		const json = (await response.json()) as { message?: unknown };
		if (typeof json.message === 'string') server_message = json.message;
	} catch {
		// No JSON body; the status decides the message.
	}

	if (response.status === 401) {
		throw new PlaySessionError('Your sign-in expired. Sign out and back in.', 'unauthorized');
	}
	if (response.status === 403) {
		throw new PlaySessionError(server_message || 'You can’t add play details to this post.', 'unavailable');
	}
	if (response.status === 400) {
		throw new PlaySessionError(server_message || 'The play details weren’t accepted.', 'invalid');
	}
	if (response.status === 501) {
		throw new PlaySessionError(
			server_message || 'Post Kinds for IndieWeb can’t store play sessions on this site.',
			'unsupported',
		);
	}
	throw new PlaySessionError('Your site returned ' + String(response.status) + '.', 'server_error');
}
