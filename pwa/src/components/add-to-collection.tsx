import { useEffect, useRef, useState } from 'preact/hooks';
import {
	client_uuid_for,
	collect_request,
	collection_status,
	CollectionError,
	type CollectGame,
	type CollectionEnvironment,
} from '../lib/collection';
import { collect_or_queue } from '../lib/collect-or-queue';
import type { OfflineQueueEnvironment } from '../lib/offline-queue';

/**
 * Add a game to the Games Collector catalog, through Post Kinds.
 *
 * The flow: Outpost asks the site whether a write could run (Post Kinds'
 * gates: its opt-in setting, Games Collector 2.0.0, the person's permission).
 * A closed gate shows its reason and the flow sends nothing. Otherwise the
 * person taps "Add to collection", then confirms. The confirm makes the
 * client UUID, once per game in this activity, and keeps it in the tab's
 * sessionStorage; every later send for that game (a second tap, an offline
 * replay, a retry after Post Kinds is busy, a reload) reuses it, so the site
 * creates one draft.
 *
 * When the work is already in the catalog, nothing is written. With an
 * `onLink` handler the flow offers "Link to the existing record" first;
 * without one it offers no link. "Linked" shows only when the handler says
 * the link took; otherwise its reason shows and the link button goes. A
 * second copy needs its own confirmation (contract decision D4).
 *
 * Lives inside a composer form, so every button is `type="button"`. The
 * status line stays mounted and toggles its text, for VoiceOver.
 *
 * Hard Contract: structural markup only; paint comes from `var(--outpost-*)`.
 */

export interface AddToCollectionProps {
	/** The game to add, as the host composer holds it. Null renders nothing. */
	game: CollectGame | null;
	/** Signed-in "me" URL; owns a queued write. */
	me: string;
	accessToken: string;
	/**
	 * Links the existing record instead of adding a copy. Resolves null when
	 * the activity now points at the record, or with the reason it doesn't.
	 * Without it, no link is offered.
	 */
	onLink?: (postId: number) => Promise<string | null>;
	/** The host's activity key, so a UUID belongs to (activity, game). */
	activityKey?: string;
	/** Locks every button, for example while the host composer posts. */
	disabled?: boolean;
	env?: CollectionEnvironment;
	queueEnv?: OfflineQueueEnvironment;
}

type State =
	| { kind: 'checking' }
	| { kind: 'unavailable'; message: string }
	| { kind: 'ready'; offline: boolean }
	| { kind: 'confirm' }
	| { kind: 'sending' }
	| { kind: 'added'; postId: number; existing: boolean }
	| { kind: 'queued' }
	| { kind: 'match'; postId: number }
	| { kind: 'confirm-copy'; postId: number }
	| { kind: 'linking'; postId: number }
	| { kind: 'linked'; postId: number }
	| { kind: 'link-failed'; postId: number; message: string }
	| { kind: 'error'; message: string; newCopy: boolean };

function game_key(game: CollectGame): string {
	return JSON.stringify([game.title, game.gameRef, game.facts ?? {}]);
}

