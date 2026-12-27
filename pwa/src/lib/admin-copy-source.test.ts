/**
 * The "Copy source" button on the Outpost admin page.
 *
 * Runs the script that ships, lifted out of Outpost_Admin_Page::inline_js()
 * in includes/class-admin-page.php.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterAll, beforeAll, beforeEach, afterEach, describe, expect, it, vi } from 'vitest';

function admin_script(): string {
	const php = readFileSync(resolve(__dirname, '../../../includes/class-admin-page.php'), 'utf8');
	const start = php.indexOf("return '", php.indexOf('function inline_js(): string {')) + "return '".length;
	return php
		.slice(start, php.indexOf("';\n\t}", start))
		.replace(/' \. esc_js\( __\( 'Copied!', 'outpost-mobile-publishing' \) \) \. '/g, 'Copied!');
}

function button(id: string): HTMLButtonElement {
	return document.querySelector(`[data-outpost-copy-source="${id}"]`) as HTMLButtonElement;
}

describe('Copy source on the admin page', () => {
	beforeAll(() => {
		// One listener on the document, as on the real page.
		new Function(admin_script())();
	});

	beforeEach(() => {
		vi.useFakeTimers();
		vi.stubGlobal('navigator', { clipboard: { writeText: (): Promise<void> => Promise.resolve() } });
		document.body.innerHTML = ['like', 'reply']
			.map((id) => `<button data-outpost-copy-source="${id}">Copy source</button><textarea id="${id}">x</textarea>`)
			.join('');
	});

	afterEach(() => {
		vi.useRealTimers();
		vi.unstubAllGlobals();
	});

	afterAll(() => {
		document.body.innerHTML = '';
	});

	it('says Copied! and then goes back to its label', async () => {
		button('like').click();
		await vi.advanceTimersByTimeAsync(0);
		expect(button('like').textContent).toBe('Copied!');
		await vi.advanceTimersByTimeAsync(1500);
		expect(button('like').textContent).toBe('Copy source');
	});

	it('goes back to its label after a second click within 1.5 seconds', async () => {
		button('like').click();
		await vi.advanceTimersByTimeAsync(1000);
		button('like').click();
		// The second click starts the 1.5 seconds again.
		await vi.advanceTimersByTimeAsync(1000);
		expect(button('like').textContent).toBe('Copied!');
		await vi.advanceTimersByTimeAsync(5000);
		expect(button('like').textContent).toBe('Copy source');
	});

	it('tracks each button on its own', async () => {
		button('like').click();
		await vi.advanceTimersByTimeAsync(1000);
		button('reply').click();
		await vi.advanceTimersByTimeAsync(500);
		expect(button('like').textContent).toBe('Copy source');
		expect(button('reply').textContent).toBe('Copied!');
		await vi.advanceTimersByTimeAsync(1000);
		expect(button('reply').textContent).toBe('Copy source');
	});
});
