<?php
/**
 * Sicurezza: la sentinella.
 *
 * Una volta al giorno (e a comando) guarda se nel sito è cambiato qualcosa
 * che non doveva cambiare:
 *
 * - amministratori: ne è comparso uno nuovo, o a uno è cambiata l'email;
 * - codice: file PHP modificati, comparsi o spariti rispetto all'ultima
 *   impronta (presa a ogni deploy, dopo `wp cartesio migrate`);
 * - file caricati: PHP dove dovrebbero esserci solo immagini e documenti;
 * - impostazioni: registrazione aperta con ruolo alto, errori a schermo.
 *
 * Il risultato è un semaforo (verde, giallo, rosso) con le voci, salvato
 * nell'opzione `cartesio_sicurezza_stato` e letto da pannello, WP-CLI e REST.
 *
 * @package Cartesio\Toolkit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cartella da cui partono i percorsi dell'impronta e cartelle da leggere.
 *
 * Bedrock: la radice del progetto (web/, vendor/, config/). WordPress
 * classico: la cartella di WordPress.
 *
 * @return array [ radice, cartelle ]
 */
function cartesio_sicurezza_radici() {
	$contenuti = wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) );
	$progetto  = dirname( $contenuti, 2 );

	if ( 'app' === basename( $contenuti ) && is_file( $progetto . '/vendor/autoload.php' ) && is_dir( $progetto . '/config' ) ) {
		$cartelle = array( dirname( $contenuti ), $progetto . '/vendor', $progetto . '/config' );

		return array( $progetto, $cartelle );
	}

	$radice   = wp_normalize_path( untrailingslashit( ABSPATH ) );
	$cartelle = array( $radice );

	// Contenuti spostati fuori dalla cartella di WordPress.
	if ( 0 !== strpos( $contenuti . '/', $radice . '/' ) ) {
		$cartelle[] = $contenuti;
	}

	return array( $radice, $cartelle );
}

/**
 * Percorsi che l'impronta non guarda: cartelle che cambiano da sole.
 *
 * @return string Espressione regolare sul percorso relativo.
 */
function cartesio_sicurezza_ignora() {
	$caricati       = wp_get_upload_dir();
	list( $radice ) = cartesio_sicurezza_radici();

	$rel = ltrim( str_replace( $radice, '', wp_normalize_path( untrailingslashit( $caricati['basedir'] ) ) ), '/' );

	$parti = array(
		'^' . preg_quote( $rel, '#' ) . '/',
		'(?:^|/)(?:cache|upgrade|upgrade-temp-backup|languages|node_modules|\.git|wp-rocket-config|w3tc-config|wflogs)/',
		'(?:^|/)(?:advanced-cache|object-cache)\.php$',
	);

	/**
	 * Percorsi (espressioni regolari sul percorso relativo) che l'impronta del codice non guarda.
	 *
	 * @param array $parti Espressioni.
	 */
	$parti = (array) apply_filters( 'cartesio_sicurezza_ignora', $parti );

	return '#' . implode( '|', $parti ) . '#';
}

/**
 * Impronta del codice: percorso relativo => impronta del contenuto.
 *
 * Guarda i file che il server può eseguire o che ne cambiano il
 * comportamento: PHP e simili, .htaccess, .user.ini, php.ini.
 *
 * @return array
 */
