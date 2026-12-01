/**
 * Outpost PluginSidebar component (G3.5c).
 *
 * Single PluginSidebar that Outpost panels hang off of, as `<PanelBody>`
 * sections. The slot components come from slots.js, which prefers
 * @wordpress/editor and falls back to edit-post on WordPress 6.5.
 *
 * @file
 */

import { __ } from '@wordpress/i18n';

import './outpost-sidebar.scss';
import { FetchRecentPanel } from './fetch-recent/fetch-recent-panel.js';
import { fingerpost } from '../icons/fingerpost.js';
import { resolveSidebarSlots } from './slots.js';

/**
 * Render the Outpost PluginSidebar.
 *
 * @return {JSX.Element} The sidebar tree.
 */
export function OutpostSidebar() {
	const { PluginSidebar, PluginSidebarMoreMenuItem } = resolveSidebarSlots();
	if ( ! PluginSidebar || ! PluginSidebarMoreMenuItem ) {
		return null;
	}
	return (
		<>
			<PluginSidebarMoreMenuItem target="outpost-sidebar" icon={ fingerpost }>
				{ __( 'Outpost', 'outpost-mobile-publishing' ) }
			</PluginSidebarMoreMenuItem>
			<PluginSidebar
				name="outpost-sidebar"
				title={ __( 'Outpost', 'outpost-mobile-publishing' ) }
				icon={ fingerpost }
			>
				<FetchRecentPanel />
			</PluginSidebar>
		</>
	);
}
