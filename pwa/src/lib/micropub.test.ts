import { describe, it, expect } from 'vitest';
import {
	discover_micropub_endpoint,
	discover_media_endpoint,
	discover_syndication_targets,
	post_h_entry,
	post_note,
	MicropubError,
	type MicropubEnvironment,
} from './micropub';

function make_response(init: {
	status?: number;
	headers?: Record<string, string>;
	body?: string;
}): Response {
	return new Response(init.body ?? '', {
		status: init.status ?? 200,
		headers: init.headers ?? {},
	});
}

describe('discover_micropub_endpoint', () => {
	it('finds endpoint in Link header', async () => {
		const env: MicropubEnvironment = {
			fetch: async () =>
				make_response({
					headers: { Link: '<https://example.test/micropub>; rel="micropub"' },
					body: '<html></html>',
				}),
		};
		const endpoint = await discover_micropub_endpoint('https://example.test/', env);
		expect(endpoint).toBe('https://example.test/micropub');
	});

	it('finds endpoint in HTML <link rel>', async () => {
		const env: MicropubEnvironment = {
			fetch: async () =>
				make_response({
					body:
						'<html><head><link rel="micropub" href="https://example.test/mp"></head></html>',
				}),
		};
		const endpoint = await discover_micropub_endpoint('https://example.test/', env);
		expect(endpoint).toBe('https://example.test/mp');
	});

	it('prefers Link header over HTML link (first-wins)', async () => {
		const env: MicropubEnvironment = {
			fetch: async () =>
				make_response({
					headers: { Link: '<https://example.test/header>; rel="micropub"' },
					body:
						'<html><head><link rel="micropub" href="https://example.test/html"></head></html>',
				}),
		};
		const endpoint = await discover_micropub_endpoint('https://example.test/', env);
		expect(endpoint).toBe('https://example.test/header');
	});

	it('throws no_endpoint when neither header nor HTML has micropub rel', async () => {
		const env: MicropubEnvironment = {
			fetch: async () => make_response({ body: '<html></html>' }),
		};
		await expect(
			discover_micropub_endpoint('https://example.test/', env),
		).rejects.toMatchObject({ code: 'no_endpoint' });
	});

	it('throws discovery_failed on non-2xx response', async () => {
		const env: MicropubEnvironment = {
			fetch: async () => make_response({ status: 500, body: 'oops' }),
		};
		await expect(
			discover_micropub_endpoint('https://example.test/', env),
		).rejects.toMatchObject({ code: 'discovery_failed' });
	});

	it('throws discovery_failed when fetch rejects', async () => {
		const env: MicropubEnvironment = {
			fetch: async () => {
				throw new Error('network down');
			},
		};
		await expect(
			discover_micropub_endpoint('https://example.test/', env),
		).rejects.toMatchObject({ code: 'discovery_failed' });
	});

	it('error is an instance of MicropubError', async () => {
		const env: MicropubEnvironment = {
			fetch: async () => make_response({ body: '<html></html>' }),
		};
		await expect(
			discover_micropub_endpoint('https://example.test/', env),
		).rejects.toBeInstanceOf(MicropubError);
	});
});

