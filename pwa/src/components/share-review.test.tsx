/**
 * Shared content waits for an explicit decision (T10-S3-05 v1.1).
 *
 * A share (system share sheet, bookmarklet, Shortcut, or a link carrying
 * share parameters) can come from any page, so it is untrusted until the
 * person chooses "Use shared content". Before that choice nothing from the
 * share reaches a composer form, a draft, a preview request, Micropub, or the
 * offline queue, and typing in the form doesn't count as accepting it.
 * "Discard shared content" removes it without touching a draft the person
 * already had. Photo shares wait in the share inbox; when a second one
 * arrives the person keeps the earlier one, uses the new one, or discards both.
 */
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import 'fake-indexeddb/auto';
import { IDBFactory } from 'fake-indexeddb';
import { render } from 'preact';
import { ComposerTabs } from './composer-tabs';
import type { StoredToken } from '../lib/token-store';
import type { MicropubEnvironment } from '../lib/micropub';
import { write_cache } from '../lib/appearance';
import { stash_share_target, type ShareTargetData } from '../lib/share-target';
import { DRAFT_SAVE_DELAY_MS, read_draft, write_draft, type DraftMode } from '../lib/drafts';
import { stash_shared_photos, read_share_inbox, SHARE_INBOX_KEY, type ShareInboxEnvironment } from '../lib/share-inbox';
import { list } from '../lib/offline-queue';
import { fetch_preview, fetch_source_preview } from '../lib/preview';

vi.mock('../lib/preview', async (importOriginal) => {
	const mod = await importOriginal<typeof import('../lib/preview')>();
	return {
		...mod,
		fetch_preview: vi.fn(mod.fetch_preview),
		fetch_source_preview: vi.fn(mod.fetch_source_preview),
	};
});

const ME = 'https://example.test/';
const token: StoredToken = { accessToken: 'test-token', tokenType: 'Bearer', scope: 'create', me: ME, storedAt: 0 };
const SHARED_TEXT = 'Shared body text';

let root: HTMLDivElement;
let inbox_env: ShareInboxEnvironment;
let posted: string[];

const micropub: MicropubEnvironment = {
	fetch: async (_input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
		if (init?.method === 'POST') {
			posted.push(String(init.body ?? ''));
			return new Response('', { status: 201, headers: { Location: 'https://example.test/p/1' } });
		}
		return new Response('<html></html>', { status: 200, headers: { Link: '<https://example.test/mp>; rel="micropub"' } });
	},
};

function mount(): void {
	render(
		<ComposerTabs
			token={token}
			tokenStore={{ indexedDB: globalThis.indexedDB, crypto: globalThis.crypto }}
			micropubEnv={micropub}
			composerConfigEnv={{ fetch: ((): Promise<Response> => new Promise(() => {})) as typeof fetch }}
			appearanceEnv={{ fetch: () => Promise.reject(new TypeError('offline')) }}
			queueEnv={{ indexedDB: globalThis.indexedDB }}
			shareInboxEnv={inbox_env}
		/>,
		root,
	);
}

async function wait(ms: number): Promise<void> {
	await new Promise((resolve) => setTimeout(resolve, ms));
}

function button(name: string): HTMLButtonElement | null {
	const found = Array.from(root.querySelectorAll('button')).find((b) => (b.textContent ?? '').trim() === name);
	return (found ?? null) as HTMLButtonElement | null;
}

function click(name: string): void {
	const b = button(name);
	expect(b, `button "${name}"`).not.toBeNull();
	b?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
}

function field(id: string): HTMLInputElement | HTMLTextAreaElement {
	return root.querySelector('#' + id) as HTMLInputElement | HTMLTextAreaElement;
}

function type(id: string, value: string): void {
	const el = field(id);
	el.value = value;
	el.dispatchEvent(new Event('input', { bubbles: true }));
}

function region(): HTMLElement | null {
	return root.querySelector('[data-outpost-share-review]');
}

/** Controls a person can reach: not inside a hidden or inert subtree, and not disabled. */
function reachable(): Element[] {
	return Array.from(root.querySelectorAll('button, input, textarea, select, a[href]')).filter(
		(el) => !el.closest('[hidden], [inert]') && !(el as HTMLButtonElement).disabled,
	);
}

function remount(): void {
	render(null, root);
	mount();
}

function preview_calls(): number {
	return vi.mocked(fetch_preview).mock.calls.length + vi.mocked(fetch_source_preview).mock.calls.length;
}

async function queued_shared(): Promise<number> {
	const entries = await list({ indexedDB: globalThis.indexedDB });
	return entries.filter((e) => JSON.stringify(e.properties).includes('Shared')).length;
}

