import { describe, it, expect } from 'vitest';
import { lookup_media, MediaLookupError, type MediaLookupEnvironment } from './media-lookup';

function make_response(init: { status?: number; body?: unknown }): Response {
	const body = typeof init.body === 'string' ? init.body : JSON.stringify(init.body ?? {});
	return new Response(body, {
		status: init.status ?? 200,
		headers: { 'Content-Type': 'application/json' },
	});
}

function ok_body(results: unknown[], notConfigured = false): Response {
	return make_response({ body: { results, kind: 'watch', notConfigured } });
}

describe('lookup_media', () => {
	it('returns normalized results on success', async () => {
		const env: MediaLookupEnvironment = {
			fetch: async () =>
				ok_body([
					{
						title: 'Inception',
						cover: 'https://img.example/p.jpg',
						creator: 'Christopher Nolan',
						year: '2010',
						external_id: '27205',
						url: '',
					},
				]),
		};
		const results = await lookup_media(
			{ kind: 'watch', query: 'Inception', accessToken: 'abc' },
			env,
		);
		expect(results).toHaveLength(1);
		expect(results[0]?.title).toBe('Inception');
		expect(results[0]?.cover).toBe('https://img.example/p.jpg');
		expect(results[0]?.year).toBe('2010');
	});

	it('maps external_id to externalId', async () => {
		const env: MediaLookupEnvironment = {
			fetch: async () => ok_body([{ title: 'Dune', external_id: '/works/OL893415W' }]),
		};
		const results = await lookup_media({ kind: 'read', query: 'Dune', accessToken: 'abc' }, env);
		expect(results[0]?.externalId).toBe('/works/OL893415W');
	});

	it('sends kind + query + access_token as form-encoded fields', async () => {
		let captured_body = new URLSearchParams();
		const env: MediaLookupEnvironment = {
			fetch: async (_input: RequestInfo | URL, init?: RequestInit) => {
				captured_body = new URLSearchParams((init?.body as string) ?? '');
				return ok_body([]);
			},
		};
		await lookup_media({ kind: 'listen', query: 'Discovery', accessToken: 'tok-1' }, env);
		expect(captured_body.get('kind')).toBe('listen');
		expect(captured_body.get('q')).toBe('Discovery');
		expect(captured_body.get('access_token')).toBe('tok-1');
	});

	it('sends Authorization Bearer header, form content-type, and omits credentials', async () => {
		let captured_headers: Record<string, string> = {};
		let captured_credentials: RequestCredentials | undefined;
		const env: MediaLookupEnvironment = {
			fetch: async (_input: RequestInfo | URL, init?: RequestInit) => {
				captured_headers = (init?.headers as Record<string, string>) ?? {};
				captured_credentials = init?.credentials;
				return ok_body([]);
			},
		};
		await lookup_media({ kind: 'watch', query: 'The Bear', accessToken: 'token-xyz' }, env);
		expect(captured_headers['Authorization']).toBe('Bearer token-xyz');
		expect(captured_headers['Content-Type']).toBe('application/x-www-form-urlencoded');
		expect(captured_credentials).toBe('omit');
	});

	it('includes type in the body when provided (movie/tv toggle)', async () => {
		let captured_body = new URLSearchParams();
		const env: MediaLookupEnvironment = {
			fetch: async (_input: RequestInfo | URL, init?: RequestInit) => {
				captured_body = new URLSearchParams((init?.body as string) ?? '');
				return ok_body([]);
			},
		};
		await lookup_media(
			{ kind: 'watch', query: 'The Bear', type: 'tv', accessToken: 'abc' },
			env,
		);
		expect(captured_body.get('type')).toBe('tv');
	});

	it('omits type from the body when not provided', async () => {
		let captured_body = new URLSearchParams();
		const env: MediaLookupEnvironment = {
			fetch: async (_input: RequestInfo | URL, init?: RequestInit) => {
				captured_body = new URLSearchParams((init?.body as string) ?? '');
				return ok_body([]);
			},
		};
		await lookup_media({ kind: 'read', query: 'Dune', accessToken: 'abc' }, env);
		expect(captured_body.has('type')).toBe(false);
	});

	it('throws unauthorized on 401', async () => {
		const env: MediaLookupEnvironment = {
			fetch: async () => make_response({ status: 401, body: {} }),
		};
		await expect(
			lookup_media({ kind: 'watch', query: 'x', accessToken: 'abc' }, env),
		).rejects.toMatchObject({ code: 'unauthorized' });
	});

	it('throws unauthorized on 403', async () => {
		const env: MediaLookupEnvironment = {
			fetch: async () => make_response({ status: 403, body: {} }),
		};
		await expect(
			lookup_media({ kind: 'watch', query: 'x', accessToken: 'abc' }, env),
		).rejects.toMatchObject({ code: 'unauthorized' });
	});

	it('throws post_kinds_inactive on 501', async () => {
		const env: MediaLookupEnvironment = {
			fetch: async () => make_response({ status: 501, body: { code: 'post_kinds_inactive' } }),
		};
		await expect(
			lookup_media({ kind: 'watch', query: 'x', accessToken: 'abc' }, env),
		).rejects.toMatchObject({ code: 'post_kinds_inactive' });
	});

	it('throws rate_limited on 429', async () => {
		const env: MediaLookupEnvironment = {
			fetch: async () => make_response({ status: 429, body: {} }),
		};
		await expect(
			lookup_media({ kind: 'watch', query: 'x', accessToken: 'abc' }, env),
		).rejects.toMatchObject({ code: 'rate_limited' });
	});

	it('throws server_error on 5xx', async () => {
		const env: MediaLookupEnvironment = {
			fetch: async () => make_response({ status: 502, body: {} }),
		};
		await expect(
			lookup_media({ kind: 'watch', query: 'x', accessToken: 'abc' }, env),
		).rejects.toMatchObject({ code: 'server_error' });
	});

	it('throws not_configured when the server flags the provider unconfigured', async () => {
		const env: MediaLookupEnvironment = {
			fetch: async () => ok_body([], true),
		};
		await expect(
			lookup_media({ kind: 'game', query: 'Catan', accessToken: 'abc' }, env),
		).rejects.toMatchObject({ code: 'not_configured' });
	});

	it('throws fetch_failed when fetch rejects', async () => {
		const env: MediaLookupEnvironment = {
			fetch: async () => {
				throw new Error('network down');
			},
		};
		await expect(
			lookup_media({ kind: 'watch', query: 'x', accessToken: 'abc' }, env),
		).rejects.toMatchObject({ code: 'fetch_failed' });
	});

	it('error is an instance of MediaLookupError', async () => {
		const env: MediaLookupEnvironment = {
			fetch: async () => make_response({ status: 401, body: {} }),
		};
		await expect(
			lookup_media({ kind: 'watch', query: 'x', accessToken: 'abc' }, env),
		).rejects.toBeInstanceOf(MediaLookupError);
	});

	it('returns an empty array when the server returns no results', async () => {
		const env: MediaLookupEnvironment = {
			fetch: async () => ok_body([]),
		};
		const results = await lookup_media({ kind: 'watch', query: 'zzz', accessToken: 'abc' }, env);
		expect(results).toEqual([]);
	});
});

