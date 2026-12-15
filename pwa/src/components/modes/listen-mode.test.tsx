import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import 'fake-indexeddb/auto';
import { render } from 'preact';
import { ListenMode, DOING_VARIANT_LABELS } from './listen-mode';
import type { StoredToken } from '../../lib/token-store';
import type { MicropubEnvironment } from '../../lib/micropub';
import type { MediaLookupEnvironment } from '../../lib/media-lookup';
import { fetch_source_preview, type PreviewEnvironment } from '../../lib/preview';
import { stash_share_target } from '../../lib/share-target';
import type { ComposerConfig } from '../../lib/composer-config';
import { write_draft } from '../../lib/drafts';
import type { PlaySessionEnvironment } from '../../lib/play-session';
import { IDBFactory } from 'fake-indexeddb';
import { fake_site, type FakeSite } from '../../lib/collection-fake-site';
import type { CollectionStorage } from '../../lib/collection';

// T10-S3-03: count every source-preview call, whichever environment it uses.
vi.mock('../../lib/preview', async (importOriginal) => {
	const mod = await importOriginal<typeof import('../../lib/preview')>();
	return { ...mod, fetch_source_preview: vi.fn(mod.fetch_source_preview) };
});

// OUT-PLAY review: the location picker answers from a fixed place, so no
// request leaves for the geocoder.
vi.mock('../../lib/geocode', async (importOriginal) => {
	const mod = await importOriginal<typeof import('../../lib/geocode')>();
	return {
		...mod,
		geocode: vi.fn(async () => ({
			results: [{ lat: 47.60621, lon: -122.33207, displayName: 'Fixture Game Cafe', type: 'cafe' }],
			cached: false,
			attribution: 'Fixture data',
		})),
	};
});

const mock_token: StoredToken = {
	accessToken: 'test-token',
	tokenType: 'Bearer',
	scope: 'create',
	me: 'https://example.test/',
	storedAt: 0,
};

let root: HTMLDivElement;
let posted_bodies: string[];

beforeEach(() => {
	root = document.createElement('div');
	document.body.appendChild(root);
	posted_bodies = [];
});

afterEach(() => {
	render(null, root);
	root.remove();
});

/**
 * Discovery GET returns a Link header; create POSTs are captured into
 * posted_bodies and succeed with 201 + Location.
 */
function make_env(): MicropubEnvironment {
	return {
		fetch: async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
			if (init?.method === 'POST') {
				posted_bodies.push(String(init.body ?? ''));
				return new Response('', {
					status: 201,
					headers: { Location: 'https://example.test/2026/07/02/created' },
				});
			}
			return new Response('<html></html>', {
				status: 200,
				headers: { Link: '<https://example.test/mp>; rel="micropub"' },
			});
		},
	};
}

function mount(env: MicropubEnvironment): void {
	render(<ListenMode token={mock_token} micropubEnv={env} />, root);
}

async function flush(times = 1): Promise<void> {
	for (let i = 0; i < times; i++) {
		await new Promise((resolve) => setTimeout(resolve, 0));
	}
}

function variant_radios(): HTMLInputElement[] {
	return Array.from(
		root.querySelectorAll('input[name="outpost-listen-variant"]'),
	) as HTMLInputElement[];
}

function input_for(id: string): HTMLInputElement {
	return root.querySelector('#' + id) as HTMLInputElement;
}

function set_value(el: HTMLInputElement, value: string): void {
	el.value = value;
	el.dispatchEvent(new Event('input', { bubbles: true }));
}

function submit(): void {
	root
		.querySelector('form')
		?.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
}

// VARIANT_ORDER: listen(0) watch(1) read(2) play(3) game(4) jam(5)
//                checkin(6) eat(7) drink(8) exercise(9)

describe('ListenMode variant-scoped field state', () => {
	it('a stale rating from Listen does not block or leak into a Drink post', async () => {
		// Regression for the 2026-07-02 Tier 2 pass (T2.26 → T2.27): a
		// rating of 9 entered on Listen kept validating after switching to
		// Drink — which has no rating field — surfacing a phantom
		// "Rating must be a number between 1 and 5." error on submit.
		const env = make_env();
		mount(env);

		// Listen: valid URL + out-of-range rating → validation error.
		set_value(input_for('outpost-listen-target'), 'https://example.test/track');
		set_value(input_for('outpost-listen-rating'), '9');
		await flush(); // let Preact commit the input state before submitting
		submit();
		await flush(2);
		expect(root.textContent).toContain('Rating must be a number between 1 and 5.');
		expect(posted_bodies.length).toBe(0);

		// Switch to Drink and post with only the drink name filled.
		variant_radios()[8]?.click();
		await flush();
		set_value(input_for('outpost-listen-person'), 'Coffee');
		await flush();
		submit();
		await flush(4);

		expect(root.textContent).not.toContain('Rating must be a number');
		expect(posted_bodies.length).toBe(1);
		expect(posted_bodies[0]).toContain('drink-of=Coffee');
		expect(posted_bodies[0]).not.toContain('rating=');
	});

	it('a stale video URL from Drink does not submit on Listen', async () => {
		// The video input only renders for hasGeocode variants; its state
		// must not ride along when posting from a variant without it.
		const env = make_env();
		mount(env);

		variant_radios()[8]?.click(); // drink — has the video field
		await flush();
		set_value(input_for('outpost-listen-video-url'), 'https://example.test/clip.mp4');
		await flush();

		variant_radios()[0]?.click(); // back to listen — no video field
		await flush();
		set_value(input_for('outpost-listen-target'), 'https://example.test/track');
		await flush();
		submit();
		await flush(4);

		expect(posted_bodies.length).toBe(1);
		expect(posted_bodies[0]).toContain('listen-of=');
		expect(posted_bodies[0]).not.toContain('video=');
	});
});

describe('ListenMode media lookup wiring', () => {
	function lookup_env(rows: unknown[]): MediaLookupEnvironment {
		return {
			fetch: async () =>
				new Response(JSON.stringify({ results: rows, kind: 'listen', notConfigured: false }), {
					status: 200,
					headers: { 'Content-Type': 'application/json' },
				}),
		};
	}

	it('renders the metadata lookup for the default Listen variant', () => {
		mount(make_env());
		expect(root.querySelector('.outpost-media-lookup__search')).toBeTruthy();
	});

	it('does not render the metadata lookup for Eat (no catalog to search)', async () => {
		mount(make_env());
		variant_radios()[7]?.click(); // eat
		await flush();
		expect(root.querySelector('.outpost-media-lookup__search')).toBeNull();
	});

	it('shows the Movie/TV toggle only for Watch', async () => {
		mount(make_env());
		variant_radios()[1]?.click(); // watch
		await flush();
		expect(root.querySelector('input[value="tv"]')).toBeTruthy();
		variant_radios()[0]?.click(); // back to listen (no toggle)
		await flush();
		expect(root.querySelector('input[value="tv"]')).toBeNull();
	});

	it('fills Title and Artist from a Listen lookup result', async () => {
		const env = lookup_env([
			{
				title: 'Discovery',
				cover: 'https://img.example/discovery.jpg',
				creator: 'Daft Punk',
				year: '2001',
				external_id: 'mbid-1',
				url: '',
			},
		]);
		render(<ListenMode token={mock_token} micropubEnv={make_env()} mediaLookupEnv={env} />, root);

		set_value(input_for('outpost-listen-listen-media-lookup-query'), 'Discovery');
		await flush();
		(root.querySelector('.outpost-media-lookup__search') as HTMLButtonElement).click();
		await flush(3);
		(root.querySelector('.outpost-media-lookup__result') as HTMLButtonElement).click();
		await flush(2);

		expect(input_for('outpost-listen-watch-title').value).toBe('Discovery');
		expect(input_for('outpost-listen-person').value).toBe('Daft Punk');
	});

	it('drops the lookup cover photo when the target is a Spotify (embeddable) URL', async () => {
		const env = lookup_env([
			{
				title: 'American Obituary',
				cover: 'https://img.example/cover.jpg',
				creator: 'U2',
				year: '',
				external_id: 'mbid-1',
				url: '',
			},
		]);
		render(<ListenMode token={mock_token} micropubEnv={make_env()} mediaLookupEnv={env} />, root);

		set_value(input_for('outpost-listen-listen-media-lookup-query'), 'American Obituary');
		await flush();
		(root.querySelector('.outpost-media-lookup__search') as HTMLButtonElement).click();
		await flush(3);
		(root.querySelector('.outpost-media-lookup__result') as HTMLButtonElement).click();
		await flush(2);

		// The Spotify player supplies album art, so the separately looked-up
		// cover must NOT also ride along as a photo (that duplicated the art in
		// a gallery below the card).
		set_value(input_for('outpost-listen-target'), 'https://open.spotify.com/track/3OeSl8lZH1');
		await flush();
		submit();
		await flush(2);

		expect(posted_bodies.length).toBe(1);
		expect(posted_bodies[0]).toContain('listen-of=');
		expect(posted_bodies[0]).not.toContain('photo=');
	});

	it('keeps the lookup cover photo for a non-embeddable target URL', async () => {
		const env = lookup_env([
			{
				title: 'Some Album',
				cover: 'https://img.example/cover.jpg',
				creator: 'Some Artist',
				year: '',
				external_id: 'mbid-2',
				url: '',
			},
		]);
		render(<ListenMode token={mock_token} micropubEnv={make_env()} mediaLookupEnv={env} />, root);

		set_value(input_for('outpost-listen-listen-media-lookup-query'), 'Some Album');
		await flush();
		(root.querySelector('.outpost-media-lookup__search') as HTMLButtonElement).click();
		await flush(3);
		(root.querySelector('.outpost-media-lookup__result') as HTMLButtonElement).click();
		await flush(2);

		set_value(input_for('outpost-listen-target'), 'https://example.com/album');
		await flush();
		submit();
		await flush(2);

		expect(posted_bodies.length).toBe(1);
		expect(posted_bodies[0]).toContain('photo=');
	});
});

