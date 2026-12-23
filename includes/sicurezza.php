<?php
/**
 * Modulo: sicurezza del sito.
 *
 * Ogni sito Cartesio si protegge da solo, senza servizi esterni:
 *
 * - scudo: ferma le richieste di attacco più comuni prima che arrivino a
 *   WordPress e ai plugin (sonde, caricamento di PHP, lettura di file del
 *   server, elenco degli utenti, XML-RPC, tentativi sul database);
 * - accessi: dopo troppe password sbagliate l'indirizzo non può più provare;
 * - blindatura: impostazioni di WordPress più strette (sicurezza/blindatura.php);
 * - sentinella: controllo quotidiano di amministratori, codice e file caricati
 *   (sicurezza/sentinella.php);
 * - rapporto: pagina nel pannello, comandi WP-CLI e REST con chiave
 *   (sicurezza/pannello.php, sicurezza/api.php).
 *
 * Lo scudo gira al caricamento dei mu-plugin: i dati (registro, conteggi,
 * indirizzi fermati) stanno nel database, così sopravvivono ai deploy.
 *
 * Spegnerlo in emergenza: CARTESIO_SICUREZZA_OFF=1 nel .env. Sbloccare un
 * indirizzo: wp cartesio sicurezza sblocca <indirizzo>.
 *
 * @package Cartesio\Toolkit
 */

defined( 'ABSPATH' ) || exit;

define( 'CARTESIO_SICUREZZA_DB_VERSION', '1' );
define( 'CARTESIO_SICUREZZA_DIR', __DIR__ . '/sicurezza' );

/*
 * ─── Configurazione ─────────────────────────────────────────────────────────
 */

/**
 * Valore di configurazione da costante o dal .env.
 *
 * @param string $nome Nome della costante o della variabile.
 * @return mixed Null se non c'è.
 */