describe('save a WordPress draft', () => {
	const draft = {
		properties: { content: 'Review copy', 'post-status': 'draft' as const },
		accessToken: 'abc123',
		micropubEndpoint: 'https://example.test/micropub',
	};

	it('returns the same-origin editor URL from the saved draft response', async () => {
		const edit_url = 'https://example.test/wp-admin/post.php?post=72&action=edit';
		const result = await post_h_entry(draft, {
			fetch: async (_url, init) => {
				expect(init?.credentials).toBe('omit');
				expect(init?.redirect).toBe('error');
				expect(new URLSearchParams(String(init?.body)).get('post-status')).toBe('draft');
				return make_response({
					status: 201,
					headers: { Location: 'https://example.test/?p=72', 'X-Outpost-Draft-Edit': edit_url },
				});
			},
		});
		expect(result).toEqual({ draftEditUrl: edit_url });
	});

	it('sends the token only in the Authorization header', async () => {
		let url = '';
		let init: RequestInit | undefined;
		await post_h_entry(draft, {
			fetch: async (input, request) => {
				url = String(input);
				init = request;
				return make_response({ status: 201 });
			},
		});
		expect((init?.headers as Record<string, string>).Authorization).toBe('Bearer abc123');
		expect(new URLSearchParams(String(init?.body)).has('access_token')).toBe(false);
		expect(String(init?.body)).not.toContain('abc123');
		expect(url).not.toContain('abc123');
	});

	it('returns the editor URL when Micropub saved an ordinary post as a draft', async () => {
		const edit_url = 'https://example.test/wp-admin/post.php?post=73&action=edit';
		const result = await post_h_entry(
			{ properties: { content: 'Contributor post' }, accessToken: 'abc123', micropubEndpoint: draft.micropubEndpoint },
			{
				fetch: async () =>
					make_response({
						status: 201,
						headers: { Location: 'https://example.test/?p=73', 'X-Outpost-Draft-Edit': edit_url },
					}),
			},
		);
		expect(result).toEqual({ location: 'https://example.test/?p=73', draftEditUrl: edit_url });
	});

	it('ignores an editor URL on another origin for an ordinary post', async () => {
		const result = await post_h_entry(
			{ properties: { content: 'Contributor post' }, accessToken: 'abc123', micropubEndpoint: draft.micropubEndpoint },
			{
				fetch: async () =>
					make_response({
						status: 201,
						headers: {
							Location: 'https://example.test/?p=73',
							'X-Outpost-Draft-Edit': 'https://wrong.example/wp-admin/post.php?post=73&action=edit',
						},
					}),
			},
		);
		expect(result).toEqual({ location: 'https://example.test/?p=73' });
	});

	it.each([undefined, 'javascript:alert(1)', 'https://wrong.example/wp-admin/post.php?post=72'])(
		'does not treat the preview URL as an editor link when the edit header is %s',
		async (edit_url) => {
			const headers: Record<string, string> = { Location: 'https://example.test/?p=72' };
			if (edit_url) headers['X-Outpost-Draft-Edit'] = edit_url;
			const result = await post_h_entry(draft, {
				fetch: async () => make_response({ status: 201, headers }),
			});
			expect(result).toEqual({});
		},
	);
});

