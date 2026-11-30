import { expect, test, type Page } from '@playwright/test';

/**
 * wp-admin accessibility checks for the Outpost home and Appearance screens:
 * every control has a programmatic label, and a rejected Appearance save
 * keeps what was typed, names the field by its label and puts focus on it.
 *
 * Signs in as an administrator: admin/password on wp-env, or WP_ADMIN_USER
 * and WP_ADMIN_PASS for another site at OUTPOST_E2E_BASE_URL.
 */

const USER = process.env.WP_ADMIN_USER ?? 'admin';
const PASS = process.env.WP_ADMIN_PASS ?? 'password';

async function login(page: Page): Promise<void> {
	await page.goto('/wp-login.php', { waitUntil: 'load' });
	// wp-login.php focuses and selects the username field on a timer.
	await page.waitForTimeout(300);
	await page.fill('#user_login', USER);
	await page.fill('#user_pass', PASS);
	await page.click('#wp-submit');
	await page.waitForURL('**/wp-admin/**');
}

async function open(page: Page, path: string): Promise<void> {
	const response = await page.goto(path);
	expect(response?.status(), `${path} loads`).toBe(200);
	await expect(page.locator('#wpbody-content h1').first()).toBeVisible();
}

/**
 * Contrast of an element's text over the color painted behind it: every
 * translucent background and ancestor opacity is composited, and a
 * background image or gradient fails the check instead of being guessed.
 */
async function paintedContrast(page: Page, selector: string): Promise<number> {
	return page.locator(selector).evaluate((el) => {
		const view = el.ownerDocument.defaultView as Window;
		const parse = (value: string): number[] => {
			const ctx = el.ownerDocument
				.createElement('canvas')
				.getContext('2d') as CanvasRenderingContext2D;
			ctx.fillStyle = '#000';
			ctx.fillStyle = value;
			ctx.fillRect(0, 0, 1, 1);
			const d = ctx.getImageData(0, 0, 1, 1).data;
			return [d[0] ?? 0, d[1] ?? 0, d[2] ?? 0, (d[3] ?? 0) / 255];
		};
		const over = (top: number[], below: number[]): number[] =>
			[0, 1, 2]
				.map(
					(i) =>
						(top[i] ?? 0) * (top[3] ?? 0) +
						(below[i] ?? 0) * (1 - (top[3] ?? 0))
				)
				.concat(1);
		const mix = (a: number[], b: number[], t: number): number[] =>
			a.map((c, i) => c * (1 - t) + (b[i] ?? 0) * t);
		const chain: Element[] = [];
		for (let node: Element | null = el; node; node = node.parentElement) {
			chain.unshift(node);
		}
		const paint = (
			i: number,
			below: number[],
			withText: boolean
		): number[] => {
			const node = chain[i];
			if (!node) {
				return withText
					? over(parse(view.getComputedStyle(el).color), below)
					: below;
			}
			const style = view.getComputedStyle(node);
			if (style.backgroundImage !== 'none') {
				throw new Error(`Background image on ${node.tagName}`);
			}
			const inside = over(parse(style.backgroundColor), below);
			return mix(
				below,
				paint(i + 1, inside, withText),
				parseFloat(style.opacity)
			);
		};
		const lum = (c: number[]): number =>
			[0, 1, 2]
				.map((i) => (c[i] ?? 0) / 255)
				.map((v) =>
					v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4
				)
				.reduce(
					(sum, v, i) => sum + v * ([0.2126, 0.7152, 0.0722][i] ?? 0),
					0
				);
		const a = lum(paint(0, [255, 255, 255, 1], true));
		const b = lum(paint(0, [255, 255, 255, 1], false));
		return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
	});
}

test.beforeEach(async ({ page }) => {
	await login(page);
});

test('Outpost home: composer defaults and bookmarklet sources have labels', async ({
	page,
}) => {
	await open(page, '/wp-admin/admin.php?page=outpost');

	await expect(
		page.getByLabel('Default Post variant', { exact: true })
	).toHaveAttribute('id', 'default_post_variant');
	await expect(
		page.getByLabel('Default tags', { exact: true })
	).toHaveAttribute('id', 'default_tags');

	const sources = page.locator('textarea[id^="outpost-bookmarklet-source-"]');
	const count = await sources.count();
	expect(count).toBe(4);
	for (let i = 0; i < count; i++) {
		// Each source sits in a closed "Show source" disclosure; open it
		// from the keyboard the way a user reaches the textarea.
		const summary = page
			.locator('.outpost-admin__bookmarklet-details summary')
			.nth(i);
		await summary.focus();
		await page.keyboard.press('Enter');
		await expect(sources.nth(i), `textarea ${i}`).toBeVisible();
		await expect(sources.nth(i), `textarea ${i}`).toHaveAccessibleName(
			/^Bookmarklet source: \S/
		);
	}
});