function cartesio_sicurezza_impronta() {
	list( $radice, $cartelle ) = cartesio_sicurezza_radici();

	$ignora = cartesio_sicurezza_ignora();
	$file   = array();

	foreach ( $cartelle as $cartella ) {
		if ( ! is_dir( $cartella ) ) {
			continue;
		}

		try {
			$giro = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $cartella, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS ),
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);

			foreach ( $giro as $f ) {
				$nome = $f->getFilename();

				if ( ! preg_match( '#(?:\.(?:php\d?|phtml|phar|pht|phps|inc)|^\.htaccess|^\.user\.ini|^php\.ini)$#i', $nome ) || ! $f->isFile() ) {
					continue;
				}

				$rel = ltrim( str_replace( $radice, '', wp_normalize_path( $f->getPathname() ) ), '/' );

				if ( preg_match( $ignora, $rel ) ) {
					continue;
				}

				$file[ $rel ] = substr( (string) md5_file( $f->getPathname() ), 0, 20 );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	ksort( $file );

	return $file;
}

/**
 * File PHP tra i file caricati (dove non devono esserci).
 *
 * I file `index.php` vuoti o di solo commento, messi da alcuni plugin per
 * nascondere l'elenco della cartella, non contano.
 *
 * @param int $massimo Quanti elencarne al più.
 * @return array Percorsi relativi alla cartella dei file caricati.
 */
function cartesio_sicurezza_php_caricati( $massimo = 50 ) {
	$caricati = wp_get_upload_dir();
	$dir      = wp_normalize_path( untrailingslashit( $caricati['basedir'] ) );
	$trovati  = array();

	if ( ! is_dir( $dir ) ) {
		return $trovati;
	}

	try {
		$giro = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS ),
			RecursiveIteratorIterator::LEAVES_ONLY,
			RecursiveIteratorIterator::CATCH_GET_CHILD
		);

		foreach ( $giro as $f ) {
			if ( ! preg_match( '#\.(?:php\d?|phtml|phar|pht|phps)$#i', $f->getFilename() ) || ! $f->isFile() ) {
				continue;
			}

			if ( 'index.php' === $f->getFilename() && $f->getSize() < 200 ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions
				$codice = trim( (string) preg_replace( '#/\*.*?\*/|//[^\n]*|\#[^\n]*#s', '', (string) file_get_contents( $f->getPathname() ) ) );

				if ( in_array( $codice, array( '', '<?php', '<?php ?>' ), true ) ) {
					continue;
				}
			}

			$trovati[] = ltrim( str_replace( $dir, '', wp_normalize_path( $f->getPathname() ) ), '/' );

			if ( count( $trovati ) >= $massimo ) {
				break;
			}
		}
	} catch ( \Throwable $e ) {
		unset( $e );
	}

	return $trovati;
}

/**
 * Amministratori del sito: id => dati.
 *
 * @return array
 */
function cartesio_sicurezza_amministratori() {
	$elenco = array();

	foreach ( get_users(
		array(
			'capability' => 'manage_options',
			'fields'     => array( 'ID', 'user_login', 'user_email', 'user_registered' ),
			'orderby'    => 'ID',
		)
	) as $u ) {
		$elenco[ (int) $u->ID ] = array(
			'nome'       => (string) $u->user_login,
			'email'      => substr( md5( strtolower( (string) $u->user_email ) ), 0, 12 ),
			'registrato' => (string) $u->user_registered,
			'accesso'    => (int) get_user_meta( $u->ID, 'cartesio_ultimo_accesso', true ),
		);
	}

	return $elenco;
}

/**
 * Lo stato di riferimento: quello con cui la sentinella confronta.
 *
 * @return array
 */
function cartesio_sicurezza_base() {
	$base = get_option( 'cartesio_sicurezza_base' );

	return is_array( $base ) ? $base : array();
}

/**
 * L'impronta del codice salvata nel riferimento.
 *
 * @param array $base Riferimento.
 * @return array
 */
function cartesio_sicurezza_base_codice( $base ) {
	if ( empty( $base['codice'] ) || ! is_string( $base['codice'] ) ) {
		return array();
	}

	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.NoSilencedErrors
	$testo = @gzuncompress( (string) base64_decode( $base['codice'] ) );
	$file  = is_string( $testo ) ? json_decode( $testo, true ) : null;

	return is_array( $file ) ? $file : array();
}

/**
 * Prende lo stato di adesso come riferimento.
 *
 * Si chiama da sola dopo ogni deploy (`wp cartesio migrate`) e dopo gli
 * aggiornamenti fatti dal pannello; a mano con `wp cartesio sicurezza conferma`.
 *
 * @param string $cosa tutto | codice | amministratori.
 * @param string $chi  Chi lo ha chiesto (per il registro).
 * @return array Il nuovo riferimento.
 */
