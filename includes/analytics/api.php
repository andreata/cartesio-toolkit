<?php
/**
 * Statistiche: accesso via REST (per i report Cartesio) e WP-CLI.
 *
 * GET /wp-json/cartesio/v1/statistiche?dal=2026-11-01&al=2026-11-30&limite=100
 *
 * Risponde a chi è collegato con la capacità delle statistiche, oppure a chi
 * manda la chiave CARTESIO_ANALYTICS_TOKEN (dal .env o da una costante) in
 * «Authorization: Bearer …» o in «X-Cartesio-Token» (alcuni hosting tolgono
 * l'intestazione Authorization). Senza chiave configurata, solo gli utenti.
 *
 * @package Cartesio\Toolkit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Chiave per leggere le statistiche da fuori.
 *
 * @return string Vuota se non configurata o troppo corta.
 */
function cartesio_analytics_token() {
	$chiave = defined( 'CARTESIO_ANALYTICS_TOKEN' ) ? CARTESIO_ANALYTICS_TOKEN : getenv( 'CARTESIO_ANALYTICS_TOKEN' );
	$chiave = is_string( $chiave ) ? trim( $chiave ) : '';

	return strlen( $chiave ) >= 24 ? $chiave : '';
}

/**
 * Permesso di lettura per la REST.
 *
 * @param WP_REST_Request $richiesta Richiesta.
 * @return bool
 */
function cartesio_analytics_rest_permission( $richiesta ) {
	if ( current_user_can( cartesio_analytics_capability() ) ) {
		return true;
	}

	$chiave = cartesio_analytics_token();

	if ( '' === $chiave ) {
		return false;
	}

	$inviata = (string) $richiesta->get_header( 'x_cartesio_token' );

	if ( '' === $inviata && preg_match( '/^Bearer\s+(\S+)$/i', (string) $richiesta->get_header( 'authorization' ), $m ) ) {
		$inviata = $m[1];
	}

	return '' !== $inviata && hash_equals( $chiave, $inviata );
}

/**
 * Data valida in formato Y-m-d?
 *
 * @param string $data Data.
 * @return bool
 */
function cartesio_analytics_valid_date( $data ) {
	$d = DateTime::createFromFormat( 'Y-m-d', (string) $data );

	return $d && $d->format( 'Y-m-d' ) === $data;
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'cartesio/v1',
			'/statistiche',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'cartesio_analytics_rest_permission',
				'args'                => array(
					'dal'    => array(
						'type'              => 'string',
						'validate_callback' => function ( $v ) {
							return cartesio_analytics_valid_date( $v );
						},
					),
					'al'     => array(
						'type'              => 'string',
						'validate_callback' => function ( $v ) {
							return cartesio_analytics_valid_date( $v );
						},
					),
					'limite' => array(
						'type'    => 'integer',
						'default' => 100,
						'minimum' => 1,
						'maximum' => 500,
					),
				),
				'callback'            => function ( WP_REST_Request $richiesta ) {
					list( $dal, $al ) = cartesio_analytics_range( 30 );

					$dal = $richiesta['dal'] ? $richiesta['dal'] : $dal;
					$al  = $richiesta['al'] ? $richiesta['al'] : $al;

					if ( $dal > $al || ( strtotime( $al ) - strtotime( $dal ) ) > 400 * DAY_IN_SECONDS ) {
						return new WP_Error( 'cartesio_periodo', __( 'Periodo non valido: al massimo 400 giorni, «dal» prima di «al».', 'cartesio' ), array( 'status' => 400 ) );
					}

					global $wpdb;

					$primo     = $wpdb->get_var( 'SELECT MIN(giorno) FROM ' . cartesio_analytics_table( 'giorni' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
					$dettaglio = $wpdb->get_var( 'SELECT MIN(giorno) FROM ' . cartesio_analytics_table( 'eventi' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

					$risposta = array(
						'sito'          => home_url( '/' ),
						'versione'      => CARTESIO_TOOLKIT_VERSION,
						'generato'      => current_time( 'c' ),
						'primo_giorno'  => $primo ? $primo : $dettaglio,
						'conservazione' => cartesio_analytics_retention(),
					) + cartesio_analytics_report( $dal, $al, (int) $richiesta['limite'] );

					$risposta = rest_ensure_response( $risposta );
					$risposta->header( 'Cache-Control', 'no-store' );

					return $risposta;
				},
			)
		);
	}
);

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * Mostra le statistiche del sito.
 *
 * ## OPTIONS
 *
 * [--giorni=<n>]
 * : Ultimi N giorni, oggi compreso.
 * ---
 * default: 30
 * ---
 *
 * [--format=<formato>]
 * : table o json.
 * ---
 * default: table
 * ---
 *
 * ## EXAMPLES
 *
 *     wp cartesio statistiche
 *     wp cartesio statistiche --giorni=7 --format=json
 *
 * @param array $args       Argomenti posizionali.
 * @param array $assoc_args Opzioni.
 */
function cartesio_analytics_cli( $args, $assoc_args ) {
	$giorni = max( 1, (int) ( $assoc_args['giorni'] ?? 30 ) );

	list( $dal, $al ) = cartesio_analytics_range( $giorni );

	$dati = cartesio_analytics_report( $dal, $al, 10 );

	if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
		WP_CLI::line( (string) wp_json_encode( $dati, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		return;
	}

	$t = $dati['totali'];

	WP_CLI::log( sprintf( 'Dal %s al %s: %d visitatori, %d pagine viste, %d contatti, %d acquisti (%s €).', $dal, $al, $t['visitatori'], $t['pagine'], $t['contatti'], $t['acquisti'], number_format( $t['incasso'], 2, ',', '.' ) ) );

	foreach ( array( 'fonti', 'eventi', 'pagine' ) as $elenco ) {
		if ( $dati[ $elenco ] ) {
			WP_CLI::log( '' );
			WP_CLI::log( ucfirst( $elenco ) . ':' );
			$campi = array();

			foreach ( $dati[ $elenco ] as $riga ) {
				$campi = array_unique( array_merge( $campi, array_keys( $riga ) ) );
			}

			$righe = array_map(
				function ( $riga ) use ( $campi ) {
					return array_merge( array_fill_keys( $campi, '' ), $riga );
				},
				$dati[ $elenco ]
			);

			WP_CLI\Utils\format_items( 'table', $righe, $campi );
		}
	}
}

WP_CLI::add_command( 'cartesio statistiche', 'cartesio_analytics_cli' );

WP_CLI::add_command(
	'cartesio statistiche-manutenzione',
	function () {
		cartesio_analytics_maintenance();
		WP_CLI::success( 'Totali giornalieri aggiornati e dettaglio vecchio cancellato.' );
	},
	array( 'shortdesc' => 'Riassume i giorni finiti e cancella il dettaglio oltre il periodo di conservazione.' )
);
