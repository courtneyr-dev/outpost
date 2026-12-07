import { describe, it, expect } from 'vitest';
import {
	validate_play_session,
	save_play_session,
	PlaySessionError,
	type PlaySessionDraft,
	type PlaySessionEnvironment,
} from './play-session';

// Games Collector contract §9 fixtures (synthetic IDs from 9000001).
const W1_URL = 'https://boardgamegeek.com/boardgame/9000001';
const C1 = 9000101;

function draft(overrides: Partial<PlaySessionDraft> = {}): PlaySessionDraft {
	return {
		game: { url: '', title: 'Salt and Ink', year: '', coverUrl: '', picked: false, catalogPostId: null },
		date: '',
		minutes: '',
		label: '',
		players: [],
		...overrides,
	};
}

describe('validate_play_session', () => {
	it('builds the payload the play-session route reads', () => {
		const result = validate_play_session(
			draft({
				game: { url: W1_URL, title: 'Harbor Lights', year: '1998', coverUrl: '', picked: true, catalogPostId: C1 },
				date: '2026-12-06',
				minutes: '45',
				label: ' Evening session ',
				players: [
					{ name: 'Fixture Player A', score: '12' },
					{ name: 'Fixture Player B', score: '9' },
				],
			}),
		);

		expect(result).toEqual({
			ok: true,
			payload: {
				game: {
					url: W1_URL,
					title: 'Harbor Lights',
					year: '1998',
					cover_url: '',
					picked: true,
					catalog_post_id: C1,
				},
				date: '2026-12-06',
				minutes: 45,
				label: 'Evening session',
				players: [
					{ name: 'Fixture Player A', score: '12' },
					{ name: 'Fixture Player B', score: '9' },
				],
			},
		});
	});

	it('sends no minutes when the field is empty and keeps 0', () => {
		const empty = validate_play_session(draft());
		const zero = validate_play_session(draft({ minutes: '0' }));
		expect(empty.ok && empty.payload.minutes).toBeNull();
		expect(zero.ok && zero.payload.minutes).toBe(0);
	});

	it.each(['-30', '1.5', 'abc', '1e3', '10081', ' 4 5 '])('refuses minutes %j', (minutes) => {
		const result = validate_play_session(draft({ minutes }));
		expect(result.ok).toBe(false);
		expect(!result.ok && result.message).toMatch(/whole number/i);
	});

	it.each([true, 7, null])('refuses a player name that is %j, not text', (name) => {
		const players = [{ name, score: '1' }] as unknown as PlaySessionDraft['players'];
		const result = validate_play_session(draft({ players }));
		expect(result.ok).toBe(false);
	});

	it('refuses a score that is a boolean', () => {
		const players = [{ name: 'Fixture Player A', score: true }] as unknown as PlaySessionDraft['players'];
		expect(validate_play_session(draft({ players })).ok).toBe(false);
	});

	it('drops player rows with neither a name nor a score', () => {
		const result = validate_play_session(
			draft({ players: [{ name: ' ', score: '' }, { name: 'Fixture Player A', score: '' }] }),
		);
		expect(result.ok && result.payload.players).toEqual([{ name: 'Fixture Player A', score: '' }]);
	});

	it('refuses an impossible date', () => {
		expect(validate_play_session(draft({ date: '2026-02-30' })).ok).toBe(false);
	});

	it('sends a catalog reference only with the author’s pick', () => {
		const result = validate_play_session(
			draft({ game: { url: W1_URL, title: 'Harbor Lights', year: '', coverUrl: '', picked: false, catalogPostId: C1 } }),
		);
		expect(result.ok && result.payload.game.catalog_post_id).toBeNull();
	});
});

describe('save_play_session', () => {
	function capture(status = 200, body: unknown = { saved: true }): {
		env: PlaySessionEnvironment;
		calls: { url: string; init: RequestInit }[];
	} {
		const calls: { url: string; init: RequestInit }[] = [];
		return {
			calls,
			env: {
				fetch: async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
					calls.push({ url: String(input), init: init ?? {} });
					return new Response(JSON.stringify(body), {
						status,
						headers: { 'Content-Type': 'application/json' },
					});
				},
			},
		};
	}

	const payload = {
		game: { url: '', title: 'Salt and Ink', year: '', cover_url: '', picked: false, catalog_post_id: null },
		date: '',
		minutes: null,
		label: '',
		players: [{ name: 'Fixture Player A', score: '12' }],
	};

	it('form-encodes the post ID, the session JSON and the token, without cookies', async () => {
		const { env, calls } = capture();

		await save_play_session({ postId: 9000501, accessToken: 'test-token', session: payload }, env);

		expect(calls).toHaveLength(1);
		expect(calls[0]!.url).toMatch(/^\/wp-json\/outpost\/v1\/play-session\?_t=\d+$/);
		expect(calls[0]!.init.method).toBe('POST');
		expect(calls[0]!.init.credentials).toBe('omit');
		const body = new URLSearchParams(String(calls[0]!.init.body));
		expect(body.get('id')).toBe('9000501');
		expect(body.get('access_token')).toBe('test-token');
		expect(JSON.parse(body.get('session') ?? '')).toEqual(payload);
	});

	it.each([
		[401, 'unauthorized'],
		[403, 'unavailable'],
		[400, 'invalid'],
		[501, 'unsupported'],
		[500, 'server_error'],
	])('maps HTTP %i to %s', async (status, code) => {
		const { env } = capture(status, { code: 'x', message: 'Server says no.' });
		await expect(
			save_play_session({ postId: 9000501, accessToken: 'test-token', session: payload }, env),
		).rejects.toMatchObject({ code });
	});

	it('reports a network failure', async () => {
		const env: PlaySessionEnvironment = {
			fetch: async () => {
				throw new TypeError('Failed to fetch');
			},
		};
		await expect(
			save_play_session({ postId: 9000501, accessToken: 'test-token', session: payload }, env),
		).rejects.toBeInstanceOf(PlaySessionError);
	});
});