beforeEach(() => {
	localStorage.clear();
	sessionStorage.clear();
	globalThis.indexedDB = new IDBFactory();
	inbox_env = { indexedDB: globalThis.indexedDB };
	posted = [];
	vi.mocked(fetch_preview).mockClear();
	vi.mocked(fetch_source_preview).mockClear();
	write_cache({ mode: 'system', source: 'outpost', css: '', start: 'note', me: ME });
	root = document.createElement('div');
	document.body.appendChild(root);
	URL.createObjectURL = vi.fn(() => 'blob:test');
	URL.revokeObjectURL = vi.fn();
});

afterEach(() => {
	render(null, root);
	root.remove();
});

interface ModeCase {
	mode: DraftMode;
	share: ShareTargetData;
	photo?: boolean;
	/** Field that the accepted share fills, and the value it should hold. */
	filled: { id: string; value: string };
	/** A field the person can type into. */
	typed: string;
}

const CASES: ModeCase[] = [
	{
		mode: 'note',
		share: { tab: 'note', title: 'Shared title', content: SHARED_TEXT },
		filled: { id: 'outpost-note-content', value: SHARED_TEXT },
		typed: 'outpost-note-content',
	},
	{
		mode: 'reply',
		share: { tab: 'reply', replyVariant: 'bookmark', url: 'https://example.test/shared-page', content: SHARED_TEXT },
		filled: { id: 'outpost-reply-target', value: 'https://example.test/shared-page' },
		typed: 'outpost-reply-content',
	},
	{
		mode: 'listen',
		share: { tab: 'listen', doingVariant: 'listen', url: 'https://open.spotify.com/track/0000000000000000000000', sourceId: 'spotify' },
		filled: { id: 'outpost-listen-target', value: 'https://open.spotify.com/track/0000000000000000000000' },
		typed: 'outpost-listen-content',
	},
	{
		mode: 'life',
		share: { tab: 'life', lifeVariant: 'mood', content: SHARED_TEXT },
		filled: { id: 'outpost-life-content', value: SHARED_TEXT },
		typed: 'outpost-life-title',
	},
	{
		mode: 'recipe',
		share: { tab: 'recipe', title: 'Shared title', content: SHARED_TEXT, url: 'https://example.test/recipe' },
		filled: { id: 'outpost-recipe-content', value: SHARED_TEXT },
		typed: 'outpost-recipe-name',
	},
	{
		mode: 'photo',
		share: { tab: 'photo', sharedPhotos: true },
		photo: true,
		filled: { id: 'outpost-photo-content', value: SHARED_TEXT },
		typed: 'outpost-photo-name',
	},
];

async function arrive(c: ModeCase): Promise<void> {
	stash_share_target(c.share);
	if (c.photo) {
		await stash_shared_photos(
			{ files: [new File([new Uint8Array([1, 2, 3])], 'shared.jpg', { type: 'image/jpeg' })], title: 'Shared title', text: SHARED_TEXT, received: 1 },
			inbox_env,
		);
	}
	mount();
	await wait(30);
	// A photo share's text and file names come from the IndexedDB share
	// inbox, read after mount; until that read lands the review shows only
	// its heading and "Use shared content" does nothing. Waiting a fixed
	// delay raced it in CI.
	if (c.photo) await vi.waitFor(() => expect(region()?.textContent).toContain('shared.jpg'), { timeout: 5000 });
}

describe.each(CASES)('$mode share waits for "Use shared content"', (c) => {
	it('shows the share for review without filling the form, saving, previewing, posting or queueing', async () => {
		await arrive(c);

		expect(region()).not.toBeNull();
		expect(region()?.textContent).toContain(c.share.url ?? SHARED_TEXT);
		expect(button('Use shared content')).not.toBeNull();
		expect(field(c.filled.id).value).not.toBe(c.filled.value);

		root.querySelector<HTMLFormElement>(`#outpost-panel-${c.mode} form`)?.dispatchEvent(
			new Event('submit', { bubbles: true, cancelable: true }),
		);
		await wait(DRAFT_SAVE_DELAY_MS + 100);

		expect(JSON.stringify(read_draft(c.mode, ME) ?? {})).not.toContain('Shared');
		expect(preview_calls()).toBe(0);
		expect(posted.filter((b) => b.includes('Shared')).length).toBe(0);
		expect(await queued_shared()).toBe(0);
	});

	it('does not treat typing in the form as accepting the share', async () => {
		await arrive(c);
		type(c.typed, 'my own words');
		await wait(DRAFT_SAVE_DELAY_MS + 100);

		expect(region()).not.toBeNull();
		expect(field(c.filled.id).value).not.toBe(c.filled.value);
		expect(JSON.stringify(read_draft(c.mode, ME) ?? {})).not.toContain('Shared');
	});

	it('"Use shared content" fills the form and normal drafts resume', async () => {
		await arrive(c);
		click('Use shared content');
		await wait(40);

		expect(region()).toBeNull();
		expect(field(c.filled.id).value).toBe(c.filled.value);

		type(c.typed, 'and my words');
		await wait(DRAFT_SAVE_DELAY_MS + 100);
		expect(read_draft(c.mode, ME)).not.toBeNull();
	});

	it('"Discard shared content" removes the share and keeps the earlier draft as it was', async () => {
		write_draft(c.mode, ME, { content: 'My own draft' }, {}, localStorage);
		const before = JSON.stringify(read_draft(c.mode, ME));
		await arrive(c);
		click('Discard shared content');
		await wait(DRAFT_SAVE_DELAY_MS + 100);

		expect(region()).toBeNull();
		expect(JSON.stringify(read_draft(c.mode, ME))).toBe(before);
		expect(field(c.filled.id).value).not.toBe(c.filled.value);
		if (c.photo) {
			expect((await read_share_inbox(inbox_env)).pending).toBeNull();
		}
	});

	it('shows only the decision while it is open, then returns focus to the tab', async () => {
		await arrive(c);
		// "Use shared content" waits until the photo records are read (it says
		// "Still reading" before that), so click only once the file is listed.

		const outside = reachable().filter(
			(el) => !el.closest('[data-outpost-share-review]') && (el as HTMLInputElement).name !== 'outpost-header-mode',
		);
		expect(outside.map((el) => el.outerHTML.slice(0, 60))).toEqual([]);

		click('Use shared content');
		await vi.waitFor(() => expect(document.activeElement?.id).toBe(`outpost-tab-${c.mode}`));
		expect(sessionStorage.getItem('outpost.share_target')).toBeNull();
	});
});

