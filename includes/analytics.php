<?php
/**
 * Modulo: statistiche del sito, senza servizi esterni.
 *
 * Conta visite, provenienze ed eventi (telefono, email, WhatsApp, moduli,
 * download, acquisti WooCommerce) e salva tutto nel database del sito.
 *
 * Niente cookie e nessun indirizzo IP salvato: per riconoscere lo stesso
 * visitatore nella stessa giornata si usa un codice anonimo, calcolato con un
 * sale che cambia ogni giorno e poi viene buttato. Il giorno dopo nessuno,
 * nemmeno chi ha accesso al database, può ricollegare quel codice a una
 * persona. Per questo le statistiche non richiedono il consenso (linee guida
 * cookie del Garante, 10 giugno 2021): basta citarle nell'informativa.
 *
 * Il dettaglio resta per CARTESIO_ANALYTICS_RETENTION giorni (90 di default),
 * poi restano solo i totali giornalieri.
 *
 * @package Cartesio\Toolkit
 */

defined( 'ABSPATH' ) || exit;

const CARTESIO_ANALYTICS_DB_VERSION = '1';

/**
 * Nome completo di una tabella del modulo.
 *
 * @param string $nome eventi | giorni.
 * @return string
 */
function cartesio_analytics_table( $nome ) {
	global $wpdb;

	return $wpdb->prefix . 'cartesio_stat_' . $nome;
}

/**
 * Giorni di conservazione del dettaglio.
 *
 * @return int
 */
function cartesio_analytics_retention() {
	$giorni = defined( 'CARTESIO_ANALYTICS_RETENTION' ) ? CARTESIO_ANALYTICS_RETENTION : getenv( 'CARTESIO_ANALYTICS_RETENTION' );

	$giorni = (int) $giorni;

	return $giorni >= 7 ? $giorni : 90;
}

/**
 * Capacità necessaria per vedere le statistiche nel pannello.
 *
 * @return string
 */
function cartesio_analytics_capability() {
	/**
	 * Filtra chi può vedere le statistiche. Di default chi modifica le pagine:
	 * amministratori, editor e gestori del negozio.
	 *
	 * @param string $capability Capacità WordPress.
	 */
	return apply_filters( 'cartesio_analytics_capability', 'edit_pages' );
}

/**
 * Tipi di evento che contano come «contatto».
 *
 * @return array
 */
function cartesio_analytics_contact_types() {
	/**
	 * Filtra i tipi di evento sommati nel totale «Contatti».
	 *
	 * @param array $tipi Slug degli eventi.
	 */
	return apply_filters( 'cartesio_analytics_contact_types', array( 'telefono', 'email', 'whatsapp', 'modulo' ) );
}

/*
 * ─── Richiesta corrente ─────────────────────────────────────────────────────
 *
 * User agent e indirizzo vanno letti adesso: il modulo è caricato fra i
 * mu-plugin, prima che WordPress aggiunga le barre di escape a $_SERVER. Così
 * il codice del visitatore è identico fra la raccolta (che gira qui) e gli
 * eventi registrati dal server più tardi (carrello, acquisto, moduli).
 */
