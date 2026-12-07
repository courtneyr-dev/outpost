import { describe, it, expect } from 'vitest';
import { describe_public_play } from './play-review';
import type { PlaySessionPayload } from './play-session';

const W1_URL = 'https://boardgamegeek.com/boardgame/9000001';
const COVER = 'https://images.example.test/harbor-lights.jpg';

function session(overrides: Partial<PlaySessionPayload> = {}): PlaySessionPayload {
	return {
		game: { url: W1_URL, title: 'Harbor Lights', year: '1998', cover_url: COVER, picked: true, catalog_post_id: 9000101 },
		date: '2026-12-06',
		minutes: 45,
		label: 'Evening session',
		players: [{ name: 'Fixture Player A', score: '73' }],
		...overrides,
	};
}

describe('describe_public_play', () => {
	it('lists the location, place, cross-posts, relationship, tags and cover that Micropub publishes', () => {
		const lines = describe_public_play(
			{
				'play-of': W1_URL,
				name: 'Harbor Lights',
				'pkiw-kind': 'play',
				photo: COVER,
				location: 'geo:47.60621,-122.33207',
				'mp-place-name': 'Fixture Game Cafe',
				category: ['boardgames', 'friday'],
				'mp-syndicate-to': ['https://social.example.test/@fixture'],
				'mp-xfn': ['friend', 'met'],
				'mp-xfn-target': W1_URL,
			},
			null,
			0,
		);
		const text = lines.join('\n');

		expect(text).toContain('Game link: ' + W1_URL);
		expect(text).toContain('Title: Harbor Lights');
		expect(text).toContain('Location: geo:47.60621,-122.33207');
		expect(text).toContain('Place: Fixture Game Cafe');
		expect(text).toContain('Tags: boardgames, friday');
		expect(text).toContain('Also posts to: https://social.example.test/@fixture');
		expect(text).toMatch(/relationship to .*9000001 \(XFN\): friend, met/);
		expect(text).toMatch(/cover image, copied into your media library: .*harbor-lights\.jpg/i);
		expect(text).not.toContain('pkiw-kind');
	});

	it('lists the game reference fields that Post Kinds exposes: library link, year, cover and session fields', () => {
		const text = describe_public_play({ name: 'Harbor Lights' }, session(), 0).join('\n');

		expect(text).toMatch(/your library/i);
		expect(text).toContain('Game year: 1998');
		expect(text).toContain(COVER);
		expect(text).toContain('Date played: 2026-12-06');
		expect(text).toContain('Minutes played: 45');
		expect(text).toContain('Session label: Evening session');
	});

	it('never lists players or scores', () => {
		const text = describe_public_play({ name: 'Harbor Lights' }, session(), 0).join('\n');
		expect(text).not.toContain('Fixture Player A');
		expect(text).not.toContain('73');
	});

	it('shows a property it has no wording for under its Micropub name', () => {
		const text = describe_public_play({ name: 'Harbor Lights', 'mp-new-field': 'shown anyway' }, null, 0).join('\n');
		expect(text).toContain('mp-new-field: shown anyway');
	});

	it('counts attached photos and says a draft publishes nothing yet', () => {
		const lines = describe_public_play({ 'post-status': 'draft', name: 'Harbor Lights' }, null, 2);
		expect(lines[0]).toMatch(/draft/i);
		expect(lines.join('\n')).toMatch(/2 photos/);
	});
});
