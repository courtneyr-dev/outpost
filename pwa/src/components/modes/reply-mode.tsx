import { useRef, useState } from 'preact/hooks';
import {
	report_post_failure,
	type HEntryProperties,
	type MicropubEnvironment,
} from '../../lib/micropub';
import { fetch_preview, PreviewError, type PreviewResult } from '../../lib/preview';
import { is_safe_http_url } from '../../lib/url-validation';
import type { StoredToken } from '../../lib/token-store';
import { pkiw_kind_hint, type ComposerConfig, type PostKindSlug } from '../../lib/composer-config';
import { post_or_queue } from '../../lib/post-or-queue';
import { mark_posted_once } from '../../lib/install-prompt-state';
import { useMoreOpen } from '../../lib/composer-prefs';
import { peek_share_target, consume_share_target } from '../../lib/share-target';
import { VoiceButton } from '../voice-button';
import { CharCounter } from '../char-counter';
import { GeocodePicker } from '../geocode-picker';
import { geo_uri, type GeocodeResult } from '../../lib/geocode';
import { Drawer } from '../drawer';
import { draft_text, read_draft, useDraft } from '../../lib/drafts';
import { DraftStatus } from '../draft-status';
import { ExternalLink } from '../external-link';
import { PublishButton } from '../publish-button';
import { useRevealError } from '../../lib/use-reveal-error';
import {
	MorePanel,
	useMorePanelValues,
	merge_more_values,
} from '../more-panel';

/**
 * Reply mode — h-entry with a target URL plus optional content.
 *
 * Phase C1 + C1b ship four post kinds that share the same form shape
 * (URL + optional content + target-property name) under a single tab,
 * switched via a radio picker:
 *
 *   - Reply    → in-reply-to  (content REQUIRED)
 *   - Like     → like-of      (content optional)
 *   - Repost   → repost-of    (content optional — annotation/commentary)
 *   - Bookmark → bookmark-of  (content optional — annotation)
 *
 * RSVP and Follow defer to a future C1c — RSVP needs an extra rsvp:
 * yes/no/maybe control; Follow's spec is contested across servers.
 *
 * Optional preview step (Show preview button) runs the B2 preview
 * endpoint to surface citation context (page title) before submission.
 *
 * State persists across tab switches (the parent ComposerTabs renders
 * all panels eagerly and toggles visibility). Variant selection,
 * URL, and content all survive tab switches.
 */

export interface ReplyModeProps {
	token: StoredToken;
	micropubEnv?: MicropubEnvironment;
	composerConfig?: ComposerConfig;
	/** Called when a post fails because the sign-in expired (401), so the shell can offer Sign in again. */
	onSignInExpired?: () => void;
}

type Variant =
	| 'reply'
	| 'like'
	| 'favorite'
	| 'repost'
	| 'bookmark'
	| 'rsvp'
	| 'follow'
	| 'wishlist'
	| 'tag'
	| 'acquisition'
	| 'review'
	| 'issue';

type VariantProperty =
	| 'in-reply-to'
	| 'like-of'
	| 'favorite-of'
	| 'repost-of'
	| 'bookmark-of'
	| 'follow-of'
	| 'wish-of'
	| 'tag-of'
	| 'acquisition-of'
	| 'item';

interface VariantConfig {
	label: string;
	property: VariantProperty;
	/** Post Kinds kind slug this variant maps to (sent as `pkiw-kind`
	 *  when the Post Kinds companion is active). */
	kind: PostKindSlug;
	contentRequired: boolean;
	targetLabel: string;
	contentLabel: string;
	submitLabel: string;
	previewIntro: string;
}