$GLOBALS['cartesio_analytics_client'] = array(
	'ua'      => isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( (string) $_SERVER['HTTP_USER_AGENT'], 0, 512 ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- usato solo dentro un hash e per riconoscere i robot.
	'ip'      => cartesio_analytics_client_ip(),
	// Global Privacy Control o Do Not Track: niente misura, né dallo script né dal server.
	'rifiuta' => '1' === ( $_SERVER['HTTP_SEC_GPC'] ?? '' ) || '1' === ( $_SERVER['HTTP_DNT'] ?? '' ),
);

/**
 * Indirizzo del visitatore, anche dietro Cloudflare o un proxy.
 *
 * Non viene mai salvato: entra solo nel calcolo del codice anonimo.
 *
 * @return string
 */
function cartesio_analytics_client_ip() {
	$remoto = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validato sotto con filter_var.

	if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
		$cf = filter_var( (string) $_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validato con filter_var.
		if ( $cf ) {
			return $cf;
		}
	}

	// Un indirizzo privato vuol dire che davanti c'è un proxy: il visitatore è nell'intestazione.
	$pubblico = filter_var( $remoto, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );

	if ( ! $pubblico ) {
		foreach ( array( 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ) as $chiave ) {
			if ( empty( $_SERVER[ $chiave ] ) ) {
				continue;
			}

			$primo = trim( explode( ',', (string) $_SERVER[ $chiave ] )[0] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validato con filter_var.
			$ip    = filter_var( $primo, FILTER_VALIDATE_IP );

			if ( $ip ) {
				return $ip;
			}
		}
	}

	return (string) filter_var( $remoto, FILTER_VALIDATE_IP );
}

/**
 * Riconosce robot, monitor e strumenti automatici dallo user agent.
 *
 * @param string $ua User agent.
 * @return bool
 */
function cartesio_analytics_is_bot( $ua ) {
	if ( '' === trim( $ua ) ) {
		return true;
	}

	return (bool) preg_match(
		'/bot\b|bot\/|crawl|spider|slurp|archiver|facebookexternalhit|embedly|preview|headless|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|python|curl|wget|httpclient|java\/|go-http|okhttp|axios|node-fetch|scrapy|phantomjs|selenium|puppeteer|playwright/i',
		$ua
	);
}

/**
 * Host del sito senza «www.».
 *
 * @return string
 */
function cartesio_analytics_site_host() {
	static $host = null;

	if ( null === $host ) {
		$host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	}

	return $host;
}

/**
 * Verifica se un host è quello del sito.
 *
 * @param string $host Host da confrontare.
 * @return bool
 */
function cartesio_analytics_same_host( $host ) {
	return preg_replace( '/^www\./', '', strtolower( (string) $host ) ) === cartesio_analytics_site_host();
}

/**
 * Sale del giorno: casuale, tenuto solo per oggi e sostituito domani.
 *
 * @return string
 */
function cartesio_analytics_salt() {
	$oggi = current_time( 'Y-m-d' );
	$sale = get_option( 'cartesio_analytics_salt' );

	if ( is_array( $sale ) && isset( $sale['giorno'], $sale['sale'] ) && $oggi === $sale['giorno'] ) {
		return (string) $sale['sale'];
	}

	$sale = array(
		'giorno' => $oggi,
		'sale'   => bin2hex( random_bytes( 16 ) ),
	);

	update_option( 'cartesio_analytics_salt', $sale, true );

	return $sale['sale'];
}

/**
 * Codice anonimo del visitatore, valido solo per oggi.
 *
 * @return string 16 caratteri esadecimali, vuoto se non c'è niente da cui calcolarlo.
 */
function cartesio_analytics_visitor() {
	$client = $GLOBALS['cartesio_analytics_client'];

	if ( '' === $client['ip'] && '' === $client['ua'] ) {
		return '';
	}

	return substr( hash( 'sha256', cartesio_analytics_salt() . '|' . $client['ip'] . '|' . $client['ua'] . '|' . cartesio_analytics_site_host() ), 0, 16 );
}

/**
 * Tipo di dispositivo, dalla larghezza dello schermo o dallo user agent.
 *
 * @param int    $larghezza Larghezza dello schermo in pixel, 0 se sconosciuta.
 * @param string $ua        User agent.
 * @return string mobile | tablet | desktop
 */
function cartesio_analytics_device( $larghezza, $ua ) {
	$larghezza = (int) $larghezza;

	if ( $larghezza > 0 ) {
		if ( $larghezza < 768 ) {
			return 'mobile';
		}

		return $larghezza < 1024 ? 'tablet' : 'desktop';
	}

	if ( preg_match( '/iPad|Tablet|Android(?!.*Mobile)/i', $ua ) ) {
		return 'tablet';
	}

	return preg_match( '/Mobi|iPhone|Android/i', $ua ) ? 'mobile' : 'desktop';
}

/**
 * Pulisce un testo breve: niente HTML, niente a capo, niente «|» (separa le chiavi).
 *
 * @param mixed $testo  Valore ricevuto.
 * @param int   $limite Lunghezza massima.
 * @return string
 */
function cartesio_analytics_clean_text( $testo, $limite ) {
	if ( ! is_scalar( $testo ) ) {
		return '';
	}

	$testo = wp_check_invalid_utf8( wp_strip_all_tags( (string) $testo ), true );
	$testo = (string) preg_replace( '/[\x00-\x1F\x7F|]+/u', ' ', $testo );
	$testo = trim( (string) preg_replace( '/\s+/u', ' ', $testo ) );

	return mb_substr( $testo, 0, $limite );
}

/**
 * Percorso della pagina: senza parametri, senza numeri d'ordine.
 *
 * @param mixed $percorso Percorso ricevuto.
 * @return string
 */
function cartesio_analytics_clean_path( $percorso ) {
	$percorso = is_scalar( $percorso ) ? (string) $percorso : '';
	$percorso = (string) strtok( $percorso, '?#' );

	if ( '' === $percorso || '/' !== $percorso[0] ) {
		$percorso = '/' . ltrim( $percorso, '/' );
	}

	// Le pagine di un ordine portano il numero nell'indirizzo: non deve finire nelle statistiche.
	$percorso = (string) preg_replace( '#/(order-received|view-order|order-pay)/\d+/?#', '/$1/', $percorso );

	return cartesio_analytics_clean_text( rawurldecode( $percorso ), 191 );
}

/**
 * Provenienze riconosciute: espressione sull'host, nome, mezzo.
 *
 * @return array
 */
function cartesio_analytics_known_sources() {
	$fonti = array(
		array( '/^(chatgpt\.com|chat\.openai\.com)$/', 'chatgpt', 'ai' ),
		array( '/(^|\.)perplexity\.ai$/', 'perplexity', 'ai' ),
		array( '/^gemini\.google\.com$/', 'gemini', 'ai' ),
		array( '/^copilot\.microsoft\.com$/', 'copilot', 'ai' ),
		array( '/^claude\.ai$/', 'claude', 'ai' ),
		array( '/^(mail\.google\.com|com\.google\.android\.gm)$/', 'gmail', 'email' ),
		array( '/^(outlook\.(live|office|office365)\.com)$/', 'outlook', 'email' ),
		array( '/^(webmail|mail|posta)\./', 'webmail', 'email' ),
		array( '/(^|\.)google\.[a-z.]+$/', 'google', 'organico' ),
		array( '/(^|\.)bing\.com$/', 'bing', 'organico' ),
		array( '/(^|\.)duckduckgo\.com$/', 'duckduckgo', 'organico' ),
		array( '/(^|\.)yahoo\.[a-z.]+$/', 'yahoo', 'organico' ),
		array( '/(^|\.)ecosia\.org$/', 'ecosia', 'organico' ),
		array( '/(^|\.)qwant\.com$/', 'qwant', 'organico' ),
		array( '/(^|\.)yandex\.[a-z.]+$/', 'yandex', 'organico' ),
		array( '/(^|\.)baidu\.com$/', 'baidu', 'organico' ),
		array( '/^search\.brave\.com$/', 'brave', 'organico' ),
		array( '/(^|\.)startpage\.com$/', 'startpage', 'organico' ),
		array( '/(^|\.)(facebook\.com|fb\.me|fb\.com)$/', 'facebook', 'social' ),
		array( '/(^|\.)instagram\.com$/', 'instagram', 'social' ),
		array( '/(^|\.)(linkedin\.com|lnkd\.in)$/', 'linkedin', 'social' ),
		array( '/^(t\.co|twitter\.com|x\.com)$/', 'x', 'social' ),
		array( '/(^|\.)(youtube\.com|youtu\.be)$/', 'youtube', 'social' ),
		array( '/(^|\.)tiktok\.com$/', 'tiktok', 'social' ),
		array( '/(^|\.)pinterest\.[a-z.]+$/', 'pinterest', 'social' ),
		array( '/(^|\.)reddit\.com$/', 'reddit', 'social' ),
		array( '/(^|\.)threads\.(net|com)$/', 'threads', 'social' ),
		array( '/(^|\.)(whatsapp\.com|wa\.me)$/', 'whatsapp', 'social' ),
		array( '/^(t\.me|web\.telegram\.org)$/', 'telegram', 'social' ),
	);

	/**
	 * Filtra le provenienze riconosciute.
	 *
	 * @param array $fonti Righe array( regex sull'host, nome, mezzo ).
	 */
	return apply_filters( 'cartesio_analytics_sources', $fonti );
}

/**
 * Da dove arriva il visitatore: parametri UTM, poi la pagina di provenienza.
 *
 * @param string $referrer Pagina di provenienza.
 * @param array  $utm      utm source/medium/campaign, gclid, fbclid.
 * @return array fonte, mezzo, campagna.
 */
function cartesio_analytics_source( $referrer, $utm ) {
	$utm      = is_array( $utm ) ? $utm : array();
	$campagna = cartesio_analytics_clean_text( $utm['campaign'] ?? '', 100 );

	if ( ! empty( $utm['source'] ) ) {
		$mezzo = strtolower( cartesio_analytics_clean_text( $utm['medium'] ?? '', 32 ) );

		return array(
			strtolower( cartesio_analytics_clean_text( $utm['source'], 64 ) ),
			'' === $mezzo ? 'campagna' : $mezzo,
			$campagna,
		);
	}

	if ( ! empty( $utm['gclid'] ) ) {
		return array( 'google', 'cpc', $campagna );
	}

	$host = strtolower( (string) wp_parse_url( is_scalar( $referrer ) ? (string) $referrer : '', PHP_URL_HOST ) );
	$host = (string) preg_replace( '/^(www|m|l|lm|mobile|out)\./', '', $host );

	if ( '' === $host || cartesio_analytics_same_host( $host ) ) {
		return array( 'diretto', 'diretto', $campagna );
	}

	foreach ( cartesio_analytics_known_sources() as $regola ) {
		if ( preg_match( $regola[0], $host ) ) {
			return array( $regola[1], $regola[2], $campagna );
		}
	}

	return array( cartesio_analytics_clean_text( $host, 64 ), 'link', $campagna );
}

/**
 * Registra un evento.
 *
 * @param array $evento {
 *     Dati dell'evento.
 *
 *     @type string     $tipo      Pagina, telefono, email, whatsapp, modulo, download, acquisto, eccetera.
 *     @type string     $percorso  Percorso della pagina.
 *     @type string     $dettaglio Testo breve: numero, file, nome del modulo o del prodotto.
 *     @type float|null $valore    Importo (solo eventi registrati dal server).
 *     @type string     $referrer  Pagina di provenienza (solo per «pagina»).
 *     @type array      $utm       Parametri della campagna (solo per «pagina»).
 *     @type int        $larghezza Larghezza dello schermo.
 * }
 * @return bool
 */
function cartesio_analytics_record( array $evento ) {
	global $wpdb;

	$client = $GLOBALS['cartesio_analytics_client'];

	if ( $client['rifiuta'] || cartesio_analytics_is_bot( $client['ua'] ) ) {
		return false;
	}

	$tipo = strtolower( is_scalar( $evento['tipo'] ?? '' ) ? (string) $evento['tipo'] : '' );

	if ( ! preg_match( '/^[a-z0-9_-]{1,32}$/', $tipo ) ) {
		return false;
	}

	$tabella    = cartesio_analytics_table( 'eventi' );
	$giorno     = current_time( 'Y-m-d' );
	$visitatore = cartesio_analytics_visitor();

	$riga = array(
		'creato'      => current_time( 'mysql' ),
		'giorno'      => $giorno,
		'visitatore'  => $visitatore,
		'tipo'        => $tipo,
		'percorso'    => cartesio_analytics_clean_path( $evento['percorso'] ?? '/' ),
		'primo'       => 0,
		'fonte'       => '',
		'mezzo'       => '',
		'campagna'    => '',
		'dispositivo' => cartesio_analytics_device( $evento['larghezza'] ?? 0, $client['ua'] ),
		'dettaglio'   => cartesio_analytics_clean_text( $evento['dettaglio'] ?? '', 191 ),
		'valore'      => isset( $evento['valore'] ) && is_numeric( $evento['valore'] ) ? round( (float) $evento['valore'], 2 ) : null,
	);

	// La prima pagina del giorno porta la provenienza: è lei che dice da dove è arrivato.
	if ( 'pagina' === $tipo && '' !== $visitatore ) {
		$gia_visto = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT 1 FROM {$tabella} WHERE giorno = %s AND visitatore = %s AND tipo = 'pagina' LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$giorno,
				$visitatore
			)
		);

		if ( ! $gia_visto ) {
			$riga['primo'] = 1;

			list( $riga['fonte'], $riga['mezzo'], $riga['campagna'] ) = cartesio_analytics_source( $evento['referrer'] ?? '', $evento['utm'] ?? array() );
		}
	}

	/**
	 * Filtra la riga prima del salvataggio. Restituire false per scartarla.
	 *
	 * @param array|false $riga   Riga della tabella.
	 * @param array       $evento Evento ricevuto.
	 */
	$riga = apply_filters( 'cartesio_analytics_record', $riga, $evento );

	if ( ! is_array( $riga ) ) {
		return false;
	}

	return (bool) $wpdb->insert( $tabella, $riga ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Registra un evento dal server, nella richiesta del visitatore.
 *
 * Da usare nei moduli fatti a mano, per contare solo gli invii riusciti:
 *
 *     cartesio_analytics_track( 'modulo', 'Iscriviti' );
 *
 * Al form va aggiunto data-cartesio-no, altrimenti lo script conta anche l'invio.
 *
 * @param string     $tipo      Tipo di evento.
 * @param string     $dettaglio Testo breve.
 * @param float|null $valore    Importo.
 * @return bool
 */
function cartesio_analytics_track( $tipo, $dettaglio = '', $valore = null ) {
	if ( ! cartesio_analytics_counts_current_user() ) {
		return false;
	}

	return cartesio_analytics_record(
		array(
			'tipo'      => $tipo,
			'percorso'  => cartesio_analytics_request_path(),
			'dettaglio' => $dettaglio,
			'valore'    => $valore,
		)
	);
}

/**
 * Chi lavora sul sito (amministratori, redattori) non viene contato.
 *
 * @return bool
 */
function cartesio_analytics_counts_current_user() {
	if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
		return true;
	}

	/**
	 * Filtra la capacità che esclude dal conteggio. Di default chi scrive articoli.
	 *
	 * @param string $capability Capacità WordPress.
	 */
	return ! current_user_can( apply_filters( 'cartesio_analytics_exclude_capability', 'edit_posts' ) );
}

/**
 * Percorso della pagina da cui parte la richiesta.
 *
 * Nelle chiamate AJAX, REST e admin-post.php (aggiunta al carrello, invio di
 * un modulo) la pagina vera è quella di provenienza, non l'indirizzo dell'API.
 *
 * @return string
 */
function cartesio_analytics_request_path() {
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- pulito da cartesio_analytics_clean_path.

	$api = is_admin()
		|| wp_doing_ajax()
		|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		|| isset( $_GET['wc-ajax'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		|| str_contains( $uri, '/' . rest_get_url_prefix() . '/' );

	if ( $api ) {
		$referer = wp_get_raw_referer();
		$host    = $referer ? wp_parse_url( $referer, PHP_URL_HOST ) : '';

		return ( $host && cartesio_analytics_same_host( $host ) ) ? (string) wp_parse_url( $referer, PHP_URL_PATH ) : '/';
	}

	return (string) wp_parse_url( $uri, PHP_URL_PATH );
}

/*
 * ─── Raccolta ───────────────────────────────────────────────────────────────
 *
 * Lo script della pagina manda gli eventi a /?cartesio_m=1. La richiesta si
 * chiude qui, mentre si caricano i mu-plugin: niente plugin, tema o query
 * principale, così ogni visita costa poco anche sugli hosting piccoli.
 */

/**
 * Riceve gli eventi dallo script della pagina e risponde 204.
 */
function cartesio_analytics_collect() {
	global $wpdb;

	$wpdb->suppress_errors( true );

	$corpo = file_get_contents( 'php://input', false, null, 0, 4096 );
	$dati  = json_decode( (string) $corpo, true );

	if ( is_array( $dati ) && isset( $dati['e'] ) && is_array( $dati['e'] ) && cartesio_analytics_same_origin() ) {
		foreach ( array_slice( $dati['e'], 0, 5 ) as $indice => $evento ) {
			if ( ! is_array( $evento ) ) {
				continue;
			}

			$riga = array(
				'tipo'      => $evento['t'] ?? '',
				'percorso'  => $dati['p'] ?? '/',
				'dettaglio' => $evento['d'] ?? '',
				'larghezza' => (int) ( $dati['w'] ?? 0 ),
			);

			// Provenienza e campagna contano solo per la pagina vista, che arriva per prima.
			if ( 0 === $indice ) {
				$riga['referrer'] = $dati['r'] ?? '';
				$riga['utm']      = isset( $dati['u'] ) && is_array( $dati['u'] ) ? $dati['u'] : array();
			}

			cartesio_analytics_record( $riga );
		}
	}

	header( 'Cache-Control: no-store' );
	http_response_code( 204 );
	exit;
}

/**
 * La richiesta arriva da una pagina di questo sito?
 *
 * @return bool
 */
function cartesio_analytics_same_origin() {
	foreach ( array( 'HTTP_ORIGIN', 'HTTP_REFERER' ) as $chiave ) {
		if ( ! empty( $_SERVER[ $chiave ] ) ) {
			$host = wp_parse_url( (string) $_SERVER[ $chiave ], PHP_URL_HOST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- confrontato con l'host del sito.

			return $host && cartesio_analytics_same_host( $host );
		}
	}

	return true;
}

if ( isset( $_GET['cartesio_m'] ) && 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	cartesio_analytics_collect();
}

/*
 * ─── Database ───────────────────────────────────────────────────────────────
 */

/**
 * Crea o aggiorna le tabelle.
 */
function cartesio_analytics_install() {
	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset = $wpdb->get_charset_collate();
	$eventi  = cartesio_analytics_table( 'eventi' );
	$giorni  = cartesio_analytics_table( 'giorni' );

	dbDelta(
		"CREATE TABLE {$eventi} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  creato datetime NOT NULL,
  giorno date NOT NULL,
  visitatore char(16) NOT NULL DEFAULT '',
  tipo varchar(32) NOT NULL,
  percorso varchar(191) NOT NULL DEFAULT '',
  primo tinyint(1) NOT NULL DEFAULT 0,
  fonte varchar(64) NOT NULL DEFAULT '',
  mezzo varchar(32) NOT NULL DEFAULT '',
  campagna varchar(100) NOT NULL DEFAULT '',
  dispositivo varchar(8) NOT NULL DEFAULT '',
  dettaglio varchar(191) NOT NULL DEFAULT '',
  valore decimal(12,2) DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY giorno_tipo (giorno,tipo),
  KEY giorno_visitatore (giorno,visitatore)
) {$charset};"
	);

	dbDelta(
		"CREATE TABLE {$giorni} (
  giorno date NOT NULL,
  metrica varchar(32) NOT NULL,
  chiave varchar(191) NOT NULL DEFAULT '',
  volte int(10) unsigned NOT NULL DEFAULT 0,
  visitatori int(10) unsigned NOT NULL DEFAULT 0,
  valore decimal(14,2) NOT NULL DEFAULT 0,
  PRIMARY KEY  (giorno,metrica,chiave)
) {$charset};"
	);

	update_option( 'cartesio_analytics_db', CARTESIO_ANALYTICS_DB_VERSION, true );
}

add_action(
	'init',
	function () {
		if ( CARTESIO_ANALYTICS_DB_VERSION !== get_option( 'cartesio_analytics_db' ) ) {
			cartesio_analytics_install();
		}

		if ( ! wp_next_scheduled( 'cartesio_analytics_daily' ) ) {
			wp_schedule_event( strtotime( 'tomorrow 03:15' ), 'daily', 'cartesio_analytics_daily' );
		}
	},
	1
);

add_action( 'cartesio_analytics_daily', 'cartesio_analytics_maintenance' );

/*
 * ─── Totali giornalieri ─────────────────────────────────────────────────────
 *
 * Ogni giorno finito viene riassunto in cartesio_stat_giorni (metrica, chiave,
 * volte, visitatori, valore). Le statistiche si leggono da lì, più la giornata
 * di oggi calcolata al volo. Il dettaglio può così essere cancellato dopo
 * qualche mese senza perdere i numeri.
 */

/**
 * Riassume una giornata a partire dal dettaglio.
 *
 * @param string $giorno Data Y-m-d.
 * @return array Righe con metrica, chiave, volte, visitatori, valore.
 */
function cartesio_analytics_rollup_day( $giorno ) {
	global $wpdb;

	$t = cartesio_analytics_table( 'eventi' );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$query = array(
		'totale'      => "SELECT '' AS chiave, COUNT(*) AS volte, COALESCE(SUM(primo), 0) AS visitatori, 0 AS valore FROM {$t} WHERE giorno = %s AND tipo = 'pagina' HAVING volte > 0",
		'pagina'      => "SELECT percorso AS chiave, COUNT(*) AS volte, COUNT(DISTINCT visitatore) AS visitatori, 0 AS valore FROM {$t} WHERE giorno = %s AND tipo = 'pagina' GROUP BY percorso",
		'ingresso'    => "SELECT percorso AS chiave, COUNT(*) AS volte, COUNT(*) AS visitatori, 0 AS valore FROM {$t} WHERE giorno = %s AND tipo = 'pagina' AND primo = 1 GROUP BY percorso",
		'fonte'       => "SELECT LEFT(CONCAT(fonte, '|', mezzo), 191) AS chiave, COUNT(*) AS volte, COUNT(*) AS visitatori, 0 AS valore FROM {$t} WHERE giorno = %s AND tipo = 'pagina' AND primo = 1 GROUP BY chiave",
		'campagna'    => "SELECT LEFT(CONCAT(fonte, '|', campagna), 191) AS chiave, COUNT(*) AS volte, COUNT(*) AS visitatori, 0 AS valore FROM {$t} WHERE giorno = %s AND tipo = 'pagina' AND primo = 1 AND campagna <> '' GROUP BY chiave",
		'dispositivo' => "SELECT dispositivo AS chiave, COUNT(*) AS volte, COUNT(*) AS visitatori, 0 AS valore FROM {$t} WHERE giorno = %s AND tipo = 'pagina' AND primo = 1 GROUP BY dispositivo",
		'evento'      => "SELECT tipo AS chiave, COUNT(*) AS volte, COUNT(DISTINCT NULLIF(visitatore, '')) AS visitatori, COALESCE(SUM(valore), 0) AS valore FROM {$t} WHERE giorno = %s AND tipo <> 'pagina' GROUP BY tipo",
		'dettaglio'   => "SELECT LEFT(CONCAT(tipo, '|', dettaglio), 191) AS chiave, COUNT(*) AS volte, COUNT(DISTINCT NULLIF(visitatore, '')) AS visitatori, COALESCE(SUM(valore), 0) AS valore FROM {$t} WHERE giorno = %s AND tipo <> 'pagina' GROUP BY chiave",
		// Ogni evento eredita la provenienza della prima pagina vista quel giorno dallo stesso visitatore.
		'conversione' => "SELECT LEFT(CONCAT(e.tipo, '|', f.fonte, '|', f.mezzo), 191) AS chiave, COUNT(*) AS volte, COUNT(DISTINCT e.visitatore) AS visitatori, COALESCE(SUM(e.valore), 0) AS valore
			FROM {$t} e
			JOIN (SELECT visitatore, MIN(id) AS id FROM {$t} WHERE giorno = %s AND tipo = 'pagina' AND primo = 1 GROUP BY visitatore) p ON p.visitatore = e.visitatore
			JOIN {$t} f ON f.id = p.id
			WHERE e.giorno = %s AND e.tipo <> 'pagina' AND e.visitatore <> ''
			GROUP BY chiave",
	);
	// phpcs:enable

	$righe = array();

	foreach ( $query as $metrica => $sql ) {
		$argomenti = array_fill( 0, substr_count( $sql, '%s' ), $giorno );
		$risultati = $wpdb->get_results( $wpdb->prepare( $sql, $argomenti ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		foreach ( (array) $risultati as $r ) {
			$righe[] = array(
				'metrica'    => $metrica,
				'chiave'     => (string) $r['chiave'],
				'volte'      => (int) $r['volte'],
				'visitatori' => (int) $r['visitatori'],
				'valore'     => (float) $r['valore'],
			);
		}
	}

	return $righe;
}

/**
 * Salva il riassunto di una giornata, sostituendo quello vecchio.
 *
 * @param string $giorno Data Y-m-d.
 */
function cartesio_analytics_rollup_save( $giorno ) {
	global $wpdb;

	$tabella = cartesio_analytics_table( 'giorni' );

	$wpdb->delete( $tabella, array( 'giorno' => $giorno ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	foreach ( cartesio_analytics_rollup_day( $giorno ) as $r ) {
		// Le chiavi che differiscono solo per maiuscole o spazi finali collidono nella collation: si sommano.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$tabella} (giorno, metrica, chiave, volte, visitatori, valore) VALUES (%s, %s, %s, %d, %d, %f)
				ON DUPLICATE KEY UPDATE volte = volte + VALUES(volte), visitatori = visitatori + VALUES(visitatori), valore = valore + VALUES(valore)",
				$giorno,
				$r['metrica'],
				$r['chiave'],
				$r['volte'],
				$r['visitatori'],
				$r['valore']
			)
		);
		// phpcs:enable
	}
}

/**
 * Riassume i giorni finiti che non sono ancora stati riassunti.
 */
function cartesio_analytics_rollup_pending() {
	global $wpdb;

	if ( get_transient( 'cartesio_analytics_lock' ) ) {
		return;
	}

	set_transient( 'cartesio_analytics_lock', 1, 5 * MINUTE_IN_SECONDS );

	$tabella = cartesio_analytics_table( 'eventi' );
	$ultimo  = (string) get_option( 'cartesio_analytics_rollup', '1970-01-01' );

	$giorni = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT DISTINCT giorno FROM {$tabella} WHERE giorno > %s AND giorno < %s ORDER BY giorno", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ultimo,
			current_time( 'Y-m-d' )
		)
	);

	foreach ( (array) $giorni as $giorno ) {
		cartesio_analytics_rollup_save( $giorno );
		update_option( 'cartesio_analytics_rollup', $giorno, false );
	}

	delete_transient( 'cartesio_analytics_lock' );
}

/**
 * Manutenzione notturna: riassume i giorni finiti e cancella il dettaglio vecchio.
 */
function cartesio_analytics_maintenance() {
	global $wpdb;

	cartesio_analytics_rollup_pending();

	$tabella = cartesio_analytics_table( 'eventi' );
	$limite  = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -' . cartesio_analytics_retention() . ' days' ) );
	$ultimo  = (string) get_option( 'cartesio_analytics_rollup', '1970-01-01' );

	// Si cancella solo ciò che è già nei totali giornalieri.
	$limite = min( $limite, $ultimo );

	for ( $giri = 0; $giri < 50; $giri++ ) {
		$cancellate = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "DELETE FROM {$tabella} WHERE giorno < %s LIMIT 5000", $limite ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( ! $cancellate ) {
			break;
		}
	}
}

/*
 * ─── Lettura ────────────────────────────────────────────────────────────────
 */

/**
 * Statistiche di un periodo.
 *
 * @param string $dal    Data iniziale Y-m-d.
 * @param string $al     Data finale Y-m-d.
 * @param int    $limite Righe massime per elenco.
 * @return array
 */
function cartesio_analytics_report( $dal, $al, $limite = 20 ) {
	global $wpdb;

	cartesio_analytics_rollup_pending();

	$tabella = cartesio_analytics_table( 'giorni' );
	$oggi    = current_time( 'Y-m-d' );
	$somme   = array();
	$serie   = array();

	$aggiungi = function ( $giorno, $r ) use ( &$somme, &$serie ) {
		$m = $r['metrica'];
		$k = $r['chiave'];

		if ( ! isset( $somme[ $m ][ $k ] ) ) {
			$somme[ $m ][ $k ] = array( 0, 0, 0.0 );
		}

		$somme[ $m ][ $k ][0] += (int) $r['volte'];
		$somme[ $m ][ $k ][1] += (int) $r['visitatori'];
		$somme[ $m ][ $k ][2] += (float) $r['valore'];

		if ( null !== $giorno && ( 'totale' === $m || 'evento' === $m ) ) {
			$serie[ $giorno ][ $m . '|' . $k ] = array( (int) $r['volte'], (int) $r['visitatori'] );
		}
	};

	$righe = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT metrica, chiave, SUM(volte) AS volte, SUM(visitatori) AS visitatori, SUM(valore) AS valore FROM {$tabella} WHERE giorno BETWEEN %s AND %s GROUP BY metrica, chiave", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$dal,
			$al
		),
		ARRAY_A
	);

	foreach ( (array) $righe as $r ) {
		$aggiungi( null, $r );
	}

	$giornaliere = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT giorno, metrica, chiave, volte, visitatori FROM {$tabella} WHERE giorno BETWEEN %s AND %s AND metrica IN ('totale', 'evento')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$dal,
			$al
		),
		ARRAY_A
	);

	foreach ( (array) $giornaliere as $r ) {
		$serie[ $r['giorno'] ][ $r['metrica'] . '|' . $r['chiave'] ] = array( (int) $r['volte'], (int) $r['visitatori'] );
	}

	// Oggi non è ancora nei totali: si calcola al volo.
	if ( $dal <= $oggi && $al >= $oggi ) {
		foreach ( cartesio_analytics_rollup_day( $oggi ) as $r ) {
			$aggiungi( $oggi, $r );
		}
	}

	$contatti = cartesio_analytics_contact_types();
	$valore   = function ( $m, $k, $i ) use ( $somme ) {
		return $somme[ $m ][ $k ][ $i ] ?? 0;
	};

	$elenco = function ( $metrica, $campi, $ordine = 0 ) use ( $somme, $limite ) {
		$righe = array();

		foreach ( $somme[ $metrica ] ?? array() as $chiave => $n ) {
			$parti = explode( '|', (string) $chiave, count( $campi ) );
			$riga  = array();

			foreach ( $campi as $i => $campo ) {
				$riga[ $campo ] = $parti[ $i ] ?? '';
			}

			$riga['volte']      = $n[0];
			$riga['visitatori'] = $n[1];

			if ( $n[2] ) {
				$riga['valore'] = round( $n[2], 2 );
			}

			$righe[] = $riga;
		}

		$campo_ordine = 0 === $ordine ? 'volte' : 'visitatori';

		usort(
			$righe,
			function ( $a, $b ) use ( $campo_ordine ) {
				return $b[ $campo_ordine ] <=> $a[ $campo_ordine ];
			}
		);

		return array_slice( $righe, 0, $limite );
	};

	$giorni_serie = array();
	$cursore      = strtotime( $dal );
	$fine         = strtotime( $al );

	while ( $cursore <= $fine ) {
		$g     = gmdate( 'Y-m-d', $cursore );
		$dati  = $serie[ $g ] ?? array();
		$somma = 0;

		foreach ( $contatti as $tipo ) {
			$somma += $dati[ 'evento|' . $tipo ][0] ?? 0;
		}

		$giorni_serie[] = array(
			'giorno'     => $g,
			'visitatori' => $dati['totale|'][1] ?? 0,
			'pagine'     => $dati['totale|'][0] ?? 0,
			'contatti'   => $somma,
		);

		$cursore = strtotime( '+1 day', $cursore );
	}

	$totale_contatti = 0;

	foreach ( $contatti as $tipo ) {
		$totale_contatti += $valore( 'evento', $tipo, 0 );
	}

	return array(
		'dal'         => $dal,
		'al'          => $al,
		'totali'      => array(
			'visitatori' => $valore( 'totale', '', 1 ),
			'pagine'     => $valore( 'totale', '', 0 ),
			'contatti'   => $totale_contatti,
			'acquisti'   => $valore( 'evento', 'acquisto', 0 ),
			'incasso'    => round( (float) $valore( 'evento', 'acquisto', 2 ), 2 ),
		),
		'serie'       => $giorni_serie,
		'fonti'       => $elenco( 'fonte', array( 'fonte', 'mezzo' ), 1 ),
		'pagine'      => $elenco( 'pagina', array( 'percorso' ) ),
		'ingressi'    => $elenco( 'ingresso', array( 'percorso' ) ),
		'campagne'    => $elenco( 'campagna', array( 'fonte', 'campagna' ), 1 ),
		'dispositivi' => $elenco( 'dispositivo', array( 'dispositivo' ), 1 ),
		'eventi'      => $elenco( 'evento', array( 'tipo' ) ),
		'dettagli'    => $elenco( 'dettaglio', array( 'tipo', 'dettaglio' ) ),
		'conversioni' => $elenco( 'conversione', array( 'tipo', 'fonte', 'mezzo' ) ),
	);
}

