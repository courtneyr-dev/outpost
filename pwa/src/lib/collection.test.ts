/**
 * Add-to-collection client and its offline-queue replay.
 *
 * Fixtures (Games Collector contract §9, synthetic IDs from 9000001):
 *   FX-W2 Harbor Lights, bgg:boardgame:9000002, held by FX-C3 (9000103)
 *   FX-W4 Harbor Lights: Lone Keeper, bgg:boardgameexpansion:9000004
 *   FX-K1 key (00000000-0000-4000-8000-000000000001, bgg:boardgameexpansion:9000004), sent twice
 *   FX-K2 FX-W2: match first; a copy only on confirmation
 *
 * No request leaves the test: the fake site stands in for Outpost's routes
 * and Post Kinds' writer.
 */
import { describe, it, expect, beforeEach } from 'vitest';
import 'fake-indexeddb/auto';
import { IDBFactory } from 'fake-indexeddb';
import {
	add_to_collection,
	collect_request,
	collection_status,
	CollectionError,
	new_client_uuid,
	type CollectGame,
} from './collection';
import { collect_or_queue } from './collect-or-queue';
import { flush, list, is_retryable_error, type OfflineQueueEnvironment } from './offline-queue';
import { write_token, type TokenStoreEnvironment } from './token-store';
import { fake_site } from './collection-fake-site';

const ME = 'https://example.test/';
const TOKEN = 'token-for-tests';
const K1_UUID = '00000000-0000-4000-8000-000000000001';
const K2_UUID = '00000000-0000-4000-8000-000000000002';
const C3 = 9000103;

const FX_W4: CollectGame = {
	title: 'Harbor Lights: Lone Keeper',
	gameRef: {
		ids: ['bgg:boardgameexpansion:9000004'],
		expands: 'bgg:boardgame:9000001',
		standalone: true,
	},
};

const FX_W2: CollectGame = {
	title: 'Harbor Lights',
	gameRef: { ids: ['bgg:boardgame:9000002'], snapshot: { title: 'Harbor Lights', year: '2021' } },
	facts: { min_players: 1, max_players: 5, age: 12, min_time: 90, max_time: 90 },
};

let queue: OfflineQueueEnvironment;
let tokens: TokenStoreEnvironment;

beforeEach(async () => {
	localStorage.clear();
	queue = { indexedDB: new IDBFactory() };
	tokens = { indexedDB: new IDBFactory(), crypto: globalThis.crypto };
	await write_token({ accessToken: TOKEN, tokenType: 'Bearer', scope: 'create update', me: ME }, tokens);
});