const VARIANTS: Record<Variant, VariantConfig> = {
	reply: {
		label: 'Reply',
		property: 'in-reply-to',
		kind: 'reply',
		contentRequired: true,
		targetLabel: 'In reply to',
		contentLabel: 'Your reply',
		submitLabel: 'Post reply',
		previewIntro: 'Replying to:',
	},
	like: {
		label: 'Like',
		property: 'like-of',
		kind: 'like',
		contentRequired: false,
		targetLabel: 'Like of',
		contentLabel: 'Optional note',
		submitLabel: 'Post like',
		previewIntro: 'Liking:',
	},
	favorite: {
		// Post Kinds: `favorite-of` — a starred/saved item. Same shape as
		// Like; the kind expresses a stronger, deliberate keep-this signal.
		label: 'Favorite',
		property: 'favorite-of',
		kind: 'favorite',
		contentRequired: false,
		targetLabel: 'Favorite of',
		contentLabel: 'Optional note',
		submitLabel: 'Post favorite',
		previewIntro: 'Favoriting:',
	},
	repost: {
		label: 'Repost',
		property: 'repost-of',
		kind: 'repost',
		contentRequired: false,
		targetLabel: 'Repost of',
		contentLabel: 'Optional commentary',
		submitLabel: 'Post repost',
		previewIntro: 'Reposting:',
	},
	bookmark: {
		label: 'Bookmark',
		property: 'bookmark-of',
		kind: 'bookmark',
		contentRequired: false,
		targetLabel: 'Bookmark of',
		contentLabel: 'Optional note',
		submitLabel: 'Post bookmark',
		previewIntro: 'Bookmarking:',
	},
	rsvp: {
		// RSVP per IndieWeb: h-entry with `in-reply-to` (event URL) + `rsvp`
		// (yes/no/maybe/interested). Submit handler adds the rsvp value.
		label: 'RSVP',
		property: 'in-reply-to',
		kind: 'rsvp',
		contentRequired: false,
		targetLabel: 'Event URL',
		contentLabel: 'Optional note',
		submitLabel: 'Post RSVP',
		previewIntro: 'RSVPing to:',
	},
	follow: {
		// Follow per IndieWeb: h-entry with `follow-of` (target person URL).
		// Spec is contested across servers; some prefer `mention-of`.
		// `follow-of` is the most common convention as of 2026.
		label: 'Follow',
		property: 'follow-of',
		kind: 'follow',
		contentRequired: false,
		targetLabel: 'Person or feed URL',
		contentLabel: 'Optional note',
		submitLabel: 'Post follow',
		previewIntro: 'Following:',
	},
	wishlist: {
		// Post Kinds: `wish-of` (item URL — the canonical property matching
		// the wish card's u-wish-of; the earlier `wishlist-of` spelling
		// survives as a bridge-side compat alias), optional commentary.
		label: 'Wishlist',
		property: 'wish-of',
		kind: 'wish',
		contentRequired: false,
		targetLabel: 'Wishlist item URL',
		contentLabel: 'Why you want it (optional)',
		submitLabel: 'Post wishlist',
		previewIntro: 'Wishing for:',
	},
	tag: {
		// Post Kinds: `tag-of` (URL of the page being tagged). Used as a
		// public bookmark-like signal, often paired with categories so the
		// post itself surfaces under the tag taxonomy.
		label: 'Tag',
		property: 'tag-of',
		kind: 'tag',
		contentRequired: false,
		targetLabel: 'URL to tag',
		contentLabel: 'Optional note (use More options → Categories for tags)',
		submitLabel: 'Post tag',
		previewIntro: 'Tagging:',
	},
	acquisition: {
		// Post Kinds: `acquisition-of` (URL of the item acquired / added to
		// a collection). Bookmark-shaped; the kind carries the "I now own
		// this" meaning.
		label: 'Acquisition',
		property: 'acquisition-of',
		kind: 'acquisition',
		contentRequired: false,
		targetLabel: 'Item URL',
		contentLabel: 'Optional note',
		submitLabel: 'Post acquisition',
		previewIntro: 'Acquired:',
	},
	review: {
		// Post Kinds: `item` (URL of the reviewed item, flattened h-review
		// p-item) + `pkiw-kind: 'review'`. Matches Outpost_Game_Share_Prefill
		// and Outpost_Source_Game_Base::mode_options ('review').
		label: 'Review',
		property: 'item',
		kind: 'review',
		contentRequired: true,
		targetLabel: 'Item URL',
		contentLabel: 'Your review',
		submitLabel: 'Post review',
		previewIntro: 'Reviewing:',
	},
	issue: {
		// An issue is a reply to a source-code repository, so it reuses
		// `in-reply-to` (matching Post Kinds' microformats map — there is
		// no dedicated issue-of property). Only the `pkiw-kind` hint
		// distinguishes it from a plain reply, which is exactly why the
		// hint exists. Body holds the issue description.
		label: 'Issue',
		property: 'in-reply-to',
		kind: 'issue',
		contentRequired: true,
		targetLabel: 'Repository or project URL',
		contentLabel: 'Issue description',
		submitLabel: 'Post issue',
		previewIntro: 'Filing issue against:',
	},
};

