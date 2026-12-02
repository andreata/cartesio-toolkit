/*
 * Statistiche Cartesio: misura le pagine viste e alcune azioni, senza cookie.
 * La configurazione arriva da PHP in window.cartesioMisura:
 *   u  indirizzo di raccolta
 *   e  eventi della pagina, coppie [tipo, dettaglio]
 *   p  percorso da usare al posto di quello vero (pagine con dati privati)
 */
( function ( w, d, n ) {
	var c = w.cartesioMisura;

	// Chi chiede di non essere tracciato, e i browser pilotati da programmi, non si misurano.
	if ( ! c || n.webdriver || n.globalPrivacyControl || n.doNotTrack === '1' || w.doNotTrack === '1' ) {
		return;
	}

	var percorso = c.p || location.pathname;
	var FILE = /\.(pdf|zip|rar|7z|docx?|xlsx?|pptx?|odt|ods|csv|txt|rtf|epub|mp3|mp4|mov|dwg|dxf|stp|step)$/i;
	var SALTA = /(^|\s)(wpcf7-form|wpforms-form|elementor-form|cart|woocommerce-cart-form|checkout|variations_form|woocommerce-form-login|woocommerce-form-register|login|search-form)(\s|$)/;

	function invia( eventi, conPagina ) {
		var dati = { e: eventi, p: percorso, w: ( w.screen && w.screen.width ) || w.innerWidth };

		if ( conPagina ) {
			dati.r = d.referrer;
			dati.u = utm();
		}

		var corpo = JSON.stringify( dati );

		if ( n.sendBeacon && n.sendBeacon( c.u, corpo ) ) {
			return;
		}

		try {
			fetch( c.u, { method: 'POST', body: corpo, keepalive: true, credentials: 'omit' } );
		} catch ( e ) {}
	}

	function utm() {
		var q = new URLSearchParams( location.search );
		var u = {};

		[ 'source', 'medium', 'campaign' ].forEach( function ( k ) {
			var v = q.get( 'utm_' + k );
			if ( v ) {
				u[ k ] = v;
			}
		} );

		if ( q.has( 'gclid' ) ) {
			u.gclid = 1;
		}

		return u;
	}

	function evento( tipo, dettaglio ) {
		invia( [ { t: tipo, d: dettaglio || '' } ] );
	}

	function vista() {
		var eventi = [ { t: 'pagina' } ];

		( c.e || [] ).forEach( function ( x ) {
			eventi.push( { t: x[ 0 ], d: x[ 1 ] || '' } );
		} );

		invia( eventi, true );
	}

	function clic( ev ) {
		var el = ev.target && ev.target.closest ? ev.target.closest( '[data-cartesio-evento], a[href]' ) : null;

		if ( ! el ) {
			return;
		}

		var tipo = el.getAttribute( 'data-cartesio-evento' );

		if ( tipo ) {
			evento( tipo, el.getAttribute( 'data-cartesio-dettaglio' ) || ( el.textContent || '' ).trim().slice( 0, 80 ) );
			return;
		}

		var href = el.getAttribute( 'href' ) || '';
		var schema = href.split( ':' )[ 0 ].toLowerCase();

		if ( schema === 'tel' ) {
			return evento( 'telefono', decodeURIComponent( href.slice( 4 ) ).replace( /[^\d+]/g, '' ) );
		}

		if ( schema === 'mailto' ) {
			return evento( 'email', decodeURIComponent( href.slice( 7 ).split( '?' )[ 0 ] ) );
		}

		if ( schema === 'whatsapp' ) {
			return evento( 'whatsapp', '' );
		}

		if ( ! /^https?:$/.test( el.protocol || '' ) ) {
			return;
		}

		var host = el.hostname.replace( /^www\./, '' );

		if ( host === 'wa.me' || /(^|\.)whatsapp\.com$/.test( host ) ) {
			var numero = host === 'wa.me' ? el.pathname : ( new URLSearchParams( el.search ).get( 'phone' ) || '' );
			return evento( 'whatsapp', numero.replace( /\D/g, '' ) );
		}

		if ( host === 'maps.app.goo.gl' || ( /(^|\.)google\.[a-z.]+$/.test( host ) && el.pathname.indexOf( '/maps' ) === 0 ) ) {
			return evento( 'mappa', '' );
		}

		if ( FILE.test( el.pathname ) ) {
			return evento( 'download', decodeURIComponent( el.pathname.split( '/' ).pop() ) );
		}

		if ( host !== location.hostname.replace( /^www\./, '' ) ) {
			evento( 'uscita', host );
		}
	}

	function invio( ev ) {
		var f = ev.target;

		if ( ! f || f.nodeName !== 'FORM' || f.hasAttribute( 'data-cartesio-no' ) ) {
			return;
		}

		// Solo i moduli che spediscono dati: ricerche, filtri e ordinamenti usano GET.
		if ( ( f.getAttribute( 'method' ) || 'get' ).toLowerCase() !== 'post' ) {
			return;
		}

		if ( SALTA.test( f.className || '' ) || f.id === 'loginform' || f.getAttribute( 'role' ) === 'search' ) {
			return;
		}

		var tipo = f.id === 'commentform' ? 'commento' : 'modulo';
		var nome = f.getAttribute( 'data-cartesio-dettaglio' ) || f.getAttribute( 'aria-label' ) || f.getAttribute( 'name' ) || f.id || '';

		evento( tipo, nome );
	}

	if ( d.prerendering ) {
		d.addEventListener( 'prerenderingchange', vista, { once: true } );
	} else {
		vista();
	}

	d.addEventListener( 'click', clic, true );
	d.addEventListener( 'auxclick', function ( ev ) {
		if ( ev.button === 1 ) {
			clic( ev );
		}
	}, true );
	d.addEventListener( 'submit', invio, true );
}( window, document, navigator ) );