describe('add_to_collection', () => {
	it('FX-K1: a double confirm sends one UUID and the site keeps one draft', async () => {
		const site = fake_site();
		const request = collect_request(FX_W4, K1_UUID);
		const first = await add_to_collection(request, TOKEN, site);
		const second = await add_to_collection(request, TOKEN, site);

		expect(first).toEqual({ status: 'created', postId: 9000201 });
		expect(second).toEqual({ status: 'existing', postId: 9000201 });
		expect(site.drafts.size).toBe(1);
		expect(site.writes().map((r) => r.body.get('client_uuid'))).toEqual([K1_UUID, K1_UUID]);
	});

	it('sends the game reference unchanged, every fact, and the token the way the lookup proxy does', async () => {
		const site = fake_site();
		await add_to_collection(collect_request(FX_W2, K2_UUID), TOKEN, site);
		const [sent] = site.writes();
		expect(sent).toBeDefined();
		expect(sent!.method).toBe('POST');
		expect(sent!.credentials).toBe('omit');
		expect(sent!.authorization).toBe('Bearer ' + TOKEN);
		expect(sent!.body.get('access_token')).toBe(TOKEN);
		expect(JSON.parse(sent!.body.get('game_ref') ?? '')).toEqual(FX_W2.gameRef);
		expect(sent!.body.get('title')).toBe('Harbor Lights');
		expect(
			['min_players', 'max_players', 'age', 'min_time', 'max_time'].map((n) => sent!.body.get(`facts[${n}]`)),
		).toEqual(['1', '5', '12', '90', '90']);
		expect(sent!.body.has('new_copy')).toBe(false);
	});

	it('leaves out facts that are missing, zero or not whole numbers', () => {
		const request = collect_request(
			{ ...FX_W2, facts: { min_players: 2, max_players: 0, age: 7.5, min_time: -1 } },
			K2_UUID,
		);
		expect(request.facts).toEqual({ min_players: 2 });
	});

	it('FX-K2: answers match and writes nothing until a new copy is confirmed', async () => {
		const site = fake_site({ catalog: { '9000002': C3 } });
		expect(await add_to_collection(collect_request(FX_W2, K2_UUID), TOKEN, site)).toEqual({
			status: 'match',
			postId: C3,
		});
		expect(site.drafts.size).toBe(0);

		const copy = await add_to_collection(collect_request(FX_W2, K2_UUID, true), TOKEN, site);
		expect(copy.status).toBe('created');
		expect(copy.postId).not.toBe(C3);
		expect(site.writes()[1]!.body.get('new_copy')).toBe('true');
		expect(site.drafts.size).toBe(1);
	});

	it('marks busy retryable and a closed gate or missing Post Kinds not retryable', async () => {
		const busy = fake_site({ busy: 1 });
		const err = await add_to_collection(collect_request(FX_W4, K1_UUID), TOKEN, busy).catch((e: unknown) => e);
		expect(err).toBeInstanceOf(CollectionError);
		expect((err as CollectionError).code).toBe('pkiw_catalog_busy');
		expect(is_retryable_error(err)).toBe(true);

		const off = fake_site({ gate: { code: 'pkiw_catalog_writes_off', message: 'Creating Games Collector records is off.' } });
		const closed = await add_to_collection(collect_request(FX_W4, K1_UUID), TOKEN, off).catch((e: unknown) => e);
		expect((closed as CollectionError).code).toBe('pkiw_catalog_writes_off');
		expect((closed as CollectionError).message).toBe('Creating Games Collector records is off.');
		expect(is_retryable_error(closed)).toBe(false);

		const missing: typeof fetch = async () =>
			new Response(JSON.stringify({ code: 'post_kinds_inactive', message: 'needs Post Kinds' }), { status: 501 });
		const absent = await add_to_collection(collect_request(FX_W4, K1_UUID), TOKEN, { fetch: missing }).catch(
			(e: unknown) => e,
		);
		expect((absent as CollectionError).code).toBe('post_kinds_inactive');
		expect(is_retryable_error(absent)).toBe(false);
	});

	it('refuses an answer without a positive post ID instead of reporting success', async () => {
		const odd: typeof fetch = async () => new Response(JSON.stringify({ status: 'created', postId: 0 }), { status: 201 });
		await expect(add_to_collection(collect_request(FX_W4, K1_UUID), TOKEN, { fetch: odd })).rejects.toMatchObject({
			code: 'bad_response',
		});
	});
});

describe('collection_status', () => {
	it('reports a closed gate with its reason and sends no write', async () => {
		const site = fake_site({
			gate: { code: 'pkiw_catalog_unsupported', message: 'Creating Games Collector records needs Games Collector 2.0.0. Active version: none.' },
		});
		expect(await collection_status(TOKEN, site)).toEqual({
			available: false,
			code: 'pkiw_catalog_unsupported',
			message: 'Creating Games Collector records needs Games Collector 2.0.0. Active version: none.',
		});
		expect(site.writes()).toEqual([]);
	});

	it('reports available when every gate is open', async () => {
		expect(await collection_status(TOKEN, fake_site())).toEqual({ available: true });
	});
});

describe('new_client_uuid', () => {
	it('makes a version 4 UUID with or without crypto.randomUUID', () => {
		const v4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
		expect(new_client_uuid()).toMatch(v4);
		const original = globalThis.crypto.randomUUID;
		try {
			Object.defineProperty(globalThis.crypto, 'randomUUID', { value: undefined, configurable: true });
			const made = new Set(Array.from({ length: 50 }, () => new_client_uuid()));
			expect(made.size).toBe(50);
			for (const uuid of made) expect(uuid).toMatch(v4);
		} finally {
			Object.defineProperty(globalThis.crypto, 'randomUUID', { value: original, configurable: true });
		}
	});
});