function cartesio_sicurezza_env( $nome ) {
	if ( defined( $nome ) ) {
		return constant( $nome );
	}

	$v = getenv( $nome );

	if ( false === $v && isset( $_ENV[ $nome ] ) ) {
		$v = $_ENV[ $nome ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	return false === $v ? null : $v;
}

/**
 * Elenco da stringa separata da virgole (o da array).
 *
 * @param mixed $v Valore.
 * @return array
 */
function cartesio_sicurezza_lista( $v ) {
	if ( is_string( $v ) ) {
		$v = explode( ',', $v );
	}

	return array_values( array_filter( array_map( 'trim', array_map( 'strval', (array) $v ) ), 'strlen' ) );
}

/**
 * Sì o no da un valore del .env.
 *
 * @param mixed $v Valore.
 * @return bool
 */
function cartesio_sicurezza_si( $v ) {
	return true === $v || in_array( strtolower( trim( (string) $v ) ), array( '1', 'true', 'on', 'si', 'sì', 'yes' ), true );
}

/**
 * Configurazione del modulo.
 *
 * I valori di base si cambiano dal progetto, in config/application.php, con
 * la costante CARTESIO_SICUREZZA (array) oppure con le variabili del .env:
 * CARTESIO_SICUREZZA_OFF, _MODO, _OSSERVA, _FIDATI, _PROXY, _XMLRPC, _EMAIL.
 *
 * @return array
 */
function cartesio_sicurezza_config() {
	static $cfg = null;

	if ( null !== $cfg ) {
		return $cfg;
	}

	$cfg = array(
		// Tutto lo scudo spento (la blindatura e la sentinella restano).
		'spento'              => false,
		// «blocca» oppure «osserva» (registra soltanto, non ferma nessuno).
		'modo'                => 'blocca',
		// Regole che fermano la richiesta. Le altre registrano soltanto.
		'blocca'              => array( 'sonda', 'carica', 'percorso', 'lista', 'accesso', 'utenti', 'xmlrpc', 'sql' ),
		// Indirizzi mai controllati.
		'fidati'              => array(),
		// Proxy davanti al sito (indirizzi o reti a.b.c.d/n): l'indirizzo vero si legge da X-Forwarded-For.
		'proxy'               => array(),
		'soglia_sonde'        => 4,
		'pausa_sonde'         => 86400,
		'soglia_accessi'      => 5,
		'pausa_accessi'       => 3600,
		// XML-RPC serve ancora (app, Jetpack): si fermano solo i metodi usati negli attacchi.
		'xmlrpc_aperto'       => false,
		// Intestazioni di sicurezza nelle risposte.
		'intestazioni'        => true,
		// Secondo passaggio via email per gli amministratori (serve il plugin Two-Factor): 1, oppure elenco di nomi utente.
		'due_passaggi'        => 0,
		'due_passaggi_esenti' => array(),
		// Giorni di registro conservati.
		'conserva'            => 30,
		// A chi scrivere quando la sentinella trova qualcosa di grave.
		'email'               => '',
	);

	if ( defined( 'CARTESIO_SICUREZZA' ) && is_array( CARTESIO_SICUREZZA ) ) {
		$cfg = array_merge( $cfg, CARTESIO_SICUREZZA );
	}

	if ( null !== cartesio_sicurezza_env( 'CARTESIO_SICUREZZA_OFF' ) ) {
		$cfg['spento'] = cartesio_sicurezza_si( cartesio_sicurezza_env( 'CARTESIO_SICUREZZA_OFF' ) );
	}

	if ( 'osserva' === cartesio_sicurezza_env( 'CARTESIO_SICUREZZA_MODO' ) ) {
		$cfg['modo'] = 'osserva';
	}

	$osserva = cartesio_sicurezza_lista( cartesio_sicurezza_env( 'CARTESIO_SICUREZZA_OSSERVA' ) );

	if ( $osserva ) {
		$cfg['blocca'] = array_values( array_diff( (array) $cfg['blocca'], $osserva ) );
	}

	foreach ( array(
		'fidati' => 'CARTESIO_SICUREZZA_FIDATI',
		'proxy'  => 'CARTESIO_SICUREZZA_PROXY',
	) as $chiave => $nome ) {
		$v = cartesio_sicurezza_env( $nome );

		if ( null !== $v ) {
			$cfg[ $chiave ] = array_merge( (array) $cfg[ $chiave ], cartesio_sicurezza_lista( $v ) );
		}
	}

	if ( null !== cartesio_sicurezza_env( 'CARTESIO_SICUREZZA_XMLRPC' ) ) {
		$cfg['xmlrpc_aperto'] = cartesio_sicurezza_si( cartesio_sicurezza_env( 'CARTESIO_SICUREZZA_XMLRPC' ) );
	}

	if ( is_string( cartesio_sicurezza_env( 'CARTESIO_SICUREZZA_EMAIL' ) ) ) {
		$cfg['email'] = trim( cartesio_sicurezza_env( 'CARTESIO_SICUREZZA_EMAIL' ) );
	}

	return $cfg;
}

/**
 * Nome di una tabella del modulo.
 *
 * @param string $nome eventi | conta | blocchi.
 * @return string
 */
function cartesio_sicurezza_table( $nome ) {
	global $wpdb;

	return $wpdb->prefix . 'cartesio_scudo_' . $nome;
}

/**
 * Le tabelle ci sono già?
 *
 * @return bool
 */
function cartesio_sicurezza_pronto() {
	return CARTESIO_SICUREZZA_DB_VERSION === get_option( 'cartesio_sicurezza_db' );
}

/**
 * Crea o aggiorna le tabelle.
 */
function cartesio_sicurezza_install() {
	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset = $wpdb->get_charset_collate();
	$eventi  = cartesio_sicurezza_table( 'eventi' );
	$conta   = cartesio_sicurezza_table( 'conta' );
	$blocchi = cartesio_sicurezza_table( 'blocchi' );

	dbDelta(
		"CREATE TABLE {$eventi} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  quando datetime NOT NULL,
  ip varchar(45) NOT NULL DEFAULT '',
  certo tinyint(1) NOT NULL DEFAULT 0,
  regola varchar(24) NOT NULL,
  azione varchar(12) NOT NULL,
  metodo varchar(8) NOT NULL DEFAULT '',
  uri varchar(200) NOT NULL DEFAULT '',
  dettaglio varchar(120) NOT NULL DEFAULT '',
  ua varchar(100) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY quando (quando),
  KEY ip (ip)
) {$charset};"
	);

	dbDelta(
		"CREATE TABLE {$conta} (
  ip varchar(45) NOT NULL,
  tipo char(1) NOT NULL,
  inizio int(10) unsigned NOT NULL DEFAULT 0,
  n int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (ip,tipo)
) {$charset};"
	);

	dbDelta(
		"CREATE TABLE {$blocchi} (
  ip varchar(45) NOT NULL,
  tipo varchar(8) NOT NULL,
  fino int(10) unsigned NOT NULL DEFAULT 0,
  motivo varchar(80) NOT NULL DEFAULT '',
  creato datetime NOT NULL,
  PRIMARY KEY  (ip,tipo)
) {$charset};"
	);

	update_option( 'cartesio_sicurezza_db', CARTESIO_SICUREZZA_DB_VERSION, true );
}

/**
 * Pulizia quotidiana: registro oltre la conservazione, blocchi e conteggi scaduti.
 */
function cartesio_sicurezza_pulizia() {
	global $wpdb;

	if ( ! cartesio_sicurezza_pronto() ) {
		return;
	}

	$cfg    = cartesio_sicurezza_config();
	$giorni = max( 1, (int) $cfg['conserva'] );
	$eventi = cartesio_sicurezza_table( 'eventi' );
	$conta  = cartesio_sicurezza_table( 'conta' );
	$blocco = cartesio_sicurezza_table( 'blocchi' );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$eventi} WHERE quando < %s", gmdate( 'Y-m-d H:i:s', time() - $giorni * DAY_IN_SECONDS ) ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$conta} WHERE inizio < %d", time() - 2 * DAY_IN_SECONDS ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$blocco} WHERE fino < %d", time() ) );
	// phpcs:enable
}

/*
 * ─── Scudo ──────────────────────────────────────────────────────────────────
 */

/**
 * Lo scudo: esamina ogni richiesta prima di WordPress.
 *
 * Regole: sonda (nomi noti di porte nascoste, .env, .git, copie di wp-config,
 * PHP tra i file caricati), carica (caricamento di file PHP), percorso (lettura
 * di file del server), lista (indirizzo già fermato), accesso (troppe password
 * sbagliate), utenti (elenco degli utenti), xmlrpc, sql, codice, oggetti,
 * fantasma (file PHP che non esistono). Quelle in config «blocca» rispondono
 * 403, le altre scrivono soltanto nel registro.
 */
final class Cartesio_Scudo {