/*
 * ─── Pagina e WooCommerce ───────────────────────────────────────────────────
 */

/**
 * Eventi legati alla pagina stessa, mandati insieme alla pagina vista.
 *
 * @return array Coppie array( tipo, dettaglio ).
 */
function cartesio_analytics_page_events() {
	$eventi = array();

	if ( is_404() ) {
		$eventi[] = array( '404', cartesio_analytics_request_path() );
	}

	if ( is_search() ) {
		$termine = strtolower( cartesio_analytics_clean_text( get_search_query( false ), 60 ) );

		// Una ricerca con un indirizzo email o un numero di telefono non si salva.
		if ( str_contains( $termine, '@' ) || preg_match( '/\d{5,}/', $termine ) ) {
			$termine = '';
		}

		$eventi[] = array( 'ricerca', $termine );
	}

	if ( function_exists( 'is_product' ) && is_product() ) {
		$eventi[] = array( 'prodotto', get_the_title( get_queried_object_id() ) );
	}

	if ( function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() ) {
		$eventi[] = array( 'cassa', '' );
	}

	/**
	 * Filtra gli eventi mandati insieme alla pagina vista.
	 *
	 * @param array $eventi Coppie array( tipo, dettaglio ).
	 */
	return apply_filters( 'cartesio_analytics_page_events', $eventi );
}

