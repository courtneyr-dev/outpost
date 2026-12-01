/* global process */
/**
 * OUT-05: the Appearance unsaved-changes guard, run as shipped. Each case
 * gets a fresh form and its own stand-in window, so listeners from one
 * case can't leak into the next.
 */

import { readFileSync } from 'fs';
import { resolve } from 'path';

const SOURCE = readFileSync(
	resolve( process.cwd(), 'assets/js/appearance-unsaved-guard.js' ),
	'utf8'
);

const form = ( attrs = '' ) => `
	<form class="outpost-appearance-form" action="#"${ attrs }>
		<input type="text" name="colors_day[bg]" value="#ffffff">
		<label><input type="radio" name="preview_mode" value="day" checked> Day</label>
		<label><input type="radio" name="preview_mode" value="night"> Night</label>
		<button type="submit">Save</button>
	</form>`;
const FORM = form();

function load( markup = FORM ) {
	document.body.innerHTML = markup;
	const win = new EventTarget();
	// Runs the shipped file against this case's window.
	new Function( 'window', 'document', SOURCE )( win, document );
	const dom = { window: { Event } };
	return {
		edit() {
			const input = document.querySelector( 'input[type="text"]' );
			input.value = '#000000';
			input.dispatchEvent(
				new dom.window.Event( 'input', { bubbles: true } )
			);
		},
		switchPreview() {
			const night = document.querySelector( 'input[value="night"]' );
			night.checked = true;
			night.dispatchEvent(
				new dom.window.Event( 'change', { bubbles: true } )
			);
		},
		submit() {
			document
				.querySelector( 'form' )
				.dispatchEvent(
					new dom.window.Event( 'submit', {
						bubbles: true,
						cancelable: true,
					} )
				);
		},
		/** @return {boolean} Whether leaving the page would be blocked. */
		leaveBlocked() {
			const event = new dom.window.Event( 'beforeunload', {
				cancelable: true,
			} );
			win.dispatchEvent( event );
			return event.defaultPrevented;
		},
	};
}

describe( 'Appearance unsaved-changes guard', () => {
	it( 'requires the Appearance form to exist', () => {
		expect( SOURCE ).toContain( '.outpost-appearance-form' );
		expect( load().leaveBlocked() ).toBe( false );
	} );

	it( 'an edit sets the guard', () => {
		const page = load();
		page.edit();
		expect( page.leaveBlocked() ).toBe( true );
	} );

	it( 'switching the preview mode alone does not', () => {
		const page = load();
		page.switchPreview();
		expect( page.leaveBlocked() ).toBe( false );
	} );

	it( 'submitting clears the guard', () => {
		const page = load();
		page.edit();
		page.submit();
		expect( page.leaveBlocked() ).toBe( false );
	} );

	it( 'an edit after submitting sets it again', () => {
		const page = load();
		page.edit();
		page.submit();
		page.edit();
		expect( page.leaveBlocked() ).toBe( true );
	} );
	it( 'a page loaded after a rejected save starts guarded', () => {
		const page = load( form( ' data-outpost-unsaved="1"' ) );
		expect( page.leaveBlocked() ).toBe( true );
		page.submit();
		expect( page.leaveBlocked() ).toBe( false );
	} );
} );
