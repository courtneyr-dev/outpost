/**
 * The add-to-collection confirm step.
 *
 * Fixtures (Games Collector contract §9, synthetic IDs from 9000001): FX-W4
 * bgg:boardgameexpansion:9000004; FX-W2 bgg:boardgame:9000002, held by
 * FX-C3 (9000103); FX-W6 Kitchen Table Dice, no IDs. The fake site stands
 * in for Outpost's routes and Post Kinds' writer; no request leaves the test.
 */
import { describe, it, expect, beforeEach, afterEach } from 'vitest';
import { render } from 'preact';
import 'fake-indexeddb/auto';
import { IDBFactory } from 'fake-indexeddb';
import { AddToCollection } from './add-to-collection';
import type { CollectGame, CollectionStorage } from '../lib/collection';
import { list, type OfflineQueueEnvironment } from '../lib/offline-queue';
import { fake_site, type FakeSite } from '../lib/collection-fake-site';

const ME = 'https://example.test/';
const TOKEN = 'token-for-tests';
const C3 = 9000103;

const FX_W4: CollectGame = {
	title: 'Harbor Lights: Lone Keeper',
	gameRef: { ids: ['bgg:boardgameexpansion:9000004'] },
};
const FX_W2: CollectGame = {
	title: 'Harbor Lights',
	gameRef: { ids: ['bgg:boardgame:9000002'] },
	facts: { min_players: 1, max_players: 5 },
};
const FX_W6: CollectGame = { title: 'Kitchen Table Dice', gameRef: { ids: [] } };

let root: HTMLDivElement;
let queue: OfflineQueueEnvironment;
/** The tab's sessionStorage, fresh for each test. */
let store: CollectionStorage & { items: Map<string, string> };

function memory_storage(): CollectionStorage & { items: Map<string, string> } {
	const items = new Map<string, string>();
	return {
		items,
		getItem: (key) => items.get(key) ?? null,
		setItem: (key, value) => {
			items.set(key, value);
		},
	};
}

beforeEach(() => {
	root = document.createElement('div');
	document.body.appendChild(root);
	queue = { indexedDB: new IDBFactory() };
	store = memory_storage();
});

afterEach(() => {
	render(null, root);
	root.remove();
});

async function settle(): Promise<void> {
	for (let i = 0; i < 6; i++) await new Promise((resolve) => setTimeout(resolve, 0));
}

function status_text(): string {
	return root.querySelector('[role="status"]')?.textContent ?? '';
}

function button(label: string): HTMLButtonElement | undefined {
	return Array.from(root.querySelectorAll('button')).find((b) => b.textContent?.trim() === label);
}

function labels(): string[] {
	return Array.from(root.querySelectorAll('button')).map((b) => b.textContent?.trim() ?? '');
}

/** Counts UUIDs handed out, so a test can prove one is made per game. */
function counted_uuids(): { make: () => string; made: string[] } {
	const made: string[] = [];
	return {
		made,
		make: () => {
			const uuid = `00000000-0000-4000-8000-${String(made.length + 1).padStart(12, '0')}`;
			made.push(uuid);
			return uuid;
		},
	};
}

async function mount(
	game: CollectGame,
	site: FakeSite,
	extra: {
		onLink?: (id: number) => Promise<string | null>;
		uuids?: ReturnType<typeof counted_uuids>;
		activityKey?: string;
		disabled?: boolean;
	} = {},
): Promise<void> {
	render(
		<AddToCollection
			game={game}
			me={ME}
			accessToken={TOKEN}
			{...(extra.onLink ? { onLink: extra.onLink } : {})}
			{...(extra.activityKey !== undefined ? { activityKey: extra.activityKey } : {})}
			{...(extra.disabled !== undefined ? { disabled: extra.disabled } : {})}
			env={
				extra.uuids
					? { fetch: site.fetch, randomUUID: extra.uuids.make, storage: store }
					: { fetch: site.fetch, storage: store }
			}
			queueEnv={queue}
		/>,
		root,
	);
	await settle();
}