describe('text and link share conflicts (T10-S3-05 v1.2)', () => {
	it('holds a second share as the new one instead of replacing the first', async () => {
		stash_share_target({ tab: 'note', content: 'First shared words' });
		mount();
		await wait(30);
		stash_share_target({ tab: 'reply', replyVariant: 'bookmark', url: 'https://example.test/second' });
		remount();
		await wait(30);

		const r = region();
		expect(r?.querySelector('h2')?.textContent).toBe('Two shares are waiting');
		expect(r?.textContent).toContain('First shared words');
		expect(r?.textContent).toContain('https://example.test/second');
	});

	it('keeps both waiting shares across a reload until the person decides', async () => {
		stash_share_target({ tab: 'note', content: 'First shared words' });
		mount();
		await wait(30);
		stash_share_target({ tab: 'note', content: 'Second shared words' });
		remount();
		await wait(30);
		remount();
		await wait(30);

		expect(region()?.textContent).toContain('First shared words');
		expect(region()?.textContent).toContain('Second shared words');
	});

	it('refuses a third share without replacing either and says so', async () => {
		stash_share_target({ tab: 'note', content: 'First shared words' });
		mount();
		await wait(30);
		stash_share_target({ tab: 'note', content: 'Second shared words' });
		remount();
		await wait(30);
		stash_share_target({ tab: 'note', content: 'Third shared words' });
		remount();
		await wait(30);

		expect(region()?.textContent).not.toContain('Third shared words');
		expect(region()?.querySelector('[role="status"]')?.textContent).toMatch(/wasn.t kept/i);
	});

	it('Keep earlier share, then Use shared content, fills the first share', async () => {
		stash_share_target({ tab: 'note', content: 'First shared words' });
		mount();
		await wait(30);
		stash_share_target({ tab: 'note', content: 'Second shared words' });
		remount();
		await wait(30);
		click('Keep earlier share');
		await wait(30);
		click('Use shared content');
		await wait(40);

		expect(field('outpost-note-content').value).toBe('First shared words');
	});

	it('Use new share, then Use shared content, fills the second share', async () => {
		stash_share_target({ tab: 'note', content: 'First shared words' });
		mount();
		await wait(30);
		stash_share_target({ tab: 'note', content: 'Second shared words' });
		remount();
		await wait(30);
		click('Use new share');
		await wait(30);
		click('Use shared content');
		await wait(40);

		expect(field('outpost-note-content').value).toBe('Second shared words');
	});

	it('Discard both clears both waiting shares', async () => {
		stash_share_target({ tab: 'note', content: 'First shared words' });
		mount();
		await wait(30);
		stash_share_target({ tab: 'note', content: 'Second shared words' });
		remount();
		await wait(30);
		click('Discard both');
		await wait(30);
		remount();
		await wait(30);

		expect(region()).toBeNull();
	});

	it('shows one decision when a photo share arrives after a text share', async () => {
		stash_share_target({ tab: 'note', content: 'First shared words' });
		mount();
		await wait(30);
		await stash_shared_photos({ files: [new File([new Uint8Array([1])], 'later.jpg', { type: 'image/jpeg' })], title: 'Later', text: '', received: 2 }, inbox_env, 'pending');
		stash_share_target({ tab: 'photo', sharedPhotos: true });
		remount();
		await vi.waitFor(() => expect(region()?.textContent).toContain('later.jpg'), { timeout: 5000 });

		expect(root.querySelectorAll('[data-outpost-share-review]').length).toBe(1);
		expect(region()?.textContent).toContain('First shared words');

		click('Use new share');
		await vi.waitFor(() => expect(region()?.textContent).not.toContain('First shared words'), { timeout: 5000 });
		expect(region()?.textContent).toContain('later.jpg');
		expect((await read_share_inbox(inbox_env)).pending?.title).toBe('Later');
	});
});

