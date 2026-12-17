/**
 * The Export tab's logo picker: a button that opens WordPress's own media
 * modal (JPEG and PNG only), a thumbnail, and a remove button. The chosen
 * attachment ID rides a hidden field; the server re-checks it on save
 * (`ReportLogo::accepts()`), so this script is a convenience, never a gate.
 */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		var root = document.querySelector( '[data-ops404-logo-picker]' );
		if ( ! root || ! window.wp || ! window.wp.media ) {
			return;
		}
		var field = root.querySelector( 'input[type="hidden"]' );
		var preview = root.querySelector( '[data-logo-preview]' );
		var choose = root.querySelector( '[data-logo-choose]' );
		var remove = root.querySelector( '[data-logo-remove]' );
		var frame = null;

		function show( id, url ) {
			field.value = id ? String( id ) : '';
			preview.textContent = '';
			if ( id && url ) {
				var img = document.createElement( 'img' );
				img.src = url;
				img.alt = '';
				img.style.maxHeight = '48px';
				img.style.maxWidth = '160px';
				preview.appendChild( img );
			}
			remove.hidden = ! id;
		}

		choose.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			if ( ! frame ) {
				frame = window.wp.media( {
					title: choose.getAttribute( 'data-title' ),
					button: { text: choose.getAttribute( 'data-button' ) },
					library: { type: [ 'image/jpeg', 'image/png' ] },
					multiple: false,
				} );
				frame.on( 'select', function () {
					var item = frame.state().get( 'selection' ).first().toJSON();
					var sizes = item.sizes || {};
					show( item.id, ( sizes.thumbnail || {} ).url || item.url );
				} );
			}
			frame.open();
		} );

		remove.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			show( 0, '' );
		} );
	} );
}() );
