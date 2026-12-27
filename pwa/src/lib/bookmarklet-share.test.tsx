/**
 * A bookmarklet click, end to end on the PWA side.
 *
 * tests/fixtures/bookmarklet-shares.json holds, for each bookmarklet, the
 * query it opens /post/share-target with and the query PHP redirects to the
 * composer with. ShareTargetControllerTest and ShareTargetDispatchTest check
 * that PHP turns one into the other; this file checks both ends of it.
 */
import 'fake-indexeddb/auto';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { render } from 'preact';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { BookmarkletList } from '../components/bookmarklet-list';
import { ReplyMode } from '../components/modes/reply-mode';
import {
	hold_share_for_review,
	parse_dispatch_params,
	parse_share_target,
	release_held_share,
	stash_share_target,
} from './share-target';

interface Fixture {
	page: { url: string; title: string; selection: string };
	/** The selection after PHP cleans it: one line. */
	text: string;
	shares: Array<{ variant: string; request: string; redirect: string }>;
}

const { page, text, shares } = JSON.parse(
	readFileSync(resolve(__dirname, '../../../tests/fixtures/bookmarklet-shares.json'), 'utf8'),
) as Fixture;

let root: HTMLDivElement;

beforeEach(() => {
	sessionStorage.clear();
	localStorage.clear();
	root = document.createElement('div');
	document.body.appendChild(root);
});

afterEach(() => {
	render(null, root);
	root.remove();
});

function field(id: string): string {
	return (root.querySelector('#' + id) as HTMLInputElement | HTMLTextAreaElement).value;
}

describe.each(shares)('the $variant bookmarklet', ({ variant, request, redirect }) => {
	it('opens the share target with the page address, title and selection', () => {
		render(<BookmarkletList />, root);
		const href = [...root.querySelectorAll<HTMLAnchorElement>('a[href^="javascript:"]')]
			.map((a) => a.getAttribute('href') ?? '')
			.find((source) => source.includes(`variant=${variant}&`));
		let opened = '';
		new Function('window', 'location', 'document', (href ?? '').replace(/^javascript:/, ''))(
			{
				getSelection: () => page.selection,
				open: (url: string): null => {
					opened = url;
					return null;
				},
			},
			{ href: page.url },
			{ title: page.title },
		);
		expect(opened).toBe(`${location.origin}/post/share-target?${request}`);
	});

	it('fills the Reply form with its type, address, title and selection', () => {
		const share = parse_dispatch_params('?' + redirect);
		expect(share).toEqual({
			tab: 'reply',
			replyVariant: variant,
			title: page.title,
			content: text,
			url: page.url,
		});

		// Through sessionStorage and the review, as when a person reloads
		// before choosing "Use shared content". Signing in discards the share.
		stash_share_target(share!);
		const held = hold_share_for_review();
		expect(held.shares).toEqual([share]);
		release_held_share(held.epoch);

		render(
			<ReplyMode
				token={{ accessToken: 't', tokenType: 'Bearer', scope: 'create', me: 'https://example.test/', storedAt: 0 }}
			/>,
			root,
		);
		const checked = root.querySelector<HTMLInputElement>('input[name="outpost-reply-variant"]:checked');
		expect(checked?.value).toBe(variant);
		expect(field('outpost-reply-target')).toBe(page.url);
		expect(field('outpost-reply-title')).toBe(page.title);
		expect(field('outpost-reply-content')).toBe(text);
	});

	it('leaves nothing from the page in the form after an offline save', async () => {
		stash_share_target(parse_dispatch_params('?' + redirect)!);
		release_held_share(hold_share_for_review().epoch);
		render(
			<ReplyMode
				token={{ accessToken: 't', tokenType: 'Bearer', scope: 'create', me: 'https://example.test/', storedAt: 0 }}
				micropubEnv={{
					fetch: async (_input, init) => {
						if (init?.method === 'POST') throw new TypeError('Failed to fetch');
						return new Response('', { headers: { Link: '<https://example.test/mp>; rel="micropub"' } });
					},
				}}
			/>,
			root,
		);
		expect(field('outpost-reply-title')).toBe(page.title);
		root.querySelector('form')?.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));

		await vi.waitFor(() => expect(field('outpost-reply-target')).toBe(''), { timeout: 5000 });
		expect(field('outpost-reply-title')).toBe('');
		expect(field('outpost-reply-content')).toBe('');
	});

	it('keeps the title when the cached app reads the bookmarklet query offline', () => {
		expect(parse_share_target('?' + request)).toMatchObject({
			tab: 'reply',
			replyVariant: variant,
			title: page.title,
			url: page.url,
		});
	});
});

describe('a phone share read offline', () => {
	it('leaves the title out of a link share, as before', () => {
		expect(parse_share_target('?title=T&text=B&url=https%3A%2F%2Fexample.test%2Fp')).toEqual({
			tab: 'reply',
			content: 'B',
			url: 'https://example.test/p',
		});
	});
});