describe('a decision made before the share inbox is read (T10-S3-05 v1.2)', () => {
	/** Fake-indexeddb behind an open that answers only after `ms`. */
	function slow_env(ms: number): ShareInboxEnvironment {
		const real = globalThis.indexedDB;
		return {
			indexedDB: {
				open(name: string, version?: number): IDBOpenDBRequest {
					const proxy = { result: null as unknown, error: null, onsuccess: null as null | (() => void), onerror: null, onupgradeneeded: null as null | (() => void) };
					setTimeout(() => {
						const req = real.open(name, version);
						req.onupgradeneeded = (): void => {
							proxy.result = req.result;
							proxy.onupgradeneeded?.();
						};
						req.onsuccess = (): void => {
							proxy.result = req.result;
							proxy.onsuccess?.();
						};
					}, ms);
					return proxy as unknown as IDBOpenDBRequest;
				},
			} as unknown as IDBFactory,
		};
	}

	it('stays made: the first inbox read does not bring a discarded share back', async () => {
		stash_share_target({ tab: 'note', content: 'First shared words' });
		inbox_env = slow_env(60);
		mount();
		await wait(5);
		click('Discard shared content');
		await wait(150);

		expect(region()).toBeNull();
		expect(sessionStorage.getItem('outpost.share_review')).toBeNull();
	});
});

describe('photo decisions without IndexedDB fail closed (T10-S3-05 v1.3)', () => {
	const PHOTO: ShareTargetData = { tab: 'photo', sharedPhotos: true };
	const TEXT: ShareTargetData = { tab: 'note', content: 'Shared words' };

	/** Put shares straight into the two session slots, then mount with no IndexedDB. */
	async function waiting(earlier: ShareTargetData, candidate?: ShareTargetData): Promise<void> {
		sessionStorage.setItem('outpost.share_review', JSON.stringify(earlier));
		if (candidate) sessionStorage.setItem('outpost.share_review_candidate', JSON.stringify(candidate));
		inbox_env = { indexedDB: undefined };
		mount();
		await vi.waitFor(() => expect(region()).not.toBeNull());
		// The mount reads the share inbox once; with no IndexedDB and a photo
		// held, that read ends by announcing UNREADABLE. Decide only after it,
		// as a person would, so its late result can't race the choice.
		if ([earlier, candidate].some((share) => share?.sharedPhotos)) {
			await vi.waitFor(() => expect(status_line()).toBe(UNREADABLE));
		}
	}

	function status_line(): string {
		return region()?.querySelector('[role="status"]')?.textContent ?? '';
	}

	function slots(): Array<string | null> {
		return [sessionStorage.getItem('outpost.share_review'), sessionStorage.getItem('outpost.share_review_candidate')];
	}

	/** What the region shows, without its live status line. */
	function summary(): string {
		const copy = region()?.cloneNode(true) as HTMLElement | undefined;
		copy?.querySelector('[role="status"]')?.remove();
		return copy?.textContent ?? '';
	}

	/** The exact message each outcome announces (written out, not imported). */
	const UNREADABLE = "Couldn't read the shared photos on this device, so this choice wasn't applied. Reload and try again.";
	const NOT_APPLIED =
		"Your choice wasn't applied because this device couldn't update its saved shares. Nothing changed; try again.";

	// [label, action, earlier, candidate, expected]. Every photo decision needs
	// a readable inbox, discard included (P4I-02), so each case here is
	// UNREADABLE; NOT_APPLIED is a readable inbox whose write fails (below).
	const CASES: Array<[string, string, ShareTargetData, ShareTargetData | undefined, string]> = [
		['one photo share', 'Use shared content', PHOTO, undefined, UNREADABLE],
		['one photo share', 'Discard shared content', PHOTO, undefined, UNREADABLE],
		['two photo shares', 'Keep earlier share', PHOTO, PHOTO, UNREADABLE],
		['two photo shares', 'Use new share', PHOTO, PHOTO, UNREADABLE],
		['two photo shares', 'Discard both', PHOTO, PHOTO, UNREADABLE],
		['text, then photo', 'Keep earlier share', TEXT, PHOTO, UNREADABLE],
		['text, then photo', 'Use new share', TEXT, PHOTO, UNREADABLE],
		['text, then photo', 'Discard both', TEXT, PHOTO, UNREADABLE],
		['photo, then text', 'Keep earlier share', PHOTO, TEXT, UNREADABLE],
		['photo, then text', 'Use new share', PHOTO, TEXT, UNREADABLE],
		['photo, then text', 'Discard both', PHOTO, TEXT, UNREADABLE],
	];

	it.each(CASES)('%s: "%s" keeps the review, both slots, and the summary', async (_label, action, earlier, candidate, expected) => {
		await waiting(earlier, candidate);
		const before_slots = slots();
		const before_summary = summary();
		expect(region()).not.toBeNull();

		click(action);
		await wait(40);
		await vi.waitFor(() => expect(status_line()).toBe(expected));

		expect(region()).not.toBeNull();
		expect(slots()).toEqual(before_slots);
		expect(summary()).toBe(before_summary);
		const status = region()?.querySelector('[role="status"]')?.textContent ?? '';
		expect(status).toBe(expected);
		expect(status).not.toMatch(/discarded|kept the|using the|added to/i);
		expect(root.querySelector('.outpost-share-status')?.textContent ?? '').not.toMatch(/discarded|added to/i);
	});

	it('announces the unreadable-photo outcome when a choice would keep a photo it cannot read', async () => {
		await waiting(PHOTO);
		click('Use shared content');
		await wait(40);
		await vi.waitFor(() => expect(status_line()).toBe(UNREADABLE));
	});

	it('announces the unreadable outcome for a discard too (P4I-02)', async () => {
		await waiting(PHOTO);
		click('Discard shared content');
		await vi.waitFor(() => expect(status_line()).toBe(UNREADABLE));
	});

	it('announces the failed-update outcome when a readable inbox can’t be changed', async () => {
		const real = new IDBFactory();
		await stash_shared_photos(
			{ files: [new File([new Uint8Array([1, 2, 3])], 'p.jpg', { type: 'image/jpeg' })], title: 'Photo', text: '', received: 1, id: 'p' },
			{ indexedDB: real },
		);
		inbox_env = {
			indexedDB: {
				open: (...args: Parameters<IDBFactory['open']>): IDBOpenDBRequest => {
					const req = real.open(...args);
					req.addEventListener('success', () => {
						const db = req.result;
						const transaction = db.transaction.bind(db);
						db.transaction = ((stores: string | string[], mode?: IDBTransactionMode) => {
							if (mode === 'readwrite') throw new DOMException('write refused');
							return transaction(stores, mode);
						}) as IDBDatabase['transaction'];
					});
					return req;
				},
			} as unknown as IDBFactory,
		};
		stash_share_target({ tab: 'photo', sharedPhotos: true });
		mount();
		await vi.waitFor(() => expect(region()?.textContent).toContain('p.jpg'), { timeout: 5000 });

		click('Discard shared content');
		await vi.waitFor(() => expect(status_line()).toBe(NOT_APPLIED));
		expect(region()).not.toBeNull();
		expect((await read_share_inbox({ indexedDB: real })).pending?.title).toBe('Photo');
	});

	it('text-only decisions still work without IndexedDB', async () => {
		await waiting(TEXT, { tab: 'note', content: 'Second words' });
		click('Use new share');
		await wait(30);
		click('Use shared content');
		await wait(40);

		expect(region()).toBeNull();
		expect(field('outpost-note-content').value).toBe('Second words');
		expect(slots()).toEqual([null, null]);
	});
});

