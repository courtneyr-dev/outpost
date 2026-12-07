/**
 * Test double for Outpost's collection routes in front of Post Kinds' writer.
 *
 * Answers the way `includes/class-collection-endpoint.php` does with Post
 * Kinds `2f979840`'s writer behind it: the status route reports the first
 * closed gate; a write keys on rule 4 `(client UUID, first ID)`, returns
 * `existing` for a repeated key, `match` (writing nothing) when a BGG
 * boardgame or expansion ID (as `bgg:type:N` or a BoardGameGeek URL, which
 * Post Kinds' `Game_Ref` normalizes) is already in the catalog and no copy was
 * confirmed, and `pkiw_catalog_busy` while `busy` is above zero.
 *
 * Synthetic IDs only (Games Collector contract D6). Imported by tests only.
 */

export interface SentRequest {
	url: string;
	method: string;
	credentials: RequestCredentials | undefined;
	authorization: string | null;
	body: URLSearchParams;
}

export interface FakeSiteOptions {
	gate?: { code: string; message: string } | null;
	/** BGG ID → existing catalog record. */
	catalog?: Record<string, number>;
	busy?: number;
	offline?: boolean;
}

export interface FakeSite {
	fetch: typeof fetch;
	sent: SentRequest[];
	writes: () => SentRequest[];
	/** Drafts created, by post ID. */
	drafts: Map<number, URLSearchParams>;
	/** BGG ID → catalog record. Delete a key to stand in for a deleted record. */
	catalog: Map<string, number>;
	options: FakeSiteOptions;
}

export function fake_site(options: FakeSiteOptions = {}): FakeSite {
	const sent: SentRequest[] = [];
	const drafts = new Map<number, URLSearchParams>();
	const keys = new Map<string, number>();
	const catalog = new Map<string, number>(Object.entries(options.catalog ?? {}));
	let next_id = 9000201;

	const json = (status: number, body: unknown): Response =>
		new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

	const site: FakeSite = {
		sent,
		drafts,
		catalog,
		options,
		writes: () => sent.filter((r) => new URL(r.url, 'https://example.test').pathname === '/wp-json/outpost/v1/collection'),
		fetch: (async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
			if (site.options.offline) throw new TypeError('Failed to fetch');
			const url = String(input);
			const body = new URLSearchParams(typeof init?.body === 'string' ? init.body : '');
			sent.push({
				url,
				method: init?.method ?? 'GET',
				credentials: init?.credentials,
				authorization: new Headers(init?.headers).get('Authorization'),
				body,
			});
			const path = new URL(url, 'https://example.test').pathname;
			const gate = site.options.gate ?? null;
			if (path === '/wp-json/outpost/v1/collection/status') {
				return json(200, gate ? { available: false, code: gate.code, message: gate.message } : { available: true });
			}
			if (path !== '/wp-json/outpost/v1/collection') return json(404, { code: 'rest_no_route' });
			if (gate) return json(409, { code: gate.code, message: gate.message, data: { status: 409 } });
			if ((site.options.busy ?? 0) > 0) {
				site.options.busy = (site.options.busy ?? 0) - 1;
				return json(409, { code: 'pkiw_catalog_busy', message: 'This catalog record is being created.' });
			}
			const ref = JSON.parse(body.get('game_ref') ?? '{}') as { ids?: unknown[] };
			const first = Array.isArray(ref.ids) && typeof ref.ids[0] === 'string' ? ref.ids[0] : 'title:' + (body.get('title') ?? '').toLowerCase();
			const key = (body.get('client_uuid') ?? '').toLowerCase() + '|' + first;
			const known = keys.get(key);
			if (known !== undefined) return json(200, { status: 'existing', postId: known });
			const bgg =
				/^bgg:(?:boardgame|boardgameexpansion):([1-9][0-9]*)$/.exec(first)?.[1] ??
				/^https:\/\/(?:www\.)?boardgamegeek\.com\/(?:boardgame|boardgameexpansion)\/([1-9][0-9]*)(?:\/|$)/.exec(first)?.[1];
			const held = bgg !== undefined ? catalog.get(bgg) : undefined;
			if (held !== undefined && body.get('new_copy') !== 'true') return json(200, { status: 'match', postId: held });
			const id = next_id++;
			keys.set(key, id);
			drafts.set(id, body);
			if (bgg !== undefined && held === undefined) catalog.set(bgg, id);
			return json(201, { status: 'created', postId: id });
		}) as typeof fetch,
	};
	return site;
}