describe('AddToCollection', () => {
	it.each([
		['pkiw_catalog_writes_off', 'Creating Games Collector records is off. Turn it on in Post Kinds settings.'],
		['pkiw_catalog_unsupported', 'Creating Games Collector records needs Games Collector 2.0.0. Active version: none.'],
		['pkiw_catalog_unsupported', 'Creating Games Collector records needs Games Collector 2.0.0. Active version: 1.4.0.'],
		['post_kinds_inactive', 'Adding games to the collection needs Post Kinds for IndieWeb 1.11 or later, active on this site.'],
	])('closed gate %s: shows the reason, offers no button, sends no write', async (code, message) => {
		const site = fake_site({ gate: { code, message } });
		await mount(FX_W4, site);
		expect(status_text()).toBe(message);
		expect(labels()).toEqual([]);
		expect(site.writes()).toEqual([]);
	});

	it('FX-K1: a double click on Confirm sends one write with one UUID', async () => {
		const site = fake_site();
		const uuids = counted_uuids();
		await mount(FX_W4, site, { uuids });

		button('Add to collection')!.click();
		await settle();
		expect(status_text()).toContain('Add “Harbor Lights: Lone Keeper” to your collection as a draft?');
		expect(site.writes()).toEqual([]);

		const confirm = button('Confirm')!;
		confirm.click();
		confirm.click();
		await settle();

		expect(site.writes()).toHaveLength(1);
		expect(uuids.made).toHaveLength(1);
		expect(site.drafts.size).toBe(1);
		expect(status_text()).toBe('Added “Harbor Lights: Lone Keeper” to your collection as draft record 9000201.');
	});

	it('offline: confirming queues the write with the UUID made at the confirm', async () => {
		const site = fake_site({ offline: true });
		const uuids = counted_uuids();
		await mount(FX_W4, site, { uuids });
		expect(status_text()).toContain("You're offline");

		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();

		expect(status_text()).toBe("Saved. “Harbor Lights: Lone Keeper” will be added when you're back online.");
		const [entry] = await list(queue);
		expect(entry?.source).toBe('collect');
		expect(entry?.collect?.clientUuid).toBe(uuids.made[0]);
		expect(uuids.made).toHaveLength(1);
	});

	it('busy: the write waits in the queue with its UUID, never a new one', async () => {
		const site = fake_site({ busy: 1 });
		const uuids = counted_uuids();
		await mount(FX_W4, site, { uuids });
		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();

		expect(status_text()).toContain('will be added');
		const [entry] = await list(queue);
		expect(entry?.collect?.clientUuid).toBe(uuids.made[0]);
		expect(site.writes()[0]!.body.get('client_uuid')).toBe(uuids.made[0]);
		expect(site.drafts.size).toBe(0);
	});

	it('FX-K2: a match offers "Link to the existing record" first and writes nothing', async () => {
		const site = fake_site({ catalog: { '9000002': C3 } });
		const linked: number[] = [];
		await mount(FX_W2, site, {
			onLink: (id) => {
				linked.push(id);
				return Promise.resolve(null);
			},
		});
		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();

		expect(status_text()).toBe('“Harbor Lights” is already in your collection as record 9000103. Nothing was added.');
		expect(labels()).toEqual(['Link to the existing record', 'Add a new copy']);
		expect(site.drafts.size).toBe(0);

		button('Link to the existing record')!.click();
		await settle();
		expect(linked).toEqual([C3]);
		expect(status_text()).toBe('Linked to record 9000103.');
		expect(site.writes()).toHaveLength(1);
		expect(site.drafts.size).toBe(0);
	});

	it('FX-K2 without a link handler: offers no link and never reports one', async () => {
		const site = fake_site({ catalog: { '9000002': C3 } });
		await mount(FX_W2, site);
		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();

		expect(status_text()).toBe('“Harbor Lights” is already in your collection as record 9000103. Nothing was added.');
		expect(labels()).toEqual(['Add a new copy']);

		button('Add a new copy')!.click();
		await settle();
		button('Cancel')!.click();
		await settle();
		expect(labels()).toEqual(['Add a new copy']);
		expect(root.textContent).not.toContain('Linked');
		expect(site.drafts.size).toBe(0);
	});

	it('FX-K2: a new copy needs its own confirmation and keeps the UUID', async () => {
		const site = fake_site({ catalog: { '9000002': C3 } });
		const uuids = counted_uuids();
		await mount(FX_W2, site, { uuids, onLink: () => Promise.resolve(null) });
		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();

		button('Add a new copy')!.click();
		await settle();
		expect(status_text()).toBe('Add a second copy of “Harbor Lights”? Your collection will list it twice.');
		expect(site.writes()).toHaveLength(1);

		button('Cancel')!.click();
		await settle();
		expect(labels()).toEqual(['Link to the existing record', 'Add a new copy']);

		button('Add a new copy')!.click();
		await settle();
		button('Confirm new copy')!.click();
		await settle();

		const writes = site.writes();
		expect(writes).toHaveLength(2);
		expect(writes[0]!.body.has('new_copy')).toBe(false);
		expect(writes[1]!.body.get('new_copy')).toBe('true');
		expect(writes[1]!.body.get('client_uuid')).toBe(writes[0]!.body.get('client_uuid'));
		expect(uuids.made).toHaveLength(1);
		expect(site.drafts.size).toBe(1);
		expect(status_text()).toBe('Added “Harbor Lights” to your collection as draft record 9000201.');
	});

	it('a different game gets its own UUID', async () => {
		const site = fake_site();
		const uuids = counted_uuids();
		await mount(FX_W4, site, { uuids });
		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();

		await mount(FX_W2, site, { uuids });
		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();

		expect(uuids.made).toHaveLength(2);
		expect(site.writes().map((r) => r.body.get('client_uuid'))).toEqual(uuids.made);
		expect(site.drafts.size).toBe(2);
	});

	it('ignores a late status answer for the game shown before', async () => {
		const site = fake_site();
		let status_calls = 0;
		const slow_then_fast: typeof fetch = async (input, init) => {
			if (String(input).includes('/collection/status') && ++status_calls === 1) {
				await new Promise((resolve) => setTimeout(resolve, 30));
				return new Response(JSON.stringify({ available: false, code: 'pkiw_catalog_writes_off', message: 'late and stale' }), {
					status: 200,
				});
			}
			return site.fetch(input, init);
		};
		const props = { me: ME, accessToken: TOKEN, env: { fetch: slow_then_fast }, queueEnv: queue };
		render(<AddToCollection game={FX_W4} {...props} />, root);
		render(<AddToCollection game={FX_W2} {...props} />, root);
		await new Promise((resolve) => setTimeout(resolve, 60));
		await settle();

		expect(status_calls).toBe(2);
		expect(status_text()).not.toContain('late and stale');
		expect(labels()).toEqual(['Add to collection']);
	});

	it('FX-K2: a link the host refuses shows its reason, never "Linked", and drops the link button', async () => {
		const site = fake_site({ catalog: { '9000002': C3 } });
		const asked: number[] = [];
		const reason = 'Record 9000103 isn’t published in your library, so this play can’t link it. Nothing was linked.';
		await mount(FX_W2, site, {
			onLink: (id) => {
				asked.push(id);
				return Promise.resolve(reason);
			},
		});
		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();
		button('Link to the existing record')!.click();
		await settle();

		expect(asked).toEqual([C3]);
		expect(status_text()).toBe(reason);
		expect(root.textContent).not.toContain('Linked to record');
		expect(labels()).toEqual(['Add a new copy']);
		expect(site.writes()).toHaveLength(1);
		expect(site.drafts.size).toBe(0);
	});

	it('FX-K2: a link handler that throws reports that nothing was linked', async () => {
		const site = fake_site({ catalog: { '9000002': C3 } });
		await mount(FX_W2, site, { onLink: () => Promise.reject(new Error('lookup down')) });
		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();
		button('Link to the existing record')!.click();
		await settle();

		expect(status_text()).toBe("Couldn't link record 9000103. Nothing was linked.");
		expect(root.textContent).not.toContain('Linked to record');
		expect(labels()).toEqual(['Add a new copy']);
	});

	it('FX-W6: a remount (a reload) in the same activity reuses the UUID, so a game with no IDs gets one draft', async () => {
		const site = fake_site();
		const uuids = counted_uuids();
		await mount(FX_W6, site, { uuids, activityKey: 'activity-1' });
		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();
		expect(status_text()).toBe('Added “Kitchen Table Dice” to your collection as draft record 9000201.');

		render(null, root);
		await mount({ ...FX_W6, facts: { min_players: 1 } }, site, { uuids, activityKey: 'activity-1' });
		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();

		expect(uuids.made).toHaveLength(1);
		const writes = site.writes();
		expect(writes).toHaveLength(2);
		expect(writes[1]!.body.get('client_uuid')).toBe(writes[0]!.body.get('client_uuid'));
		expect(site.drafts.size).toBe(1);
		expect(status_text()).toBe('Already added: “Kitchen Table Dice” is draft record 9000201.');
	});

	it('FX-W6: the next activity gets a new UUID for the same game', async () => {
		const site = fake_site();
		const uuids = counted_uuids();
		await mount(FX_W6, site, { uuids, activityKey: 'activity-1' });
		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();

		render(null, root);
		await mount(FX_W6, site, { uuids, activityKey: 'activity-2' });
		button('Add to collection')!.click();
		await settle();
		button('Confirm')!.click();
		await settle();

		expect(uuids.made).toHaveLength(2);
		expect(site.drafts.size).toBe(2);
	});

	it('disabled: every button is locked and nothing is sent', async () => {
		const site = fake_site();
		await mount(FX_W4, site, { disabled: true });
		const add = button('Add to collection')!;
		expect(add.disabled).toBe(true);
		add.click();
		await settle();
		expect(labels()).toEqual(['Add to collection']);
		expect(site.writes()).toEqual([]);
	});

	it('renders nothing without a game', async () => {
		const site = fake_site();
		render(<AddToCollection game={null} me={ME} accessToken={TOKEN} env={{ fetch: site.fetch }} />, root);
		await settle();
		expect(root.innerHTML).toBe('');
		expect(site.sent).toEqual([]);
	});
});