describe('focus after a conflict choice (T10-S3-05 v1.3)', () => {
	async function two_photos(): Promise<void> {
		const photo = (name: string): File => new File([new Uint8Array([1])], name, { type: 'image/jpeg' });
		await stash_shared_photos({ files: [photo('earlier.jpg')], title: 'Earlier', text: '', received: 1 }, inbox_env, 'pending');
		await stash_shared_photos({ files: [photo('newer.jpg')], title: 'Newer', text: '', received: 2 }, inbox_env, 'candidate');
		stash_share_target({ tab: 'photo', sharedPhotos: true });
		mount();
		await vi.waitFor(() => expect(button('Keep earlier share')).not.toBeNull());
	}

	it.each(['Keep earlier share', 'Use new share'])('"%s" moves focus to Use shared content once the single review exists', async (action) => {
		await two_photos();
		button(action)?.focus();
		click(action);
		await vi.waitFor(() => expect((document.activeElement?.textContent ?? '').trim()).toBe('Use shared content'));

		expect(region()?.querySelector('h2')?.textContent).toBe('Shared content');
		expect(document.activeElement?.closest('[data-outpost-share-review]')).not.toBeNull();
	});

	it('moves focus the same way for a text conflict', async () => {
		stash_share_target({ tab: 'note', content: 'First shared words' });
		mount();
		await wait(30);
		stash_share_target({ tab: 'note', content: 'Second shared words' });
		remount();
		await vi.waitFor(() => expect(button('Keep earlier share')).not.toBeNull());
		button('Keep earlier share')?.focus();
		click('Keep earlier share');
		await vi.waitFor(() => expect((document.activeElement?.textContent ?? '').trim()).toBe('Use shared content'));
	});

	it('leaves focus on the activated button when the choice fails', async () => {
		sessionStorage.setItem('outpost.share_review', JSON.stringify({ tab: 'photo', sharedPhotos: true }));
		sessionStorage.setItem('outpost.share_review_candidate', JSON.stringify({ tab: 'note', content: 'Shared words' }));
		inbox_env = { indexedDB: undefined };
		mount();
		await wait(30);
		const keep = button('Use new share');
		keep?.focus();
		click('Use new share');
		await wait(60);

		expect(region()?.querySelector('h2')?.textContent).toBe('Two shares are waiting');
		expect(document.activeElement).toBe(keep);
	});
});

