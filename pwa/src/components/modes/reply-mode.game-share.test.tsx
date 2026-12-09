/**
 * A BoardGameGeek or RPGGeek share opens the Reply tab on the wish variant
 * with the game URL filled in. The server writes the post's game_ref; the
 * composer sends the URL as `wish-of` or `acquisition-of` and nothing that
 * names a relationship. Link Extension for XFN applies whatever `mp-xfn`
 * Outpost sends, so a game URL must never carry one unless the author ticks a
 * relationship (XFN-AUDIT handoff, December 6).
 *
 * Fixtures (Games Collector contract §9, synthetic IDs from 9000001):
 * FX-W1 bgg:boardgame:9000001, FX-W5 rpggeek:rpgitem:9000005.
 */
import { describe, it, expect, beforeEach, afterEach } from 'vitest';
import 'fake-indexeddb/auto';
import { render } from 'preact';
import { ReplyMode } from './reply-mode';
import type { ComposerConfig } from '../../lib/composer-config';
import { parse_dispatch_params, stash_share_target } from '../../lib/share-target';
import type { StoredToken } from '../../lib/token-store';

const W1_URL = 'https://boardgamegeek.com/boardgame/9000001/harbor-lights';
const W5_URL = 'https://rpggeek.com/rpgitem/9000005/lantern-wardens-core-rulebook';

const mock_token: StoredToken = {
	accessToken: 'test-token',
	tokenType: 'Bearer',
	scope: 'create',
	me: 'https://example.test/',
	storedAt: 0,
};

const composer_config: ComposerConfig = {
	companions: {
		'post-kinds': 'active',
		'post-formats': 'absent',
		xfn: 'active',
		'syndication-links': 'absent',
		yoast: 'absent',
		activitypub: 'absent',
		'accessibility-checker': 'absent',
		'rss-chat-routing': 'absent',
	},
	postFormats: null,
	xfnRels: ['friend', 'met', 'colleague'],
	existingCategories: [],
	existingTags: [],
	bridgyHostMap: {},
	siteSettings: { bridgyAutoSuggest: false, defaultPostVariant: 'note' },
};

let root: HTMLDivElement;
let posted_bodies: string[];

const env = {
	fetch: async (_input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
		if (init?.method === 'POST') {
			posted_bodies.push(String(init.body ?? ''));
			return new Response('', {
				status: 201,
				headers: { Location: 'https://example.test/2026/12/06/wish-1' },
			});
		}
		return new Response('<html></html>', {
			status: 200,
			headers: { Link: '<https://example.test/mp>; rel="micropub"' },
		});
	},
};

beforeEach(() => {
	posted_bodies = [];
	sessionStorage.clear();
	root = document.createElement('div');
	document.body.appendChild(root);
});

afterEach(() => {
	render(null, root);
	root.remove();
	sessionStorage.clear();
});

async function flush(times = 1): Promise<void> {
	for (let i = 0; i < times; i++) {
		await new Promise((resolve) => setTimeout(resolve, 0));
	}
}

function share(url: string, source: string): void {
	// The share-target dispatcher's redirect for a game source.
	const params = new URLSearchParams({ picker: 'reply', default: 'wishlist', source, url });
	const data = parse_dispatch_params('?' + params.toString());
	if (!data) throw new Error('dispatch params did not parse');
	stash_share_target(data);
}

function mount(): void {
	render(<ReplyMode token={mock_token} micropubEnv={env} composerConfig={composer_config} />, root);
}

function checked_variant(): string | undefined {
	const radios = Array.from(
		root.querySelectorAll('input[name="outpost-reply-variant"]'),
	) as HTMLInputElement[];
	return radios.find((r) => r.checked)?.value;
}

function click_variant(value: string): void {
	const radio = root.querySelector(
		`input[name="outpost-reply-variant"][value="${value}"]`,
	) as HTMLInputElement | null;
	if (!radio) throw new Error('no variant radio for ' + value);
	radio.click();
}

function xfn_checkbox(rel: string): HTMLInputElement | null {
	const labels = Array.from(root.querySelectorAll('.outpost-xfn-picker label'));
	const label = labels.find((l) => l.textContent?.trim() === rel);
	return (label?.querySelector('input[type="checkbox"]') as HTMLInputElement | null) ?? null;
}

async function submit(): Promise<void> {
	root.querySelector('form')?.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
	await flush(4);
}

function posted_keys(body: string): string[] {
	return Array.from(new URLSearchParams(body).keys());
}

describe('game share in the Reply tab', () => {
	it('parses the game source redirect into the wish variant with the URL', () => {
		const params = new URLSearchParams({ picker: 'reply', default: 'wishlist', source: 'bgg', url: W1_URL });
		expect(parse_dispatch_params('?' + params.toString())).toEqual({
			tab: 'reply',
			replyVariant: 'wishlist',
			url: W1_URL,
			sourceId: 'bgg',
		});
	});

	it('posts a shared board game as wish-of with no mp-xfn while no relationship is ticked', async () => {
		share(W1_URL, 'bgg');
		mount();
		await flush(2);

		expect(checked_variant()).toBe('wishlist');
		expect((root.querySelector('#outpost-reply-target') as HTMLInputElement).value).toBe(W1_URL);
		// The relationship picker is on offer for the game URL, and nothing is ticked.
		expect(xfn_checkbox('met')).not.toBeNull();
		expect(xfn_checkbox('met')?.checked).toBe(false);

		await submit();

		expect(posted_bodies).toHaveLength(1);
		const fields = new URLSearchParams(posted_bodies[0]);
		expect(fields.get('wish-of')).toBe(W1_URL);
		expect(posted_bodies[0]).not.toContain('mp-xfn');
		expect(posted_keys(posted_bodies[0]!).some((key) => key.startsWith('mp-xfn'))).toBe(false);
	});

	it('posts a shared RPGGeek item as acquisition-of with no mp-xfn', async () => {
		share(W5_URL, 'rpggeek');
		mount();
		await flush(2);
		click_variant('acquisition');
		await flush();

		await submit();

		expect(posted_bodies).toHaveLength(1);
		expect(new URLSearchParams(posted_bodies[0]).get('acquisition-of')).toBe(W5_URL);
		expect(posted_bodies[0]).not.toContain('mp-xfn');
	});

	it('posts a shared board game as review (item) with pkiw-kind review and no mp-xfn', async () => {
		share(W1_URL, 'bgg');
		mount();
		await flush(2);
		click_variant('review');
		await flush();

		const body = root.querySelector('#outpost-reply-content') as HTMLTextAreaElement;
		body.value = 'Tight resource tension for two players.';
		body.dispatchEvent(new Event('input', { bubbles: true }));
		await flush();

		await submit();

		expect(posted_bodies).toHaveLength(1);
		const fields = new URLSearchParams(posted_bodies[0]);
		expect(fields.get('item')).toBe(W1_URL);
		expect(fields.get('pkiw-kind')).toBe('review');
		expect(fields.get('content')).toBe('Tight resource tension for two players.');
		expect(posted_bodies[0]).not.toContain('mp-xfn');
	});

	it('sends mp-xfn only after the author ticks a relationship', async () => {
		share(W1_URL, 'bgg');
		mount();
		await flush(2);

		xfn_checkbox('met')?.click();
		await flush();
		await submit();

		expect(posted_bodies).toHaveLength(1);
		const fields = new URLSearchParams(posted_bodies[0]);
		const rels = [...fields.getAll('mp-xfn'), ...fields.getAll('mp-xfn[]')];
		expect(rels).toEqual(['met']);
		expect(fields.get('mp-xfn-target')).toBe(W1_URL);
	});
});