/**
 * Lo script va messo in questa pagina?
 *
 * @return bool
 */
function cartesio_analytics_should_print() {
	$no = is_admin() || is_preview() || is_customize_preview() || is_feed() || is_embed() || wp_is_json_request();

	if ( $no || ! cartesio_analytics_counts_current_user() ) {
		return false;
	}

	/**
	 * Filtra se misurare la pagina corrente.
	 *
	 * @param bool $misura True per misurare.
	 */
	return (bool) apply_filters( 'cartesio_analytics_should_print', true );
}

add_action(
	'wp_footer',
	function () {
		if ( ! cartesio_analytics_should_print() ) {
			return;
		}

		$config = array(
			'u' => add_query_arg( 'cartesio_m', '1', home_url( '/' ) ),
			'e' => cartesio_analytics_page_events(),
		);

		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			$config['p'] = cartesio_analytics_clean_path( wp_parse_url( wc_get_endpoint_url( 'order-received', '', wc_get_checkout_url() ), PHP_URL_PATH ) );
		}

		$script = file_get_contents( CARTESIO_TOOLKIT_DIR . '/assets/misura.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		wp_print_inline_script_tag(
			'window.cartesioMisura=' . wp_json_encode( $config ) . ";\n" . $script,
			array( 'id' => 'cartesio-misura' )
		);
	},
	99
);

