<?php
/**
 * Sicurezza: blindatura di WordPress.
 *
 * Impostazioni più strette di quelle di base, tutte senza effetti su chi
 * visita il sito o ci lavora: niente modifica dei file dal pannello, niente
 * versione in pagina, XML-RPC chiuso, elenco degli utenti non leggibile da
 * fuori, errori di accesso che non dicono se il nome utente esiste,
 * intestazioni di sicurezza, PHP non eseguibile tra i file caricati.
 *
 * @package Cartesio\Toolkit
 */

defined( 'ABSPATH' ) || exit;

// I file di temi e plugin non si modificano dal pannello.
if ( ! defined( 'DISALLOW_FILE_EDIT' ) ) {
	define( 'DISALLOW_FILE_EDIT', true );
}

/*
 * ─── Niente versione di WordPress in pagina ─────────────────────────────────
 */

remove_action( 'wp_head', 'wp_generator' );
remove_action( 'wp_head', 'rsd_link' );
remove_action( 'wp_head', 'wlwmanifest_link' );
add_filter( 'the_generator', '__return_empty_string' );

/*
 * ─── XML-RPC ────────────────────────────────────────────────────────────────
 *
 * Nei siti Cartesio non serve: è la porta più usata per provare password in
 * serie e per i pingback di attacco. Si riapre con CARTESIO_SICUREZZA_XMLRPC=1.
 */

if ( empty( cartesio_sicurezza_config()['xmlrpc_aperto'] ) ) {
	add_filter( 'xmlrpc_enabled', '__return_false' );
	add_filter( 'xmlrpc_methods', '__return_empty_array', 999 );
	add_filter( 'pings_open', '__return_false', 999 );

	add_filter(
		'wp_headers',
		function ( $intestazioni ) {
			unset( $intestazioni['X-Pingback'] );

			return $intestazioni;
		}
	);
}

/*
 * ─── Elenco degli utenti ────────────────────────────────────────────────────
 */

/**
 * Chi non è entrato non legge gli utenti dalla REST.
 */
add_filter(
	'rest_endpoints',
	function ( $rotte ) {
		if ( is_user_logged_in() ) {
			return $rotte;
		}

		foreach ( array_keys( $rotte ) as $rotta ) {
			if ( 0 === strpos( $rotta, '/wp/v2/users' ) ) {
				unset( $rotte[ $rotta ] );
			}
		}

		return $rotte;
	}
);

/**
 * Niente mappa del sito con gli autori.
 */
add_filter(
	'wp_sitemaps_add_provider',
	function ( $fornitore, $nome ) {
		return 'users' === $nome ? false : $fornitore;
	},
	10,
	2
);

/**
 * Niente nome dell'autore nelle anteprime oEmbed.
 */
add_filter(
	'oembed_response_data',
	function ( $dati ) {
		unset( $dati['author_name'], $dati['author_url'] );

		return $dati;
	}
);

/*
 * ─── Accesso ────────────────────────────────────────────────────────────────
 */

/**
 * L'errore di accesso non dice se il nome utente esiste.
 */
add_filter(
	'authenticate',
	function ( $utente ) {
		if ( ! is_wp_error( $utente ) ) {
			return $utente;
		}

		if ( array_intersect( $utente->get_error_codes(), array( 'invalid_username', 'invalid_email', 'incorrect_password' ) ) ) {
			return new WP_Error( 'incorrect_password', __( '<strong>Errore:</strong> nome utente o password non corretti.', 'cartesio' ) );
		}

		return $utente;
	},
	100
);

/**
 * Chi si registra da solo non diventa mai amministratore o redattore: è il
 * trucco più usato dopo aver scritto nel database da una falla di un plugin.
 */
add_filter(
	'option_default_role',
	function ( $ruolo ) {
		return in_array( $ruolo, array( 'administrator', 'editor', 'shop_manager' ), true ) ? 'subscriber' : $ruolo;
	}
);

/*
 * ─── Intestazioni di sicurezza ──────────────────────────────────────────────
 */

/**
 * Intestazioni aggiunte solo se non le manda già il server o un plugin.
 */
function cartesio_sicurezza_intestazioni() {
	if ( headers_sent() ) {
		return;
	}

	header_remove( 'X-Powered-By' );

	$gia = strtolower( implode( "\n", headers_list() ) );

	if ( false === strpos( $gia, 'x-content-type-options:' ) ) {
		header( 'X-Content-Type-Options: nosniff' );
	}

	if ( false === strpos( $gia, 'referrer-policy:' ) ) {
		header( 'Referrer-Policy: strict-origin-when-cross-origin' );
	}

	if ( false === strpos( $gia, 'x-frame-options:' ) && false === strpos( $gia, 'frame-ancestors' ) ) {
		header( 'X-Frame-Options: SAMEORIGIN' );
	}

	if ( is_ssl() && false === strpos( $gia, 'strict-transport-security:' ) ) {
		header( 'Strict-Transport-Security: max-age=31536000' );
	}
}

