<?php
/**
 * Statistiche: pagina nel pannello e riquadro nella bacheca.
 *
 * @package Cartesio\Toolkit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Nomi leggibili dei tipi di evento.
 *
 * @param string $tipo Slug dell'evento.
 * @return string
 */
function cartesio_analytics_event_label( $tipo ) {
	$nomi = array(
		'telefono' => __( 'Clic sul telefono', 'cartesio' ),
		'email'    => __( 'Clic sull\'email', 'cartesio' ),
		'whatsapp' => __( 'WhatsApp', 'cartesio' ),
		'modulo'   => __( 'Moduli inviati', 'cartesio' ),
		'download' => __( 'File scaricati', 'cartesio' ),
		'mappa'    => __( 'Indicazioni stradali', 'cartesio' ),
		'uscita'   => __( 'Link verso altri siti', 'cartesio' ),
		'prodotto' => __( 'Prodotti visti', 'cartesio' ),
		'carrello' => __( 'Aggiunte al carrello', 'cartesio' ),
		'cassa'    => __( 'Arrivati alla cassa', 'cartesio' ),
		'acquisto' => __( 'Acquisti', 'cartesio' ),
		'ricerca'  => __( 'Ricerche nel sito', 'cartesio' ),
		'404'      => __( 'Pagine non trovate', 'cartesio' ),
		'commento' => __( 'Commenti', 'cartesio' ),
	);

	return $nomi[ $tipo ] ?? ucfirst( $tipo );
}

/**
 * Nomi leggibili dei mezzi di provenienza.
 *
 * @param string $mezzo Slug del mezzo.
 * @return string
 */
function cartesio_analytics_medium_label( $mezzo ) {
	$nomi = array(
		'organico' => __( 'Ricerca', 'cartesio' ),
		'social'   => __( 'Social', 'cartesio' ),
		'ai'       => __( 'Assistente AI', 'cartesio' ),
		'email'    => __( 'Email', 'cartesio' ),
		'link'     => __( 'Link da un altro sito', 'cartesio' ),
		'diretto'  => __( 'Indirizzo scritto o salvato', 'cartesio' ),
		'cpc'      => __( 'Pubblicità', 'cartesio' ),
		'campagna' => __( 'Campagna', 'cartesio' ),
	);

	return $nomi[ $mezzo ] ?? $mezzo;
}

/**
 * Periodi selezionabili: giorni => etichetta.
 *
 * @return array
 */
function cartesio_analytics_periods() {
	return array(
		7   => __( '7 giorni', 'cartesio' ),
		30  => __( '30 giorni', 'cartesio' ),
		90  => __( '3 mesi', 'cartesio' ),
		365 => __( '12 mesi', 'cartesio' ),
	);
}

/**
 * Date di inizio e fine per gli ultimi N giorni, oggi compreso.
 *
 * @param int $giorni  Lunghezza del periodo.
 * @param int $indietro Quanti periodi tornare indietro (1 = il periodo precedente).
 * @return array dal, al.
 */
function cartesio_analytics_range( $giorni, $indietro = 0 ) {
	$oggi = strtotime( current_time( 'Y-m-d' ) );
	$al   = strtotime( '-' . ( $giorni * $indietro ) . ' days', $oggi );
	$dal  = strtotime( '-' . ( $giorni - 1 ) . ' days', $al );

	return array( gmdate( 'Y-m-d', $dal ), gmdate( 'Y-m-d', $al ) );
}

/**
 * Raggruppa la serie giornaliera per settimana o per mese nei periodi lunghi.
 *
 * @param array $serie  Righe giorno, visitatori, pagine, contatti.
 * @param int   $giorni Lunghezza del periodo.
 * @return array Righe etichetta, titolo, visitatori, pagine, contatti.
 */