describe('share inbox storage failures (T10-S3-05 v1.2)', () => {
	/** Wrap fake-indexeddb so read-write work fails the given way. */
	function failing_env(mode: 'open' | 'write' | 'abort'): ShareInboxEnvironment {
		const real = globalThis.indexedDB;
		return {
			indexedDB: {
				open(name: string, version?: number): IDBOpenDBRequest {
					if (mode === 'open') {
						const req = { error: new DOMException('blocked'), onerror: null as null | (() => void) } as unknown as IDBOpenDBRequest;
						setTimeout(() => (req.onerror as unknown as (() => void) | null)?.(), 0);
						return req;
					}
					const req = real.open(name, version);
					const original = req.addEventListener.bind(req);
					void original;
					const wrap = (): void => {
						const db = req.result;
						const tx = db.transaction.bind(db);
						db.transaction = ((stores: string | string[], m?: IDBTransactionMode) => {
							if (m === 'readwrite' && mode === 'write') throw new DOMException('write failed', 'UnknownError');
							const t = tx(stores, m);
							if (m === 'readwrite' && mode === 'abort') {
								// Abort while the transaction is still active, after work is queued on it.
								const store_of = t.objectStore.bind(t);
								t.objectStore = ((store_name: string) => {
									const store = store_of(store_name);
									queueMicrotask(() => t.abort());
									return store;
								}) as IDBTransaction['objectStore'];
							}
							return t;
						}) as IDBDatabase['transaction'];
					};
					const handler = { set: undefined as undefined | ((e: Event) => void) };
					Object.defineProperty(req, 'onsuccess', {
						set(fn: (e: Event) => void) {
							handler.set = fn;
							req.addEventListener('success', (e) => {
								wrap();
								handler.set?.(e);
							});
						},
						get() {
							return handler.set;
						},
					});
					return req;
				},
			} as unknown as IDBFactory,
		};
	}

	async function photo_share_waiting(): Promise<void> {
		await stash_shared_photos({ files: [new File([new Uint8Array([1])], 'a.jpg', { type: 'image/jpeg' })], title: 'A', text: '', received: 1 }, inbox_env, 'pending');
		stash_share_target({ tab: 'photo', sharedPhotos: true });
	}

	it.each(['write', 'abort'] as const)('a %s failure on Discard keeps the review and says the choice wasn\'t applied', async (mode) => {
		await photo_share_waiting();
		inbox_env = failing_env(mode);
		mount();
		// Wait for the shared photo read to settle, not a fixed delay: on a
		// slow runner a click during the read gets "Still reading".
		await vi.waitFor(() => expect(region()?.textContent).toContain('a.jpg'), { timeout: 5000 });
		click('Discard shared content');
		await vi.waitFor(
			() =>
				expect(region()?.querySelector('[role="status"]')?.textContent).toBe(
					"Your choice wasn't applied because this device couldn't update its saved shares. Nothing changed; try again.",
				),
			{ timeout: 5000 },
		);

		expect(region()).not.toBeNull();
		expect(region()?.textContent).not.toMatch(/discarded/i);
		expect(sessionStorage.getItem('outpost.share_review')).not.toBeNull();
		expect((await read_share_inbox({ indexedDB: globalThis.indexedDB })).pending?.title).toBe('A');
	});

	it('an inbox that cannot be opened is reported, not treated as empty', async () => {
		await photo_share_waiting();
		inbox_env = failing_env('open');
		mount();
		await vi.waitFor(
			() => expect(region()?.querySelector('[role="status"]')?.textContent).toBe(
				"Couldn't read the shared photos on this device, so this choice wasn't applied. Reload and try again.",
			),
			{ timeout: 5000 },
		);
		expect(region()).not.toBeNull();
		expect(button('Use shared content')).not.toBeNull();
	});

	it('read_share_inbox reports failure instead of an empty inbox', async () => {
		const state = await read_share_inbox(failing_env('open'));
		expect(state.status).toBe('unavailable');
		expect((await read_share_inbox(inbox_env)).status).toBe('ok');
	});
});

