/**
 * The "Goes public" lines of the play review step.
 *
 * They're read from the Micropub properties and the play session that
 * Confirm sends, built by the same functions Confirm calls, so the list
 * can't fall behind a field the composer adds later: a property with no
 * wording here still shows, under its Micropub name.
 *
 * Players and scores never appear: they aren't in either input's public
 * part (the session's `players` stay private meta).
 */

import type { PlaySessionPayload } from './play-session';

/** Properties that travel with another line, or never show on the post. */
const FOLDED = new Set([
	// The play's kind, which the page shows as the post type.
	'pkiw-kind',
	// Shown inside the photo and cover lines.
	'mp-photo-alt',
	'mp-cover-image-alt',
	// Shown inside the relationship line.
	'mp-xfn-target',
	// Handled by the draft line.
	'post-status',
	// An SEO keyphrase saved for Yoast; never rendered on the post.
	'mp-yoast-focuskw',
]);

function text(value: unknown): string {
	if (Array.isArray(value)) return value.map(text).filter((v) => v !== '').join(', ');
	if (value === true) return 'yes';
	if (typeof value === 'string' || typeof value === 'number') return String(value);
	return '';
}

export function describe_public_play(
	properties: Record<string, unknown>,
	session: PlaySessionPayload | null,
	photoCount: number,
): string[] {
	const lines: string[] = [];
	const add = (label: string, value: unknown): void => {
		const shown = text(value).trim();
		if (shown !== '') lines.push(label + ': ' + shown);
	};

	if (properties['post-status'] === 'draft') {
		lines.push('Saved as a draft: nothing below publishes until you publish the post.');
	}

	for (const [key, value] of Object.entries(properties)) {
		if (FOLDED.has(key)) continue;
		switch (key) {
			case 'name':
				add('Title', value);
				break;
			case 'play-of':
				add('Game link', value);
				break;
			case 'content':
				add('Comment', value);
				break;
			case 'rating':
				add('Rating (of 5)', value);
				break;
			case 'author':
				add('By', value);
				break;
			case 'photo': {
				const alt = text(properties['mp-photo-alt']);
				add('Cover image, copied into your media library', text(value) + (alt ? ' (alt: ' + alt + ')' : ''));
				break;
			}
			case 'mp-cover-image': {
				const alt = text(properties['mp-cover-image-alt']);
				add('Cover image', text(value) + (alt ? ' (alt: ' + alt + ')' : ''));
				break;
			}
			case 'video':
				add('Video', value);
				break;
			case 'location':
				add('Location', value);
				break;
			case 'mp-place-name':
				add('Place', value);
				break;
			case 'category':
				add('Tags', value);
				break;
			case 'mp-categories':
				add('Categories', value);
				break;
			case 'mp-syndicate-to':
				add('Also posts to', value);
				break;
			case 'mp-xfn': {
				const target = text(properties['mp-xfn-target']);
				add('Your relationship' + (target ? ' to ' + target : '') + ' (XFN)', value);
				break;
			}
			case 'mp-slug':
				add('Web address slug', value);
				break;
			case 'mp-post-format':
				add('Post format', value);
				break;
			case 'pkiw-promote':
				if (value === true) lines.push('Shown on your main blog archive, not only the plays stream');
				break;
			case 'p-publication':
				add('Publication', value);
				break;
			case 'mp-rss-chat-routing':
				add('rss.chat routing', value);
				break;
			default:
				add(key, value);
		}
	}

	if (photoCount > 0) {
		lines.push(
			String(photoCount) +
				(photoCount === 1 ? ' photo' : ' photos') +
				', with the alt text you wrote, copied into your media library',
		);
	}

	if (session) {
		const game = session.game;
		if (game.catalog_post_id !== null) {
			lines.push('Your library: linked to your library copy, which shows you own this game');
		}
		add('Game year', game.year);
		add('Game cover, saved with the game reference', game.cover_url);
		add('Date played', session.date);
		if (session.minutes !== null) add('Minutes played', session.minutes);
		add('Session label', session.label);
	}

	return lines;
}