describe('post_note', () => {
	it('returns Location URL on 201 Created', async () => {
		const env: MicropubEnvironment = {
			fetch: async (input, init) => {
				const url = typeof input === 'string' ? input : (input as Request).url;
				expect(url).toBe('https://example.test/micropub');
				expect(init?.method).toBe('POST');
				const headers = init?.headers as Record<string, string>;
				expect(headers['Authorization']).toBe('Bearer abc123');
				expect(headers['Content-Type']).toBe('application/x-www-form-urlencoded');
				expect(init?.body).toContain('h=entry');
				expect(init?.body).toContain('content=Hello');
				return make_response({
					status: 201,
					headers: { Location: 'https://example.test/2026/05/01/hello-world' },
				});
			},
		};
		const result = await post_note(
			{
				content: 'Hello world',
				accessToken: 'abc123',
				micropubEndpoint: 'https://example.test/micropub',
			},
			env,
		);
		expect(result.location).toBe('https://example.test/2026/05/01/hello-world');
	});

	it('treats 202 Accepted as success', async () => {
		const env: MicropubEnvironment = {
			fetch: async () =>
				make_response({
					status: 202,
					headers: { Location: 'https://example.test/queued' },
				}),
		};
		const result = await post_note(
			{
				content: 'Async post',
				accessToken: 'abc',
				micropubEndpoint: 'https://example.test/mp',
			},
			env,
		);
		expect(result.location).toBe('https://example.test/queued');
	});

	it('treats bare 200 as success when a gateway rewrites the status', async () => {
		const env: MicropubEnvironment = {
			fetch: async () =>
				make_response({
					status: 200,
					headers: { Location: 'https://example.test/2026/07/02/rewritten' },
				}),
		};
		const result = await post_note(
			{
				content: 'Gateway-mangled post',
				accessToken: 'abc',
				micropubEndpoint: 'https://example.test/mp',
			},
			env,
		);
		expect(result.location).toBe('https://example.test/2026/07/02/rewritten');
	});

	it('returns an empty result on 200 with no Location header (soft success, no failure banner)', async () => {
		const env: MicropubEnvironment = {
			fetch: async () => make_response({ status: 200 }),
		};
		const result = await post_note(
			{
				content: 'Stripped response',
				accessToken: 'abc',
				micropubEndpoint: 'https://example.test/mp',
			},
			env,
		);
		expect(result.location).toBeUndefined();
	});

	it('throws post_failed on 4xx with body included in message', async () => {
		const env: MicropubEnvironment = {
			fetch: async () =>
				make_response({ status: 400, body: '{"error":"invalid_request"}' }),
		};
		try {
			await post_note(
				{
					content: 'bad',
					accessToken: 'abc',
					micropubEndpoint: 'https://example.test/mp',
				},
				env,
			);
			throw new Error('should have thrown MicropubError');
		} catch (err) {
			expect(err).toBeInstanceOf(MicropubError);
			expect((err as MicropubError).code).toBe('post_failed');
			expect((err as MicropubError).message).toContain('400');
			expect((err as MicropubError).message).toContain('invalid_request');
		}
	});

	it('returns an empty result when 201 response has no Location header', async () => {
		// Some Micropub plugin configurations omit Location on edge cases
		// (multi-photo galleries against the WP plugin have surfaced this).
		// The post still succeeded server-side, so we soft-fail to a result
		// without a location field rather than throwing.
		const env: MicropubEnvironment = {
			fetch: async () => make_response({ status: 201 }),
		};
		const result = await post_note(
			{
				content: 'no loc',
				accessToken: 'abc',
				micropubEndpoint: 'https://example.test/mp',
			},
			env,
		);
		expect(result).toEqual({});
	});

	it('throws post_failed when fetch rejects', async () => {
		const env: MicropubEnvironment = {
			fetch: async () => {
				throw new Error('network down');
			},
		};
		await expect(
			post_note(
				{
					content: 'noop',
					accessToken: 'abc',
					micropubEndpoint: 'https://example.test/mp',
				},
				env,
			),
		).rejects.toMatchObject({ code: 'post_failed' });
	});

	it('throws invalid_location when Location is a javascript: URL (compromised endpoint defense)', async () => {
		const env: MicropubEnvironment = {
			fetch: async () =>
				make_response({
					status: 201,
					headers: { Location: 'javascript:alert(1)' },
				}),
		};
		await expect(
			post_note(
				{
					content: 'attempt',
					accessToken: 'abc',
					micropubEndpoint: 'https://example.test/mp',
				},
				env,
			),
		).rejects.toMatchObject({ code: 'invalid_location' });
	});

	it('throws invalid_location when Location is a data: URL', async () => {
		const env: MicropubEnvironment = {
			fetch: async () =>
				make_response({
					status: 201,
					headers: { Location: 'data:text/html,<script>1</script>' },
				}),
		};
		await expect(
			post_note(
				{
					content: 'attempt',
					accessToken: 'abc',
					micropubEndpoint: 'https://example.test/mp',
				},
				env,
			),
		).rejects.toMatchObject({ code: 'invalid_location' });
	});

	it('reads lowercase "location" header (HTTP/2 convention)', async () => {
		const env: MicropubEnvironment = {
			fetch: async () =>
				make_response({
					status: 201,
					headers: { location: 'https://example.test/lc' },
				}),
		};
		const result = await post_note(
			{
				content: 'h2',
				accessToken: 'abc',
				micropubEndpoint: 'https://example.test/mp',
			},
			env,
		);
		expect(result.location).toBe('https://example.test/lc');
	});
});

