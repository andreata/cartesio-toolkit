<?php
/**
 * Sicurezza: pagina nel pannello (Strumenti › Sicurezza), solo amministratori.
 *
 * @package Cartesio\Toolkit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Nomi leggibili delle regole dello scudo.
 *
 * @param string $regola Slug.
 * @return string
 */
function cartesio_sicurezza_nome_regola( $regola ) {
	$nomi = array(
		'sonda'    => __( 'Ricerca di porte nascoste', 'cartesio' ),
		'carica'   => __( 'Caricamento di file PHP', 'cartesio' ),
		'percorso' => __( 'Lettura di file del server', 'cartesio' ),
		'lista'    => __( 'Indirizzo già fermato', 'cartesio' ),
		'accesso'  => __( 'Troppe password sbagliate', 'cartesio' ),
		'utenti'   => __( 'Elenco degli utenti', 'cartesio' ),
		'xmlrpc'   => __( 'XML-RPC', 'cartesio' ),
		'sql'      => __( 'Tentativo sul database', 'cartesio' ),
		'codice'   => __( 'Codice nella richiesta', 'cartesio' ),
		'oggetti'  => __( 'Oggetti PHP nella richiesta', 'cartesio' ),
		'fantasma' => __( 'File PHP che non esiste', 'cartesio' ),
		'entrata'  => __( 'Accesso di un amministratore', 'cartesio' ),
	);

	$base = preg_replace( '/-post$/', '', $regola );

	return isset( $nomi[ $base ] ) ? $nomi[ $base ] . ( $base !== $regola ? ' ' . __( '(dati inviati)', 'cartesio' ) : '' ) : $regola;
}

add_action(
	'admin_menu',
	function () {
		add_management_page(
			__( 'Sicurezza', 'cartesio' ),
			__( 'Sicurezza', 'cartesio' ),
			'manage_options',
			'cartesio-sicurezza',
			'cartesio_sicurezza_pagina'
		);
	}
);

/**
 * Azioni della pagina: controlla adesso, conferma, sblocca.
 */
add_action(
	'admin_post_cartesio_sicurezza',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Non hai i permessi per questa pagina.', 'cartesio' ), 403 );
		}

		check_admin_referer( 'cartesio_sicurezza' );

		$fare = isset( $_POST['fare'] ) ? sanitize_key( wp_unslash( $_POST['fare'] ) ) : '';
		$nota = '';

		if ( 'controlla' === $fare ) {
			cartesio_sicurezza_controlla();
			$nota = 'controllato';
		} elseif ( 'conferma' === $fare ) {
			cartesio_sicurezza_conferma( 'tutto', 'dal pannello: ' . wp_get_current_user()->user_login );
			cartesio_sicurezza_controlla();
			$nota = 'confermato';
		} elseif ( 'sblocca' === $fare && isset( $_POST['ip'] ) ) {
			Cartesio_Scudo::sblocca( sanitize_text_field( wp_unslash( $_POST['ip'] ) ) );
			$nota = 'sbloccato';
		}

		wp_safe_redirect( add_query_arg( 'nota', $nota, admin_url( 'tools.php?page=cartesio-sicurezza' ) ) );
		exit;
	}
);

/**
 * Pulsante che manda un'azione alla pagina.
 *
 * @param string $fare     Azione.
 * @param string $testo    Testo del pulsante.
 * @param array  $campi    Campi nascosti in più.
 * @param string $classe   Classe del pulsante.
 * @param string $conferma Domanda di conferma (vuota = nessuna).
 */
function cartesio_sicurezza_pulsante( $fare, $testo, $campi = array(), $classe = 'button', $conferma = '' ) {
	printf( '<form method="post" action="%s" style="display:inline-block;margin:0 6px 0 0"%s>', esc_url( admin_url( 'admin-post.php' ) ), $conferma ? ' onsubmit="return confirm(' . esc_attr( (string) wp_json_encode( $conferma ) ) . ')"' : '' );
	wp_nonce_field( 'cartesio_sicurezza' );
	echo '<input type="hidden" name="action" value="cartesio_sicurezza">';
	printf( '<input type="hidden" name="fare" value="%s">', esc_attr( $fare ) );

	foreach ( $campi as $nome => $valore ) {
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $nome ), esc_attr( $valore ) );
	}

	printf( '<button type="submit" class="%s">%s</button></form>', esc_attr( $classe ), esc_html( $testo ) );
}