if ( ! empty( cartesio_sicurezza_config()['intestazioni'] ) ) {
	add_action( 'send_headers', 'cartesio_sicurezza_intestazioni', 99 );
	add_action( 'login_init', 'cartesio_sicurezza_intestazioni', 99 );
	add_action( 'admin_init', 'cartesio_sicurezza_intestazioni', 99 );
}

/*
 * ─── PHP non eseguibile tra i file caricati ─────────────────────────────────
 */

/**
 * Regole per il server (.htaccess della cartella dei file caricati).
 *
 * @return string
 */
function cartesio_sicurezza_regole_caricati() {
	return implode(
		"\n",
		array(
			'# BEGIN Cartesio sicurezza',
			'# Nessun file PHP si esegue da questa cartella. Scritto dal toolkit: non modificare.',
			'<FilesMatch "\.(?:php\d?|phtml|phar|pht|phps)$">',
			'  <IfModule mod_authz_core.c>',
			'    Require all denied',
			'  </IfModule>',
			'  <IfModule !mod_authz_core.c>',
			'    Order allow,deny',
			'    Deny from all',
			'  </IfModule>',
			'</FilesMatch>',
			'# END Cartesio sicurezza',
			'',
		)
	);
}

/**
 * Risposta del sito a un file della cartella dei file caricati.
 *
 * @param string $url Indirizzo.
 * @return array [ codice, corpo ]
 */
function cartesio_sicurezza_prova_file( $url ) {
	$r = wp_remote_get(
		$url,
		array(
			'timeout'     => 15,
			'redirection' => 0,
			'sslverify'   => false,
		)
	);

	if ( is_wp_error( $r ) ) {
		return array( 0, $r->get_error_message() );
	}

	return array( (int) wp_remote_retrieve_response_code( $r ), trim( (string) wp_remote_retrieve_body( $r ) ) );
}

/**
 * Impedisce l'esecuzione di PHP tra i file caricati, e verifica di non aver
 * rotto niente: se dopo la modifica un file normale non si legge più, rimette
 * tutto com'era.
 *
 * @return array [ ok (bool), messaggio ]
 */
function cartesio_sicurezza_blinda_caricati() {
	$cartella = wp_get_upload_dir();
	$dir      = untrailingslashit( $cartella['basedir'] );
	$url      = untrailingslashit( $cartella['baseurl'] );

	if ( ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
		return array( false, 'La cartella dei file caricati non è scrivibile.' );
	}

	// phpcs:disable WordPress.WP.AlternativeFunctions
	$nome   = 'cartesio-prova-' . strtolower( wp_generate_password( 12, false ) );
	$testo  = $dir . '/' . $nome . '.txt';
	$codice = $dir . '/' . $nome . '.php';
	$regole = $dir . '/.htaccess';
	$prima  = is_file( $regole ) ? (string) file_get_contents( $regole ) : null;

	$pulisci = function () use ( $testo, $codice ) {
		foreach ( array( $testo, $codice ) as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f );
			}
		}
	};

	file_put_contents( $testo, 'cartesio-ok' );

	list( $c0, $b0 ) = cartesio_sicurezza_prova_file( $url . '/' . $nome . '.txt' );

	if ( 200 !== $c0 || 'cartesio-ok' !== $b0 ) {
		$pulisci();

		return array( false, sprintf( 'Non riesco a verificare: il sito non risponde alle proprie richieste (risposta %s). Niente è stato cambiato.', $c0 ? $c0 : $b0 ) );
	}

	if ( null === $prima || false === strpos( $prima, '# BEGIN Cartesio sicurezza' ) ) {
		file_put_contents( $regole, ( null === $prima ? '' : rtrim( $prima ) . "\n\n" ) . cartesio_sicurezza_regole_caricati() );
	}

	file_put_contents( $codice, '<?php echo "cartesio-" . "eseguito";' );

	list( $c1, $b1 ) = cartesio_sicurezza_prova_file( $url . '/' . $nome . '.txt' );
	list( $c2, $b2 ) = cartesio_sicurezza_prova_file( $url . '/' . $nome . '.php' );

	$pulisci();

	if ( 200 !== $c1 || 'cartesio-ok' !== $b1 ) {
		// La regola ha rotto la lettura dei file normali: si torna indietro.
		if ( null === $prima ) {
			unlink( $regole );
		} else {
			file_put_contents( $regole, $prima );
		}

		return array( false, sprintf( 'Con la regola i file caricati non si leggevano più (risposta %d): ho rimesso tutto com\'era.', $c1 ) );
	}
	// phpcs:enable

	if ( false !== strpos( $b2, 'cartesio-eseguito' ) ) {
		return array( false, 'Il server ignora il file .htaccess: il PHP tra i file caricati si esegue ancora. Serve una regola nella configurazione del server.' );
	}

	return array( true, sprintf( 'PHP non eseguibile tra i file caricati (risposta %d a un file PHP di prova, file normali a posto).', $c2 ) );
}
