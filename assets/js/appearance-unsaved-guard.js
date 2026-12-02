/**
 * Outpost Appearance: warn before leaving with unsaved edits (OUT-05).
 *
 * An edit to any field sets the guard. Switching the live preview between
 * day and night isn't an edit, because preview_mode isn't saved. Submitting
 * the form clears the guard, and a later edit sets it again. A page
 * reloaded after a rejected save starts guarded.
 */
( function () {
	var form = document.querySelector( '.outpost-appearance-form' );
	if ( ! form ) {
		return;
	}
	// After a rejected save, the page shows the submitted values, which
	// weren't saved: start guarded.
	var dirty = form.getAttribute( 'data-outpost-unsaved' ) === '1';
	function markDirty( event ) {
		if ( event.target && event.target.name === 'preview_mode' ) {
			return;
		}
		dirty = true;
	}
	form.addEventListener( 'input', markDirty );
	form.addEventListener( 'change', markDirty );
	form.addEventListener( 'submit', function () {
		dirty = false;
	} );
	window.addEventListener( 'beforeunload', function ( event ) {
		if ( ! dirty ) {
			return;
		}
		event.preventDefault();
		event.returnValue = '';
	} );
} )();