function cartesio_analytics_group_series( $serie, $giorni ) {
	$gruppi = array();

	foreach ( $serie as $riga ) {
		$ts = strtotime( $riga['giorno'] );

		if ( $giorni > 120 ) {
			$chiave    = gmdate( 'Y-m', $ts );
			$etichetta = wp_date( 'M y', $ts, new DateTimeZone( 'UTC' ) );
		} elseif ( $giorni > 31 ) {
			$lunedi = strtotime( 'monday this week', $ts );
			$chiave = gmdate( 'Y-m-d', $lunedi );
			/* translators: %s: data del lunedì. */
			$etichetta = sprintf( __( 'sett. del %s', 'cartesio' ), wp_date( 'j M', $lunedi, new DateTimeZone( 'UTC' ) ) );
		} else {
			$chiave    = $riga['giorno'];
			$etichetta = wp_date( 'D j M', $ts, new DateTimeZone( 'UTC' ) );
		}

		if ( ! isset( $gruppi[ $chiave ] ) ) {
			$gruppi[ $chiave ] = array(
				'etichetta'  => $etichetta,
				'visitatori' => 0,
				'pagine'     => 0,
				'contatti'   => 0,
			);
		}

		$gruppi[ $chiave ]['visitatori'] += $riga['visitatori'];
		$gruppi[ $chiave ]['pagine']     += $riga['pagine'];
		$gruppi[ $chiave ]['contatti']   += $riga['contatti'];
	}

	return array_values( $gruppi );
}

/**
 * Grafico a barre dei visitatori (SVG, una sola serie: nessuna legenda).
 *
 * @param array $gruppi Righe di cartesio_analytics_group_series().
 * @return string HTML.
 */
function cartesio_analytics_chart( $gruppi ) {
	$n = count( $gruppi );

	if ( ! $n ) {
		return '';
	}

	$massimo = max( 1, max( array_column( $gruppi, 'visitatori' ) ) );
	$larg    = 1000;
	$alt     = 200;
	$fascia  = $larg / $n;
	$barra   = min( 48, max( 2, $fascia - 4 ) );
	$svg     = '';

	// Una sola linea guida a metà, appena visibile.
	$svg .= sprintf( '<line x1="0" x2="%d" y1="%d" y2="%d" class="guida" />', $larg, $alt / 2, $alt / 2 );

	foreach ( $gruppi as $i => $g ) {
		$x  = $i * $fascia;
		$h  = $g['visitatori'] ? max( 3, $alt * $g['visitatori'] / $massimo ) : 0;
		$bx = $x + ( $fascia - $barra ) / 2;
		$r  = min( 4, $barra / 2, $h );

		$titolo = sprintf(
			/* translators: 1: periodo, 2: visitatori, 3: pagine viste, 4: contatti. */
			__( '%1$s: %2$s visitatori, %3$s pagine viste, %4$s contatti', 'cartesio' ),
			$g['etichetta'],
			number_format_i18n( $g['visitatori'] ),
			number_format_i18n( $g['pagine'] ),
			number_format_i18n( $g['contatti'] )
		);

		$svg .= '<g class="colonna"><title>' . esc_html( $titolo ) . '</title>';
		// Area di passaggio del mouse più grande della barra.
		$svg .= sprintf( '<rect x="%.1f" y="0" width="%.1f" height="%d" class="zona" />', $x, $fascia, $alt );

		if ( $h > 0 ) {
			// Barra con gli angoli arrotondati solo in alto, appoggiata alla base.
			$svg .= sprintf(
				'<path class="barra" d="M%1$.1f %2$.1f V%3$.1f Q%1$.1f %4$.1f %5$.1f %4$.1f H%6$.1f Q%7$.1f %4$.1f %7$.1f %3$.1f V%2$.1f Z" />',
				$bx,
				$alt,
				$alt - $h + $r,
				$alt - $h,
				$bx + $r,
				$bx + $barra - $r,
				$bx + $barra
			);
		}

		$svg .= '</g>';
	}

	$svg .= sprintf( '<line x1="0" x2="%d" y1="%d" y2="%d" class="base" />', $larg, $alt, $alt );

	$html  = '<div class="cartesio-grafico">';
	$html .= '<div class="cartesio-scala">' . esc_html( number_format_i18n( $massimo ) ) . '</div>';
	$html .= sprintf( '<svg viewBox="0 0 %d %d" role="img" aria-label="%s">%s</svg>', $larg, $alt + 1, esc_attr__( 'Visitatori nel periodo', 'cartesio' ), $svg );
	$html .= '<div class="cartesio-assi"><span>' . esc_html( $gruppi[0]['etichetta'] ) . '</span>';

	if ( $n > 2 ) {
		$html .= '<span>' . esc_html( $gruppi[ intdiv( $n, 2 ) ]['etichetta'] ) . '</span>';
	}

	$html .= '<span>' . esc_html( $gruppi[ $n - 1 ]['etichetta'] ) . '</span></div></div>';

	return $html;
}