describe('ListenMode share intake waits for the person (T10-S3-03)', () => {
	let preview_calls: string[];

	function preview_env(): PreviewEnvironment {
		return {
			fetch: async (input: RequestInfo | URL): Promise<Response> => {
				preview_calls.push(String(input));
				return new Response(
					JSON.stringify({ extracted: { 'p-name': 'Shared Track Title', 'p-author': 'Shared Artist' } }),
					{ status: 200, headers: { 'Content-Type': 'application/json' } },
				);
			},
		};
	}

	function mount_with_preview(): void {
		render(
			<ListenMode token={mock_token} micropubEnv={make_env()} previewEnv={preview_env()} />,
			root,
		);
	}

	function fill_button(): HTMLButtonElement | null {
		const found = Array.from(root.querySelectorAll('button')).find((b) =>
			/fill in details/i.test(b.textContent ?? ''),
		);
		return (found ?? null) as HTMLButtonElement | null;
	}

	beforeEach(() => {
		preview_calls = [];
		sessionStorage.clear();
		vi.mocked(fetch_source_preview).mockClear();
	});

	it('prefills the URL from a share but sends no preview request on arrival', async () => {
		stash_share_target({
			tab: 'listen',
			doingVariant: 'listen',
			url: 'https://open.spotify.com/track/0000000000000000000000',
			sourceId: 'spotify',
		});
		mount_with_preview();
		await flush(3);

		expect(input_for('outpost-listen-target').value).toBe(
			'https://open.spotify.com/track/0000000000000000000000',
		);
		expect(vi.mocked(fetch_source_preview)).not.toHaveBeenCalled();
		expect(preview_calls.length).toBe(0);
		expect(fill_button()).not.toBeNull();
	});

	it('sends exactly one preview request after the person asks for details', async () => {
		stash_share_target({
			tab: 'listen',
			doingVariant: 'listen',
			url: 'https://open.spotify.com/track/0000000000000000000000',
			sourceId: 'spotify',
		});
		mount_with_preview();
		await flush(2);

		fill_button()?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
		await flush(4);

		expect(vi.mocked(fetch_source_preview)).toHaveBeenCalledTimes(1);
		expect(preview_calls.length).toBe(1);
		expect(preview_calls[0]).toContain('/outpost/v1/preview');
		expect(input_for('outpost-listen-watch-title').value).toBe('Shared Track Title');
	});

	it('offers no source fetch when the share carried no source', async () => {
		stash_share_target({
			tab: 'listen',
			doingVariant: 'listen',
			url: 'https://example.test/track',
		});
		mount_with_preview();
		await flush(3);

		expect(vi.mocked(fetch_source_preview)).not.toHaveBeenCalled();
		expect(fill_button()).toBeNull();
	});
});

