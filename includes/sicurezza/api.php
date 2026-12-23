<?php
/**
 * Sicurezza: rapporto, accesso via REST e WP-CLI.
 *
 * GET /wp-json/cartesio/v1/sicurezza?eventi=100&dopo=1234&controlla=1
 *
 * Risponde agli amministratori collegati, oppure a chi manda la chiave
 * CARTESIO_SICUREZZA_TOKEN (dal .env o da una costante) in «Authorization:
 * Bearer …» o in «X-Cartesio-Token». Senza chiave configurata, solo gli
 * amministratori. Serve a chi tiene d'occhio più siti da un posto solo.
 *
 * @package Cartesio\Toolkit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Chiave per leggere il rapporto da fuori.
 *
 * @return string Vuota se non configurata o troppo corta.
 */
function cartesio_sicurezza_token() {
	$chiave = cartesio_sicurezza_env( 'CARTESIO_SICUREZZA_TOKEN' );
	$chiave = is_string( $chiave ) ? trim( $chiave ) : '';

	return strlen( $chiave ) >= 24 ? $chiave : '';
}

/**
 * Righe del registro, dalla più recente.
 *
 * @param int    $quante Quante righe.
 * @param int    $dopo   Solo quelle con id maggiore di questo.
 * @param string $regola Solo questa regola.
 * @return array
 */
function cartesio_sicurezza_eventi( $quante = 50, $dopo = 0, $regola = '' ) {
	global $wpdb;

	if ( ! cartesio_sicurezza_pronto() ) {
		return array();
	}

	$t      = cartesio_sicurezza_table( 'eventi' );
	$quante = max( 1, min( 1000, (int) $quante ) );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( '' !== $regola ) {
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE id > %d AND regola = %s ORDER BY id DESC LIMIT %d", $dopo, $regola, $quante ), ARRAY_A );
	}

	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE id > %d ORDER BY id DESC LIMIT %d", $dopo, $quante ), ARRAY_A );
	// phpcs:enable
}

/**
 * Indirizzi fermi in questo momento.
 *
 * @return array
 */