const VARIANT_ORDER: Variant[] = [
	'reply',
	'like',
	'favorite',
	'repost',
	'bookmark',
	'rsvp',
	'follow',
	'wishlist',
	'tag',
	'acquisition',
	'review',
	'issue',
];

/** Variant labels in picker order; Home lists them as the tab's inventory. */
export const REPLY_VARIANT_LABELS: readonly string[] = VARIANT_ORDER.map((id) => VARIANTS[id].label);

type RsvpValue = 'yes' | 'no' | 'maybe' | 'interested';

function is_variant(value: unknown): value is Variant {
	return typeof value === 'string' && (VARIANT_ORDER as string[]).includes(value);
}

function is_rsvp(value: unknown): value is RsvpValue {
	return value === 'yes' || value === 'no' || value === 'maybe' || value === 'interested';
}
const RSVP_VALUES: RsvpValue[] = ['yes', 'no', 'maybe', 'interested'];

type Status =
	| { kind: 'idle' }
	| { kind: 'fetching-preview' }
	| { kind: 'preview-ready'; preview: PreviewResult }
	| { kind: 'discovering-endpoint' }
	| { kind: 'posting' }
	| { kind: 'posted'; location?: string }
	| { kind: 'queued' }
	| { kind: 'error'; message: string };

function consume_share_target_for_reply(): {
	url?: string;
	title?: string;
	content?: string;
	variant?: Variant;
} | null {
	const data = peek_share_target();
	if (!data || data.tab !== 'reply') return null;
	consume_share_target();
	const out: { url?: string; title?: string; content?: string; variant?: Variant } = {};
	if (data.url) out.url = data.url;
	if (data.title) out.title = data.title;
	if (data.content) out.content = data.content;
	// Runtime guard against stale sessionStorage payloads — the stash is
	// JSON from a previous session and may predate the current variant set.
	if (data.replyVariant && VARIANT_ORDER.includes(data.replyVariant as Variant)) {
		out.variant = data.replyVariant as Variant;
	}
	return out;
}

