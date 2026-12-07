import type { PlayPlayer } from '../lib/play-session';

/**
 * Session fields and the review step for the Play and Game composers.
 *
 * Both render inside ListenMode's form, so every button is `type="button"`
 * except Review's confirm, which submits the form.
 *
 * Players and scores are private: Outpost sends them only to
 * `outpost/v1/play-session`, which stores them as Post Kinds'
 * `_pkiw_play_players` meta. Post Kinds strips that meta from REST for
 * anyone who can't edit the post, and no template renders it.
 *
 * Hard Contract: structural CSS only; the theme owns paint.
 */

export interface PlaySessionFieldsProps {
	date: string;
	minutes: string;
	label: string;
	players: PlayPlayer[];
	disabled?: boolean;
	onDate: (value: string) => void;
	onMinutes: (value: string) => void;
	onLabel: (value: string) => void;
	/** Takes an updater, so two edits before a re-render both land. */
	onPlayers: (update: (previous: PlayPlayer[]) => PlayPlayer[]) => void;
}

export function PlaySessionFields({
	date,
	minutes,
	label,
	players,
	disabled,
	onDate,
	onMinutes,
	onLabel,
	onPlayers,
}: PlaySessionFieldsProps) {
	const update = (index: number, field: keyof PlayPlayer, value: string): void => {
		onPlayers((previous) => previous.map((p, i) => (i === index ? { ...p, [field]: value } : p)));
	};

	return (
		<fieldset class="outpost-play-session">
			<legend class="outpost-label">Session (optional)</legend>

			<label class="outpost-label" for="outpost-play-date">
				Date played
			</label>
			<input
				id="outpost-play-date"
				class="outpost-input"
				type="date"
				value={date}
				onInput={(event): void => onDate((event.target as HTMLInputElement).value)}
				disabled={disabled}
			/>

			<label class="outpost-label" for="outpost-play-minutes">
				Minutes played
			</label>
			<input
				id="outpost-play-minutes"
				class="outpost-input"
				// Text, not number: a number input empties "1.5" or "soon" before
				// validation can name the problem.
				type="text"
				inputMode="numeric"
				pattern="[0-9]*"
				value={minutes}
				onInput={(event): void => onMinutes((event.target as HTMLInputElement).value)}
				disabled={disabled}
			/>

			<label class="outpost-label" for="outpost-play-label">
				Session label
			</label>
			<input
				id="outpost-play-label"
				class="outpost-input"
				type="text"
				value={label}
				maxLength={200}
				onInput={(event): void => onLabel((event.target as HTMLInputElement).value)}
				placeholder="e.g., Campaign night 3"
				disabled={disabled}
			/>

			<p class="outpost-hint" id="outpost-play-players-hint">
				Players and scores stay private. Only people who can edit this post see them.
			</p>
			<ul class="outpost-play-session__players" aria-describedby="outpost-play-players-hint">
				{players.map((player, index) => {
					const n = String(index + 1);
					const id = `outpost-play-player-${String(index)}`;
					return (
						<li key={index} class="outpost-play-session__player">
							<label class="outpost-label" for={`${id}-name`}>
								Player {n} name
							</label>
							<input
								id={`${id}-name`}
								class="outpost-input"
								type="text"
								value={player.name}
								maxLength={200}
								autoComplete="off"
								onInput={(event): void => update(index, 'name', (event.target as HTMLInputElement).value)}
								disabled={disabled}
							/>
							<label class="outpost-label" for={`${id}-score`}>
								Player {n} score
							</label>
							<input
								id={`${id}-score`}
								class="outpost-input"
								type="text"
								value={player.score}
								maxLength={200}
								autoComplete="off"
								onInput={(event): void => update(index, 'score', (event.target as HTMLInputElement).value)}
								disabled={disabled}
							/>
							<button
								type="button"
								class="outpost-button outpost-button--secondary"
								onClick={(): void => onPlayers((previous) => previous.filter((_, i) => i !== index))}
								disabled={disabled}
							>
								Remove player {n}
							</button>
						</li>
					);
				})}
			</ul>
			<button
				type="button"
				class="outpost-button outpost-button--secondary"
				onClick={(): void => onPlayers((previous) => [...previous, { name: '', score: '' }])}
				disabled={disabled || players.length >= 20}
			>
				Add player
			</button>
		</fieldset>
	);
}

export interface PlayReviewProps {
	/** Lines that publish with the post, already worded. */
	publicItems: string[];
	players: PlayPlayer[];
	confirmLabel: string;
	busy?: boolean;
	onEdit: () => void;
}

/**
 * What goes public and what stays private, shown before the play posts.
 * ListenMode builds the public lines with `describe_public_play()` from the
 * same Micropub properties and session payload Confirm sends.
 */
export function PlayReview({ publicItems, players, confirmLabel, busy, onEdit }: PlayReviewProps) {
	const named = players.filter((p) => p.name.trim() !== '' || p.score.trim() !== '');
	return (
		<section class="outpost-play-review" aria-labelledby="outpost-play-review-title">
			<h3 id="outpost-play-review-title" class="outpost-label">
				Review before posting
			</h3>

			<h4 class="outpost-label">Goes public</h4>
			<ul class="outpost-play-review__public">
				{publicItems.map((item) => (
					<li key={item}>{item}</li>
				))}
			</ul>

			<h4 class="outpost-label">Stays private</h4>
			<ul class="outpost-play-review__private">
				{named.length === 0 ? (
					<li>No players added.</li>
				) : (
					named.map((p, i) => (
						<li key={i}>
							{p.name.trim() || 'Unnamed player'}
							{p.score.trim() ? ` — score ${p.score.trim()}` : ''}
						</li>
					))
				)}
			</ul>
			<p class="outpost-hint">
				Player names and scores are saved to the post for people who can edit it. They never
				appear on the published page.
			</p>

			<div class="outpost-form-actions">
				<button type="button" class="outpost-button outpost-button--secondary" onClick={onEdit} disabled={busy}>
					Edit
				</button>
				<button type="submit" class="outpost-button" disabled={busy}>
					{confirmLabel}
				</button>
			</div>
		</section>
	);
}
