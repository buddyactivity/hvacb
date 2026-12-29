/* Give a Reward: show only the fields for the chosen kind, and fill quick point amounts. Works without JS (all fields stay visible). */
( function () {
	'use strict';
	var form = document.querySelector( '.hvacb-gift-form' );
	if ( ! form ) { return; }
	var radios = form.querySelectorAll( 'input[name="kind"]' );
	var groups = form.querySelectorAll( '[data-gift-kind]' );

	function current() {
		for ( var i = 0; i < radios.length; i++ ) {
			if ( radios[ i ].checked ) { return radios[ i ].value; }
		}
		return 'points';
	}
	function sync() {
		var kind = current();
		for ( var i = 0; i < groups.length; i++ ) {
			var kinds = groups[ i ].getAttribute( 'data-gift-kind' ).split( ' ' );
			groups[ i ].hidden = kinds.indexOf( kind ) === -1;
		}
	}
	for ( var i = 0; i < radios.length; i++ ) {
		radios[ i ].addEventListener( 'change', sync );
	}
	var quick = form.querySelectorAll( '[data-gift-quick]' );
	for ( var q = 0; q < quick.length; q++ ) {
		quick[ q ].addEventListener( 'click', function ( e ) {
			var field = form.querySelector( 'input[name="points"]' );
			if ( field ) { field.value = e.currentTarget.getAttribute( 'data-gift-quick' ); field.focus(); }
		} );
	}
	sync();
}() );