describe('ListenMode Comic variant (#243)', () => {
	const COVER = 'https://img.example/comic-cover.jpg';

	function config(post_kinds?: { comics: boolean }): ComposerConfig {
		return {
			companions: {
				'post-kinds': 'active',
				'post-formats': 'absent',
				xfn: 'absent',
				'syndication-links': 'absent',
				yoast: 'absent',
				activitypub: 'absent',
				'accessibility-checker': 'absent',
				'rss-chat-routing': 'absent',
			},
			postFormats: null,
			xfnRels: [],
			existingCategories: [],
			existingTags: [],
			bridgyHostMap: {},
			siteSettings: { bridgyAutoSuggest: false, defaultPostVariant: 'article' },
			...(post_kinds ? { postKinds: post_kinds } : {}),
		};
	}

	function preview_env(extracted: Record<string, string>): PreviewEnvironment {
		return {
			fetch: async (): Promise<Response> =>
				new Response(JSON.stringify({ extracted }), {
					status: 200,
					headers: { 'Content-Type': 'application/json' },
				}),
		};
	}

	function mount_with(cfg: ComposerConfig | undefined, preview?: PreviewEnvironment): void {
		render(
			<ListenMode
				token={mock_token}
				micropubEnv={make_env()}
				{...(cfg ? { composerConfig: cfg } : {})}
				{...(preview ? { previewEnv: preview } : {})}
			/>,
			root,
		);
	}

	function variant_values(): string[] {
		return variant_radios().map((r) => r.value);
	}

	function variant_labels(): string[] {
		return variant_radios().map((r) => r.parentElement?.textContent ?? '');
	}

	function checked_variant(): string | undefined {
		return variant_radios().find((r) => r.checked)?.value;
	}

	async function pick(value: string): Promise<void> {
		variant_radios()
			.find((r) => r.value === value)
			?.click();
		await flush();
	}

	function fill_button(): HTMLButtonElement | undefined {
		return Array.from(root.querySelectorAll('button')).find((b) =>
			/fill in details/i.test(b.textContent ?? ''),
		);
	}

	function posted(): URLSearchParams {
		return new URLSearchParams(posted_bodies[0] ?? '');
	}

	/** A share with a source lands on Read; the person asks for details, which sets the cover. */
	async function share_and_fill(extracted: Record<string, string>): Promise<void> {
		stash_share_target({
			tab: 'listen',
			doingVariant: 'read',
			url: 'https://example.test/comics/issue-1',
			sourceId: 'unknown',
		});
		mount_with(config({ comics: true }), preview_env(extracted));
		await flush(2);
		fill_button()?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
		await flush(4);
	}

	beforeEach(() => {
		localStorage.clear();
		sessionStorage.clear();
	});

	it('is not offered when the server sends no postKinds capabilities', () => {
		mount_with(config());
		expect(variant_values()).not.toContain('comics');
		expect(variant_labels()).not.toContain('Comic');
	});

	it('is not offered when postKinds.comics is false', () => {
		mount_with(config({ comics: false }));
		expect(variant_values()).not.toContain('comics');
	});

	it('is not offered before the composer config loads', () => {
		mount_with(undefined);
		expect(variant_values()).not.toContain('comics');
	});

	it('is offered right after Read when postKinds.comics is true', () => {
		mount_with(config({ comics: true }));
		const values = variant_values();
		expect(values).toContain('comics');
		expect(values.indexOf('comics')).toBe(values.indexOf('read') + 1);
		expect(variant_labels()[values.indexOf('comics')]).toBe('Comic');
	});

	it('is left out of the Doing inventory Home lists as always there', () => {
		expect(DOING_VARIANT_LABELS).not.toContain('Comic');
		expect(DOING_VARIANT_LABELS).toContain('Read');
	});

	it('names the Comic URL in the publish hint until it is filled', async () => {
		mount_with(config({ comics: true }));
		await pick('comics');
		expect(root.textContent).toContain('Still needed: Comic URL.');
		set_value(input_for('outpost-listen-target'), 'https://example.test/comics/issue-1');
		await flush();
		expect(root.textContent).not.toContain('Still needed: Comic URL.');
	});

	it('sends a read-of entry with the comic fields and the comics kind hint', async () => {
		mount_with(config({ comics: true }));
		await pick('comics');
		set_value(input_for('outpost-listen-target'), 'https://example.test/comics/issue-1');
		set_value(input_for('outpost-listen-watch-title'), 'The Long Night');
		set_value(input_for('outpost-listen-person'), 'A. Writer, B. Artist');
		set_value(input_for('outpost-listen-comic-series'), ' Night Shift ');
		set_value(input_for('outpost-listen-comic-volume'), '2');
		set_value(input_for('outpost-listen-comic-issue'), '14');
		set_value(input_for('outpost-listen-comic-publisher'), 'Small Press');
		set_value(input_for('outpost-listen-comic-started'), '2026-11-01');
		set_value(input_for('outpost-listen-comic-finished'), '2026-11-03');
		const status = root.querySelector('#outpost-listen-read-status') as HTMLSelectElement;
		status.value = 'finished';
		status.dispatchEvent(new Event('change', { bubbles: true }));
		set_value(input_for('outpost-listen-rating'), '4');
		const content = root.querySelector('#outpost-listen-content') as HTMLTextAreaElement;
		content.value = 'Great finale.';
		content.dispatchEvent(new Event('input', { bubbles: true }));
		await flush();
		submit();
		await flush(4);

		expect(posted_bodies.length).toBe(1);
		const body = posted();
		expect(body.get('read-of')).toBe('https://example.test/comics/issue-1');
		expect(body.get('pkiw-kind')).toBe('comics');
		expect(body.get('name')).toBe('The Long Night');
		expect(body.get('author')).toBe('A. Writer, B. Artist');
		expect(body.get('mp-series')).toBe('Night Shift');
		expect(body.get('mp-volume')).toBe('2');
		expect(body.get('mp-issue-number')).toBe('14');
		expect(body.get('mp-publisher')).toBe('Small Press');
		expect(body.get('mp-started-at')).toBe('2026-11-01');
		expect(body.get('mp-finished-at')).toBe('2026-11-03');
		expect(body.get('read-status')).toBe('finished');
		expect(body.get('rating')).toBe('4');
		expect(body.get('content')).toBe('Great finale.');
		expect(body.has('mp-post-format')).toBe(false);
	});

	it('leaves out comic fields that are empty or only spaces', async () => {
		mount_with(config({ comics: true }));
		await pick('comics');
		set_value(input_for('outpost-listen-target'), 'https://example.test/comics/issue-1');
		set_value(input_for('outpost-listen-comic-series'), '   ');
		await flush();
		submit();
		await flush(4);

		expect(posted_bodies.length).toBe(1);
		const body = posted();
		for (const key of [
			'mp-series',
			'mp-volume',
			'mp-issue-number',
			'mp-publisher',
			'mp-started-at',
			'mp-finished-at',
		]) {
			expect(body.has(key), key).toBe(false);
		}
	});

	it('does not send comic fields from a Read post', async () => {
		mount_with(config({ comics: true }));
		await pick('comics');
		set_value(input_for('outpost-listen-comic-series'), 'Night Shift');
		await flush();
		await pick('read');
		set_value(input_for('outpost-listen-target'), 'https://example.test/books/1');
		await flush();
		submit();
		await flush(4);

		expect(posted_bodies.length).toBe(1);
		expect(posted().get('pkiw-kind')).toBe('read');
		expect(posted().has('mp-series')).toBe(false);
	});

	it('sends a source-preview cover as mp-cover-image with alt text, never as photo', async () => {
		await share_and_fill({ 'p-name': 'The Long Night', 'u-photo': COVER });
		await pick('comics');
		submit();
		await flush(4);

		expect(posted_bodies.length).toBe(1);
		const body = posted();
		expect(body.get('mp-cover-image')).toBe(COVER);
		expect(body.get('mp-cover-image-alt')).toBe('Cover of The Long Night');
		expect(body.has('photo')).toBe(false);
		expect(body.has('photo[]')).toBe(false);
	});

	it('omits the cover alt text when the comic has no title', async () => {
		await share_and_fill({ 'u-photo': COVER });
		await pick('comics');
		submit();
		await flush(4);

		const body = posted();
		expect(body.get('mp-cover-image')).toBe(COVER);
		expect(body.has('mp-cover-image-alt')).toBe(false);
		expect(body.has('photo')).toBe(false);
	});

	it('still sends a Read cover as photo', async () => {
		await share_and_fill({ 'p-name': 'A Book', 'u-photo': COVER });
		expect(checked_variant()).toBe('read');
		submit();
		await flush(4);

		const body = posted();
		expect(body.get('photo')).toBe(COVER);
		expect(body.has('mp-cover-image')).toBe(false);
		expect(body.has('mp-cover-image-alt')).toBe(false);
	});

	// F-55: the Micropub plugin downloads `photo` with download_url(), so a
	// cover that isn't an http(s) URL never leaves the composer.
	it.each(['javascript:alert(1)', 'file:///etc/passwd', 'ftp://files.example.test/cover.jpg', 'data:image/png;base64,AAAA'])(
		'never sends a non-http(s) cover %s as photo',
		async (bad_cover) => {
			await share_and_fill({ 'p-name': 'A Book', 'u-photo': bad_cover });
			expect(checked_variant()).toBe('read');
			submit();
			await flush(4);

			expect(posted_bodies.length).toBe(1);
			const body = posted();
			expect(body.has('photo')).toBe(false);
			expect(body.has('photo[]')).toBe(false);
		}
	);

	it('never sends a non-http(s) cover as mp-cover-image', async () => {
		await share_and_fill({ 'p-name': 'The Long Night', 'u-photo': 'javascript:alert(1)' });
		await pick('comics');
		submit();
		await flush(4);

		expect(posted_bodies.length).toBe(1);
		const body = posted();
		expect(body.has('mp-cover-image')).toBe(false);
		expect(body.has('mp-cover-image-alt')).toBe(false);
	});

	it('opens a saved comics draft on Listen when the site cannot build comic cards', async () => {
		write_draft(
			'listen',
			mock_token.me,
			{ target: 'https://example.test/comics/issue-1' },
			{ variant: 'comics' },
		);
		mount_with(config({ comics: false }));
		await flush();
		expect(checked_variant()).toBe('listen');
		expect(input_for('outpost-listen-comic-series')).toBeNull();
	});

	it('opens a saved comics draft on Comic once the config says comics are supported', async () => {
		write_draft(
			'listen',
			mock_token.me,
			{ target: 'https://example.test/comics/issue-1', comicSeries: 'Night Shift' },
			{ variant: 'comics' },
		);
		// The config arrives after the composer mounts, as it does in the app.
		mount_with(undefined);
		await flush();
		expect(checked_variant()).toBe('listen');
		mount_with(config({ comics: true }));
		await flush();
		expect(checked_variant()).toBe('comics');
		expect(input_for('outpost-listen-comic-series').value).toBe('Night Shift');
	});
});