describe('photo share conflicts', () => {
	async function two_waiting(): Promise<void> {
		const photo = (name: string): File => new File([new Uint8Array([1])], name, { type: 'image/jpeg' });
		await stash_shared_photos({ files: [photo('earlier.jpg')], title: 'Earlier', text: '', received: 1 }, inbox_env, 'pending');
		await stash_shared_photos({ files: [photo('newer.jpg')], title: 'Newer', text: '', received: 2 }, inbox_env, 'candidate');
		stash_share_target({ tab: 'photo', sharedPhotos: true });
		mount();
		// The conflict choices render after the IndexedDB inbox read; a fixed delay raced it in CI.
		await vi.waitFor(() => expect(region()?.textContent).toContain('newer.jpg'), { timeout: 5000 });
	}

	it('names both shares and offers the three choices', async () => {
		await two_waiting();

		expect(region()?.textContent).toContain('earlier.jpg');
		expect(region()?.textContent).toContain('newer.jpg');
		expect(button('Keep earlier share')).not.toBeNull();
		expect(button('Use new share')).not.toBeNull();
		expect(button('Discard both')).not.toBeNull();
		expect(button('Use shared content')).toBeNull();
	});

	it('"Keep earlier share" drops the new one and returns to the review', async () => {
		await two_waiting();
		click('Keep earlier share');
		await wait(30);

		const inbox = await read_share_inbox(inbox_env);
		expect(inbox.pending?.title).toBe('Earlier');
		expect(inbox.candidate).toBeNull();
		expect(button('Use shared content')).not.toBeNull();
	});

	it('"Use new share" replaces the earlier one with the new one', async () => {
		await two_waiting();
		click('Use new share');
		await wait(30);

		const inbox = await read_share_inbox(inbox_env);
		expect(inbox.pending?.title).toBe('Newer');
		expect(inbox.candidate).toBeNull();
	});

	it('"Discard both" empties the inbox', async () => {
		await two_waiting();
		click('Discard both');
		await wait(30);

		const inbox = await read_share_inbox(inbox_env);
		expect(inbox.pending).toBeNull();
		expect(inbox.candidate).toBeNull();
		expect(region()).toBeNull();
	});

	it('PROOF old fixed wait', async () => {
		stash_share_target({ tab: 'photo', sharedPhotos: true, shareRefused: true });
		await stash_shared_photos({ files: [new File([new Uint8Array([1])], 'a.jpg', { type: 'image/jpeg' })], title: 'A', text: '', received: 1 }, inbox_env, 'pending');
		mount();
		await wait(30);

		expect(root.querySelector('[data-outpost-share-review] [role="status"]')?.textContent).toMatch(/wasn.t kept/i);
	});

	it('says so when a share arrived while two were already waiting', async () => {
		stash_share_target({ tab: 'photo', sharedPhotos: true, shareRefused: true });
		await stash_shared_photos({ files: [new File([new Uint8Array([1])], 'a.jpg', { type: 'image/jpeg' })], title: 'A', text: '', received: 1 }, inbox_env, 'pending');
		mount();

		// The region only exists once the share inbox read lands, which can take
		// longer than a fixed delay on a busy machine.
		await vi.waitFor(
			() => expect(root.querySelector('[data-outpost-share-review] [role="status"]')?.textContent).toMatch(/wasn.t kept/i),
			{ timeout: 4000 },
		);
	});

	it('keeps a waiting photo share when Photo opens without a decision', async () => {
		await stash_shared_photos({ files: [new File([new Uint8Array([1])], 'a.jpg', { type: 'image/jpeg' })], title: 'A', text: '', received: 1 }, inbox_env, 'pending');
		mount();
		await wait(30);
		click('Photo');
		await wait(30);

		expect((await read_share_inbox(inbox_env)).pending?.title).toBe('A');
		expect(region()).not.toBeNull();
	});
});

describe('accessibility of the decision region', () => {
	it('has a heading, a persistent status region, and native buttons with one primary action', async () => {
		stash_share_target({ tab: 'note', content: SHARED_TEXT });
		mount();
		await wait(30);

		const r = region();
		const heading = r?.querySelector('h2');
		expect(heading?.textContent).toBe('Shared content');
		expect(r?.getAttribute('aria-labelledby')).toBe(heading?.id);
		expect(r?.querySelector('[role="status"][aria-live="polite"]')).not.toBeNull();
		const buttons = Array.from(r?.querySelectorAll('button') ?? []);
		expect(buttons.every((b) => b.type === 'button')).toBe(true);
		expect(buttons.filter((b) => !b.classList.contains('outpost-button--secondary')).map((b) => b.textContent)).toEqual([
			'Use shared content',
		]);
	});
});

/**
 * P4F (final-delta review of P4B-07): another tab signed out or in while
 * this tab's review was open, so the share epoch moved. The review's cached
 * shares must not be written back under the new epoch, and "Use" must not
 * report success for a share that was dropped.
 */