	const RX_SONDA    = '#/(?:\.env(?:\.[a-z0-9_-]+)?|\.git/(?:config|HEAD|index)|\.aws/credentials|\.ssh/id_[a-z0-9]+|wp-config\.php\.(?:bak|old|save|swp|txt|orig|dist|[0-9]+)|wp-config\.(?:bak|old|txt|save)|eval-stdin\.php|(?:alfa|alfacgiapi|alfanew|alfa-rex|wso|wso2|c99|r57|b374k|shell|cmd|webshell|minishell|wp-conflg|wp-22|xmrlpc|lufix|gecko|marijuana|indoxploit|adminer|0x|wp_filemanager|gel4y|bypass|uploader|filemanager|admin-post-ajax|autoload_classmap|atomlib|classwithtostring)[0-9]*\.php[0-9]?)$#i';
	const RX_PERCORSO = '#(?:\.\./){2,}|(?:\.\.\\\\){2,}|\.\.%2f|/etc/(?:passwd|shadow)|/proc/self/environ|php://(?:input|filter|stdin)|(?:expect|phar|zip|glob|ogg|rar)://|data://text|wp-config\.php#i';
	const RX_OGGETTI  = '#(?:^|[;{}\s"\'=])[OC]:\+?\d+:"[A-Za-z_\\\\][\w\\\\]*":\d+:[{\[]#';
	const RX_CODICE   = '#(?:\b(?:eval|assert|system|passthru|shell_exec|proc_open|popen|pcntl_exec|base64_decode|gzinflate|gzuncompress|str_rot13|file_put_contents|move_uploaded_file|call_user_func(?:_array)?|create_function|phpinfo)\s*\(|<\?(?:php|=)|\$_(?:GET|POST|REQUEST|COOKIE|SERVER|FILES)\s*\[|\$\{\s*(?:jndi|\w+\s*\())#i';
	const RX_SQL      = '#(?:\bunion\b[\s/*+(]+(?:all[\s/*+(]+)?select\b|\bselect\b.{1,80}\bfrom\b.{1,40}\b(?:information_schema|mysql\.|wp_users)|\b(?:sleep|benchmark|pg_sleep|extractvalue|updatexml)\s*\(\s*[\d(\'"]|\bwaitfor\s+delay\b|[\'"]\s*(?:or|and)\s+[\'"]?\d+[\'"]?\s*=\s*[\'"]?\d|;\s*(?:drop|truncate)\s+table\b)#is';
	const RX_FILE_PHP = '#\.(?:php\d?|phtml|phar|pht|phps)(?:\.|\s*$)#i';

	/**
	 * Configurazione.
	 *
	 * @var array
	 */
	private static $cfg = array();

	/**
	 * Indirizzo di chi fa la richiesta.
	 *
	 * @var string
	 */
	private static $ip = '';

	/**
	 * L'indirizzo è certo (non passa da un proxy sconosciuto)?
	 *
	 * @var bool
	 */
	private static $ip_certo = false;

	/**
	 * Verdetto rimandato a quando si sa chi è l'utente.
	 *
	 * @var array|null
	 */
	private static $sospeso = null;

	/**
	 * Lo scudo sta esaminando questa richiesta?
	 *
	 * @var bool
	 */
	private static $attivo = false;