describe('?q= discovery keeps the token out of the URL', () => {
	const TOKEN = 'SECRET_TOKEN_VALUE';

	interface RecordedRequest {
		url: string;
		init: RequestInit | undefined;
	}

	function recording_env(responses: Response[]): {
		env: MicropubEnvironment;
		urls: string[];
		requests: RecordedRequest[];
	} {
		const urls: string[] = [];
		const requests: RecordedRequest[] = [];
		let i = 0;
		const env: MicropubEnvironment = {
			fetch: async (input: URL | RequestInfo, init?: RequestInit) => {
				urls.push(String(input));
				requests.push({ url: String(input), init });
				return responses[Math.min(i++, responses.length - 1)] as Response;
			},
		};
		return { env, urls, requests };
	}

	function authorization_of(request: RecordedRequest | undefined): string | null {
		return new Headers(request?.init?.headers ?? {}).get('authorization');
	}

	const callers = [
		{
			name: 'discover_media_endpoint',
			run: (env: MicropubEnvironment): Promise<unknown> =>
				discover_media_endpoint('https://example.test/mp', TOKEN, env),
			ok_body: JSON.stringify({ 'media-endpoint': 'https://example.test/media' }),
		},
		{
			name: 'discover_syndication_targets',
			run: (env: MicropubEnvironment): Promise<unknown> =>
				discover_syndication_targets('https://example.test/mp', TOKEN, env),
			ok_body: JSON.stringify({ 'syndicate-to': [] }),
		},
	] as const;

	for (const caller of callers) {
		it(`${caller.name}: a 200 is one request with the bearer header and no cookies`, async () => {
			const { env, requests } = recording_env([make_response({ body: caller.ok_body })]);

			await caller.run(env);

			expect(requests).toHaveLength(1);
			expect(authorization_of(requests[0])).toBe('Bearer ' + TOKEN);
			expect(requests[0]?.init?.credentials).toBe('omit');
			expect(requests[0]?.url).not.toContain(TOKEN);
			expect(requests[0]?.url).not.toContain('access_token');
		});

		it(`${caller.name}: a 401 is not retried with the token in the URL`, async () => {
			// A second, successful response is queued so a retry would succeed
			// and the test can't pass by accident on a retrying client.
			const { env, urls } = recording_env([
				make_response({ status: 401 }),
				make_response({ body: caller.ok_body }),
			]);

			const error = await caller.run(env).then(
				() => null,
				(err: unknown) => err,
			);

			expect(urls).toHaveLength(1);
			for (const url of urls) {
				expect(url).not.toContain('access_token');
				expect(url).not.toContain(TOKEN);
			}
			expect(error).toBeInstanceOf(MicropubError);
			expect((error as MicropubError).code).toBe('unauthorized');
			expect((error as MicropubError).status).toBe(401);
		});
	}

	it('does not retry a 403, which is a permissions answer', async () => {
		const { env, urls } = recording_env([ make_response({ status: 403 }) ]);

		await expect(
			discover_media_endpoint('https://example.test/mp', TOKEN, env),
		).rejects.toBeInstanceOf(MicropubError);

		expect(urls).toHaveLength(1);
		expect(urls[0]).not.toContain('access_token');
	});
});

// OUT-PLAY: the play composer sends the session to the post Micropub made.
describe('post_h_entry — X-Outpost-Post-Id', () => {
	const play = {
		properties: { name: 'Salt and Ink' },
		accessToken: 'abc123',
		micropubEndpoint: 'https://example.test/micropub',
	};

	function created(post_id: string): { fetch: () => Promise<Response> } {
		return {
			fetch: async () =>
				make_response({
					status: 201,
					headers: { Location: 'https://example.test/?p=9000501', 'X-Outpost-Post-Id': post_id },
				}),
		};
	}

	it('returns the post ID the server named', async () => {
		const result = await post_h_entry(play, created('9000501'));
		expect(result).toEqual({ location: 'https://example.test/?p=9000501', postId: 9000501 });
	});

	it.each(['0', '-4', 'abc', '12.5', ''])('ignores a post ID header of %j', async (value) => {
		const result = await post_h_entry(play, created(value));
		expect(result.postId).toBeUndefined();
	});
});