/**
 * Variazione rispetto al periodo precedente.
 *
 * @param int|float $ora   Valore del periodo.
 * @param int|float $prima Valore del periodo precedente.
 * @return string HTML.
 */
function cartesio_analytics_delta( $ora, $prima ) {
	if ( ! $prima ) {
		return '';
	}

	$delta = round( ( $ora - $prima ) / $prima * 100 );
	$segno = $delta > 0 ? '+' : '';

	/* translators: %s: variazione percentuale. */
	return '<span class="cartesio-delta">' . esc_html( sprintf( __( '%s%% sul periodo prima', 'cartesio' ), $segno . $delta ) ) . '</span>';
}

/**
 * Tabella semplice.
 *
 * @param string $titolo   Titolo del riquadro.
 * @param array  $colonne  Intestazioni.
 * @param array  $righe    Righe di celle già pronte (testo semplice).
 * @param string $vuoto    Testo quando non ci sono righe.
 * @return string HTML.
 */
function cartesio_analytics_table_html( $titolo, $colonne, $righe, $vuoto = '' ) {
	$html = '<div class="cartesio-riquadro"><h2>' . esc_html( $titolo ) . '</h2>';

	if ( ! $righe ) {
		return $html . '<p class="cartesio-vuoto">' . esc_html( '' === $vuoto ? __( 'Ancora nessun dato in questo periodo.', 'cartesio' ) : $vuoto ) . '</p></div>';
	}

	$html .= '<table class="widefat striped"><thead><tr>';

	foreach ( $colonne as $i => $colonna ) {
		$html .= '<th' . ( $i ? ' class="num"' : '' ) . '>' . esc_html( $colonna ) . '</th>';
	}

	$html .= '</tr></thead><tbody>';

	foreach ( $righe as $riga ) {
		$html .= '<tr>';

		foreach ( array_values( $riga ) as $i => $cella ) {
			$html .= '<td' . ( $i ? ' class="num"' : '' ) . '>' . esc_html( (string) $cella ) . '</td>';
		}

		$html .= '</tr>';
	}

	return $html . '</tbody></table></div>';
}

/**
 * Pagina «Statistiche».
 */