export function AddToCollection({
	game,
	me,
	accessToken,
	onLink,
	activityKey = '',
	disabled = false,
	env,
	queueEnv,
}: AddToCollectionProps) {
	const [state, setState] = useState<State>({ kind: 'checking' });
	const sending = useRef(false);
	const key = game ? game_key(game) : '';

	useEffect(() => {
		if (!game) return undefined;
		let current = true;
		setState({ kind: 'checking' });
		collection_status(accessToken, env)
			.then((status) => {
				if (!current) return;
				setState(status.available ? { kind: 'ready', offline: false } : { kind: 'unavailable', message: status.message });
			})
			.catch((err: unknown) => {
				if (!current) return;
				if (err instanceof CollectionError && err.code === 'fetch_failed') {
					setState({ kind: 'ready', offline: true });
					return;
				}
				setState({ kind: 'unavailable', message: err instanceof Error ? err.message : 'Could not check the collection.' });
			});
		return (): void => {
			current = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- `key` covers every field of `game`.
	}, [key, accessToken]);

	if (!game) return null;

	const send = async (newCopy: boolean): Promise<void> => {
		if (sending.current) return;
		sending.current = true;
		const request = collect_request(game, client_uuid_for(me, activityKey, game, env ?? {}), newCopy);
		setState({ kind: 'sending' });
		try {
			const result = await collect_or_queue({ request, me, accessToken }, env, queueEnv);
			if (result.status === 'queued') setState({ kind: 'queued' });
			else if (result.status === 'match') setState({ kind: 'match', postId: result.postId });
			else setState({ kind: 'added', postId: result.postId, existing: result.status === 'existing' });
		} catch (err) {
			setState({ kind: 'error', message: err instanceof Error ? err.message : 'Adding the game failed.', newCopy });
		} finally {
			sending.current = false;
		}
	};

	const link = async (postId: number): Promise<void> => {
		if (!onLink || sending.current) return;
		sending.current = true;
		setState({ kind: 'linking', postId });
		let reason: string | null;
		try {
			reason = await onLink(postId);
		} catch {
			reason = `Couldn't link record ${String(postId)}. Nothing was linked.`;
		} finally {
			sending.current = false;
		}
		setState(reason === null ? { kind: 'linked', postId } : { kind: 'link-failed', postId, message: reason });
	};

	const title = game.title;
	const message = ((): string => {
		switch (state.kind) {
			case 'checking':
				return 'Checking whether games can be added to your collection…';
			case 'unavailable':
				return state.message;
			case 'ready':
				return state.offline ? "You're offline. Confirming saves this for when you're back online." : '';
			case 'confirm':
				return `Add “${title}” to your collection as a draft?`;
			case 'sending':
				return 'Adding…';
			case 'added':
				return state.existing
					? `Already added: “${title}” is draft record ${String(state.postId)}.`
					: `Added “${title}” to your collection as draft record ${String(state.postId)}.`;
			case 'queued':
				return `Saved. “${title}” will be added when you're back online.`;
			case 'match':
				return `“${title}” is already in your collection as record ${String(state.postId)}. Nothing was added.`;
			case 'confirm-copy':
				return `Add a second copy of “${title}”? Your collection will list it twice.`;
			case 'linking':
				return `Linking to record ${String(state.postId)}…`;
			case 'linked':
				return `Linked to record ${String(state.postId)}.`;
			case 'link-failed':
				return state.message;
			case 'error':
				return state.message;
		}
	})();

	return (
		<div class="outpost-add-to-collection">
			<p class="outpost-add-to-collection__status" data-g25-planted-fault="no live region">
				{message}
			</p>
			{state.kind === 'ready' && (
				<button
					class="outpost-button outpost-button--secondary"
					type="button"
					disabled={disabled}
					onClick={(): void => setState({ kind: 'confirm' })}
				>
					Add to collection
				</button>
			)}
			{state.kind === 'confirm' && (
				<div class="outpost-add-to-collection__actions">
					<button class="outpost-button" type="button" disabled={disabled} onClick={(): void => void send(false)}>
						Confirm
					</button>
					<button
						class="outpost-button outpost-button--secondary"
						type="button"
						disabled={disabled}
						onClick={(): void => setState({ kind: 'ready', offline: false })}
					>
						Cancel
					</button>
				</div>
			)}
			{state.kind === 'match' && (
				<div class="outpost-add-to-collection__actions">
					{onLink && (
						<button
							class="outpost-button"
							type="button"
							disabled={disabled}
							onClick={(): void => void link(state.postId)}
						>
							Link to the existing record
						</button>
					)}
					<button
						class="outpost-button outpost-button--secondary"
						type="button"
						disabled={disabled}
						onClick={(): void => setState({ kind: 'confirm-copy', postId: state.postId })}
					>
						Add a new copy
					</button>
				</div>
			)}
			{state.kind === 'link-failed' && (
				<button
					class="outpost-button outpost-button--secondary"
					type="button"
					disabled={disabled}
					onClick={(): void => setState({ kind: 'confirm-copy', postId: state.postId })}
				>
					Add a new copy
				</button>
			)}
			{state.kind === 'confirm-copy' && (
				<div class="outpost-add-to-collection__actions">
					<button class="outpost-button" type="button" disabled={disabled} onClick={(): void => void send(true)}>
						Confirm new copy
					</button>
					<button
						class="outpost-button outpost-button--secondary"
						type="button"
						disabled={disabled}
						onClick={(): void => setState({ kind: 'match', postId: state.postId })}
					>
						Cancel
					</button>
				</div>
			)}
			{state.kind === 'error' && (
				<button
					class="outpost-button outpost-button--secondary"
					type="button"
					disabled={disabled}
					onClick={(): void => void send(state.newCopy)}
				>
					Try again
				</button>
			)}
		</div>
	);
}