// Moduli: si contano dal server gli invii riusciti; lo script salta questi form.
add_action(
	'wpcf7_mail_sent',
	function ( $modulo ) {
		cartesio_analytics_track( 'modulo', $modulo->title() );
	}
);

add_action(
	'gform_after_submission',
	function ( $voce, $modulo ) {
		cartesio_analytics_track( 'modulo', $modulo['title'] ?? 'Gravity Forms' );
	},
	10,
	2
);

add_action(
	'wpforms_process_complete',
	function ( $campi, $voce, $modulo ) {
		cartesio_analytics_track( 'modulo', $modulo['settings']['form_title'] ?? 'WPForms' );
	},
	10,
	3
);

// WooCommerce: aggiunta al carrello dal server, solo con POST (i robot seguono i link ?add-to-cart=).
add_action(
	'woocommerce_add_to_cart',
	function ( $chiave, $prodotto_id, $quantita, $variante_id ) {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}

		$prodotto = wc_get_product( $variante_id ? $variante_id : $prodotto_id );

		if ( $prodotto ) {
			cartesio_analytics_track( 'carrello', get_the_title( $prodotto_id ), (float) $prodotto->get_price() * (int) $quantita );
		}
	},
	10,
	4
);

// WooCommerce: acquisto contato una volta sola, sulla pagina di ringraziamento del cliente.
add_action(
	'template_redirect',
	function () {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}

		$ordine = wc_get_order( absint( get_query_var( 'order-received' ) ) );
		$chiave = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $ordine || ! $ordine->key_is_valid( $chiave ) || $ordine->get_meta( '_cartesio_misurato' ) ) {
			return;
		}

		if ( ! $ordine->has_status( array( 'processing', 'completed', 'on-hold' ) ) ) {
			return;
		}

		$ordine->update_meta_data( '_cartesio_misurato', 1 );
		$ordine->save_meta_data();

		cartesio_analytics_track( 'acquisto', $ordine->get_payment_method_title(), (float) $ordine->get_total() );
	}
);