/**
 * La pagina.
 */
function cartesio_sicurezza_pagina() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$dati   = cartesio_sicurezza_rapporto();
	$stato  = $dati['sentinella'];
	$scudo  = $dati['scudo'];
	$colori = array(
		'verde'  => '#1a7f37',
		'giallo' => '#bf8700',
		'rosso'  => '#cf222e',
	);
	$note   = array(
		'controllato' => __( 'Controllo fatto.', 'cartesio' ),
		'confermato'  => __( 'Lo stato di adesso è il nuovo riferimento.', 'cartesio' ),
		'sbloccato'   => __( 'Indirizzo sbloccato.', 'cartesio' ),
	);
	// phpcs:ignore WordPress.Security.NonceVerification
	$nota = isset( $_GET['nota'] ) ? sanitize_key( wp_unslash( $_GET['nota'] ) ) : '';

	echo '<div class="wrap"><h1>' . esc_html__( 'Sicurezza', 'cartesio' ) . '</h1>';

	if ( isset( $note[ $nota ] ) ) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $note[ $nota ] ) . '</p></div>';
	}

	// Sentinella.
	echo '<h2>' . esc_html__( 'Controllo del sito', 'cartesio' ) . '</h2>';

	if ( ! $stato ) {
		echo '<p>' . esc_html__( 'Il controllo non è ancora mai girato.', 'cartesio' ) . '</p>';
	} else {
		printf(
			'<p><span style="display:inline-block;width:12px;height:12px;border-radius:50%%;background:%s;margin-right:6px"></span><strong>%s</strong> — %s</p>',
			esc_attr( $colori[ $stato['livello'] ] ?? '#888' ),
			esc_html( 'verde' === $stato['livello'] ? __( 'Tutto a posto', 'cartesio' ) : ( 'giallo' === $stato['livello'] ? __( 'Qualcosa da guardare', 'cartesio' ) : __( 'Da guardare subito', 'cartesio' ) ) ),
			/* translators: %s: data e ora. */
			esc_html( sprintf( __( 'ultimo controllo: %s', 'cartesio' ), get_date_from_gmt( $stato['quando'], 'd/m/Y H:i' ) ) )
		);

		echo '<table class="widefat striped" style="max-width:980px"><tbody>';

		foreach ( $stato['voci'] as $v ) {
			printf( '<tr><td style="width:18px"><span style="display:inline-block;width:10px;height:10px;border-radius:50%%;background:%s"></span></td><td>%s', esc_attr( $colori[ $v['livello'] ] ?? '#888' ), esc_html( $v['testo'] ) );

			if ( $v['dettagli'] ) {
				echo '<ul style="margin:.4em 0 0 1.2em;list-style:disc">';

				foreach ( $v['dettagli'] as $d ) {
					echo '<li><code>' . esc_html( $d ) . '</code></li>';
				}

				echo '</ul>';
			}

			echo '</td></tr>';
		}

		echo '</tbody></table>';
	}

	echo '<p style="margin-top:12px">';
	cartesio_sicurezza_pulsante( 'controlla', __( 'Controlla adesso', 'cartesio' ), array(), 'button button-primary' );

	if ( $stato && 'verde' !== $stato['livello'] ) {
		cartesio_sicurezza_pulsante( 'conferma', __( 'È tutto voluto: prendi questo stato come riferimento', 'cartesio' ), array(), 'button', __( 'Sicuro? Da qui in poi amministratori e codice di adesso saranno considerati giusti.', 'cartesio' ) );
	}

	echo '</p>';

	// Scudo.
	echo '<h2>' . esc_html__( 'Scudo', 'cartesio' ) . '</h2>';

	if ( ! $scudo['acceso'] ) {
		echo '<p><strong>' . esc_html__( 'Lo scudo è spento.', 'cartesio' ) . '</strong></p>';
	} else {
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: richieste fermate in 7 giorni, 2: indirizzi fermi, 3: richieste respinte in 24 ore. */
					__( 'Acceso. Richieste fermate negli ultimi 7 giorni: %1$d. Indirizzi fermi adesso: %2$d. Richieste respinte da indirizzi già fermati nelle ultime 24 ore: %3$d.', 'cartesio' ),
					$scudo['fermati_7_giorni'],
					$scudo['indirizzi_fermi'],
					$scudo['respinti_24_ore']
				) . ( 'blocca' !== $scudo['modo'] ? ' ' . __( 'Attenzione: osserva soltanto, non ferma nessuno.', 'cartesio' ) : '' )
			)
		);
	}

	$fermi = cartesio_sicurezza_fermi();

	if ( $fermi ) {
		echo '<h3>' . esc_html__( 'Indirizzi fermi', 'cartesio' ) . '</h3><table class="widefat striped" style="max-width:980px"><thead><tr><th>' . esc_html__( 'Indirizzo', 'cartesio' ) . '</th><th>' . esc_html__( 'Dove', 'cartesio' ) . '</th><th>' . esc_html__( 'Fino a', 'cartesio' ) . '</th><th>' . esc_html__( 'Motivo', 'cartesio' ) . '</th><th></th></tr></thead><tbody>';

		foreach ( array_slice( $fermi, 0, 100 ) as $f ) {
			printf( '<tr><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td><td>', esc_html( $f['ip'] ), esc_html( 'accesso' === $f['tipo'] ? __( 'solo accesso', 'cartesio' ) : __( 'tutto il sito', 'cartesio' ) ), esc_html( wp_date( 'd/m/Y H:i', (int) $f['fino'] ) ), esc_html( $f['motivo'] ) );
			cartesio_sicurezza_pulsante( 'sblocca', __( 'Sblocca', 'cartesio' ), array( 'ip' => $f['ip'] ), 'button button-small' );
			echo '</td></tr>';
		}

		echo '</tbody></table>';
	}

	$eventi = cartesio_sicurezza_eventi( 40 );

	echo '<h3>' . esc_html__( 'Ultime righe del registro', 'cartesio' ) . '</h3>';

	if ( ! $eventi ) {
		echo '<p>' . esc_html__( 'Ancora niente.', 'cartesio' ) . '</p>';
	} else {
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Quando', 'cartesio' ) . '</th><th>' . esc_html__( 'Indirizzo', 'cartesio' ) . '</th><th>' . esc_html__( 'Cosa', 'cartesio' ) . '</th><th>' . esc_html__( 'Esito', 'cartesio' ) . '</th><th>' . esc_html__( 'Richiesta', 'cartesio' ) . '</th></tr></thead><tbody>';

		foreach ( $eventi as $e ) {
			printf(
				'<tr><td>%s</td><td><code>%s</code></td><td>%s<br><small>%s</small></td><td>%s</td><td><code>%s %s</code></td></tr>',
				esc_html( get_date_from_gmt( $e['quando'], 'd/m H:i' ) ),
				esc_html( $e['ip'] ),
				esc_html( cartesio_sicurezza_nome_regola( $e['regola'] ) ),
				esc_html( $e['dettaglio'] ),
				esc_html( $e['azione'] ),
				esc_html( $e['metodo'] ),
				esc_html( $e['uri'] )
			);
		}

		echo '</tbody></table>';
	}

	// Amministratori.
	echo '<h2>' . esc_html__( 'Amministratori', 'cartesio' ) . '</h2><ul style="list-style:disc;margin-left:1.4em">';

	foreach ( $dati['amministratori'] as $a ) {
		printf(
			'<li><strong>%s</strong> — %s</li>',
			esc_html( $a['nome'] ),
			esc_html( $a['ultimo_accesso'] ? sprintf( /* translators: %s: data. */ __( 'ultimo accesso il %s', 'cartesio' ), get_date_from_gmt( $a['ultimo_accesso'], 'd/m/Y H:i' ) ) : __( 'nessun accesso registrato da quando c\'è lo scudo', 'cartesio' ) )
		);
	}

	echo '</ul></div>';
}