function cartesio_sicurezza_fermi() {
	global $wpdb;

	if ( ! cartesio_sicurezza_pronto() ) {
		return array();
	}

	$t = cartesio_sicurezza_table( 'blocchi' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT ip, tipo, fino, motivo, creato FROM {$t} WHERE fino > %d ORDER BY fino DESC LIMIT 500", time() ), ARRAY_A );
}

/**
 * Il rapporto: scudo, semaforo della sentinella, amministratori.
 *
 * @return array
 */
function cartesio_sicurezza_rapporto() {
	global $wpdb;

	$cfg     = cartesio_sicurezza_config();
	$per_ora = array();
	$sette   = 0;
	$zitti   = 0;

	if ( cartesio_sicurezza_pronto() ) {
		$t = cartesio_sicurezza_table( 'eventi' );
		$c = cartesio_sicurezza_table( 'conta' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT regola, azione, COUNT(*) AS n FROM {$t} WHERE quando >= %s GROUP BY regola, azione", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), ARRAY_A ) as $r ) {
			$per_ora[ $r['regola'] ][ $r['azione'] ] = (int) $r['n'];
		}

		$sette = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE quando >= %s AND azione = %s", gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ), 'bloccato' ) );
		$zitti = (int) $wpdb->get_var( $wpdb->prepare( "SELECT n FROM {$c} WHERE ip = %s AND tipo = %s AND inizio >= %d", '(respinti)', 'z', time() - DAY_IN_SECONDS ) );
		// phpcs:enable
	}

	$amministratori = array();

	foreach ( cartesio_sicurezza_amministratori() as $a ) {
		$amministratori[] = array(
			'nome'           => $a['nome'],
			'registrato'     => $a['registrato'],
			'ultimo_accesso' => $a['accesso'] ? gmdate( 'Y-m-d H:i:s', $a['accesso'] ) : '',
		);
	}

	return array(
		'sito'           => home_url(),
		'ambiente'       => defined( 'WP_ENV' ) ? WP_ENV : 'production',
		'toolkit'        => CARTESIO_TOOLKIT_VERSION,
		'wordpress'      => get_bloginfo( 'version' ),
		'php'            => PHP_VERSION,
		'ora'            => gmdate( 'Y-m-d H:i:s' ),
		'scudo'          => array(
			'acceso'           => ! $cfg['spento'],
			'modo'             => $cfg['modo'],
			'blocca'           => array_values( (array) $cfg['blocca'] ),
			'ultime_24_ore'    => $per_ora,
			'fermati_7_giorni' => $sette,
			'respinti_24_ore'  => $zitti,
			'indirizzi_fermi'  => count( cartesio_sicurezza_fermi() ),
			'due_passaggi'     => ! empty( $cfg['due_passaggi'] ) && class_exists( 'Two_Factor_Core' ),
		),
		'sentinella'     => cartesio_sicurezza_stato(),
		'amministratori' => $amministratori,
	);
}

/**
 * Permesso di lettura per la REST.
 *
 * @param WP_REST_Request $richiesta Richiesta.
 * @return bool
 */
function cartesio_sicurezza_rest_permission( $richiesta ) {
	if ( current_user_can( 'manage_options' ) ) {
		return true;
	}

	$chiave = cartesio_sicurezza_token();

	if ( '' === $chiave ) {
		return false;
	}

	$inviata = (string) $richiesta->get_header( 'x_cartesio_token' );

	if ( '' === $inviata && preg_match( '/^Bearer\s+(\S+)$/i', (string) $richiesta->get_header( 'authorization' ), $m ) ) {
		$inviata = $m[1];
	}

	return '' !== $inviata && hash_equals( $chiave, $inviata );
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'cartesio/v1',
			'/sicurezza',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'cartesio_sicurezza_rest_permission',
				'args'                => array(
					'eventi'    => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'dopo'      => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'controlla' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'callback'            => function ( $richiesta ) {
					$stato = cartesio_sicurezza_stato();

					// Controllo fresco a richiesta, ma non più di una volta l'ora.
					if ( $richiesta['controlla'] && ( ! $stato || strtotime( $stato['quando'] . ' UTC' ) < time() - HOUR_IN_SECONDS ) ) {
						cartesio_sicurezza_controlla();
					}

					$dati = cartesio_sicurezza_rapporto();

					if ( (int) $richiesta['eventi'] > 0 ) {
						$dati['eventi'] = cartesio_sicurezza_eventi( (int) $richiesta['eventi'], (int) $richiesta['dopo'] );
					}

					$risposta = rest_ensure_response( $dati );
					$risposta->header( 'Cache-Control', 'no-store, private' );

					return $risposta;
				},
			)
		);
	}
);

/*
 * ─── WP-CLI ─────────────────────────────────────────────────────────────────
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * La sicurezza del sito: scudo, sentinella, indirizzi fermati.
 */
class Cartesio_Sicurezza_CLI {

