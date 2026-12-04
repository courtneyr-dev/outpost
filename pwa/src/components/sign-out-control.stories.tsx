import type { Meta, StoryObj } from '@storybook/preact-vite';
import { expect, fn, userEvent, within } from 'storybook/test';
import { SignOutControl } from './sign-out-control';
import type { OfflineQueueEnvironment } from '../lib/offline-queue';
import { ME, noopAsync, seededQueue, source } from '../../../.storybook/fixtures';

const { docs } = source(
	'pwa/src/components/sign-out-control.tsx',
	'"Sign out of this device", with a choice when this account has posts in the offline queue: keep them for the next sign-in, or remove them. Removing deletes only this account\'s posts. The sign-in is always cleared first and queued posts are removed only after that succeeds, so retained work is never deleted while a credential that could publish it remains. With nothing queued, signing out happens at once.',
);
const signOutHelp =
	'Signing out removes this sign-in, your unsent drafts, and the preferences copy from this device. If you have queued posts, you choose whether to keep them on this device or remove them.';

const meta = {
	title: 'Components/SignOutControl',
	component: SignOutControl,
	parameters: { docs: { ...docs, story: { inline: false, height: '220px' } } },
	args: { owner: ME, clearSignIn: noopAsync, finishSignOut: fn() },
	render: (args, { loaded }) => {
		const queueEnv = loaded['queueEnv'] as OfflineQueueEnvironment | undefined;
		return (
			<>
				<SignOutControl {...args} {...(queueEnv ? { queueEnv } : {})} />
				<p class="outpost-help" id="outpost-about-signout-help">
					{signOutHelp}
				</p>
			</>
		);
	},
} satisfies Meta<typeof SignOutControl>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Idle: Story = {
	loaders: [async () => ({ queueEnv: await seededQueue([]) })],
	play: async ({ canvasElement }) => {
		const canvas = within(canvasElement);
		await expect(canvas.getByRole('button', { name: 'Sign out of this device' })).toHaveAccessibleDescription(
			signOutHelp,
		);
	},
};

export const ChooseWithQueuedPosts: Story = {
	loaders: [async () => ({ queueEnv: await seededQueue(['Posted from the ridge, no signal.', 'Lunch by the lake.']) })],
	play: async ({ canvasElement }) => {
		const canvas = within(canvasElement);
		await userEvent.click(canvas.getByRole('button', { name: 'Sign out of this device' }));
		await canvas.findByRole('button', { name: 'Keep queued posts on this device' });
	},
};
