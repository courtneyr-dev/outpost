/**
 * OUT-04: with neither @wordpress/editor's slots nor wp.editPost (the Site
 * Editor on WordPress 6.5), the sidebar renders nothing instead of two
 * undefined component types.
 */

import { render } from '@testing-library/react';
import { OutpostSidebar } from '../outpost-sidebar';

jest.mock( '@wordpress/editor', () => ( {} ) );
jest.mock( '../fetch-recent/fetch-recent-panel.js', () => ( {
	FetchRecentPanel: () => <div data-testid="fetch-recent-panel" />,
} ) );

describe( 'OutpostSidebar without slot components', () => {
	it( 'renders nothing', () => {
		delete globalThis.wp;
		const { container } = render( <OutpostSidebar /> );
		expect( container ).toBeEmptyDOMElement();
	} );
} );