	/**
	 * Mostra lo stato: scudo, semaforo della sentinella, amministratori.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table o json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cartesio sicurezza stato
	 *
	 * @param array $args       Argomenti posizionali.
	 * @param array $assoc_args Opzioni.
	 */
	public function stato( $args, $assoc_args ) {
		$dati = cartesio_sicurezza_rapporto();

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::line( (string) wp_json_encode( $dati, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		$s = $dati['scudo'];

		WP_CLI::log( sprintf( 'Scudo: %s (%s). Fermati negli ultimi 7 giorni: %d. Indirizzi fermi ora: %d.', $s['acceso'] ? 'acceso' : 'SPENTO', $s['modo'], $s['fermati_7_giorni'], $s['indirizzi_fermi'] ) );

		foreach ( $s['ultime_24_ore'] as $regola => $azioni ) {
			WP_CLI::log( sprintf( '  ultime 24 ore, %s: %s', $regola, implode( ', ', array_map( fn( $a, $n ) => $n . ' ' . $a, array_keys( $azioni ), $azioni ) ) ) );
		}

		$stato = $dati['sentinella'];

		if ( ! $stato ) {
			WP_CLI::log( 'Sentinella: mai girata. Lancia «wp cartesio sicurezza controlla».' );
		} else {
			WP_CLI::log( sprintf( 'Sentinella: %s (controllo del %s, %s s).', strtoupper( $stato['livello'] ), get_date_from_gmt( $stato['quando'], 'd/m/Y H:i' ), $stato['durata'] ) );

			foreach ( $stato['voci'] as $v ) {
				WP_CLI::log( sprintf( '  [%s] %s', $v['livello'], $v['testo'] ) );

				foreach ( $v['dettagli'] as $d ) {
					WP_CLI::log( '      ' . $d );
				}
			}
		}

		WP_CLI::log( 'Amministratori: ' . implode( ', ', array_map( fn( $a ) => $a['nome'] . ( $a['ultimo_accesso'] ? ' (ultimo accesso ' . get_date_from_gmt( $a['ultimo_accesso'], 'd/m/Y' ) . ')' : '' ), $dati['amministratori'] ) ) );
	}

	/**
	 * Lancia adesso il controllo della sentinella.
	 *
	 * @param array $args       Argomenti posizionali.
	 * @param array $assoc_args Opzioni.
	 */
	public function controlla( $args, $assoc_args ) {
		if ( ! cartesio_sicurezza_pronto() ) {
			cartesio_sicurezza_install();
		}

		$stato = cartesio_sicurezza_controlla();

		$this->stato( $args, $assoc_args );

		if ( 'rosso' === $stato['livello'] ) {
			WP_CLI::warning( 'Ci sono voci rosse. Se il cambiamento è voluto: wp cartesio sicurezza conferma' );
		}
	}

	/**
	 * Prende lo stato di adesso (codice e amministratori) come riferimento.
	 *
	 * Da usare quando un cambiamento segnalato è voluto. Dopo un deploy non
	 * serve: lo fa da solo `wp cartesio migrate`.
	 *
	 * ## OPTIONS
	 *
	 * [--cosa=<cosa>]
	 * : tutto, codice o amministratori.
	 * ---
	 * default: tutto
	 * ---
	 *
	 * @param array $args       Argomenti posizionali.
	 * @param array $assoc_args Opzioni.
	 */
	public function conferma( $args, $assoc_args ) {
		$base = cartesio_sicurezza_conferma( $assoc_args['cosa'] ?? 'tutto', 'a mano da WP-CLI' );

		cartesio_sicurezza_controlla();

		WP_CLI::success( sprintf( 'Riferimento aggiornato: %d file di codice, %d amministratori.', (int) ( $base['codice_n'] ?? 0 ), count( (array) ( $base['amministratori'] ?? array() ) ) ) );
	}

	/**
	 * Mostra le ultime righe del registro dello scudo.
	 *
	 * ## OPTIONS
	 *
	 * [--n=<n>]
	 * : Quante righe.
	 * ---
	 * default: 30
	 * ---
	 *
	 * [--regola=<regola>]
	 * : Solo una regola (sonda, carica, percorso, accesso, utenti, xmlrpc, sql…).
	 *
	 * [--format=<format>]
	 * : table, json o csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Argomenti posizionali.
	 * @param array $assoc_args Opzioni.
	 */
	public function eventi( $args, $assoc_args ) {
		$righe = cartesio_sicurezza_eventi( (int) ( $assoc_args['n'] ?? 30 ), 0, (string) ( $assoc_args['regola'] ?? '' ) );

		if ( ! $righe ) {
			WP_CLI::log( 'Registro vuoto.' );
			return;
		}

		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $righe, array( 'id', 'quando', 'ip', 'regola', 'azione', 'metodo', 'uri', 'dettaglio' ) );
	}

	/**
	 * Elenca gli indirizzi fermi in questo momento.
	 *
	 * @param array $args       Argomenti posizionali.
	 * @param array $assoc_args Opzioni.
	 */
	public function fermi( $args, $assoc_args ) {
		$righe = array_map(
			function ( $r ) {
				$r['fino'] = wp_date( 'd/m/Y H:i', (int) $r['fino'] );

				return $r;
			},
			cartesio_sicurezza_fermi()
		);

		if ( ! $righe ) {
			WP_CLI::log( 'Nessun indirizzo fermo.' );
			return;
		}

		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $righe, array( 'ip', 'tipo', 'fino', 'motivo' ) );
	}

