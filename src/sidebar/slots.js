/**
 * Resolve the editor's plugin sidebar slots.
 *
 * WordPress 6.6 moved PluginSidebar and PluginSidebarMoreMenuItem to
 * @wordpress/editor and deprecated the edit-post exports. Outpost still
 * supports 6.5, where only wp.editPost has them, so fall back to
 * edit-post when the editor package doesn't provide both.
 *
 * @file
 */

import * as editor from '@wordpress/editor';

/**
 * @param {Object} [editorPackage]   The @wordpress/editor exports.
 * @param {Object} [editPostPackage] window.wp.editPost, when loaded.
 * @return {{PluginSidebar: Function, PluginSidebarMoreMenuItem: Function}} The slots.
 */
export function resolveSidebarSlots(
	editorPackage = editor,
	editPostPackage = globalThis.wp?.editPost
) {
	if (
		editorPackage?.PluginSidebar &&
		editorPackage?.PluginSidebarMoreMenuItem
	) {
		return {
			PluginSidebar: editorPackage.PluginSidebar,
			PluginSidebarMoreMenuItem: editorPackage.PluginSidebarMoreMenuItem,
		};
	}
	return {
		PluginSidebar: editPostPackage?.PluginSidebar,
		PluginSidebarMoreMenuItem: editPostPackage?.PluginSidebarMoreMenuItem,
	};
}