test('Outpost Appearance: a rejected color keeps the input, names the field and takes focus', async ({
	page,
}) => {
	await open(page, '/wp-admin/admin.php?page=outpost-appearance');

	const bg = page.locator('#outpost-color-night-bg');
	const text = page.locator('#outpost-color-day-text');
	await text.fill('#123456');
	await bg.fill('banana');
	await bg.press('Enter');
	await page.waitForURL(/notice=error/);

	await expect(bg).toHaveValue('banana');
	await expect(text).toHaveValue('#123456');
	await expect(bg).toBeFocused();
	await expect(bg).toHaveAttribute('aria-invalid', 'true');
	await expect(bg).toHaveAccessibleDescription(/Background, Night mode/);
	await expect(page.locator('.notice-error')).not.toContainText('for bg');
	await expect(
		page.locator('.notice-error a[href="#outpost-color-night-bg"]')
	).toBeVisible();
	expect(
		await paintedContrast(page, '#outpost-color-night-bg-error')
	).toBeGreaterThanOrEqual(4.5);

	// A fresh visit shows the stored values, not the rejected ones.
	await open(page, '/wp-admin/admin.php?page=outpost-appearance');
	await expect(page.locator('#outpost-color-night-bg')).not.toHaveValue(
		'banana'
	);
	await expect(page.locator('[aria-invalid="true"]')).toHaveCount(0);
});

const APPEARANCE = '/wp-admin/admin.php?page=outpost-appearance';

/** Put the fields these tests touch back to inherited values. */
async function resetAppearance(page: Page): Promise<void> {
	await open(page, APPEARANCE);
	for (const id of [
		'#outpost-color-day-text',
		'#outpost-color-night-text',
		'#outpost-color-night-bg',
	]) {
		await page.locator(id).fill('');
	}
	for (const box of await page
		.locator('input[name^="bypass_contrast_row["]')
		.all()) {
		await box.uncheck();
	}
	await page.locator('#outpost-color-night-bg').press('Enter');
	await page.waitForURL(/notice=saved/);
}

/**
 * Submit the Appearance form from `page` and hold the error redirect, as
 * if this tab hadn't followed it yet. Returns the redirect URL.
 */
async function submitAndHold(page: Page): Promise<string> {
	let held = '';
	await page.route('**/wp-admin/admin-post.php', async (route) => {
		const response = await route.fetch({ maxRedirects: 0 });
		held = new URL(
			response.headers()['location'] ?? '',
			route.request().url()
		).toString();
		await route.fulfill({
			status: 200,
			contentType: 'text/plain',
			body: 'Held for the test.',
		});
	});
	await page.locator('#outpost-color-night-bg').press('Enter');
	await expect.poll(() => held).toContain('notice=error');
	await page.unroute('**/wp-admin/admin-post.php');
	return held;
}

/** Save colors in a second tab of the same session. */
async function saveInAnotherTab(
	page: Page,
	colors: Record<string, string>
): Promise<void> {
	const tab = await page.context().newPage();
	await open(tab, APPEARANCE);
	for (const [id, value] of Object.entries(colors)) {
		await tab.locator(id).fill(value);
	}
	await tab.locator('#outpost-color-night-bg').press('Enter');
	await tab.waitForURL(/notice=saved/);
	await tab.close();
}