function cartesio_analytics_render_page() {
	if ( ! current_user_can( cartesio_analytics_capability() ) ) {
		return;
	}

	$periodi = cartesio_analytics_periods();
	$giorni  = isset( $_GET['periodo'] ) ? absint( $_GET['periodo'] ) : 30; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- sola lettura.
	$giorni  = isset( $periodi[ $giorni ] ) ? $giorni : 30;

	list( $dal, $al )             = cartesio_analytics_range( $giorni );
	list( $dal_prima, $al_prima ) = cartesio_analytics_range( $giorni, 1 );

	$dati     = cartesio_analytics_report( $dal, $al, 50 );
	$prima    = cartesio_analytics_report( $dal_prima, $al_prima, 1 )['totali'];
	$t        = $dati['totali'];
	$negozio  = class_exists( 'WooCommerce' ) || $t['acquisti'];
	$contatti = cartesio_analytics_contact_types();

	echo '<div class="wrap cartesio-statistiche">';
	echo '<h1>' . esc_html__( 'Statistiche', 'cartesio' ) . '</h1>';

	echo '<nav class="cartesio-periodi" aria-label="' . esc_attr__( 'Periodo', 'cartesio' ) . '">';

	foreach ( $periodi as $valore => $etichetta ) {
		printf(
			'<a href="%s" class="button%s"%s>%s</a> ',
			esc_url( add_query_arg( 'periodo', $valore ) ),
			$valore === $giorni ? ' button-primary' : '',
			$valore === $giorni ? ' aria-current="page"' : '',
			esc_html( $etichetta )
		);
	}

	echo '</nav>';

	// Numeri principali.
	$tessere = array(
		array( __( 'Visitatori', 'cartesio' ), number_format_i18n( $t['visitatori'] ), cartesio_analytics_delta( $t['visitatori'], $prima['visitatori'] ) ),
		array( __( 'Pagine viste', 'cartesio' ), number_format_i18n( $t['pagine'] ), cartesio_analytics_delta( $t['pagine'], $prima['pagine'] ) ),
		array( __( 'Contatti', 'cartesio' ), number_format_i18n( $t['contatti'] ), cartesio_analytics_delta( $t['contatti'], $prima['contatti'] ) ),
	);

	if ( $negozio ) {
		$tessere[] = array(
			__( 'Vendite', 'cartesio' ),
			number_format_i18n( $t['acquisti'] ) . ' · ' . number_format_i18n( $t['incasso'], 2 ) . ' €',
			cartesio_analytics_delta( $t['incasso'], $prima['incasso'] ),
		);
	}

	echo '<div class="cartesio-tessere">';

	foreach ( $tessere as $tessera ) {
		echo '<div class="cartesio-tessera"><span class="etichetta">' . esc_html( $tessera[0] ) . '</span><strong>' . esc_html( $tessera[1] ) . '</strong>' . wp_kses_post( $tessera[2] ) . '</div>';
	}

	echo '</div>';

	echo '<div class="cartesio-riquadro"><h2>' . esc_html__( 'Visitatori', 'cartesio' ) . '</h2>';
	echo cartesio_analytics_chart( cartesio_analytics_group_series( $dati['serie'], $giorni ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- costruito con esc_* in cartesio_analytics_chart().
	echo '</div>';

	$griglia = array();

	$righe = array();
	foreach ( array_slice( $dati['fonti'], 0, 15 ) as $f ) {
		$righe[] = array(
			'diretto' === $f['fonte'] ? __( 'Diretto', 'cartesio' ) : $f['fonte'],
			cartesio_analytics_medium_label( $f['mezzo'] ),
			number_format_i18n( $f['visitatori'] ),
		);
	}
	$griglia[] = cartesio_analytics_table_html( __( 'Da dove arrivano', 'cartesio' ), array( __( 'Provenienza', 'cartesio' ), __( 'Tipo', 'cartesio' ), __( 'Visitatori', 'cartesio' ) ), $righe );

	$righe = array();
	foreach ( $dati['eventi'] as $e ) {
		$righe[] = array(
			cartesio_analytics_event_label( $e['tipo'] ),
			number_format_i18n( $e['volte'] ),
			isset( $e['valore'] ) ? number_format_i18n( $e['valore'], 2 ) . ' €' : '',
		);
	}
	$griglia[] = cartesio_analytics_table_html( __( 'Contatti e azioni', 'cartesio' ), array( __( 'Azione', 'cartesio' ), __( 'Volte', 'cartesio' ), __( 'Valore', 'cartesio' ) ), $righe );

	$righe = array();
	foreach ( array_slice( $dati['pagine'], 0, 15 ) as $p ) {
		$righe[] = array( $p['percorso'], number_format_i18n( $p['volte'] ), number_format_i18n( $p['visitatori'] ) );
	}
	$griglia[] = cartesio_analytics_table_html( __( 'Pagine più viste', 'cartesio' ), array( __( 'Pagina', 'cartesio' ), __( 'Viste', 'cartesio' ), __( 'Visitatori', 'cartesio' ) ), $righe );

	$righe = array();
	foreach ( array_slice( $dati['ingressi'], 0, 15 ) as $p ) {
		$righe[] = array( $p['percorso'], number_format_i18n( $p['volte'] ) );
	}
	$griglia[] = cartesio_analytics_table_html( __( 'Prima pagina vista', 'cartesio' ), array( __( 'Pagina', 'cartesio' ), __( 'Visitatori', 'cartesio' ) ), $righe );

	// Contatti e vendite per provenienza: è il numero che dice cosa funziona.
	$righe = array();
	foreach ( $dati['conversioni'] as $c ) {
		if ( ! in_array( $c['tipo'], $contatti, true ) && 'acquisto' !== $c['tipo'] ) {
			continue;
		}
		$righe[] = array(
			( 'diretto' === $c['fonte'] ? __( 'Diretto', 'cartesio' ) : $c['fonte'] ) . ' · ' . cartesio_analytics_medium_label( $c['mezzo'] ),
			cartesio_analytics_event_label( $c['tipo'] ),
			number_format_i18n( $c['volte'] ),
		);
	}
	$griglia[] = cartesio_analytics_table_html( __( 'Contatti per provenienza', 'cartesio' ), array( __( 'Provenienza', 'cartesio' ), __( 'Azione', 'cartesio' ), __( 'Volte', 'cartesio' ) ), array_slice( $righe, 0, 15 ) );

	$righe = array();
	foreach ( $dati['dettagli'] as $d ) {
		if ( in_array( $d['tipo'], array( 'prodotto', 'carrello', 'cassa' ), true ) || '' === $d['dettaglio'] ) {
			continue;
		}
		$righe[] = array( cartesio_analytics_event_label( $d['tipo'] ), $d['dettaglio'], number_format_i18n( $d['volte'] ) );
	}
	$griglia[] = cartesio_analytics_table_html( __( 'Dettaglio delle azioni', 'cartesio' ), array( __( 'Azione', 'cartesio' ), __( 'Cosa', 'cartesio' ), __( 'Volte', 'cartesio' ) ), array_slice( $righe, 0, 15 ) );

	if ( $negozio ) {
		$righe = array();
		foreach ( $dati['dettagli'] as $d ) {
			if ( 'prodotto' === $d['tipo'] ) {
				$righe[] = array( $d['dettaglio'], number_format_i18n( $d['volte'] ), number_format_i18n( $d['visitatori'] ) );
			}
		}
		$griglia[] = cartesio_analytics_table_html( __( 'Prodotti più visti', 'cartesio' ), array( __( 'Prodotto', 'cartesio' ), __( 'Viste', 'cartesio' ), __( 'Visitatori', 'cartesio' ) ), array_slice( $righe, 0, 15 ) );
	}

	$somma = max( 1, array_sum( array_column( $dati['dispositivi'], 'visitatori' ) ) );
	$righe = array();
	$nomi  = array(
		'mobile'  => __( 'Telefono', 'cartesio' ),
		'tablet'  => __( 'Tablet', 'cartesio' ),
		'desktop' => __( 'Computer', 'cartesio' ),
	);
	foreach ( $dati['dispositivi'] as $d ) {
		$righe[] = array( $nomi[ $d['dispositivo'] ] ?? $d['dispositivo'], number_format_i18n( $d['visitatori'] ), round( $d['visitatori'] / $somma * 100 ) . '%' );
	}
	$griglia[] = cartesio_analytics_table_html( __( 'Dispositivi', 'cartesio' ), array( __( 'Dispositivo', 'cartesio' ), __( 'Visitatori', 'cartesio' ), __( 'Quota', 'cartesio' ) ), $righe );

	if ( $dati['campagne'] ) {
		$righe = array();
		foreach ( $dati['campagne'] as $c ) {
			$righe[] = array( $c['campagna'], $c['fonte'], number_format_i18n( $c['visitatori'] ) );
		}
		$griglia[] = cartesio_analytics_table_html( __( 'Campagne', 'cartesio' ), array( __( 'Campagna', 'cartesio' ), __( 'Provenienza', 'cartesio' ), __( 'Visitatori', 'cartesio' ) ), array_slice( $righe, 0, 15 ) );
	}

	echo '<div class="cartesio-griglia">' . implode( '', $griglia ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- costruito con esc_* in cartesio_analytics_table_html().

	echo '<p class="cartesio-nota">' . esc_html(
		sprintf(
			/* translators: %d: giorni di conservazione del dettaglio. */
			__( 'Statistiche anonime: niente cookie, nessun indirizzo IP salvato, nessun servizio esterno. I visitatori sono contati giorno per giorno. Chi lavora sul sito non viene contato. Il dettaglio resta %d giorni, poi restano i totali giornalieri.', 'cartesio' ),
			cartesio_analytics_retention()
		)
	) . '</p>';

	echo '</div>';
}

add_action(
	'admin_menu',
	function () {
		$pagina = add_menu_page(
			__( 'Statistiche', 'cartesio' ),
			__( 'Statistiche', 'cartesio' ),
			cartesio_analytics_capability(),
			'cartesio-statistiche',
			'cartesio_analytics_render_page',
			'dashicons-chart-bar',
			3
		);

		add_action(
			'admin_head-' . $pagina,
			function () {
				echo '<style>' . cartesio_analytics_css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS statico.
			}
		);
	}
);

/**
 * Stili della pagina e del riquadro (colori del pannello WordPress).
 *
 * @return string
 */
function cartesio_analytics_css() {
	return '
.cartesio-statistiche .cartesio-periodi{margin:12px 0 16px}
.cartesio-tessere{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin-bottom:16px}
.cartesio-tessera{background:#fff;border:1px solid #dcdcde;border-radius:4px;padding:12px 16px}
.cartesio-tessera .etichetta{display:block;color:#50575e;font-size:13px}
.cartesio-tessera strong{display:block;font-size:26px;line-height:1.3;color:#1d2327;font-weight:600}
.cartesio-delta{display:block;color:#50575e;font-size:12px}
.cartesio-riquadro{background:#fff;border:1px solid #dcdcde;border-radius:4px;padding:12px 16px 16px;margin-bottom:16px;min-width:0}
.cartesio-riquadro h2{font-size:14px;margin:0 0 10px}
.cartesio-riquadro table{border:0}
.cartesio-riquadro td,.cartesio-riquadro th{padding:6px 8px;overflow-wrap:anywhere}
.cartesio-riquadro .num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
.cartesio-griglia{display:grid;grid-template-columns:repeat(auto-fit,minmax(380px,1fr));gap:0 16px}
.cartesio-vuoto,.cartesio-nota{color:#50575e}
.cartesio-grafico{position:relative}
.cartesio-grafico svg{display:block;width:100%;height:auto;max-height:260px}
.cartesio-grafico .barra{fill:#2271b1}
.cartesio-grafico .zona{fill:transparent}
.cartesio-grafico .colonna:hover .barra{fill:#135e96}
.cartesio-grafico .colonna:hover .zona{fill:#f0f0f1}
.cartesio-grafico .guida{stroke:#f0f0f1;stroke-width:1}
.cartesio-grafico .base{stroke:#c3c4c7;stroke-width:1}
.cartesio-scala{color:#50575e;font-size:12px;margin-bottom:4px}
.cartesio-assi{display:flex;justify-content:space-between;color:#50575e;font-size:12px;margin-top:4px}
@media (max-width:600px){.cartesio-griglia{grid-template-columns:1fr}}
';
}

// Riquadro nella bacheca: la settimana in breve.
add_action(
	'wp_dashboard_setup',
	function () {
		if ( ! current_user_can( cartesio_analytics_capability() ) ) {
			return;
		}

		wp_add_dashboard_widget(
			'cartesio_statistiche',
			__( 'Statistiche: ultimi 7 giorni', 'cartesio' ),
			function () {
				list( $dal, $al ) = cartesio_analytics_range( 7 );

				$dati = cartesio_analytics_report( $dal, $al, 3 );
				$t    = $dati['totali'];

				echo '<p style="font-size:14px">';
				printf(
					/* translators: 1: visitatori, 2: pagine viste, 3: contatti. */
					esc_html__( '%1$s visitatori · %2$s pagine viste · %3$s contatti', 'cartesio' ),
					'<strong>' . esc_html( number_format_i18n( $t['visitatori'] ) ) . '</strong>',
					'<strong>' . esc_html( number_format_i18n( $t['pagine'] ) ) . '</strong>',
					'<strong>' . esc_html( number_format_i18n( $t['contatti'] ) ) . '</strong>'
				);

				if ( $t['acquisti'] ) {
					/* translators: 1: numero di vendite, 2: incasso. */
					echo '<br>' . esc_html( sprintf( __( '%1$s vendite per %2$s €', 'cartesio' ), number_format_i18n( $t['acquisti'] ), number_format_i18n( $t['incasso'], 2 ) ) );
				}

				echo '</p>';

				if ( $dati['fonti'] ) {
					$fonti = array();

					foreach ( $dati['fonti'] as $f ) {
						$fonti[] = ( 'diretto' === $f['fonte'] ? __( 'diretto', 'cartesio' ) : $f['fonte'] ) . ' (' . number_format_i18n( $f['visitatori'] ) . ')';
					}

					echo '<p>' . esc_html__( 'Arrivano soprattutto da:', 'cartesio' ) . ' ' . esc_html( implode( ', ', $fonti ) ) . '</p>';
				}

				echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=cartesio-statistiche' ) ) . '">' . esc_html__( 'Tutte le statistiche', 'cartesio' ) . ' →</a></p>';
			}
		);
	}
);
