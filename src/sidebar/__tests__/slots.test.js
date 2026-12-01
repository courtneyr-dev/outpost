/**
 * OUT-04: the sidebar slots come from @wordpress/editor on WordPress 6.6+
 * and from wp.editPost on 6.5, the declared minimum.
 */

import { resolveSidebarSlots } from '../slots';

jest.mock( '@wordpress/editor', () => ( {} ) );

const editorSlots = {
	PluginSidebar: function EditorSidebar() {},
	PluginSidebarMoreMenuItem: function EditorMenuItem() {},
};
const editPostSlots = {
	PluginSidebar: function EditPostSidebar() {},
	PluginSidebarMoreMenuItem: function EditPostMenuItem() {},
};

describe( 'resolveSidebarSlots', () => {
	it( 'uses @wordpress/editor when it has both slots (WordPress 6.6+)', () => {
		const slots = resolveSidebarSlots( editorSlots, editPostSlots );
		expect( slots.PluginSidebar ).toBe( editorSlots.PluginSidebar );
		expect( slots.PluginSidebarMoreMenuItem ).toBe(
			editorSlots.PluginSidebarMoreMenuItem
		);
	} );

	it( 'falls back to wp.editPost when the editor package lacks them (WordPress 6.5)', () => {
		const slots = resolveSidebarSlots( {}, editPostSlots );
		expect( slots.PluginSidebar ).toBe( editPostSlots.PluginSidebar );
		expect( slots.PluginSidebarMoreMenuItem ).toBe(
			editPostSlots.PluginSidebarMoreMenuItem
		);
	} );

	it( 'falls back as a pair when the editor package has only one slot', () => {
		const slots = resolveSidebarSlots(
			{ PluginSidebar: editorSlots.PluginSidebar },
			editPostSlots
		);
		expect( slots.PluginSidebar ).toBe( editPostSlots.PluginSidebar );
		expect( slots.PluginSidebarMoreMenuItem ).toBe(
			editPostSlots.PluginSidebarMoreMenuItem
		);
	} );

	it( 'reads window.wp.editPost by default', () => {
		globalThis.wp = { editPost: editPostSlots };
		try {
			expect( resolveSidebarSlots( {} ).PluginSidebar ).toBe(
				editPostSlots.PluginSidebar
			);
		} finally {
			delete globalThis.wp;
		}
	} );
	it( 'returns no slots when neither package has them (Site Editor on 6.5)', () => {
		const slots = resolveSidebarSlots( {}, undefined );
		expect( slots.PluginSidebar ).toBeNull();
		expect( slots.PluginSidebarMoreMenuItem ).toBeNull();
	} );
} );