// OUT-PLAY: the play composer. Fixtures from the Games Collector contract §9
// (synthetic IDs from 9000001): FX-W1 and FX-W2 are two works titled Harbor
// Lights, FX-C1 (9000101) and FX-C3 (9000103) their catalog records, FX-W7
// Salt and Ink a game with no IDs. No request leaves for a game provider:
// every lookup answers from the stubbed proxy below.
describe('ListenMode play composer (OUT-PLAY)', () => {
	const W1_URL = 'https://boardgamegeek.com/boardgame/9000001';
	const W2_URL = 'https://boardgamegeek.com/boardgame/9000002';
	const PLAY_ID = '9000501';

	const C1_ROW = {
		title: 'Harbor Lights',
		year: '1998',
		cover: '',
		creator: '',
		external_id: '',
		url: '',
		source: 'local',
		catalog: { plugin: 'games-collector', post_id: 9000101 },
		provider: 'bgg',
		provider_id: '9000001',
	};
	const C3_ROW = { ...C1_ROW, year: '2021', catalog: { plugin: 'games-collector', post_id: 9000103 }, provider_id: '9000002' };
	const W1_ROW = { title: 'Harbor Lights', year: '1998', cover: '', creator: '', external_id: '9000001', url: W1_URL };
	const W2_ROW = { title: 'Harbor Lights', year: '2021', cover: '', creator: '', external_id: '9000002', url: W2_URL };

	let lookup_bodies: URLSearchParams[];
	let session_bodies: URLSearchParams[];

	beforeEach(() => {
		localStorage.clear();
		sessionStorage.clear();
		lookup_bodies = [];
		session_bodies = [];
	});

	function config(
		post_kinds: { comics: boolean; playSession?: boolean; gameLibrary?: boolean } = {
			comics: false,
			playSession: true,
			gameLibrary: true,
		},
		xfn: 'active' | 'absent' = 'absent',
	): ComposerConfig {
		return {
			companions: {
				'post-kinds': 'active',
				'post-formats': 'absent',
				xfn,
				'syndication-links': 'absent',
				yoast: 'absent',
				activitypub: 'absent',
				'accessibility-checker': 'absent',
				'rss-chat-routing': 'absent',
			},
			postFormats: null,
			xfnRels: xfn === 'active' ? ['friend', 'met', 'co-worker'] : [],
			existingCategories: [],
			existingTags: [],
			bridgyHostMap: {},
			siteSettings: { bridgyAutoSuggest: false, defaultPostVariant: 'article' },
			postKinds: post_kinds,
		};
	}

	/** Micropub answers 201 with Location and the X-Outpost-Post-Id header. */
	function play_env(fail_post = false): MicropubEnvironment {
		return {
			fetch: async (_input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
				if (init?.method === 'POST') {
					if (fail_post) throw new TypeError('Failed to fetch');
					posted_bodies.push(String(init.body ?? ''));
					return new Response('', {
						status: 201,
						headers: {
							Location: 'https://example.test/2026/12/06/play',
							'X-Outpost-Post-Id': PLAY_ID,
						},
					});
				}
				return new Response('<html></html>', {
					status: 200,
					headers: { Link: '<https://example.test/mp>; rel="micropub"' },
				});
			},
		};
	}

	/** What WordPress answers when a required route argument is absent. */
	function missing_q(): Response {
		return new Response(
			JSON.stringify({ code: 'rest_missing_callback_param', message: 'Missing parameter(s): q', data: { status: 400, params: ['q'] } }),
			{ status: 400, headers: { 'Content-Type': 'application/json' } },
		);
	}

	/**
	 * The lookup proxy: library rows for source=local, the typed row for an ID,
	 * provider rows otherwise. Like the real route, it refuses a body with no
	 * `q` (registered `required`), even for an ID lookup.
	 */
	function lookup_env(): MediaLookupEnvironment {
		return {
			fetch: async (_input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
				const body = new URLSearchParams(String(init?.body ?? ''));
				lookup_bodies.push(body);
				if (!body.has('q')) return missing_q();
				const rows =
					body.get('source') === 'local'
						? [C1_ROW, C3_ROW]
						: body.get('id') === '9000001'
							? [W1_ROW]
							: [W2_ROW];
				return new Response(JSON.stringify({ results: rows, kind: 'play', notConfigured: false }), {
					status: 200,
					headers: { 'Content-Type': 'application/json' },
				});
			},
		};
	}

	function session_env(): PlaySessionEnvironment {
		return {
			fetch: async (_input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
				session_bodies.push(new URLSearchParams(String(init?.body ?? '')));
				return new Response(JSON.stringify({ saved: true }), {
					status: 200,
					headers: { 'Content-Type': 'application/json' },
				});
			},
		};
	}

	async function mount_play(cfg: ComposerConfig = config(), fail_post = false): Promise<void> {
		render(
			<ListenMode
				token={mock_token}
				micropubEnv={play_env(fail_post)}
				composerConfig={cfg}
				mediaLookupEnv={lookup_env()}
				playSessionEnv={session_env()}
				collectionEnv={{ fetch: fake_site().fetch }}
			/>,
			root,
		);
		variant_radios()
			.find((r) => r.value === 'play')
			?.click();
		await flush();
	}

	function button_named(pattern: RegExp): HTMLButtonElement | undefined {
		return Array.from(root.querySelectorAll('button')).find((b) => pattern.test(b.textContent ?? ''));
	}

	/** Every live region on the page now. */
	function live_regions(): Element[] {
		return Array.from(root.querySelectorAll('[role="status"], [role="alert"], [aria-live]'));
	}

	/**
	 * A screen reader announces a live region's text change, not a region
	 * inserted with its text already in it (WCAG 4.1.3). So the innermost
	 * region that says `text` must be one that was mounted before the action.
	 */
	function expect_announced(before: Element[], text: RegExp): void {
		const region = live_regions()
			.filter((node) => text.test(node.textContent ?? ''))
			.pop();
		expect(region, `A live region says ${String(text)}.`).toBeDefined();
		expect(before, `The region that says ${String(text)} was mounted before the action.`).toContain(region);
	}

	/** Search one MediaLookup (by its input ID) and tap result `index`. */
	async function lookup_and_pick(input_id: string, query: string, index: number): Promise<void> {
		const input = input_for(input_id);
		set_value(input, query);
		await flush();
		(input.closest('.outpost-media-lookup')?.querySelector('.outpost-media-lookup__search') as HTMLButtonElement).click();
		await flush(3);
		(root.querySelectorAll('.outpost-media-lookup__result')[index] as HTMLButtonElement).click();
		await flush(4);
	}

	async function add_player(index: number, name: string, score: string): Promise<void> {
		button_named(/add player/i)?.click();
		await flush();
		set_value(input_for(`outpost-play-player-${String(index)}-name`), name);
		set_value(input_for(`outpost-play-player-${String(index)}-score`), score);
		await flush();
	}

	function review(): HTMLElement | null {
		return root.querySelector('.outpost-play-review');
	}

	/** Submit opens the review step; Confirm posts. */
	async function review_and_post(): Promise<void> {
		submit();
		await flush(2);
		expect(review()).toBeTruthy();
		expect(posted_bodies).toHaveLength(0);
		button_named(/^post play$/i)?.click();
		await flush(8);
	}

	function saved_session(): Record<string, unknown> & { game: Record<string, unknown> } {
		expect(session_bodies).toHaveLength(1);
		expect(session_bodies[0]!.get('id')).toBe(PLAY_ID);
		return JSON.parse(session_bodies[0]!.get('session') ?? '{}');
	}

	it('FX-A1: picking a library game posts one play and saves the catalog reference with match selected', async () => {
		await mount_play();
		await lookup_and_pick('outpost-listen-library-media-lookup-query', 'Harbor Lights', 0);

		// Post Kinds typed the record's BGG ID; the composer asked for it by ID.
		expect(lookup_bodies.map((b) => b.get('source'))).toEqual(['local', 'bgg']);
		expect(lookup_bodies[1]!.get('id')).toBe('9000001');
		expect(input_for('outpost-listen-target').value).toBe(W1_URL);
		expect(input_for('outpost-listen-watch-title').value).toBe('Harbor Lights');

		await review_and_post();

		expect(posted_bodies).toHaveLength(1);
		const posted = new URLSearchParams(posted_bodies[0]);
		expect(posted.get('play-of')).toBe(W1_URL);
		expect(posted.get('name')).toBe('Harbor Lights');
		expect(posted_bodies[0]).not.toContain('9000101');
		expect(posted_bodies[0]).not.toContain('catalog');

		const session = saved_session();
		expect(session.game).toMatchObject({ url: W1_URL, title: 'Harbor Lights', picked: true, catalog_post_id: 9000101 });
		expect(root.textContent).toContain('View published post');
	});

	it('FX-A2: a typed game URL without a pick saves no catalog reference', async () => {
		await mount_play();
		set_value(input_for('outpost-listen-target'), W1_URL);
		set_value(input_for('outpost-listen-watch-title'), 'Harbor Lights');
		await flush();

		await review_and_post();

		expect(review()?.textContent ?? '').not.toMatch(/your library/i);
		expect(saved_session().game).toMatchObject({ url: W1_URL, picked: false, catalog_post_id: null });
	});

	it('FX-A3: a game picked from provider results is selected with no catalog reference', async () => {
		await mount_play();
		await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);

		expect(lookup_bodies[0]!.get('source')).toBeNull();
		await review_and_post();

		expect(saved_session().game).toMatchObject({ url: W2_URL, picked: true, catalog_post_id: null });
	});

	it('FX-A4: player names and scores go only to the session route, never to Micropub', async () => {
		await mount_play();
		set_value(input_for('outpost-listen-watch-title'), 'Salt and Ink');
		set_value(input_for('outpost-play-minutes'), '45');
		set_value(input_for('outpost-play-date'), '2026-12-06');
		await flush();
		await add_player(0, 'Fixture Player A', '12');
		await add_player(1, 'Fixture Player B', '9');

		submit();
		await flush(2);
		const private_list = root.querySelector('.outpost-play-review__private');
		expect(private_list?.textContent).toContain('Fixture Player A');
		expect(private_list?.textContent).toContain('Fixture Player B');
		expect(root.querySelector('.outpost-play-review__public')?.textContent).not.toContain('Fixture Player');
		button_named(/^post play$/i)?.click();
		await flush(8);

		expect(posted_bodies).toHaveLength(1);
		expect(posted_bodies[0]).not.toMatch(/Fixture|player|score/i);
		expect(posted_bodies[0]).not.toContain('play-of');
		expect(new URLSearchParams(posted_bodies[0]).get('name')).toBe('Salt and Ink');

		const session = saved_session();
		expect(session.players).toEqual([
			{ name: 'Fixture Player A', score: '12' },
			{ name: 'Fixture Player B', score: '9' },
		]);
		expect(session.minutes).toBe(45);
		expect(session.date).toBe('2026-12-06');
		expect(session.game).toMatchObject({ title: 'Salt and Ink', url: '', picked: false, catalog_post_id: null });
	});

	it('sends no mp-xfn for a play with players and a game URL unless the author picks a relationship', async () => {
		await mount_play(config(undefined, 'active'));
		set_value(input_for('outpost-listen-target'), W1_URL);
		set_value(input_for('outpost-listen-watch-title'), 'Harbor Lights');
		await flush();
		await add_player(0, 'Fixture Player A', '12');

		await review_and_post();

		expect(posted_bodies).toHaveLength(1);
		expect(posted_bodies[0]).not.toContain('mp-xfn');
	});

	it('the review step names what goes public and keeps players and scores private', async () => {
		await mount_play();
		await lookup_and_pick('outpost-listen-library-media-lookup-query', 'Harbor Lights', 0);
		await add_player(0, 'Fixture Player A', '12');

		submit();
		await flush(2);

		const public_list = root.querySelector('.outpost-play-review__public');
		expect(review()?.textContent).toMatch(/goes public/i);
		expect(review()?.textContent).toMatch(/stays private/i);
		expect(public_list?.textContent).toContain('Harbor Lights');
		expect(public_list?.textContent).toContain(W1_URL);
		expect(public_list?.textContent).toMatch(/your library/i);
		expect(root.querySelector('.outpost-play-review__private')?.textContent).toContain('12');

		button_named(/^edit$/i)?.click();
		await flush();
		expect(review()).toBeNull();
		expect(posted_bodies).toHaveLength(0);
	});

	it.each(['-30', '1.5', 'soon'])('refuses %j minutes before anything is posted', async (minutes) => {
		await mount_play();
		set_value(input_for('outpost-listen-watch-title'), 'Salt and Ink');
		set_value(input_for('outpost-play-minutes'), minutes);
		await flush();

		submit();
		await flush(2);

		expect(review()).toBeNull();
		expect(root.textContent).toMatch(/whole number/i);
		expect(posted_bodies).toHaveLength(0);
		expect(session_bodies).toHaveLength(0);
	});

	it('drops the library link when the author changes the game URL after the pick', async () => {
		await mount_play();
		await lookup_and_pick('outpost-listen-library-media-lookup-query', 'Harbor Lights', 0);
		set_value(input_for('outpost-listen-target'), W2_URL);
		await flush();

		await review_and_post();

		expect(saved_session().game).toMatchObject({ url: W2_URL, picked: false, catalog_post_id: null });
	});

	it('FX-A1: the library pick asks for the game by ID with the empty q the route requires', async () => {
		await mount_play();
		await lookup_and_pick('outpost-listen-library-media-lookup-query', 'Harbor Lights', 0);

		const id_lookup = lookup_bodies.find((b) => b.has('id'));
		expect(id_lookup?.get('source')).toBe('bgg');
		expect(id_lookup?.get('id')).toBe('9000001');
		expect(id_lookup?.has('q')).toBe(true);
		expect(id_lookup?.get('q')).toBe('');
		expect(root.textContent).toMatch(/linked to your library copy/i);
	});

	describe('a library pick that can’t find its game links nothing', () => {
		/** Library rows answer; the ID lookup gets `answer`. */
		function failing_id_env(answer: () => Promise<Response>): MediaLookupEnvironment {
			const ok = lookup_env();
			return {
				fetch: async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
					const body = new URLSearchParams(String(init?.body ?? ''));
					if (body.get('id')) {
						lookup_bodies.push(body);
						return answer();
					}
					return ok.fetch(input, init);
				},
			};
		}

		async function mount_with(lookup: MediaLookupEnvironment): Promise<void> {
			render(
				<ListenMode
					token={mock_token}
					micropubEnv={play_env()}
					composerConfig={config()}
					mediaLookupEnv={lookup}
					playSessionEnv={session_env()}
				/>,
				root,
			);
			variant_radios()
				.find((r) => r.value === 'play')
				?.click();
			await flush();
		}

		function expect_not_linked(): void {
			expect(root.textContent).not.toMatch(/linked to your library copy/i);
			expect(root.textContent).toMatch(/Nothing was linked\./);
			expect(input_for('outpost-listen-target').value).toBe('');
			expect(button_named(/unlink library copy/i)).toBeUndefined();
		}

		it.each([
			['refused for a missing q (400)', async (): Promise<Response> => missing_q()],
			['a server error (500)', async (): Promise<Response> => new Response('{}', { status: 500 })],
			['no row with a game URL', async (): Promise<Response> =>
				new Response(JSON.stringify({ results: [{ ...W1_ROW, url: '' }], kind: 'play', notConfigured: false }), {
					status: 200,
					headers: { 'Content-Type': 'application/json' },
				})],
			['a network failure', async (): Promise<Response> => {
				throw new TypeError('Failed to fetch');
			}],
		])('when the ID lookup ends in %s', async (_name, answer) => {
			await mount_with(failing_id_env(answer));
			await lookup_and_pick('outpost-listen-library-media-lookup-query', 'Harbor Lights', 0);
			expect_not_linked();

			// The review step lists no library copy either.
			set_value(input_for('outpost-listen-target'), W1_URL);
			await flush();
			submit();
			await flush(2);
			expect(review()?.textContent ?? '').not.toMatch(/your library/i);
		});

		it('when the library row names no provider ID', async () => {
			const no_id_env: MediaLookupEnvironment = {
				fetch: async (_input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
					lookup_bodies.push(new URLSearchParams(String(init?.body ?? '')));
					return new Response(
						JSON.stringify({ results: [{ ...C1_ROW, provider: '', provider_id: '' }], kind: 'play', notConfigured: false }),
						{ status: 200, headers: { 'Content-Type': 'application/json' } },
					);
				},
			};
			await mount_with(no_id_env);
			await lookup_and_pick('outpost-listen-library-media-lookup-query', 'Harbor Lights', 0);
			expect(lookup_bodies.filter((b) => b.has('id'))).toHaveLength(0);
			expect_not_linked();
		});
	});

	describe('library pick messages reach a screen reader (WCAG 4.1.3)', () => {
		async function mount_play_with(lookup: MediaLookupEnvironment): Promise<void> {
			render(
				<ListenMode
					token={mock_token}
					micropubEnv={play_env()}
					composerConfig={config()}
					mediaLookupEnv={lookup}
					playSessionEnv={session_env()}
				/>,
				root,
			);
			variant_radios()
				.find((r) => r.value === 'play')
				?.click();
			await flush();
		}

		it('announces "Linked to your library copy." in a region that was already there', async () => {
			await mount_play_with(lookup_env());
			const before = live_regions();
			await lookup_and_pick('outpost-listen-library-media-lookup-query', 'Harbor Lights', 0);
			expect_announced(before, /Linked to your library copy\./);
		});

		it('announces "Nothing was linked." in a region that was already there', async () => {
			const no_id_env: MediaLookupEnvironment = {
				fetch: async (_input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
					lookup_bodies.push(new URLSearchParams(String(init?.body ?? '')));
					return new Response(
						JSON.stringify({ results: [{ ...C1_ROW, provider: '', provider_id: '' }], kind: 'play', notConfigured: false }),
						{ status: 200, headers: { 'Content-Type': 'application/json' } },
					);
				},
			};
			await mount_play_with(no_id_env);
			const before = live_regions();
			await lookup_and_pick('outpost-listen-library-media-lookup-query', 'Harbor Lights', 0);
			expect_announced(before, /Nothing was linked\./);
		});
	});

	describe('a library pick whose ID lookup answers late', () => {
		let release: () => void;

		/** The ID lookup waits for release(); everything else answers at once. */
		function late_lookup_env(): MediaLookupEnvironment {
			const fast = lookup_env();
			return {
				fetch: async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
					const body = new URLSearchParams(String(init?.body ?? ''));
					if (body.get('id')) {
						await new Promise<void>((resolve) => {
							release = resolve;
						});
					}
					return fast.fetch(input, init);
				},
			};
		}

		async function mount_late(): Promise<void> {
			render(
				<ListenMode
					token={mock_token}
					micropubEnv={play_env()}
					composerConfig={config()}
					mediaLookupEnv={late_lookup_env()}
					playSessionEnv={session_env()}
					collectionEnv={{ fetch: fake_site().fetch }}
				/>,
				root,
			);
			variant_radios()
				.find((r) => r.value === 'play')
				?.click();
			await flush();
		}

		it('does not overwrite a game URL the author typed meanwhile', async () => {
			await mount_late();
			await lookup_and_pick('outpost-listen-library-media-lookup-query', 'Harbor Lights', 0);
			set_value(input_for('outpost-listen-target'), W2_URL);
			await flush();

			release();
			await flush(4);

			expect(input_for('outpost-listen-target').value).toBe(W2_URL);
			await review_and_post();
			expect(saved_session().game).toMatchObject({ url: W2_URL, picked: false, catalog_post_id: null });
		});

		it('does not replace a provider game picked meanwhile', async () => {
			await mount_late();
			await lookup_and_pick('outpost-listen-library-media-lookup-query', 'Harbor Lights', 0);
			await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);
			expect(input_for('outpost-listen-target').value).toBe(W2_URL);

			release();
			await flush(4);

			expect(input_for('outpost-listen-target').value).toBe(W2_URL);
			await review_and_post();
			expect(saved_session().game).toMatchObject({ url: W2_URL, picked: true, catalog_post_id: null });
		});
	});

	it('says the session wasn’t saved when the site names no post', async () => {
		render(
			<ListenMode
				token={mock_token}
				micropubEnv={make_env()}
				composerConfig={config()}
				mediaLookupEnv={lookup_env()}
				playSessionEnv={session_env()}
			/>,
			root,
		);
		variant_radios()
			.find((r) => r.value === 'play')
			?.click();
		await flush();
		set_value(input_for('outpost-listen-watch-title'), 'Salt and Ink');
		await flush();
		await add_player(0, 'Fixture Player A', '12');

		await review_and_post();

		expect(posted_bodies).toHaveLength(1);
		expect(session_bodies).toHaveLength(0);
		expect(root.textContent).toMatch(/session details weren’t saved/);
	});

	it('offers no library search when the lookup cannot search the library', async () => {
		await mount_play(config({ comics: false, playSession: true, gameLibrary: false }));
		expect(root.querySelector('#outpost-listen-library-media-lookup-query')).toBeNull();
		expect(root.querySelector('#outpost-listen-play-media-lookup-query')).toBeTruthy();
	});

	it('without play-session support, a play posts straight away with no review step', async () => {
		await mount_play(config({ comics: false }));
		expect(root.querySelector('#outpost-play-minutes')).toBeNull();
		set_value(input_for('outpost-listen-target'), W1_URL);
		await flush();

		submit();
		await flush(6);

		expect(review()).toBeNull();
		expect(posted_bodies).toHaveLength(1);
		expect(session_bodies).toHaveLength(0);
	});

	it('keeps a play with players out of the offline queue when the network fails', async () => {
		await mount_play(config(), true);
		set_value(input_for('outpost-listen-watch-title'), 'Salt and Ink');
		await flush();
		await add_player(0, 'Fixture Player A', '12');

		await review_and_post();

		expect(root.textContent).not.toContain('Saved for later');
		expect(root.querySelector('.outpost-error')?.textContent).toMatch(/offline|network|connection/i);
		expect(session_bodies).toHaveLength(0);
	});
	it('the review lists everything Confirm publishes: location, cross-posts and the looked-up cover', async () => {
		const COVER = 'https://images.example.test/harbor-lights.jpg';
		const SOCIAL = 'https://social.example.test/@fixture';
		const env: MicropubEnvironment = {
			fetch: async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
				if (init?.method === 'POST') {
					posted_bodies.push(String(init.body ?? ''));
					return new Response('', {
						status: 201,
						headers: { Location: 'https://example.test/2026/12/06/play', 'X-Outpost-Post-Id': PLAY_ID },
					});
				}
				if (String(input).includes('q=syndicate-to')) {
					return new Response(JSON.stringify({ 'syndicate-to': [{ uid: SOCIAL, name: 'Fixture Social' }] }), {
						status: 200,
						headers: { 'Content-Type': 'application/json' },
					});
				}
				return new Response('<html></html>', {
					status: 200,
					headers: { Link: '<https://example.test/mp>; rel="micropub"' },
				});
			},
		};
		const covered_lookup: MediaLookupEnvironment = {
			fetch: async (): Promise<Response> =>
				new Response(JSON.stringify({ results: [{ ...W2_ROW, cover: COVER }], kind: 'play', notConfigured: false }), {
					status: 200,
					headers: { 'Content-Type': 'application/json' },
				}),
		};
		render(
			<ListenMode
				token={mock_token}
				micropubEnv={env}
				composerConfig={config()}
				mediaLookupEnv={covered_lookup}
				playSessionEnv={session_env()}
				collectionEnv={{ fetch: fake_site().fetch }}
			/>,
			root,
		);
		variant_radios()
			.find((r) => r.value === 'play')
			?.click();
		await flush();

		// A first play finds the Micropub endpoint, which the cross-post list needs.
		set_value(input_for('outpost-listen-watch-title'), 'Salt and Ink');
		await flush();
		await review_and_post();
		expect(posted_bodies).toHaveLength(1);
		await flush(4);

		await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);
		const place_query = input_for('outpost-listen-geocode-query');
		set_value(place_query, 'Fixture Game Cafe');
		await flush();
		(place_query.parentElement?.querySelector('button') as HTMLButtonElement).click();
		await flush(3);
		(root.querySelector('.outpost-geocode-result') as HTMLButtonElement).click();
		await flush();
		const cross_post = root.querySelector('.outpost-syndication-picker input[type="checkbox"]') as HTMLInputElement;
		cross_post.click();
		await flush();

		submit();
		await flush(2);
		const public_text = root.querySelector('.outpost-play-review__public')?.textContent ?? '';
		expect(public_text).toContain('geo:47.60621,-122.33207');
		expect(public_text).toContain('Fixture Game Cafe');
		expect(public_text).toContain(SOCIAL);
		expect(public_text).toContain(COVER);

		button_named(/^post play$/i)?.click();
		await flush(8);
		expect(posted_bodies).toHaveLength(2);

		// Every value Confirm sent to Micropub was in the review list.
		const not_shown = new Set(['h', 'access_token', 'pkiw-kind', 'mp-cover-image-alt', 'mp-photo-alt']);
		const posted = new URLSearchParams(posted_bodies[1]);
		const sent = Array.from(posted.entries()).filter(([key]) => !not_shown.has(key.replace(/\[\]$/, '')));
		expect(sent.map(([key]) => key)).toEqual(expect.arrayContaining(['location', 'mp-syndicate-to[]']));
		for (const [, value] of sent) {
			expect(public_text).toContain(value);
		}
	});

	it('keeps the form and sends the same session again when the session save fails', async () => {
		let session_fails = true;
		const flaky_session: PlaySessionEnvironment = {
			fetch: async (_input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
				session_bodies.push(new URLSearchParams(String(init?.body ?? '')));
				return session_fails
					? new Response(JSON.stringify({ code: 'x', message: 'Server says no.' }), { status: 500 })
					: new Response(JSON.stringify({ saved: true }), { status: 200 });
			},
		};
		render(
			<ListenMode
				token={mock_token}
				micropubEnv={play_env()}
				composerConfig={config()}
				mediaLookupEnv={lookup_env()}
				playSessionEnv={flaky_session}
			/>,
			root,
		);
		variant_radios()
			.find((r) => r.value === 'play')
			?.click();
		await flush();
		await lookup_and_pick('outpost-listen-library-media-lookup-query', 'Harbor Lights', 0);
		await add_player(0, 'Fixture Player A', '12');

		await review_and_post();

		expect(posted_bodies).toHaveLength(1);
		expect(session_bodies).toHaveLength(1);
		expect(root.textContent).toMatch(/session details didn’t save/);
		// The form keeps the players and the library link.
		expect(input_for('outpost-play-player-0-name').value).toBe('Fixture Player A');
		expect(input_for('outpost-listen-target').value).toBe(W1_URL);
		expect(root.textContent).toMatch(/linked to your library copy/i);
		// Submitting again would post the play twice, so it does nothing,
		// whether or not a review step would come first.
		submit();
		await flush(4);
		submit();
		await flush(6);
		expect(posted_bodies).toHaveLength(1);

		session_fails = false;
		button_named(/save session details again/i)?.click();
		await flush(4);

		expect(posted_bodies).toHaveLength(1);
		expect(session_bodies).toHaveLength(2);
		expect(session_bodies[1]!.get('id')).toBe(PLAY_ID);
		expect(session_bodies[1]!.get('session')).toBe(session_bodies[0]!.get('session'));
		expect(JSON.parse(session_bodies[1]!.get('session') ?? '{}').game).toMatchObject({ catalog_post_id: 9000101 });
		expect(root.textContent).not.toMatch(/didn’t save/);
		expect(button_named(/save session details again/i)).toBeUndefined();
		expect(root.querySelector('#outpost-play-player-0-name')).toBeNull();
	});

	it('keeps the form when the site names no post, with no retry to send', async () => {
		render(
			<ListenMode
				token={mock_token}
				micropubEnv={make_env()}
				composerConfig={config()}
				mediaLookupEnv={lookup_env()}
				playSessionEnv={session_env()}
			/>,
			root,
		);
		variant_radios()
			.find((r) => r.value === 'play')
			?.click();
		await flush();
		set_value(input_for('outpost-listen-watch-title'), 'Salt and Ink');
		await flush();
		await add_player(0, 'Fixture Player A', '12');

		await review_and_post();

		expect(session_bodies).toHaveLength(0);
		expect(input_for('outpost-play-player-0-name').value).toBe('Fixture Player A');
		expect(button_named(/save session details again/i)).toBeUndefined();
		button_named(/discard session details/i)?.click();
		await flush();
		expect(root.querySelector('#outpost-play-player-0-name')).toBeNull();
		expect(input_for('outpost-listen-watch-title').value).toBe('');
	});

	it('says the result is unknown when the connection drops after the play was sent', async () => {
		await mount_play(config(), true);
		set_value(input_for('outpost-listen-watch-title'), 'Salt and Ink');
		await flush();

		await review_and_post();

		const error = root.querySelector('.outpost-error')?.textContent ?? '';
		expect(error).toMatch(/can’t tell whether the play posted/);
		expect(error).not.toMatch(/wasn’t posted/);
	});

	// OUT-COLLECT-MOUNT: add-to-collection after a lookup pick. FX-W2 is held
	// by FX-C3 (9000103) in a "held" catalog; the fake site stands in for
	// Outpost's collection routes and Post Kinds' writer, so nothing leaves.
	describe('add to collection (OUT-COLLECT-MOUNT)', () => {
		let collection: FakeSite;
		let collect_store: Map<string, string>;

		function collection_storage(): CollectionStorage {
			return {
				getItem: (key) => collect_store.get(key) ?? null,
				setItem: (key, value) => {
					collect_store.set(key, value);
				},
			};
		}

		beforeEach(() => {
			collect_store = new Map();
		});

		async function mount_collect(
			site: FakeSite,
			session: PlaySessionEnvironment = session_env(),
			lookup: MediaLookupEnvironment = lookup_env(),
		): Promise<void> {
			collection = site;
			render(
				<ListenMode
					token={mock_token}
					micropubEnv={play_env()}
					composerConfig={config()}
					mediaLookupEnv={lookup}
					playSessionEnv={session}
					collectionEnv={{ fetch: site.fetch, storage: collection_storage() }}
					collectionQueueEnv={{ indexedDB: new IDBFactory() }}
				/>,
				root,
			);
			variant_radios()
				.find((r) => r.value === 'play')
				?.click();
			await flush(3);
		}

		function collect_panel(): HTMLElement | null {
			return root.querySelector('.outpost-add-to-collection');
		}

		async function add_and_confirm(): Promise<void> {
			button_named(/^add to collection$/i)!.click();
			await flush(2);
			button_named(/^confirm$/i)!.click();
			await flush(6);
		}

		it('is offered after a provider pick, not after a library pick or a typed URL', async () => {
			await mount_collect(fake_site());
			expect(collect_panel()).toBeNull();

			set_value(input_for('outpost-listen-target'), W1_URL);
			set_value(input_for('outpost-listen-watch-title'), 'Harbor Lights');
			await flush(3);
			expect(collect_panel()).toBeNull();

			await lookup_and_pick('outpost-listen-library-media-lookup-query', 'Harbor Lights', 0);
			expect(collect_panel()).toBeNull();

			await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);
			expect(collect_panel()).not.toBeNull();
			expect(button_named(/^add to collection$/i)).toBeDefined();
			expect(collection.writes()).toEqual([]);
		});

		it('adds a draft with the game URL for Post Kinds to read, and the play publishes the same post', async () => {
			await mount_collect(fake_site());
			await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);
			await review_and_post();
			const without_add = posted_bodies[0];

			render(null, root);
			session_bodies = [];
			posted_bodies = [];
			await mount_collect(fake_site());
			await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);
			await add_and_confirm();

			const writes = collection.writes();
			expect(writes).toHaveLength(1);
			expect(writes[0]!.body.get('title')).toBe('Harbor Lights');
			expect(JSON.parse(writes[0]!.body.get('game_ref') ?? '{}')).toEqual({ ids: [W2_URL] });
			expect([...writes[0]!.body.keys()].filter((k) => k.startsWith('facts'))).toEqual([]);
			expect(collection.drafts.size).toBe(1);
			expect(collect_panel()?.textContent ?? '').toContain('Added “Harbor Lights” to your collection as draft record 9000201.');

			await review_and_post();
			expect(posted_bodies).toHaveLength(1);
			expect(posted_bodies[0]).toBe(without_add);
			expect(saved_session().game).toMatchObject({ url: W2_URL, picked: true, catalog_post_id: null });
		});

		it('FX-K2: "Link to the existing record" links the play to FX-C3 through the catalog reference', async () => {
			await mount_collect(fake_site({ catalog: { '9000002': 9000103 } }));
			await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);
			await add_and_confirm();
			expect(collect_panel()?.textContent ?? '').toContain('already in your collection as record 9000103');

			lookup_bodies = [];
			button_named(/^link to the existing record$/i)!.click();
			await flush(6);

			expect(lookup_bodies).toHaveLength(1);
			expect(lookup_bodies[0]!.get('source')).toBe('local');
			expect(lookup_bodies[0]!.get('id')).toBe('9000103');
			expect(lookup_bodies[0]!.get('q')).toBe('');
			expect(root.textContent).toMatch(/linked to your library copy/i);
			expect(collect_panel()).toBeNull();
			expect(collection.writes()).toHaveLength(1);
			expect(collection.drafts.size).toBe(0);

			await review_and_post();
			expect(saved_session().game).toMatchObject({ url: W2_URL, picked: true, catalog_post_id: 9000103 });
		});

		it('FX-K2: announces the link in a region that was already there (WCAG 4.1.3)', async () => {
			await mount_collect(fake_site({ catalog: { '9000002': 9000103 } }));
			await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);
			await add_and_confirm();
			const before = live_regions();
			button_named(/^link to the existing record$/i)!.click();
			await flush(6);
			expect_announced(before, /Linked to your library copy\./);
		});

		it('FX-K2: announces "Nothing was linked." in a region that was already there (WCAG 4.1.3)', async () => {
			await mount_collect(fake_site({ catalog: { '9000002': 9000205 } }));
			await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);
			await add_and_confirm();
			const before = live_regions();
			button_named(/^link to the existing record$/i)!.click();
			await flush(6);
			expect_announced(before, /Nothing was linked\./);
		});

		it('FX-K2: a matched record the library lookup can’t read (a draft) is never reported linked', async () => {
			await mount_collect(fake_site({ catalog: { '9000002': 9000205 } }));
			await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);
			await add_and_confirm();
			button_named(/^link to the existing record$/i)!.click();
			await flush(6);

			const panel = collect_panel()?.textContent ?? '';
			expect(panel).toContain('Record 9000205 isn’t published in your library, so this play can’t link it. Nothing was linked.');
			expect(root.textContent).not.toMatch(/linked to record|linked to your library copy/i);
			expect(button_named(/^link to the existing record$/i)).toBeUndefined();

			await review_and_post();
			expect(saved_session().game).toMatchObject({ url: W2_URL, catalog_post_id: null });
		});

		it('FX-K2: a library lookup that fails says so, not that the record is unpublished', async () => {
			const provider_only = lookup_env();
			const unreachable_library: MediaLookupEnvironment = {
				fetch: async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
					if (new URLSearchParams(String(init?.body ?? '')).get('source') === 'local') {
						throw new TypeError('Failed to fetch');
					}
					return provider_only.fetch(input, init);
				},
			};
			await mount_collect(fake_site({ catalog: { '9000002': 9000103 } }), session_env(), unreachable_library);
			await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);
			await add_and_confirm();
			button_named(/^link to the existing record$/i)!.click();
			await flush(6);

			const panel = collect_panel()?.textContent ?? '';
			expect(panel).toContain('Couldn’t reach your library to check record 9000103. Nothing was linked.');
			expect(panel).not.toMatch(/isn’t published/);
			expect(root.textContent).not.toMatch(/linked to record|linked to your library copy/i);
		});

		it('FX-K2: a pick with no game link is never reported linked, even when the site matches a record', async () => {
			const provider_rows = lookup_env();
			const no_url: MediaLookupEnvironment = {
				fetch: async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
					const body = new URLSearchParams(String(init?.body ?? ''));
					if (body.get('source') === 'local' || body.has('id')) return provider_rows.fetch(input, init);
					lookup_bodies.push(body);
					return new Response(JSON.stringify({ results: [{ ...W2_ROW, url: '' }], kind: 'play', notConfigured: false }), {
						status: 200,
						headers: { 'Content-Type': 'application/json' },
					});
				},
			};
			// The site answers "match" whatever the game reference holds.
			const site = fake_site();
			const matching: FakeSite = {
				...site,
				fetch: (async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
					if (new URL(String(input), 'https://example.test').pathname !== '/wp-json/outpost/v1/collection') {
						return site.fetch(input, init);
					}
					await site.fetch(input, init);
					return new Response(JSON.stringify({ status: 'match', postId: 9000103 }), {
						status: 200,
						headers: { 'Content-Type': 'application/json' },
					});
				}) as typeof fetch,
			};
			await mount_collect(matching, session_env(), no_url);
			await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);
			expect(input_for('outpost-listen-target').value).toBe('');
			button_named(/^add to collection$/i)!.click();
			await flush(2);
			button_named(/^confirm$/i)!.click();
			await flush(6);
			expect(collect_panel()?.textContent ?? '').toContain('already in your collection as record 9000103');

			button_named(/^link to the existing record$/i)!.click();
			await flush(6);

			expect(collect_panel()?.textContent ?? '').toContain('This play has no game link yet. Nothing was linked.');
			expect(root.textContent).not.toMatch(/linked to record|linked to your library copy/i);
		});

		it('locks the game, the lookups and the session fields while a session retry waits, and hides add-to-collection', async () => {
			const failing: PlaySessionEnvironment = {
				fetch: async (_input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
					session_bodies.push(new URLSearchParams(String(init?.body ?? '')));
					return new Response(JSON.stringify({ code: 'x', message: 'Server says no.' }), { status: 500 });
				},
			};
			await mount_collect(fake_site(), failing);
			await lookup_and_pick('outpost-listen-play-media-lookup-query', 'Harbor Lights', 0);
			await add_player(0, 'Fixture Player A', '12');
			expect(collect_panel()).not.toBeNull();

			await review_and_post();
			expect(button_named(/save session details again/i)).toBeDefined();

			for (const id of [
				'outpost-listen-target',
				'outpost-listen-watch-title',
				'outpost-listen-library-media-lookup-query',
				'outpost-listen-play-media-lookup-query',
				'outpost-play-date',
				'outpost-play-minutes',
				'outpost-play-player-0-name',
				'outpost-play-player-0-score',
			]) {
				expect(input_for(id).disabled, id).toBe(true);
			}
			expect(button_named(/add player/i)?.disabled).toBe(true);
			expect(collect_panel()).toBeNull();
			expect(collection.writes()).toEqual([]);
		});
	});

});