describe('collect_or_queue and replay', () => {
	it('FX-K1 offline: queues the write with its UUID; the replay after reconnecting sends that UUID and makes one draft', async () => {
		const site = fake_site({ offline: true });
		const request = collect_request(FX_W4, K1_UUID);
		const queued = await collect_or_queue({ request, me: ME, accessToken: TOKEN }, site, queue);
		expect(queued.status).toBe('queued');

		const [entry] = await list(queue);
		expect(entry?.source).toBe('collect');
		expect(entry?.collect).toEqual(request);
		expect(entry?.owner).toBe(ME);

		site.options.offline = false;
		const left = await flush({ fetch: site.fetch }, queue, { tokenStore: tokens });
		expect(left).toEqual([]);
		expect(site.writes().map((r) => r.body.get('client_uuid'))).toEqual([K1_UUID]);
		expect(site.drafts.size).toBe(1);

		// The person confirmed again while the replay ran: same UUID, same record.
		const again = await collect_or_queue({ request, me: ME, accessToken: TOKEN }, site, queue);
		expect(again).toEqual({ status: 'existing', postId: 9000201 });
		expect(site.drafts.size).toBe(1);
	});

	it('a replay that runs twice still leaves one draft', async () => {
		const site = fake_site({ offline: true });
		const request = collect_request(FX_W4, K1_UUID);
		await collect_or_queue({ request, me: ME, accessToken: TOKEN }, site, queue);
		await collect_or_queue({ request, me: ME, accessToken: TOKEN }, site, queue);
		expect(await list(queue)).toHaveLength(2);

		site.options.offline = false;
		await flush({ fetch: site.fetch }, queue, { tokenStore: tokens });
		expect(site.writes().map((r) => r.body.get('client_uuid'))).toEqual([K1_UUID, K1_UUID]);
		expect(site.drafts.size).toBe(1);
		expect(await list(queue)).toEqual([]);
	});

	it('busy: queues with the same UUID, keeps it through a busy replay, then sends it once more', async () => {
		const site = fake_site({ busy: 2 });
		const request = collect_request(FX_W4, K1_UUID);
		expect((await collect_or_queue({ request, me: ME, accessToken: TOKEN }, site, queue)).status).toBe('queued');

		let left = await flush({ fetch: site.fetch }, queue, { tokenStore: tokens });
		expect(left).toHaveLength(1);
		expect(left[0]?.retryable).toBe(true);
		expect(left[0]?.collect?.clientUuid).toBe(K1_UUID);
		expect(left[0]?.lastError).toContain('pkiw_catalog_busy');

		left = await flush({ fetch: site.fetch }, queue, { tokenStore: tokens });
		expect(left).toEqual([]);
		expect(site.writes().map((r) => r.body.get('client_uuid'))).toEqual([K1_UUID, K1_UUID, K1_UUID]);
		expect(site.drafts.size).toBe(1);
	});

	it('FX-K2 on replay: a match writes nothing and stays queued, not retried, with the reason', async () => {
		const site = fake_site({ offline: true, catalog: { '9000002': C3 } });
		await collect_or_queue({ request: collect_request(FX_W2, K2_UUID), me: ME, accessToken: TOKEN }, site, queue);
		site.options.offline = false;
		const left = await flush({ fetch: site.fetch }, queue, { tokenStore: tokens });
		expect(left).toHaveLength(1);
		expect(left[0]?.retryable).toBe(false);
		expect(left[0]?.lastError).toContain(String(C3));
		expect(site.drafts.size).toBe(0);
		expect(site.writes()[0]!.body.has('new_copy')).toBe(false);
	});

	it('FX-K2 on replay: the write leaves the queue, so deleting the matched record and flushing again creates nothing', async () => {
		const site = fake_site({ offline: true, catalog: { '9000002': C3 } });
		await collect_or_queue({ request: collect_request(FX_W2, K2_UUID), me: ME, accessToken: TOKEN }, site, queue);
		site.options.offline = false;

		const [held] = await flush({ fetch: site.fetch }, queue, { tokenStore: tokens });
		expect(held?.collect).toBeUndefined();
		expect(held?.collectMatch).toEqual({ postId: C3, title: 'Harbor Lights' });
		expect(held?.retryable).toBe(false);
		expect(site.writes()).toHaveLength(1);

		// The person deletes record 9000103; the confirm they gave before seeing the match must not come back.
		site.catalog.delete('9000002');
		const left = await flush({ fetch: site.fetch }, queue, { tokenStore: tokens });
		const again = await flush({ fetch: site.fetch }, queue, { tokenStore: tokens });

		expect(site.writes()).toHaveLength(1);
		expect(site.drafts.size).toBe(0);
		expect(left).toHaveLength(1);
		expect(again[0]?.collect).toBeUndefined();
		expect(again[0]?.lastError).toContain(String(C3));
	});

	it('a closed gate is shown, not queued', async () => {
		const site = fake_site({ gate: { code: 'pkiw_catalog_writes_off', message: 'off' } });
		await expect(
			collect_or_queue({ request: collect_request(FX_W4, K1_UUID), me: ME, accessToken: TOKEN }, site, queue),
		).rejects.toMatchObject({ code: 'pkiw_catalog_writes_off' });
		expect(await list(queue)).toEqual([]);
	});
});