function cartesio_sicurezza_conferma( $cosa = 'tutto', $chi = '' ) {
	$base = cartesio_sicurezza_base();

	if ( 'amministratori' !== $cosa ) {
		$file = cartesio_sicurezza_impronta();

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$base['codice']        = base64_encode( (string) gzcompress( (string) wp_json_encode( $file ), 6 ) );
		$base['codice_n']      = count( $file );
		$base['codice_unica']  = md5( (string) wp_json_encode( $file ) );
		$base['codice_quando'] = gmdate( 'Y-m-d H:i:s' );
		$base['codice_chi']    = $chi;
	}

	if ( 'codice' !== $cosa ) {
		$base['amministratori']        = array();
		$base['amministratori_quando'] = gmdate( 'Y-m-d H:i:s' );

		foreach ( cartesio_sicurezza_amministratori() as $id => $a ) {
			$base['amministratori'][ $id ] = array(
				'nome'  => $a['nome'],
				'email' => $a['email'],
			);
		}
	}

	update_option( 'cartesio_sicurezza_base', $base, false );

	return $base;
}

/**
 * Il controllo: confronta il sito con il riferimento e salva il semaforo.
 *
 * @return array Stato: quando, livello (verde | giallo | rosso), voci.
 */
function cartesio_sicurezza_controlla() {
	global $wpdb;

	$inizio = microtime( true );

	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	$cfg  = cartesio_sicurezza_config();
	$base = cartesio_sicurezza_base();
	$voci = array();

	$voce = function ( $chiave, $livello, $testo, $dettagli = array() ) use ( &$voci ) {
		$voci[] = array(
			'chiave'   => $chiave,
			'livello'  => $livello,
			'testo'    => $testo,
			'dettagli' => array_values( array_slice( (array) $dettagli, 0, 30 ) ),
		);
	};

	// La prima volta non c'è niente con cui confrontare: si prende lo stato di adesso.
	if ( empty( $base['codice'] ) || ! isset( $base['amministratori'] ) ) {
		$base = cartesio_sicurezza_conferma( empty( $base['codice'] ) && ! isset( $base['amministratori'] ) ? 'tutto' : ( empty( $base['codice'] ) ? 'codice' : 'amministratori' ), 'primo controllo' );
	}

	// Amministratori.
	$adesso = cartesio_sicurezza_amministratori();
	$nuovi  = array();
	$email  = array();

	foreach ( $adesso as $id => $a ) {
		if ( ! isset( $base['amministratori'][ $id ] ) || $base['amministratori'][ $id ]['nome'] !== $a['nome'] ) {
			$nuovi[] = sprintf( '%s (registrato il %s)', $a['nome'], substr( $a['registrato'], 0, 10 ) );
		} elseif ( $base['amministratori'][ $id ]['email'] !== $a['email'] ) {
			$email[] = $a['nome'];
		}
	}

	if ( $nuovi ) {
		$voce( 'amministratori', 'rosso', sprintf( 'Amministratori nuovi: %d.', count( $nuovi ) ), $nuovi );
	} elseif ( $email ) {
		$voce( 'amministratori', 'giallo', 'Email cambiata a un amministratore.', $email );
	} else {
		$voce( 'amministratori', 'verde', sprintf( 'Amministratori: %d, nessuno nuovo.', count( $adesso ) ) );
	}

	foreach ( $adesso as $a ) {
		if ( 'admin' === strtolower( $a['nome'] ) ) {
			$voce( 'nome_admin', 'giallo', 'C\'è un amministratore che si chiama «admin»: è il primo nome che viene provato.' );
		}
	}

	// Codice.
	$file       = cartesio_sicurezza_impronta();
	$prima      = cartesio_sicurezza_base_codice( $base );
	$modificati = array();
	$comparsi   = array();

	foreach ( $file as $percorso => $impronta ) {
		if ( ! isset( $prima[ $percorso ] ) ) {
			$comparsi[] = $percorso;
		} elseif ( $prima[ $percorso ] !== $impronta ) {
			$modificati[] = $percorso;
		}
	}

	$spariti = array_keys( array_diff_key( $prima, $file ) );
	$dal     = isset( $base['codice_quando'] ) ? get_date_from_gmt( $base['codice_quando'], 'd/m/Y H:i' ) : '';

	if ( $modificati || $comparsi ) {
		$voce(
			'codice',
			'rosso',
			sprintf( 'Codice cambiato dopo l\'ultimo deploy (%s): %d file modificati, %d comparsi, %d spariti.', $dal, count( $modificati ), count( $comparsi ), count( $spariti ) ),
			array_merge(
				array_map( fn( $p ) => 'modificato: ' . $p, $modificati ),
				array_map( fn( $p ) => 'comparso: ' . $p, $comparsi ),
				array_map( fn( $p ) => 'sparito: ' . $p, $spariti )
			)
		);
	} elseif ( $spariti ) {
		$voce( 'codice', 'giallo', sprintf( 'File di codice spariti dopo l\'ultimo deploy (%s): %d.', $dal, count( $spariti ) ), $spariti );
	} else {
		$voce( 'codice', 'verde', sprintf( 'Codice uguale all\'ultimo deploy (%s): %d file controllati.', $dal, count( $file ) ) );
	}

	// PHP tra i file caricati.
	$php = cartesio_sicurezza_php_caricati();

	if ( $php ) {
		$voce( 'caricati', 'rosso', sprintf( 'File PHP tra i file caricati: %d%s.', count( $php ), count( $php ) >= 50 ? ' o più' : '' ), $php );
	} else {
		$voce( 'caricati', 'verde', 'Nessun file PHP tra i file caricati.' );
	}

	// Impostazioni.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$ruolo = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'default_role' ) );

	if ( in_array( $ruolo, array( 'administrator', 'editor', 'shop_manager' ), true ) ) {
		$voce( 'registrazione', 'rosso', sprintf( 'Il ruolo per chi si registra è «%s»: qualcuno ha cambiato le impostazioni. Il toolkit lo tiene comunque a «sottoscrittore».', $ruolo ) );
	}

	if ( defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY && defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! defined( 'WP_ENV' ) || 'production' === WP_ENV ) ) {
		$voce( 'errori', 'giallo', 'Gli errori di PHP vengono mostrati ai visitatori.' );
	}

	if ( ( ! defined( 'WP_ENV' ) || 'production' === WP_ENV ) && 0 !== strpos( home_url(), 'https://' ) ) {
		$voce( 'https', 'giallo', 'Il sito non usa https.' );
	}

	// Aggiornamenti: una versione di correzione di WordPress va messa presto, le altre sono solo una nota.
	$nucleo  = get_site_transient( 'update_core' );
	$attuale = get_bloginfo( 'version' );
	$ramo    = implode( '.', array_slice( explode( '.', $attuale ), 0, 2 ) );
	$offerte = array();

	foreach ( is_object( $nucleo ) && ! empty( $nucleo->updates ) ? (array) $nucleo->updates : array() as $u ) {
		$v = isset( $u->version ) ? (string) $u->version : ( isset( $u->current ) ? (string) $u->current : '' );

		if ( '' !== $v && version_compare( $v, $attuale, '>' ) ) {
			$offerte[ $v ] = 0 === strpos( $v . '.', $ramo . '.' );
		}
	}

	$plugin   = get_site_transient( 'update_plugins' );
	$n_plugin = is_object( $plugin ) && ! empty( $plugin->response ) ? count( (array) $plugin->response ) : 0;

	if ( in_array( true, $offerte, true ) ) {
		$voce( 'aggiornamenti', 'giallo', sprintf( 'WordPress %s: c\'è una versione di correzione (%s). Plugin da aggiornare: %d.', $attuale, implode( ', ', array_keys( array_filter( $offerte ) ) ), $n_plugin ) );
	} elseif ( $offerte || $n_plugin ) {
		$voce( 'aggiornamenti', 'nota', sprintf( 'WordPress %s%s. Plugin da aggiornare: %d.', $attuale, $offerte ? ' (disponibile ' . implode( ', ', array_keys( $offerte ) ) . ')' : '', $n_plugin ) );
	}

	// Scudo.
	if ( $cfg['spento'] ) {
		$voce( 'scudo', 'giallo', 'Lo scudo è spento (CARTESIO_SICUREZZA_OFF).' );
	} elseif ( 'blocca' !== $cfg['modo'] ) {
		$voce( 'scudo', 'giallo', 'Lo scudo osserva soltanto: non ferma nessuno.' );
	} else {
		$voce( 'scudo', 'verde', 'Scudo acceso: ' . implode( ', ', (array) $cfg['blocca'] ) . '.' );
	}

	$livelli = array_column( $voci, 'livello' );
	$stato   = array(
		'quando'  => gmdate( 'Y-m-d H:i:s' ),
		'livello' => in_array( 'rosso', $livelli, true ) ? 'rosso' : ( in_array( 'giallo', $livelli, true ) ? 'giallo' : 'verde' ),
		'voci'    => $voci,
		'codice'  => array(
			'file'      => count( $file ),
			'unica'     => md5( (string) wp_json_encode( $file ) ),
			'deploy'    => isset( $base['codice_unica'] ) ? $base['codice_unica'] : '',
			'deploy_il' => isset( $base['codice_quando'] ) ? $base['codice_quando'] : '',
		),
		'durata'  => round( microtime( true ) - $inizio, 2 ),
	);

	update_option( 'cartesio_sicurezza_stato', $stato, false );

	cartesio_sicurezza_allarme( $stato );

	return $stato;
}

