/* Challenges form: show only the fields that apply, and never submit the ones that are hidden. */
( function () {
	'use strict';
	var form = document.getElementById( 'hvacb-ch-form' );
	if ( ! form ) { return; }

	function words( el, attr ) { return ( el.getAttribute( attr ) || '' ).split( /\s+/ ); }
	function toggle( el, show ) {
		el.hidden = ! show;
		var fields = el.querySelectorAll( 'input, select, textarea' );
		for ( var i = 0; i < fields.length; i++ ) { fields[ i ].disabled = ! show; }
	}
	function sync() {
		var modeEl = form.querySelector( 'input[name="mode"]:checked' );
		var mode = modeEl ? modeEl.value : '';
		var limited = mode === 'ranked' || mode === 'first_n' || mode === 'random';
		var rec = form.querySelector( '#ch-rec' ).value;
		var i, n;

		n = form.querySelectorAll( '[data-show-rec]' );
		for ( i = 0; i < n.length; i++ ) { toggle( n[ i ], words( n[ i ], 'data-show-rec' ).indexOf( rec ) !== -1 ); }

		// Prize blocks first: a closed block sends nothing.
		var prizes = form.querySelectorAll( '.hvacb-ch-prize' );
		for ( i = 0; i < prizes.length; i++ ) {
			var tier = parseInt( prizes[ i ].getAttribute( 'data-tier' ), 10 );
			toggle( prizes[ i ], tier === 1 || ( limited && prizes[ i ].getAttribute( 'data-open' ) === '1' ) );
		}
		// Then the mode-dependent fields, skipping anything inside a closed prize block.
		n = form.querySelectorAll( '[data-show-mode]' );
		for ( i = 0; i < n.length; i++ ) {
			var host = n[ i ].closest( '.hvacb-ch-prize' );
			if ( host && host.hidden ) { continue; }
			toggle( n[ i ], words( n[ i ], 'data-show-mode' ).indexOf( mode ) !== -1 );
		}
		// Then the prize-type fields of every open prize.
		for ( i = 0; i < prizes.length; i++ ) {
			if ( prizes[ i ].hidden ) { continue; }
			var kindEl = prizes[ i ].querySelector( '.hvacb-ch-kind' );
			var kind = kindEl ? kindEl.value : '';
			var kinds = prizes[ i ].querySelectorAll( '[data-show-kind]' );
			for ( var k = 0; k < kinds.length; k++ ) { toggle( kinds[ k ], words( kinds[ k ], 'data-show-kind' ).indexOf( kind ) !== -1 ); }
		}
		var add = document.getElementById( 'hvacb-ch-add' );
		if ( add ) { add.hidden = ! form.querySelector( '.hvacb-ch-prize[data-open="0"]' ); }
	}

	form.addEventListener( 'change', function ( e ) {
		var t = e.target;
		if ( t.name === 'mode' || t.id === 'ch-rec' || t.classList.contains( 'hvacb-ch-kind' ) ) { sync(); }
	} );
	var add = document.getElementById( 'hvacb-ch-add' );
	if ( add ) {
		add.addEventListener( 'click', function () {
			var next = form.querySelector( '.hvacb-ch-prize[data-open="0"]' );
			if ( next ) { next.setAttribute( 'data-open', '1' ); }
			sync();
		} );
	}
	// Remove a prize: close it and clear its type so nothing from it is sent.
	form.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '.hvacb-ch-remove' ) : null;
		if ( ! btn ) { return; }
		var prize = btn.closest( '.hvacb-ch-prize' );
		var kind = prize.querySelector( '.hvacb-ch-kind' );
		if ( kind ) { kind.value = ''; }
		var inputs = prize.querySelectorAll( 'input' );
		for ( var i = 0; i < inputs.length; i++ ) { inputs[ i ].value = inputs[ i ].type === 'number' && inputs[ i ].name.slice( -4 ) === '_qty' ? '1' : ''; }
		prize.setAttribute( 'data-open', '0' );
		sync();
	} );
	// Grace days follow how often it repeats, until the owner types their own.
	var grace = document.getElementById( 'ch-grace' );
	if ( grace ) {
		grace.addEventListener( 'input', function () { grace.setAttribute( 'data-touched', '1' ); } );
		form.addEventListener( 'change', function ( e ) {
			if ( e.target.id === 'ch-rec' && ! grace.getAttribute( 'data-touched' ) ) {
				grace.value = { daily: 0, weekly: 2, once: 2 }[ e.target.value ] !== undefined ? { daily: 0, weekly: 2, once: 2 }[ e.target.value ] : 7;
			}
		} );
	}
	// "?" tips: tap to open on touch screens, Escape or a tap elsewhere closes.
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '.hvacb-ch-tip__btn' ) : null;
		var open = document.querySelectorAll( '.hvacb-ch-tip.is-open' );
		for ( var i = 0; i < open.length; i++ ) { if ( ! btn || open[ i ] !== btn.parentNode ) { open[ i ].classList.remove( 'is-open' ); } }
		if ( btn ) { btn.parentNode.classList.toggle( 'is-open' ); }
	} );
	document.addEventListener( 'keydown', function ( e ) {
		if ( e.key !== 'Escape' ) { return; }
		var open = document.querySelectorAll( '.hvacb-ch-tip.is-open' );
		for ( var i = 0; i < open.length; i++ ) { open[ i ].classList.remove( 'is-open' ); }
	} );
	sync();
}() );