	/**
	 * Toglie il fermo a un indirizzo.
	 *
	 * ## OPTIONS
	 *
	 * <indirizzo>
	 * : L'indirizzo da sbloccare.
	 *
	 * @param array $args Argomenti posizionali.
	 */
	public function sblocca( $args ) {
		$n = Cartesio_Scudo::sblocca( $args[0] );

		if ( $n ) {
			WP_CLI::success( sprintf( '%s sbloccato.', $args[0] ) );
		} else {
			WP_CLI::log( sprintf( '%s non era fermo.', $args[0] ) );
		}
	}

	/**
	 * Ferma un indirizzo su tutto il sito.
	 *
	 * ## OPTIONS
	 *
	 * <indirizzo>
	 * : L'indirizzo da fermare.
	 *
	 * [--ore=<ore>]
	 * : Per quante ore.
	 * ---
	 * default: 24
	 * ---
	 *
	 * @param array $args       Argomenti posizionali.
	 * @param array $assoc_args Opzioni.
	 */
	public function ferma( $args, $assoc_args ) {
		$ore = max( 1, (int) ( $assoc_args['ore'] ?? 24 ) );

		if ( ! cartesio_sicurezza_pronto() ) {
			cartesio_sicurezza_install();
		}

		if ( ! Cartesio_Scudo::blocca_ip( $args[0], $ore * HOUR_IN_SECONDS, 'tutto', 'a mano da WP-CLI' ) ) {
			WP_CLI::error( 'Indirizzo non valido.' );
		}

		WP_CLI::success( sprintf( '%s fermo per %d ore.', $args[0], $ore ) );
	}

	/**
	 * Impedisce l'esecuzione di PHP tra i file caricati.
	 *
	 * Scrive la regola nel file .htaccess della cartella dei file caricati e
	 * verifica subito: se un file normale non si legge più, rimette tutto
	 * com'era. Sui server che non leggono .htaccess (nginx) lo dice.
	 *
	 * @param array $args Argomenti posizionali.
	 */
	public function blinda( $args ) {
		unset( $args );

		list( $ok, $messaggio ) = cartesio_sicurezza_blinda_caricati();

		if ( $ok ) {
			WP_CLI::success( $messaggio );
		} else {
			WP_CLI::warning( $messaggio );
		}
	}
}

WP_CLI::add_command( 'cartesio sicurezza', 'Cartesio_Sicurezza_CLI' );

/*
 * Dopo ogni deploy (`wp cartesio migrate`, anche senza migration in sospeso)
 * il codice appena pubblicato diventa il riferimento della sentinella.
 */
WP_CLI::add_hook(
	'after_invoke:cartesio migrate',
	function () {
		if ( ! cartesio_sicurezza_pronto() ) {
			cartesio_sicurezza_install();
		}

		$base  = cartesio_sicurezza_conferma( 'codice', 'deploy' );
		$stato = cartesio_sicurezza_controlla();

		WP_CLI::log( sprintf( 'Sicurezza: impronta del codice presa (%d file). Sentinella: %s.', (int) $base['codice_n'], $stato['livello'] ) );
	}
);