// OUT-PLAY: library search and catalog rows. Fixtures from the Games
// Collector contract §9 (synthetic IDs from 9000001).
describe('lookup_media catalog rows', () => {
	function capture(rows: unknown[]): { env: MediaLookupEnvironment; body: () => URLSearchParams } {
		let captured = new URLSearchParams();
		return {
			body: () => captured,
			env: {
				fetch: async (_input: RequestInfo | URL, init?: RequestInit) => {
					captured = new URLSearchParams((init?.body as string) ?? '');
					return make_response({ body: { results: rows, kind: 'play', notConfigured: false } });
				},
			},
		};
	}

	it('sends source=local for a library search', async () => {
		const { env, body } = capture([]);
		await lookup_media({ kind: 'play', query: 'Harbor Lights', source: 'local', accessToken: 'tok' }, env);
		expect(body().get('source')).toBe('local');
		expect(body().get('q')).toBe('Harbor Lights');
	});

	// The route registers `q` as required, so WordPress refuses a body
	// without it (400 rest_missing_callback_param) before the handler, which
	// skips the length check when an `id` is present, ever runs.
	it.each([
		['a provider ID', { source: 'bgg', id: '9000001' }],
		['a library record', { source: 'local', id: '9000103' }],
	])('sends source, id and an empty q for an ID lookup of %s', async (_name, ids) => {
		const { env, body } = capture([]);
		await lookup_media({ kind: 'play', ...ids, accessToken: 'tok' }, env);
		expect(body().get('source')).toBe(ids.source);
		expect(body().get('id')).toBe(ids.id);
		expect(body().has('q')).toBe(true);
		expect(body().get('q')).toBe('');
	});

	it('sends the query unchanged for a title search', async () => {
		const { env, body } = capture([]);
		await lookup_media({ kind: 'play', query: '  Harbor Lights ', accessToken: 'tok' }, env);
		expect(body().getAll('q')).toEqual(['  Harbor Lights ']);
	});

	it('reads the catalog reference, provider and provider ID from a library row', async () => {
		const { env } = capture([
			{
				title: 'Harbor Lights',
				cover: '',
				creator: '',
				year: '1998',
				external_id: '',
				url: '',
				source: 'local',
				catalog: { plugin: 'games-collector', post_id: 9000101 },
				provider: 'bgg',
				provider_id: '9000001',
			},
		]);
		const [row] = await lookup_media({ kind: 'play', query: 'Harbor', source: 'local', accessToken: 'tok' }, env);
		expect(row?.catalog).toEqual({ plugin: 'games-collector', postId: 9000101 });
		expect(row?.source).toBe('local');
		expect(row?.provider).toBe('bgg');
		expect(row?.providerId).toBe('9000001');
	});

	it('gives provider rows no catalog reference', async () => {
		const { env } = capture([
			{ title: 'Harbor Lights', external_id: '9000002', url: 'https://boardgamegeek.com/boardgame/9000002' },
		]);
		const [row] = await lookup_media({ kind: 'play', query: 'Harbor', accessToken: 'tok' }, env);
		expect(row?.catalog).toBeNull();
	});

	it.each([
		{ plugin: 'other-plugin', post_id: 9000101 },
		{ plugin: 'games-collector', post_id: 0 },
		{ plugin: 'games-collector', post_id: '9000101' },
	])('drops a malformed catalog reference %j', async (catalog) => {
		const { env } = capture([{ title: 'Harbor Lights', source: 'local', catalog }]);
		const [row] = await lookup_media({ kind: 'play', query: 'Harbor', source: 'local', accessToken: 'tok' }, env);
		expect(row?.catalog).toBeNull();
	});
});