/**
 * L'ultimo stato salvato.
 *
 * @return array Vuoto se il controllo non è mai girato.
 */
function cartesio_sicurezza_stato() {
	$stato = get_option( 'cartesio_sicurezza_stato' );

	return is_array( $stato ) ? $stato : array();
}

/**
 * Avvisa quando compare qualcosa di rosso (una volta sola per ogni novità).
 *
 * @param array $stato Stato appena calcolato.
 */
function cartesio_sicurezza_allarme( $stato ) {
	$rosse = array_values(
		array_filter(
			$stato['voci'],
			function ( $v ) {
				return 'rosso' === $v['livello'];
			}
		)
	);

	if ( ! $rosse ) {
		delete_option( 'cartesio_sicurezza_allarme' );
		return;
	}

	$firma = md5( (string) wp_json_encode( $rosse ) );

	if ( get_option( 'cartesio_sicurezza_allarme' ) === $firma ) {
		return;
	}

	update_option( 'cartesio_sicurezza_allarme', $firma, false );

	/**
	 * La sentinella ha trovato qualcosa di grave.
	 *
	 * @param array $rosse Voci rosse.
	 * @param array $stato Stato completo.
	 */
	do_action( 'cartesio_sicurezza_allarme', $rosse, $stato );

	$cfg = cartesio_sicurezza_config();

	if ( '' === $cfg['email'] || ! is_email( $cfg['email'] ) ) {
		return;
	}

	$righe = array( 'La sentinella di ' . home_url() . ' ha trovato:', '' );

	foreach ( $rosse as $v ) {
		$righe[] = '- ' . $v['testo'];

		foreach ( array_slice( $v['dettagli'], 0, 15 ) as $d ) {
			$righe[] = '    ' . $d;
		}
	}

	$righe[] = '';
	$righe[] = 'Dettagli nel pannello: Strumenti > Sicurezza, oppure «wp cartesio sicurezza stato».';

	wp_mail( $cfg['email'], '[Sicurezza] ' . wp_parse_url( home_url(), PHP_URL_HOST ) . ': da guardare subito', implode( "\n", $righe ) );
}

/**
 * Dopo un aggiornamento fatto dal pannello (siti senza deploy) il codice
 * cambia per forza: si riprende l'impronta, un minuto dopo.
 */
add_action(
	'upgrader_process_complete',
	function () {
		if ( ! wp_next_scheduled( 'cartesio_sicurezza_dopo_aggiornamento' ) ) {
			wp_schedule_single_event( time() + 60, 'cartesio_sicurezza_dopo_aggiornamento' );
		}
	}
);

add_action(
	'cartesio_sicurezza_dopo_aggiornamento',
	function () {
		cartesio_sicurezza_conferma( 'codice', 'aggiornamento dal pannello' );
	}
);
