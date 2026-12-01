/**
 * Outpost PluginSidebar component (G3.5c).
 *
 * Single PluginSidebar that Outpost panels hang off of, as `<PanelBody>`
 * sections. The slot components come from @wordpress/editor; the
 * edit-post package exports are deprecated since WordPress 6.6.
 *
 * @file
 */

import { PluginSidebar, PluginSidebarMoreMenuItem } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';

import './outpost-sidebar.scss';
import { FetchRecentPanel } from './fetch-recent/fetch-recent-panel.js';
import { fingerpost } from '../icons/fingerpost.js';

/**
 * Render the Outpost PluginSidebar.
 *
 * @return {JSX.Element} The sidebar tree.
 */
export function OutpostSidebar() {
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
