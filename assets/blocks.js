/* The Poolnex payment method in the block checkout. Plain script, no build step. */
( function () {
	var registry = window.wc && window.wc.wcBlocksRegistry;
	var wcSettings = window.wc && window.wc.wcSettings;
	if ( ! registry || ! wcSettings ) {
		return;
	}
	var el = window.wp.element.createElement;
	var decode = window.wp.htmlEntities.decodeEntities;
	var settings = wcSettings.getSetting( 'poolnex_data', {} );
	var title = decode( settings.title || 'Crypto' );
	var icons = Array.isArray( settings.icons ) ? settings.icons : [];

	// The title, then the coins as one labelled group (the names are said once).
	function Label() {
		var coins = icons.length
			? el(
				'span',
				{ className: 'poolnex-coins', role: 'img', 'aria-label': icons.map( function ( icon ) { return icon.alt; } ).join( ', ' ) },
				icons.map( function ( icon ) {
					return el( 'img', { key: icon.alt, src: icon.src, alt: '', width: 22, height: 22, loading: 'lazy', decoding: 'async' } );
				} )
			)
			: null;
		return el( 'span', { className: 'poolnex-label' }, el( 'span', null, title ), coins );
	}

	function Content() {
		return el( 'p', { className: 'poolnex-note' }, decode( settings.description || '' ) );
	}

	registry.registerPaymentMethod( {
		name: 'poolnex',
		label: el( Label ),
		ariaLabel: title,
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: function () {
			return true;
		},
		supports: { features: settings.supports || [ 'products' ] },
	} );
} )();