export function ReplyMode({ token, micropubEnv, composerConfig, onSignInExpired }: ReplyModeProps) {
	const initial_share = consume_share_target_for_reply();
	// A share wins over an unsent draft, as in NoteMode.
	const [draft] = useState(() => (initial_share ? null : read_draft('reply', token.me)));
	const draft_variant = draft?.meta.variant;
	const draft_rsvp = draft?.meta.rsvp;
	const [variant, setVariant] = useState<Variant>(
		initial_share?.variant ?? (is_variant(draft_variant) ? draft_variant : 'reply'),
	);
	const [target_url, setTargetUrl] = useState(initial_share?.url ?? draft_text(draft?.fields.target));
	const [title, setTitle] = useState(initial_share?.title ?? draft_text(draft?.fields.title));
	const [content, setContent] = useState(initial_share?.content ?? draft_text(draft?.fields.content));
	const [rsvp_value, setRsvpValue] = useState<RsvpValue>(is_rsvp(draft_rsvp) ? draft_rsvp : 'yes');
	const [status, setStatus] = useState<Status>({ kind: 'idle' });
	const error_ref = useRef<HTMLDivElement>(null);
	useRevealError(error_ref, status.kind === 'error' ? status.message : null);
	const [endpoint, setEndpoint] = useState<string | null>(null);
	const [preview, setPreview] = useState<PreviewResult | null>(null);
	const [more_values, setMoreValues, resetMoreValues] = useMorePanelValues(composerConfig);
	const [more_open, setMoreOpen] = useMoreOpen();
	const [picked_location, setPickedLocation] = useState<GeocodeResult | null>(null);
	const [venue_name, setVenueName] = useState(draft_text(draft?.fields.venue));
	const saved_draft = useDraft({
		mode: 'reply',
		me: token.me,
		fields: { target: target_url, title, content, venue: venue_name },
		meta: { variant, rsvp: rsvp_value },
		restored: draft !== null,
	});

	const config = VARIANTS[variant];
	const a11y_active = composerConfig?.companions['accessibility-checker'] === 'active';
	const trimmed_target_url = target_url.trim();

	const handle_preview = async (event: Event): Promise<void> => {
		event.preventDefault();
		if (!is_safe_http_url(target_url)) {
			setStatus({ kind: 'error', message: 'Target URL must be http:// or https://.' });
			return;
		}
		setStatus({ kind: 'fetching-preview' });
		try {
			const result = await fetch_preview({
				url: target_url,
				accessToken: token.accessToken,
			});
			setPreview(result);
			setStatus({ kind: 'preview-ready', preview: result });
		} catch (err) {
			const message =
				err instanceof PreviewError
					? err.code + ': ' + err.message
					: err instanceof Error
						? err.message
						: 'Unknown error';
			setStatus({ kind: 'error', message });
		}
	};

	const handle_submit = async (event: Event): Promise<void> => {
		event.preventDefault();
		const trimmed_content = content.trim();
		const trimmed_url = target_url.trim();
		if (!trimmed_url) return;
		if (config.contentRequired && !trimmed_content) return;
		if (!is_safe_http_url(trimmed_url)) {
			setStatus({ kind: 'error', message: 'Target URL must be http:// or https://.' });
			return;
		}

		try {
			const trimmed_venue = venue_name.trim();
			const trimmed_title = title.trim();
			const base: HEntryProperties = {
				[config.property]: trimmed_url,
				...pkiw_kind_hint(composerConfig, config.kind),
				...(trimmed_title ? { name: trimmed_title } : {}),
				...(trimmed_content ? { content: trimmed_content } : {}),
				...(variant === 'rsvp' ? { rsvp: rsvp_value } : {}),
				...(picked_location
					? { location: geo_uri(picked_location.lat, picked_location.lon) }
					: {}),
				...(trimmed_venue ? { 'mp-place-name': trimmed_venue } : {}),
			};
			const properties = merge_more_values(base, more_values, trimmed_url);

			const result = await post_or_queue(
				{
					source: 'reply',
					me: token.me,
					accessToken: token.accessToken,
					properties,
					micropubEndpoint: endpoint,
					onStage: (stage): void =>
						setStatus({
							kind: stage.kind === 'discovering' ? 'discovering-endpoint' : 'posting',
						}),
				},
				micropubEnv,
			);
			if (result.micropubEndpoint) setEndpoint(result.micropubEndpoint);
			saved_draft.discard();
			if (result.kind === 'queued') {
				setStatus({ kind: 'queued' });
				setContent('');
				setTitle('');
				setTargetUrl('');
				setPreview(null);
				resetMoreValues();
				return;
			}
			setStatus({
				kind: 'posted',
				...(result.location ? { location: result.location } : {}),
			});
			mark_posted_once();
			setContent('');
			setTitle('');
			setTargetUrl('');
			setPickedLocation(null);
			setVenueName('');
			setPreview(null);
			resetMoreValues();
		} catch (err) {
			const message = report_post_failure(err, onSignInExpired);
			setStatus({ kind: 'error', message });
		}
	};

	const submitting = status.kind === 'discovering-endpoint' || status.kind === 'posting';
	const fetching_preview = status.kind === 'fetching-preview';
	const can_submit =
		!!target_url.trim() && (!config.contentRequired || !!content.trim());
	// The hint names a target by its label when that label is a noun
	// ("Event URL"); "In reply to" and "Like of" read as "URL".
	const missing: string[] = [];
	if (!target_url.trim()) missing.push(/URL$/.test(config.targetLabel) ? config.targetLabel : 'URL');
	if (config.contentRequired && !content.trim()) missing.push(config.contentLabel);
	const submit_label =
		status.kind === 'discovering-endpoint'
			? 'Finding endpoint…'
			: status.kind === 'posting'
				? 'Posting…'
				: config.submitLabel;

	return (
		<section class="outpost-card" aria-labelledby="outpost-reply-mode-title">
			<h2 id="outpost-reply-mode-title" class="outpost-card__title">
				{config.label}
			</h2>
			<p class="outpost-card__lede">
				Reply, like, repost, bookmark, RSVP, follow, and more.
			</p>

			<form class="outpost-form-row" onSubmit={handle_submit} novalidate>
				<fieldset class="outpost-variant-picker outpost-variant-picker--compact">
					<legend class="outpost-label">Type</legend>
					{VARIANT_ORDER.map((id) => (
						<label key={id} class="outpost-radio">
							<input
								type="radio"
								name="outpost-reply-variant"
								value={id}
								checked={variant === id}
								onChange={(): void => {
									setVariant(id);
									// Clear any lingering success/error banner — it
									// belongs to the previous variant's submission.
									setStatus({ kind: 'idle' });
								}}
								disabled={submitting || fetching_preview}
							/>
							<span>{VARIANTS[id].label}</span>
						</label>
					))}
				</fieldset>

				<label class="outpost-label" for="outpost-reply-title">
					Title <span class="outpost-required">(optional)</span>
				</label>
				<input
					id="outpost-reply-title"
					class="outpost-input"
					type="text"
					value={title}
					onInput={(event): void => setTitle((event.target as HTMLInputElement).value)}
					autoCapitalize="sentences"
					autoComplete="off"
					disabled={submitting}
				/>

				<label class="outpost-label" for="outpost-reply-target">
					{config.targetLabel}
				</label>
				<input
					id="outpost-reply-target"
					class="outpost-input"
					type="url"
					value={target_url}
					onInput={(event): void => setTargetUrl((event.target as HTMLInputElement).value)}
					placeholder="https://example.com/post"
					inputMode="url"
					autoComplete="url"
					autoCapitalize="none"
					spellcheck={false}
					required
				/>

				{variant === 'rsvp' && (
					<fieldset class="outpost-variant-picker">
						<legend class="outpost-label">Response</legend>
						{RSVP_VALUES.map((value) => (
							<label key={value} class="outpost-radio">
								<input
									type="radio"
									name="outpost-rsvp-value"
									value={value}
									checked={rsvp_value === value}
									onChange={(): void => setRsvpValue(value)}
									disabled={submitting || fetching_preview}
								/>
								<span>{value.charAt(0).toUpperCase() + value.slice(1)}</span>
							</label>
						))}
					</fieldset>
				)}

				{preview && (
					<aside class="outpost-citation" aria-label="Preview">
						<small class="outpost-status">{config.previewIntro}</small>
						<p>
							<strong>{preview.title ?? 'Untitled page'}</strong>
							<br />
							<ExternalLink href={preview.finalUrl}>View source page</ExternalLink>
						</p>
					</aside>
				)}

				<div class="outpost-textarea-row">
					<label class="outpost-label" for="outpost-reply-content">
						{config.contentLabel}
					</label>
					<VoiceButton
						onTranscript={(text): void =>
							setContent((c) =>
								c.length > 0 && !/\s$/.test(c) ? c + ' ' + text : c + text,
							)
						}
						disabled={submitting || fetching_preview}
					/>
				</div>
				<textarea
					id="outpost-reply-content"
					class="outpost-textarea"
					rows={5}
					value={content}
					onInput={(event): void =>
						setContent((event.target as HTMLTextAreaElement).value)
					}
					disabled={submitting || fetching_preview}
					required={config.contentRequired}
				/>
				<CharCounter
					value={content}
					{...(more_values.syndicateTo.some((u) => /brid\.gy\/publish\/twitter/.test(u))
						? { limit: 280 }
						: {})}
				/>

				<GeocodePicker
					idPrefix="outpost-reply"
					accessToken={token.accessToken}
					picked={picked_location}
					onPick={setPickedLocation}
					onClear={(): void => setPickedLocation(null)}
					venueName={venue_name}
					onVenueChange={setVenueName}
					disabled={submitting}
				/>

				<DraftStatus state={saved_draft.state} />

				{composerConfig && (
					<Drawer
						open={more_open}
						onClose={(): void => setMoreOpen(false)}
						title="More options"
						idPrefix="outpost-reply"
					>
						<MorePanel
							token={token}
							composerConfig={composerConfig}
							values={more_values}
							onChange={setMoreValues}
							micropubEndpoint={endpoint}
							{...(micropubEnv ? { micropubEnv } : {})}
							xfnTargetUrl={trimmed_target_url || null}
							disabled={submitting || fetching_preview}
							idPrefix="outpost-reply"
						/>
					</Drawer>
				)}

				<div class="outpost-form-actions">
					<button
						class="outpost-button outpost-button--secondary"
						type="button"
						onClick={handle_preview}
						disabled={submitting || fetching_preview || !target_url.trim()}
					>
						{fetching_preview ? 'Fetching…' : 'Show preview'}
					</button>
					{composerConfig && (
						<button
							class="outpost-button outpost-button--secondary"
							type="button"
							onClick={(): void => setMoreOpen(true)}
							disabled={submitting || fetching_preview}
						>
							More options
						</button>
					)}
				</div>

				{/* Persistent live regions stay mounted for iOS VoiceOver. */}
				<div
					ref={error_ref}
					class={`outpost-error${status.kind === 'error' ? '' : ' outpost-error--empty'}`}
					role="alert"
					aria-live="assertive"
				>
					{status.kind === 'error' ? status.message : ''}
				</div>

				<p
					class={`outpost-status${
						status.kind === 'posted' || status.kind === 'queued' ? '' : ' outpost-status--empty'
					}`}
					aria-live="polite"
				>
					{status.kind === 'posted' ? (
						status.location ? (
							<>
								Posted to{' '}
								<ExternalLink href={status.location}>View published post</ExternalLink>
								{a11y_active && (
									<>
										{' · '}
										<ExternalLink href={`${status.location}?edac_view=1`}>
											View accessibility report
										</ExternalLink>
									</>
								)}
							</>
						) : (
							'Posted, but the server did not return a link. Check your site to confirm it published.'
						)
					) : status.kind === 'queued' ? (
						"Saved for later. Outpost will post this when you're back online."
					) : (
						''
					)}
				</p>

				<PublishButton
					idPrefix="outpost-reply"
					label={submit_label}
					disabled={submitting || fetching_preview || !can_submit}
					missing={missing}
					busy={submitting || fetching_preview}
				/>
			</form>
		</section>
	);
}