test('Outpost Appearance: the color the error suggests saves', async ({
	page,
}) => {
	await open(page, APPEARANCE);
	const bg = page.locator('#outpost-color-night-bg');
	await bg.fill('banana');
	await bg.press('Enter');
	await page.waitForURL(/notice=error/);

	const message =
		(await page.locator('#outpost-color-night-bg-error').textContent()) ??
		'';
	const suggestions =
		message.match(/#[0-9a-fA-F]{3,8}\b|rgba?\([^)]*\)/g) ?? [];
	expect(suggestions.length, message).toBeGreaterThan(0);

	try {
		for (const suggestion of suggestions) {
			await bg.fill(suggestion);
			await bg.press('Enter');
			await page.waitForURL(/notice=(saved|error)/);
			expect(page.url(), `${suggestion} saves`).toContain('notice=saved');
			await expect(page.locator('#outpost-color-night-bg')).toHaveValue(
				suggestion
			);
		}
	} finally {
		await resetAppearance(page);
	}
});

test('Outpost Appearance: a rejected save keeps the "Override anyway" choice', async ({
	page,
}) => {
	await open(page, APPEARANCE);
	// A light day text color gets auto-adjusted, which shows the checkbox.
	await page.locator('#outpost-color-day-text').fill('#cccccc');
	await page.locator('#outpost-color-day-text').press('Enter');
	await page.waitForURL(/notice=saved/);

	try {
		const bypass = page.locator(
			'input[name="bypass_contrast_row[day__text]"]'
		);
		await expect(bypass).toHaveCount(1);
		await bypass.check();
		const bg = page.locator('#outpost-color-night-bg');
		await bg.fill('banana');
		await bg.press('Enter');
		await page.waitForURL(/notice=error/);

		await expect(
			page.locator('input[name="bypass_contrast_row[day__text]"]')
		).toBeChecked();
		await expect(page.locator('#outpost-color-night-bg')).toHaveValue(
			'banana'
		);
	} finally {
		await resetAppearance(page);
	}
});

test('Outpost Appearance: two tabs that both fail each get their own values back', async ({
	page,
}) => {
	await open(page, APPEARANCE);
	const form = page.locator('form.outpost-appearance-form');
	const fields: Record<string, string> = {
		action: (await form.locator('input[name="action"]').inputValue()) ?? '',
		outpost_appearance_nonce:
			(await form
				.locator('input[name="outpost_appearance_nonce"]')
				.inputValue()) ?? '',
	};

	// Post both before following either redirect, as two tabs would.
	const locations: string[] = [];
	for (const value of ['banana-a', 'banana-b']) {
		const response = await page.request.post('/wp-admin/admin-post.php', {
			form: { ...fields, 'colors_night[bg]': value },
			maxRedirects: 0,
		});
		expect(response.status()).toBe(302);
		locations.push(response.headers()['location'] ?? '');
	}

	for (const [i, value] of ['banana-a', 'banana-b'].entries()) {
		await page.goto(locations[i] ?? '');
		await expect(
			page.locator('#outpost-color-night-bg'),
			`tab ${i + 1}`
		).toHaveValue(value);
		await expect(page.locator('#outpost-color-night-bg')).toHaveAttribute(
			'aria-invalid',
			'true'
		);
	}
});

test('Outpost Appearance: a checked override survives another tab saving first', async ({
	page,
	context,
}) => {
	await open(page, APPEARANCE);
	await page.locator('#outpost-color-day-text').fill('#cccccc');
	await page.locator('#outpost-color-day-text').press('Enter');
	await page.waitForURL(/notice=saved/);

	try {
		// Tab 1: check the override, enter an invalid night background, and
		// submit, but hold the error redirect.
		await page.locator('#outpost-color-day-text').fill('#cccccc');
		await page
			.locator('input[name="bypass_contrast_row[day__text]"]')
			.check();
		await page.locator('#outpost-color-night-bg').fill('banana');
		let held = '';
		await page.route('**/wp-admin/admin-post.php', async (route) => {
			const response = await route.fetch({ maxRedirects: 0 });
			held = new URL(
				response.headers()['location'] ?? '',
				route.request().url()
			).toString();
			await route.fulfill({
				status: 200,
				contentType: 'text/plain',
				body: 'Held for the test.',
			});
		});
		await page.locator('#outpost-color-night-bg').press('Enter');
		await expect.poll(() => held).toContain('notice=error');
		await page.unroute('**/wp-admin/admin-post.php');

		// Tab 2 saves a contrast-safe text color first.
		const tab2 = await context.newPage();
		await open(tab2, APPEARANCE);
		await tab2.locator('#outpost-color-day-text').fill('#123456');
		await tab2.locator('#outpost-color-day-text').press('Enter');
		await tab2.waitForURL(/notice=saved/);
		await expect(tab2.locator('#outpost-color-day-text')).toHaveValue(
			'#123456'
		);
		await tab2.close();

		// Tab 1 follows its redirect: the override is there and checked.
		await page.goto(held);
		const bypass = page.locator(
			'input[name="bypass_contrast_row[day__text]"]'
		);
		await expect(bypass).toBeChecked();
		await expect(page.locator('#outpost-color-day-text')).toHaveValue(
			'#cccccc'
		);

		// Tab 1 corrects the background and retries; the override applies,
		// so the stored text stays #cccccc instead of being adjusted.
		await page.locator('#outpost-color-night-bg').fill('#1e1838');
		await page.locator('#outpost-color-night-bg').press('Enter');
		await page.waitForURL(/notice=saved/);
		await expect(page.locator('#outpost-color-day-text')).toHaveValue(
			'#cccccc'
		);
		// With the override stored, the Day text row shows no adjustment.
		await expect(
			page.locator(
				'tr:has(#outpost-color-day-text) .outpost-appearance-warning'
			)
		).toHaveCount(0);
	} finally {
		await open(page, APPEARANCE);
		await page.locator('#outpost-color-day-text').fill('');
		await page.locator('#outpost-color-night-bg').fill('');
		const bypass = page.locator(
			'input[name="bypass_contrast_row[day__text]"]'
		);
		if ((await bypass.count()) > 0) {
			await bypass.uncheck();
		}
		await page.locator('#outpost-color-night-bg').press('Enter');
		await page.waitForURL(/notice=saved/);
	}
});

test('Outpost Appearance: Day and Night override boxes each restore their own choice', async ({
	page,
}) => {
	await open(page, APPEARANCE);
	await page.locator('#outpost-color-day-text').fill('#cccccc');
	await page.locator('#outpost-color-night-text').fill('#444444');
	await page.locator('#outpost-color-night-text').press('Enter');
	await page.waitForURL(/notice=saved/);

	try {
		// Each row's own box, whatever the form names it.
		const day = page.locator(
			'tr:has(#outpost-color-day-text) input[type="checkbox"]'
		);
		const night = page.locator(
			'tr:has(#outpost-color-night-text) input[type="checkbox"]'
		);
		await expect(day).toHaveCount(1);
		await expect(night).toHaveCount(1);

		// Tab 1: retype both Text colors (a saved low-contrast color comes
		// back as its adjusted value), check Day, leave Night unchecked, and
		// enter an invalid background.
		await page.locator('#outpost-color-day-text').fill('#cccccc');
		await page.locator('#outpost-color-night-text').fill('#444444');
		await day.check();
		await night.uncheck();
		await page.locator('#outpost-color-night-bg').fill('banana');
		const held = await submitAndHold(page);

		// Tab 2 saves contrast-safe Text colors in both modes.
		await saveInAnotherTab(page, {
			'#outpost-color-day-text': '#123456',
			'#outpost-color-night-text': '#eeeeee',
		});

		await page.goto(held);
		await expect(day).toBeChecked();
		await expect(night).not.toBeChecked();

		// Retry with Day cleared and unchecked, Night still unchecked: no
		// override saves, so the Night text is contrast-adjusted again.
		await page.locator('#outpost-color-day-text').fill('');
		await day.uncheck();
		await page.locator('#outpost-color-night-bg').fill('');
		await page.locator('#outpost-color-night-bg').press('Enter');
		await page.waitForURL(/notice=saved/);
		await expect(
			page.locator(
				'tr:has(#outpost-color-night-text) .outpost-appearance-warning'
			)
		).toContainText('Contrast adjustment applied.');
		await expect(night).not.toBeChecked();
	} finally {
		await resetAppearance(page);
	}
});

test("Outpost Appearance: a restored row shows figures for its own color, not another tab's", async ({
	page,
}) => {
	await open(page, APPEARANCE);
	await page.locator('#outpost-color-day-text').fill('#cccccc');
	await page.locator('#outpost-color-day-text').press('Enter');
	await page.waitForURL(/notice=saved/);

	try {
		await page.locator('#outpost-color-day-text').fill('#cccccc');
		await page.locator('#outpost-color-night-bg').fill('banana');
		const held = await submitAndHold(page);
		await saveInAnotherTab(page, { '#outpost-color-day-text': '#aaaaaa' });

		await page.goto(held);
		const warning = page.locator(
			'tr:has(#outpost-color-day-text) .outpost-appearance-warning'
		);
		await expect(page.locator('#outpost-color-day-text')).toHaveValue(
			'#cccccc'
		);
		await expect(warning).toContainText('#cccccc rendered at');
		await expect(warning).not.toContainText('#aaaaaa');
	} finally {
		await resetAppearance(page);
	}
});