/*
 * ─── Informativa ────────────────────────────────────────────────────────────
 */

add_action(
	'admin_init',
	function () {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$testo = '<p>' . sprintf(
			/* translators: %d: giorni di conservazione del dettaglio. */
			__( 'Questo sito misura le visite con uno strumento proprio, senza cookie e senza servizi esterni. Non salviamo l\'indirizzo IP: per contare i visitatori di una giornata usiamo un codice anonimo che cambia ogni giorno e non permette di riconoscerti. Registriamo la pagina vista, il sito o la campagna di provenienza, il tipo di dispositivo e alcune azioni (clic su telefono, email e WhatsApp, invio dei moduli, download, acquisti). I dati restano sul server di questo sito, servono solo a statistiche aggregate e non sono condivisi con nessuno. Il dettaglio viene cancellato dopo %d giorni; restano solo i totali giornalieri. Se il tuo browser invia il segnale Global Privacy Control o Do Not Track, non misuriamo nulla.', 'cartesio' ),
			cartesio_analytics_retention()
		) . '</p>';

		wp_add_privacy_policy_content( __( 'Statistiche del sito', 'cartesio' ), wp_kses_post( $testo ) );
	}
);

require_once __DIR__ . '/analytics/pannello.php';
require_once __DIR__ . '/analytics/api.php';