	/**
	 * Avvio: un firewall non deve mai rompere il sito.
	 */
	public static function avvia() {
		try {
			self::gira();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Lo scudo sta esaminando questa richiesta?
	 *
	 * @return bool
	 */
	public static function attivo() {
		return self::$attivo;
	}

	/**
	 * Indirizzo trovato per questa richiesta e se è certo.
	 *
	 * @return array [ indirizzo, certo ]
	 */
	public static function indirizzo() {
		return array( self::$ip, self::$ip_certo );
	}

	/**
	 * Esame della richiesta.
	 */
	private static function gira() {
		self::$cfg = cartesio_sicurezza_config();

		if ( self::$cfg['spento'] || 'cli' === PHP_SAPI || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		add_action( 'wp_login', array( __CLASS__, 'dopo_accesso' ), 0, 2 );

		if ( ! empty( self::$cfg['due_passaggi'] ) ) {
			add_filter( 'two_factor_enabled_providers_for_user', array( __CLASS__, 'due_passaggi' ), 20, 2 );
		}

		$ra = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		if ( '' === $ra || in_array( $ra, (array) self::$cfg['fidati'], true ) ) {
			return;
		}

		self::trova_ip( $ra );

		$locale = in_array( self::$ip, array( '127.0.0.1', '::1' ), true ) || ( isset( $_SERVER['SERVER_ADDR'] ) && self::$ip === $_SERVER['SERVER_ADDR'] );

		// Il server che chiama sé stesso (cron, controlli) e gli indirizzi fidati non si controllano.
		if ( ( $locale && self::$ip === $ra && empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) || in_array( self::$ip, (array) self::$cfg['fidati'], true ) ) {
			return;
		}

		self::$attivo = true;

		add_action( 'wp_login_failed', array( __CLASS__, 'accesso_fallito' ), 1 );
		add_action( 'application_password_failed_authentication', array( __CLASS__, 'accesso_fallito' ), 1 );
		add_filter( 'authenticate', array( __CLASS__, 'accesso_fermo' ), 99, 3 );

		if ( self::$ip_certo && self::bloccato( self::$ip, 'tutto' ) ) {
			if ( self::blocca( 'lista' ) ) {
				self::ferma( 'lista', '', true );
			}

			return;
		}

		$v = self::esamina();

		if ( null === $v ) {
			return;
		}

		list( $regola, $dettaglio, $puo ) = $v;

		// Chi è entrato e ha i permessi giusti non viene fermato: il verdetto aspetta di sapere chi è.
		if ( '' !== $puo && self::ha_cookie_di_accesso() ) {
			self::$sospeso = $v;
			add_action( 'plugins_loaded', array( __CLASS__, 'verdetto_dopo' ), 0 );
			return;
		}

		self::applica( $regola, $dettaglio );
	}

	/**
	 * Verdetto rimandato: redattori e amministratori non sono fermati sulle regole dei contenuti.
	 */
	public static function verdetto_dopo() {
		try {
			if ( ! is_array( self::$sospeso ) ) {
				return;
			}

			list( $regola, $dettaglio, $puo ) = self::$sospeso;

			self::$sospeso = null;

			if ( function_exists( 'current_user_can' ) && current_user_can( $puo ) ) {
				return;
			}

			self::applica( $regola, $dettaglio );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * La regola ferma la richiesta (o registra soltanto)?
	 *
	 * @param string $regola Regola.
	 * @return bool
	 */
	private static function blocca( $regola ) {
		return 'blocca' === self::$cfg['modo'] && in_array( $regola, (array) self::$cfg['blocca'], true );
	}

	/**
	 * Applica la regola: ferma oppure registra.
	 *
	 * @param string $regola    Regola.
	 * @param string $dettaglio Cosa è stato trovato.
	 */
	private static function applica( $regola, $dettaglio ) {
		if ( 'sonda' === $regola ) {
			$n = self::conta( 's' );

			if ( $n === (int) self::$cfg['soglia_sonde'] && self::$ip_certo && self::blocca( 'lista' ) ) {
				self::blocca_ip( self::$ip, (int) self::$cfg['pausa_sonde'], 'tutto', $n . ' sonde in 10 minuti' );
			}
		}

		if ( self::blocca( $regola ) ) {
			self::ferma( $regola, $dettaglio, false );
		}

		self::scrivi( $regola, 'osservato', $dettaglio );
	}

	/**
	 * L'indirizzo è in una delle reti (indirizzi esatti o a.b.c.d/n)?
	 *
	 * @param string $ip   Indirizzo.
	 * @param array  $reti Reti.
	 * @return bool
	 */
	public static function in_reti( $ip, $reti ) {
		foreach ( (array) $reti as $rete ) {
			$rete = trim( (string) $rete );

			if ( $rete === $ip ) {
				return true;
			}

			if ( false === strpos( $rete, '/' ) || false !== strpos( $ip, ':' ) ) {
				continue;
			}

			list( $base, $bit ) = explode( '/', $rete, 2 );

			$n = ip2long( $ip );
			$b = ip2long( $base );

			if ( false === $n || false === $b || ! ctype_digit( $bit ) || (int) $bit > 32 ) {
				continue;
			}

			$maschera = 0 === (int) $bit ? 0 : ( -1 << ( 32 - (int) $bit ) );

			if ( ( $b & $maschera ) === ( $n & $maschera ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Trova l'indirizzo di chi fa la richiesta e stabilisce se è certo.
	 *
	 * @param string $ra REMOTE_ADDR.
	 */
	private static function trova_ip( $ra ) {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput
		$xff = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? trim( (string) $_SERVER['HTTP_X_FORWARDED_FOR'] ) : '';
		$xri = isset( $_SERVER['HTTP_X_REAL_IP'] ) ? trim( (string) $_SERVER['HTTP_X_REAL_IP'] ) : '';
		$cf  = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? trim( (string) $_SERVER['HTTP_CF_CONNECTING_IP'] ) : '';
		// phpcs:enable

		$parti = '' !== $xff ? array_map( 'trim', explode( ',', $xff ) ) : array();
		$proxy = (array) self::$cfg['proxy'];

		// Proxy dichiarato dal progetto: vale il primo indirizzo da destra che non è un proxy.
		if ( $proxy && self::in_reti( $ra, $proxy ) ) {
			foreach ( array_reverse( $parti ) as $p ) {
				if ( filter_var( $p, FILTER_VALIDATE_IP ) && ! self::in_reti( $p, $proxy ) ) {
					self::$ip       = $p;
					self::$ip_certo = true;
					return;
				}
			}

			if ( '' !== $xri && filter_var( $xri, FILTER_VALIDATE_IP ) && ! $parti ) {
				self::$ip       = $xri;
				self::$ip_certo = true;
				return;
			}
		}

		if ( '' !== $cf && filter_var( $cf, FILTER_VALIDATE_IP ) && self::di_cloudflare( $ra ) ) {
			self::$ip       = $cf;
			self::$ip_certo = true;
			return;
		}

		$pubblico = (bool) filter_var( $ra, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		$ultimo   = $parti ? (string) end( $parti ) : '';
		$primo    = $parti ? (string) reset( $parti ) : '';

		if ( $pubblico && '' === $cf && ( '' === $xff || $ultimo === $ra ) && ( '' === $xri || $xri === $ra ) ) {
			self::$ip       = $ra;
			self::$ip_certo = true;
			return;
		}

		if ( ! $pubblico && '' === $xff && '' === $xri && '' === $cf ) {
			self::$ip       = $ra; // Chiamata dalla stessa macchina o dalla rete interna, senza proxy.
			self::$ip_certo = false;
			return;
		}

		// Dietro un proxy che non conosciamo: l'indirizzo serve solo per il registro, non per bloccare.
		$c = '' !== $primo ? $primo : ( '' !== $xri ? $xri : $ra );

		self::$ip       = filter_var( $c, FILTER_VALIDATE_IP ) ? $c : $ra;
		self::$ip_certo = false;
	}

	/**
	 * L'indirizzo è di Cloudflare?
	 *
	 * @param string $ip Indirizzo.
	 * @return bool
	 */
	private static function di_cloudflare( $ip ) {
		if ( false !== strpos( $ip, ':' ) ) {
			return (bool) preg_match( '/^(?:2400:cb00|2606:4700|2803:f800|2405:b500|2405:8100|2a06:98c|2c0f:f248)/i', $ip );
		}

		return self::in_reti( $ip, array( '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22' ) );
	}

	/**
	 * La richiesta porta un cookie di accesso a WordPress?
	 *
	 * @return bool
	 */
	private static function ha_cookie_di_accesso() {
		foreach ( $_COOKIE as $k => $x ) {
			if ( 0 === strpos( (string) $k, 'wordpress_logged_in_' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Esamina la richiesta.
	 *
	 * @return array|null [ regola, dettaglio, capacità che esenta chi è entrato ('' = nessuno) ]
	 */
	private static function esamina() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification
		$fantasma = null;
		$uri      = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		$percorso = rawurldecode( (string) strtok( $uri, '?' ) );
		$script   = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( (string) $_SERVER['SCRIPT_NAME'] ) : '';
		$metodo   = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';

		if ( 'index.php' === $script || '' === $script ) {
			if ( preg_match( self::RX_SONDA, $percorso, $m ) ) {
				return array( 'sonda', ltrim( $m[0], '/' ), '' );
			}

			if ( preg_match( '#/(?:wp-content|app)/uploads/.*\.(?:php\d?|phtml|phar|pht)$#i', $percorso ) ) {
				return array( 'sonda', 'php tra i file caricati', '' );
			}

			if ( preg_match( '#\.(?:php\d?|phtml|phar)$#i', $percorso ) && ! preg_match( '#/(?:index|wp-[a-z-]+|xmlrpc)\.php$#i', $percorso ) ) {
				$fantasma = array( 'fantasma', self::corto( basename( $percorso ) ), '' );
			}
		}

		$nomi = array();
		self::nomi_file( $_FILES, $nomi, 0 );

		foreach ( $nomi as $n ) {
			if ( preg_match( self::RX_FILE_PHP, $n ) ) {
				return array( 'carica', self::corto( $n ), 'manage_options' );
			}
		}

		$get = array();
		self::piatti( $_GET, $get, 0, 'get' );
		$get['uri'] = rawurldecode( (string) substr( $uri, 0, 4000 ) );

		foreach ( $get as $k => $val ) {
			if ( preg_match( self::RX_PERCORSO, $val, $m ) ) {
				return array( 'percorso', $k . ': ' . self::corto( $m[0] ), '' );
			}
		}

		$cookie = array();
		self::piatti( $_COOKIE, $cookie, 0, 'cookie' );

		foreach ( array(
			'get'    => $get,
			'cookie' => $cookie,
		) as $dove => $valori ) {
			foreach ( $valori as $k => $val ) {
				if ( preg_match( self::RX_OGGETTI, $val, $m ) ) {
					return array( 'oggetti', $k . ': ' . self::corto( $m[0] ), '' );
				}

				if ( preg_match( self::RX_CODICE, $val, $m ) ) {
					return array( 'codice', $k . ': ' . self::corto( $m[0] ), 'get' === $dove ? 'edit_posts' : '' );
				}

				if ( 'get' === $dove && preg_match( self::RX_SQL, $val, $m ) ) {
					return array( 'sql', $k . ': ' . self::corto( $m[0] ), 'edit_posts' );
				}
			}
		}

		foreach ( array( 'HTTP_USER_AGENT', 'HTTP_REFERER', 'HTTP_X_FORWARDED_FOR' ) as $h ) {
			if ( isset( $_SERVER[ $h ] ) && preg_match( self::RX_CODICE, substr( (string) $_SERVER[ $h ], 0, 2000 ), $m ) ) {
				return array( 'codice', strtolower( substr( $h, 5 ) ) . ': ' . self::corto( $m[0] ), '' );
			}
		}

		if ( 'xmlrpc.php' === $script ) {
			if ( 'POST' !== $metodo ) {
				return null;
			}

			$c = (string) @file_get_contents( 'php://input', false, null, 0, 3000 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

			if ( preg_match( '#<methodName>\s*([\w.]{1,60})\s*<#i', $c, $m ) ) {
				if ( empty( self::$cfg['xmlrpc_aperto'] ) || preg_match( '#^(?:system\.multicall|pingback\.ping|wp\.getUsersBlogs)$#i', $m[1] ) ) {
					return array( 'xmlrpc', self::corto( $m[1] ), '' );
				}

				return null;
			}

			return empty( self::$cfg['xmlrpc_aperto'] ) ? array( 'xmlrpc', 'richiesta senza metodo', '' ) : null;
		}

		if ( empty( $_SERVER['HTTP_AUTHORIZATION'] ) && empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) && empty( $_SERVER['PHP_AUTH_USER'] ) ) {
			if ( isset( $_GET['author'] ) && is_string( $_GET['author'] ) && ctype_digit( $_GET['author'] ) && false === strpos( $percorso, '/wp-admin' ) ) {
				return array( 'utenti', 'author=' . $_GET['author'], 'read' );
			}

			if ( preg_match( '#/wp/v2/users(?:/\d+)?/?(?:[?&]|$)#', rawurldecode( $uri ) ) ) {
				return array( 'utenti', 'elenco utenti via REST', 'read' );
			}
		}

		if ( 'POST' === $metodo || 'PUT' === $metodo || 'PATCH' === $metodo ) {
			$post = array();
			self::piatti( $_POST, $post, 0, 'post' );

			if ( ! $post ) {
				$tipo = isset( $_SERVER['CONTENT_TYPE'] ) ? strtolower( (string) $_SERVER['CONTENT_TYPE'] ) : '';

				if ( false !== strpos( $tipo, 'json' ) || false !== strpos( $tipo, 'xml' ) || 0 === strpos( $tipo, 'text/' ) ) {
					$c = (string) @file_get_contents( 'php://input', false, null, 0, 200000 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

					if ( '' !== $c ) {
						$post['corpo'] = stripcslashes( $c );
					}
				}
			}

			foreach ( $post as $k => $val ) {
				if ( preg_match( self::RX_OGGETTI, $val, $m ) ) {
					return array( 'oggetti-post', $k . ': ' . self::corto( $m[0] ), 'edit_posts' );
				}

				if ( preg_match( self::RX_PERCORSO, $val, $m ) && ! preg_match( '#^wp-config\.php$#i', $m[0] ) ) {
					return array( 'percorso-post', $k . ': ' . self::corto( $m[0] ), 'edit_posts' );
				}

				if ( preg_match( self::RX_CODICE, $val, $m ) ) {
					return array( 'codice-post', $k . ': ' . self::corto( $m[0] ), 'edit_posts' );
				}

				if ( preg_match( self::RX_SQL, $val, $m ) ) {
					return array( 'sql-post', $k . ': ' . self::corto( $m[0] ), 'edit_posts' );
				}
			}
		}

		return $fantasma;
		// phpcs:enable
	}

	/**
	 * Appiattisce un array annidato in nome => valore.
	 *
	 * @param mixed  $a   Array.
	 * @param array  $out Risultato.
	 * @param int    $liv Livello.
	 * @param string $pre Prefisso del nome.
	 */
	private static function piatti( $a, &$out, $liv, $pre ) {
		if ( ! is_array( $a ) || $liv > 5 ) {
			return;
		}

		foreach ( $a as $k => $x ) {
			if ( count( $out ) >= 300 ) {
				return;
			}

			$nome = $pre . '.' . substr( (string) $k, 0, 40 );

			if ( is_array( $x ) ) {
				self::piatti( $x, $out, $liv + 1, $nome );
			} elseif ( is_string( $x ) && '' !== $x ) {
				$x = substr( $x, 0, 6000 );

				if ( false !== strpos( $x, '%' ) ) {
					$x .= ' ' . rawurldecode( $x );
				}

				$out[ $nome ] = $x;
			}

			if ( is_string( $k ) && strlen( $k ) > 12 && preg_match( self::RX_CODICE, $k ) ) {
				$out[ $nome . '#chiave' ] = substr( $k, 0, 400 );
			}
		}
	}

	/**
	 * Raccoglie i nomi dei file caricati.
	 *
	 * @param mixed $a   Pezzo di $_FILES.
	 * @param array $out Nomi.
	 * @param int   $liv Livello.
	 */
	private static function nomi_file( $a, &$out, $liv ) {
		if ( ! is_array( $a ) || $liv > 6 || count( $out ) > 200 ) {
			return;
		}

		foreach ( $a as $k => $x ) {
			if ( 'name' === $k && is_string( $x ) ) {
				$out[] = $x;
			} elseif ( 'name' === $k && is_array( $x ) ) {
				array_walk_recursive(
					$x,
					function ( $n ) use ( &$out ) {
						if ( is_string( $n ) ) {
							$out[] = $n;
						}
					}
				);
			} elseif ( is_array( $x ) && ! in_array( $k, array( 'type', 'tmp_name', 'error', 'size', 'full_path' ), true ) ) {
				self::nomi_file( $x, $out, $liv + 1 );
			}
		}
	}

	/**
	 * Testo corto e senza caratteri strani, per il registro.
	 *
	 * @param mixed $x   Testo.
	 * @param int   $max Lunghezza massima.
	 * @return string
	 */
	private static function corto( $x, $max = 90 ) {
		return substr( preg_replace( '/[^\x20-\x7e]/', '?', (string) $x ), 0, $max );
	}

	/**
	 * Secondo passaggio obbligatorio: all'amministratore che non ha scelto un
	 * metodo suo arriva il codice per email. Vale solo dove il plugin Two-Factor
	 * è acceso. In config: 'due_passaggi' => 1 per tutti gli amministratori,
	 * oppure un elenco di nomi utente (solo quelli).
	 *
	 * @param array $attivi    Metodi già scelti dall'utente.
	 * @param int   $utente_id Utente.
	 * @return array
	 */
	public static function due_passaggi( $attivi, $utente_id = 0 ) {
		try {
			if ( ! empty( $attivi ) || ! $utente_id || ! function_exists( 'get_userdata' ) ) {
				return $attivi;
			}

			$u = get_userdata( $utente_id );

			if ( ! $u ) {
				return $attivi;
			}

			$chi = self::$cfg['due_passaggi'];

			if ( is_array( $chi ) ) {
				return in_array( $u->user_login, $chi, true ) ? array( 'Two_Factor_Email' ) : $attivi;
			}

			if ( ! user_can( $u, 'manage_options' ) || in_array( $u->user_login, (array) self::$cfg['due_passaggi_esenti'], true ) ) {
				return $attivi;
			}

			return array( 'Two_Factor_Email' );
		} catch ( \Throwable $e ) {
			return $attivi;
		}
	}

	/**
	 * Dopo una password giusta: segna l'ultimo accesso degli amministratori e lo scrive nel registro.
	 *
	 * @param string       $nome   Nome utente.
	 * @param WP_User|null $utente Utente.
	 */
	public static function dopo_accesso( $nome = '', $utente = null ) {
		try {
			if ( ! ( $utente instanceof \WP_User ) || ! user_can( $utente, 'manage_options' ) ) {
				return;
			}

			update_user_meta( $utente->ID, 'cartesio_ultimo_accesso', time() );

			if ( '' !== self::$ip ) {
				self::scrivi( 'entrata', 'riuscito', 'amministratore ' . $utente->user_login );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Indirizzo fermo per troppi accessi sbagliati: non si prova nemmeno la
	 * password, il resto del sito resta visibile.
	 *
	 * @param mixed  $utente   Esito fin qui.
	 * @param string $nome     Nome utente.
	 * @param string $password Password.
	 * @return mixed
	 */
	public static function accesso_fermo( $utente = null, $nome = '', $password = '' ) {
		try {
			if ( '' === $password || null === $password || ! self::$ip_certo || ! self::blocca( 'accesso' ) ) {
				return $utente;
			}

			$fino = self::bloccato( self::$ip, 'accesso' );

			if ( $fino ) {
				$min = max( 1, (int) ceil( ( $fino - time() ) / 60 ) );

				return new \WP_Error(
					'cartesio_accessi',
					sprintf(
						/* translators: %d: minuti di attesa. */
						__( '<strong>Troppi tentativi di accesso.</strong> Per sicurezza l\'accesso da questo indirizzo è sospeso: riprova tra %d minuti.', 'cartesio' ),
						$min
					)
				);
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		return $utente;
	}

	/**
	 * Conta una password sbagliata e, alla soglia, ferma l'indirizzo.
	 */
	public static function accesso_fallito() {
		try {
			if ( '' === self::$ip ) {
				return;
			}

			$n = self::conta( 'a' );

			if ( $n === (int) self::$cfg['soglia_accessi'] ) {
				$ferma = self::blocca( 'accesso' ) && self::$ip_certo;

				self::scrivi( 'accesso', $ferma ? 'bloccato' : 'osservato', $n . ' accessi sbagliati in 10 minuti' );

				if ( $ferma ) {
					self::blocca_ip( self::$ip, max( 300, (int) self::$cfg['pausa_accessi'] ), 'accesso', $n . ' accessi sbagliati in 10 minuti' );
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/*
	 * ─── Dati ───────────────────────────────────────────────────────────────
	 */

	/**
	 * Fino a quando l'indirizzo è fermo (0 = non lo è).
	 *
	 * @param string $ip   Indirizzo.
	 * @param string $tipo tutto | accesso.
	 * @return int
	 */
	public static function bloccato( $ip, $tipo ) {
		global $wpdb;

		if ( ! cartesio_sicurezza_pronto() ) {
			return 0;
		}

		// Nel caso normale (nessun indirizzo fermo) non si fa nemmeno la domanda al database.
		if ( 'tutto' === $tipo && (int) get_option( 'cartesio_scudo_fino', 0 ) < time() ) {
			return 0;
		}

		$t = cartesio_sicurezza_table( 'blocchi' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$fino = (int) $wpdb->get_var( $wpdb->prepare( "SELECT fino FROM {$t} WHERE ip = %s AND tipo = %s", $ip, $tipo ) );

		return $fino > time() ? $fino : 0;
	}

	/**
	 * Ferma un indirizzo per un certo tempo.
	 *
	 * @param string $ip      Indirizzo.
	 * @param int    $secondi Durata.
	 * @param string $tipo    tutto (tutto il sito) | accesso (solo la pagina di accesso).
	 * @param string $motivo  Motivo.
	 * @return bool
	 */
	public static function blocca_ip( $ip, $secondi, $tipo = 'tutto', $motivo = '' ) {
		global $wpdb;

		if ( ! cartesio_sicurezza_pronto() || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$t    = cartesio_sicurezza_table( 'blocchi' );
		$fino = time() + max( 60, (int) $secondi );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ok = $wpdb->query( $wpdb->prepare( "INSERT INTO {$t} (ip, tipo, fino, motivo, creato) VALUES (%s, %s, %d, %s, %s) ON DUPLICATE KEY UPDATE fino = GREATEST(fino, %d), motivo = %s", $ip, $tipo, $fino, self::corto( $motivo, 80 ), gmdate( 'Y-m-d H:i:s' ), $fino, self::corto( $motivo, 80 ) ) );

		if ( 'tutto' === $tipo && $fino > (int) get_option( 'cartesio_scudo_fino', 0 ) ) {
			update_option( 'cartesio_scudo_fino', $fino, true );
		}

		return false !== $ok;
	}

	/**
	 * Toglie il fermo a un indirizzo (e azzera i suoi conteggi).
	 *
	 * @param string $ip Indirizzo.
	 * @return int Righe tolte.
	 */
	public static function sblocca( $ip ) {
		global $wpdb;

		if ( ! cartesio_sicurezza_pronto() ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$n = (int) $wpdb->delete( cartesio_sicurezza_table( 'blocchi' ), array( 'ip' => $ip ) );
		$wpdb->delete( cartesio_sicurezza_table( 'conta' ), array( 'ip' => $ip ) );
		// phpcs:enable

		return $n;
	}

	/**
	 * Conta gli eventi dell'indirizzo in una finestra di tempo.
	 *
	 * @param string $tipo     e = righe di registro, s = sonde, a = accessi sbagliati, z = respinti in silenzio.
	 * @param string $chiave   Indirizzo (di base quello della richiesta).
	 * @param int    $finestra Secondi.
	 * @return int Quante volte nella finestra, questa compresa.
	 */
	private static function conta( $tipo, $chiave = '', $finestra = 600 ) {
		global $wpdb;

		if ( ! cartesio_sicurezza_pronto() ) {
			return 0;
		}

		$t      = cartesio_sicurezza_table( 'conta' );
		$chiave = '' !== $chiave ? $chiave : self::$ip;
		$ora    = time();
		$limite = $ora - $finestra;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$t} (ip, tipo, inizio, n) VALUES (%s, %s, %d, 1) ON DUPLICATE KEY UPDATE n = IF(inizio < %d, 1, n + 1), inizio = IF(inizio < %d, %d, inizio)", $chiave, $tipo, $ora, $limite, $limite, $ora ) );

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT n FROM {$t} WHERE ip = %s AND tipo = %s", $chiave, $tipo ) );
		// phpcs:enable
	}

	/**
	 * Scrive una riga nel registro.
	 *
	 * @param string $regola    Regola.
	 * @param string $azione    bloccato | osservato | riuscito.
	 * @param string $dettaglio Dettaglio.
	 */
	public static function scrivi( $regola, $azione, $dettaglio ) {
		global $wpdb;

		if ( ! cartesio_sicurezza_pronto() ) {
			return;
		}

		// Un indirizzo che martella non riempie il registro, e nemmeno tanti indirizzi insieme.
		if ( self::conta( 'e' ) > 40 || self::conta( 'e', '(tutti)' ) > 1500 ) {
			return;
		}

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			cartesio_sicurezza_table( 'eventi' ),
			array(
				'quando'    => gmdate( 'Y-m-d H:i:s' ),
				'ip'        => substr( self::$ip, 0, 45 ),
				'certo'     => self::$ip_certo ? 1 : 0,
				'regola'    => substr( $regola, 0, 24 ),
				'azione'    => substr( $azione, 0, 12 ),
				'metodo'    => isset( $_SERVER['REQUEST_METHOD'] ) ? self::corto( $_SERVER['REQUEST_METHOD'], 8 ) : '',
				'uri'       => isset( $_SERVER['REQUEST_URI'] ) ? self::corto( $_SERVER['REQUEST_URI'], 200 ) : '',
				'dettaglio' => self::corto( $dettaglio, 120 ),
				'ua'        => isset( $_SERVER['HTTP_USER_AGENT'] ) ? self::corto( $_SERVER['HTTP_USER_AGENT'], 100 ) : '',
			)
		);
		// phpcs:enable
	}

	/**
	 * Ferma la richiesta con un 403.
	 *
	 * @param string $regola    Regola.
	 * @param string $dettaglio Dettaglio.
	 * @param bool   $zitto     Senza riga di registro (indirizzo già fermato: si conta soltanto).
	 */
	private static function ferma( $regola, $dettaglio, $zitto ) {
		if ( $zitto ) {
			self::conta( 'z', '(respinti)', 86400 );
		} else {
			self::scrivi( $regola, 'bloccato', $dettaglio );
		}

		if ( ! headers_sent() ) {
			http_response_code( 403 );
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'Cache-Control: no-store, max-age=0' );
			header( 'X-Robots-Tag: noindex' );
		}

		echo '<!doctype html><meta charset="utf-8"><title>Richiesta non consentita</title><body style="font:16px system-ui,sans-serif;margin:12vh auto;max-width:34em;padding:0 1em;color:#222"><h1 style="font-size:1.3em">Richiesta non consentita</h1><p>Questa richiesta è stata fermata dalla protezione del sito. Se pensi sia un errore, scrivi a chi gestisce il sito indicando il codice <b>S-' . htmlspecialchars( $regola, ENT_QUOTES ) . '-' . gmdate( 'dHi' ) . '</b>.</p></body>'; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}
}

Cartesio_Scudo::avvia();

/*
 * ─── Il resto del modulo ────────────────────────────────────────────────────
 */

require_once CARTESIO_SICUREZZA_DIR . '/blindatura.php';
require_once CARTESIO_SICUREZZA_DIR . '/sentinella.php';
require_once CARTESIO_SICUREZZA_DIR . '/api.php';

if ( is_admin() ) {
	require_once CARTESIO_SICUREZZA_DIR . '/pannello.php';
}

add_action(
	'init',
	function () {
		if ( ! cartesio_sicurezza_pronto() ) {
			cartesio_sicurezza_install();
		}

		if ( ! wp_next_scheduled( 'cartesio_sicurezza_daily' ) ) {
			wp_schedule_event( strtotime( 'tomorrow 03:40' ), 'daily', 'cartesio_sicurezza_daily' );
		}
	},
	1
);

add_action( 'cartesio_sicurezza_daily', 'cartesio_sicurezza_pulizia' );
add_action( 'cartesio_sicurezza_daily', 'cartesio_sicurezza_controlla', 20 );
