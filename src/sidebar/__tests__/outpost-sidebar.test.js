/**
 * Outpost sidebar smoke test (G3.5c).
 *
 * Proves the build wiring works: the sidebar renders its panels inside
 * the editor's PluginSidebar slot.
 */

import { render } from '@testing-library/react';
import '@testing-library/jest-dom';
import { OutpostSidebar } from '../outpost-sidebar';

// `@wordpress/editor` exports PluginSidebar as a registered slot. In a
// test renderer with no slot infrastructure mounted, the slot renders nothing,
// so the mock renders its children directly.
jest.mock( '@wordpress/editor', () => ( {
	PluginSidebar: ( { children } ) => <div data-testid="plugin-sidebar">{ children }</div>,
	PluginSidebarMoreMenuItem: ( { children } ) => (
		<div data-testid="plugin-sidebar-more-menu-item">{ children }</div>
	),
} ) );

// Mock the fetch-recent panel away — its own tests cover its behavior;
// the parent test just needs OutpostSidebar to render without spawning
// API requests from child components.
jest.mock( '../fetch-recent/fetch-recent-panel.js', () => ( {
	FetchRecentPanel: () => <div data-testid="fetch-recent-panel" />,
} ) );

describe( 'OutpostSidebar', () => {
	it( 'renders the fetch-recent panel inside the sidebar', () => {
		const { getByTestId, queryByText } = render( <OutpostSidebar /> );
		expect( getByTestId( 'plugin-sidebar' ) ).toContainElement( getByTestId( 'fetch-recent-panel' ) );
		expect( queryByText( /Outpost sidebar is loaded/i ) ).toBeNull();
	} );

	it( 'registers the More-menu entry labelled Outpost', () => {
		const { getAllByText } = render( <OutpostSidebar /> );
		expect( getAllByText( /Outpost/ ).length ).toBeGreaterThan( 0 );
	} );
} );