describe('a review open when the account changes in another tab', () => {
	const other_tab_changes_account = (): void => localStorage.setItem('outpost.share_epoch', 'other-tab-' + String(Math.random()));
	const share_keys = (): string[] => Object.keys(sessionStorage).filter((k) => k.startsWith('outpost.share_') && k !== 'outpost.share_epoch');

	it('"Use shared content" fills nothing and says the share expired', async () => {
		stash_share_target({ tab: 'note', content: 'Account A words' });
		mount();
		await wait(30);
		other_tab_changes_account();

		click('Use shared content');
		await wait(40);

		expect(field('outpost-note-content').value).not.toBe('Account A words');
		expect(root.textContent).not.toContain('Shared content added');
		expect(root.textContent).toMatch(/expired/i);
		expect(region()).toBeNull();
	});

	it('"Keep earlier share" writes nothing back and closes the review', async () => {
		stash_share_target({ tab: 'note', content: 'Account A first' });
		mount();
		await wait(30);
		stash_share_target({ tab: 'note', content: 'Account A second' });
		remount();
		await wait(30);
		other_tab_changes_account();

		click('Keep earlier share');
		await wait(30);

		expect(region()).toBeNull();
		expect(share_keys()).toEqual([]);
		remount();
		await wait(30);
		expect(region()).toBeNull();
	});

	const b_photo = (): Promise<void> =>
		stash_shared_photos(
			{ files: [new File([new Uint8Array([4, 5, 6])], 'b.jpg', { type: 'image/jpeg' })], title: 'Account B photo', text: '', received: 2 },
			inbox_env,
		);

	it('"Discard shared content" leaves a photo the next account shared alone (P4G-02)', async () => {
		stash_share_target({ tab: 'note', content: 'Account A words' });
		mount();
		await vi.waitFor(() => expect(region()?.textContent).toContain('Account A words'), { timeout: 5000 });
		other_tab_changes_account();
		await b_photo();

		click('Discard shared content');
		await vi.waitFor(() => expect(root.textContent).toMatch(/expired/i), { timeout: 5000 });

		expect((await read_share_inbox(inbox_env)).pending?.title).toBe('Account B photo');
	});

	it('"Discard both" leaves a photo the next account shared alone (P4G-02)', async () => {
		stash_share_target({ tab: 'note', content: 'Account A first' });
		mount();
		await vi.waitFor(() => expect(region()?.textContent).toContain('Account A first'), { timeout: 5000 });
		stash_share_target({ tab: 'note', content: 'Account A second' });
		remount();
		await vi.waitFor(() => expect(region()?.textContent).toContain('Account A second'), { timeout: 5000 });
		other_tab_changes_account();
		await b_photo();

		click('Discard both');
		await vi.waitFor(() => expect(root.textContent).toMatch(/expired/i), { timeout: 5000 });

		expect((await read_share_inbox(inbox_env)).pending?.title).toBe('Account B photo');
	});

	it('a photo that replaced the reviewed one is never deleted by this review (P4H-01)', async () => {
		stash_share_target({ tab: 'photo', sharedPhotos: true });
		await stash_shared_photos(
			{ files: [new File([new Uint8Array([1, 2, 3])], 'a.jpg', { type: 'image/jpeg' })], title: 'Account A photo', text: '', received: 1, id: 'a' },
			inbox_env,
		);
		mount();
		await vi.waitFor(() => expect(region()?.textContent).toContain('a.jpg'), { timeout: 5000 });
		// The slot changed after the review read it: another account's photo.
		await stash_shared_photos(
			{ files: [new File([new Uint8Array([4, 5, 6])], 'b.jpg', { type: 'image/jpeg' })], title: 'Account B photo', text: '', received: 1, id: 'b' },
			inbox_env,
			SHARE_INBOX_KEY,
		);

		click('Discard shared content');
		await wait(60);

		expect((await read_share_inbox(inbox_env)).pending?.title).toBe('Account B photo');
		expect(region()).toBeNull();
		expect(root.textContent).toMatch(/expired/i);
	});

	it('a discard after an unreadable inbox read changes nothing (P4I-02)', async () => {
		const real = new IDBFactory();
		let failures = 1;
		inbox_env = {
			indexedDB: {
				open: (...args: Parameters<IDBFactory['open']>): IDBOpenDBRequest => {
					if (failures-- > 0) {
						const req = { error: new DOMException('blocked'), onerror: null as null | (() => void) };
						setTimeout(() => req.onerror?.(), 0);
						return req as unknown as IDBOpenDBRequest;
					}
					return real.open(...args);
				},
			} as unknown as IDBFactory,
		};
		stash_share_target({ tab: 'photo', sharedPhotos: true });
		mount();
		await wait(60);
		await stash_shared_photos(
			{ files: [new File([new Uint8Array([4, 5, 6])], 'b.jpg', { type: 'image/jpeg' })], title: 'Account B photo', text: '', received: 2, id: 'b' },
			{ indexedDB: real },
		);

		click('Discard shared content');
		await wait(60);

		expect((await read_share_inbox({ indexedDB: real })).pending?.title).toBe('Account B photo');
	});

	it('the inbox check after mount writes nothing back once the epoch moved', async () => {
		stash_share_target({ tab: 'note', content: 'Account A words' });
		mount();
		other_tab_changes_account();
		await vi.waitFor(() => expect(share_keys()).toEqual([]), { timeout: 5000 });
		remount();
		await wait(30);
		expect(region()).toBeNull();
	});
});
