<?php
/**
 * Grafici del report in SVG in linea.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Grafici resi dal server (docs/ARCHITECTURE.md A6, D10): barre delle opzioni, istogramma dei voti, ciambella. Sono solo
 * attributi SVG (nessuno stile in linea), sempre `aria-hidden`: i numeri sono nella tabella accanto, che è l'alternativa
 * testuale. Le forme si stampano come sono (i riempimenti SVG escono in stampa, gli sfondi CSS no) e funzionano senza
 * JavaScript. Valori geometrici con un decimale e il punto come separatore, qualunque sia la lingua.
 */
final class Charts {

	/**
	 * Colori della ciambella: tavolozza per daltonici (Okabe-Ito scurita), ognuno con contrasto almeno 3:1 sul bianco.
	 * Il colore non porta mai da solo il significato: la tabella ha le etichette e un campione dello stesso colore.
	 */
	public const PALETTE = array( '#0067a5', '#c24e00', '#007a5a', '#9c4f84', '#8a6100', '#50575e' );

	/**
	 * Barra di una percentuale, con l'intervallo di confidenza come segmento se richiesto.
	 *
	 * @param float|null                          $percent Percentuale (0…100), `null` senza base.
	 * @param array{low: float, high: float}|null $ci      Intervallo di Wilson da disegnare.
	 * @return string
	 */
	public static function bar( ?float $percent, ?array $ci = null ): string {
		$width = self::num( self::clamp( (float) $percent ) );
		$svg   = '<svg class="lfqsm-bar" viewBox="0 0 100 12" preserveAspectRatio="none" aria-hidden="true" focusable="false">';
		$svg  .= '<rect class="lfqsm-bar__track" x="0" y="2" width="100" height="8"/>';

		if ( null !== $percent && $percent > 0 ) {
			$svg .= '<rect class="lfqsm-bar__value" x="0" y="2" width="' . $width . '" height="8"/>';
		}

		if ( null !== $ci ) {
			$low  = self::num( self::clamp( $ci['low'] ) );
			$high = self::num( self::clamp( $ci['high'] ) );
			$svg .= '<path class="lfqsm-bar__ci" d="M' . $low . ' 6H' . $high . 'M' . $low . ' 1V11M' . $high . ' 1V11" vector-effect="non-scaling-stroke"/>';
		}

		return $svg . '</svg>';
	}

	/**
	 * Istogramma dei voti: una colonna per valore, altezza in proporzione al valore più frequente, valore sotto.
	 *
	 * @param array<int, array{value: string, count: int}> $items Distribuzione in ordine.
	 * @return string '' senza voti.
	 */
	public static function histogram( array $items ): string {
		$max = 0;
		foreach ( $items as $item ) {
			$max = max( $max, (int) $item['count'] );
		}

		if ( 0 === $max || array() === $items ) {
			return '';
		}

		$step   = 40;
		$width  = $step * count( $items );
		$height = 100;
		$svg    = '<svg class="lfqsm-histogram" viewBox="0 0 ' . $width . ' ' . ( $height + 20 ) . '" aria-hidden="true" focusable="false">';
		$svg   .= '<path class="lfqsm-histogram__axis" d="M0 ' . $height . '.5H' . $width . '"/>';

		foreach ( array_values( $items ) as $index => $item ) {
			$bar = (float) $height * (int) $item['count'] / $max;
			$x   = $index * $step + 6;

			if ( $bar > 0 ) {
				$svg .= '<rect class="lfqsm-histogram__bar" x="' . $x . '" y="' . self::num( $height - $bar ) . '" width="' . ( $step - 12 ) . '" height="' . self::num( $bar ) . '"/>';
			}

			$svg .= '<text x="' . ( $index * $step + $step / 2 ) . '" y="' . ( $height + 15 ) . '" text-anchor="middle">' . self::text( (string) $item['value'] ) . '</text>';
		}

		return $svg . '</svg>';
	}

	/**
	 * Ciambella: un arco per fetta (tratto di un cerchio con `stroke-dasharray`), in senso orario dall'alto.
	 *
	 * @param int[] $counts Conteggi delle fette nell'ordine della tabella (al massimo `count( PALETTE )`).
	 * @return string '' senza conteggi o con troppe fette.
	 */
	public static function donut( array $counts ): string {
		$total = array_sum( array_map( 'intval', $counts ) );

		if ( $total <= 0 || count( $counts ) > count( self::PALETTE ) ) {
			return '';
		}

		// Circonferenza 100 con raggio 100 / (2π): lunghezze e scostamenti sono già percentuali.
		$radius = self::num( 100 / ( 2 * M_PI ) );
		$svg    = '<svg class="lfqsm-donut" viewBox="0 0 42 42" aria-hidden="true" focusable="false">';
		$svg   .= '<circle class="lfqsm-donut__track" cx="21" cy="21" r="' . $radius . '"/>';
		$start  = 0.0;

		foreach ( array_values( $counts ) as $index => $count ) {
			$share = 100.0 * (int) $count / $total;

			if ( $share > 0 ) {
				// Arco dal punto `start`: lo scostamento iniziale di 25 porta l'inizio in alto.
				$svg .= '<circle class="lfqsm-donut__slice" cx="21" cy="21" r="' . $radius . '" stroke="' . self::PALETTE[ $index ] . '" stroke-dasharray="' . self::num( $share ) . ' ' . self::num( 100 - $share ) . '" stroke-dashoffset="' . self::num( 25 - $start ) . '"/>';
			}

			$start += $share;
		}

		return $svg . '</svg>';
	}

	/** Colori delle categorie NPS (detrattori, passivi, promotori): stessi toni della tavolozza, contrasto ≥ 3:1. */
	public const NPS_COLORS = array( '#c24e00', '#50575e', '#007a5a' );

	/**
	 * Barra impilata al 100 %: un segmento per parte, da sinistra, con i colori dati (le cifre sono nella tabella).
	 *
	 * @param int[]    $counts Conteggi delle parti, in ordine.
	 * @param string[] $colors Colori delle parti.
	 * @return string '' senza conteggi.
	 */
	public static function stack( array $counts, array $colors ): string {
		$total = array_sum( array_map( 'intval', $counts ) );

		if ( $total <= 0 ) {
			return '';
		}

		$svg   = '<svg class="lfqsm-stack" viewBox="0 0 100 12" preserveAspectRatio="none" aria-hidden="true" focusable="false">';
		$start = 0.0;

		foreach ( array_values( $counts ) as $index => $count ) {
			$share = 100.0 * (int) $count / $total;

			if ( $share > 0 ) {
				$svg .= '<rect x="' . self::num( $start ) . '" y="0" width="' . self::num( $share ) . '" height="12" fill="' . esc_attr( (string) ( $colors[ $index ] ?? self::PALETTE[ $index % count( self::PALETTE ) ] ) ) . '"/>';
			}

			$start += $share;
		}

		return $svg . '</svg>';
	}

	/**
	 * Colori dei gradi di una Likert (M8b), dal più basso al più alto: da arancio a blu passando per il grigio, così
	 * il verso della scala si legge anche senza legenda. Ogni colore ha contrasto ≥ 3:1 col bianco (WCAG 1.4.11).
	 *
	 * @param int $count Numero di gradi.
	 * @return string[]
	 */
	public static function likert_colors( int $count ): array {
		$stops  = array( array( 0xb3, 0x48, 0x00 ), array( 0x6b, 0x71, 0x78 ), array( 0x00, 0x5a, 0x92 ) );
		$colors = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$t        = $count > 1 ? $i / ( $count - 1 ) : 0.5;
			$from     = $t < 0.5 ? $stops[0] : $stops[1];
			$to       = $t < 0.5 ? $stops[1] : $stops[2];
			$local    = $t < 0.5 ? $t * 2 : ( $t - 0.5 ) * 2;
			$colors[] = sprintf(
				'#%02x%02x%02x',
				(int) round( $from[0] + ( $to[0] - $from[0] ) * $local ),
				(int) round( $from[1] + ( $to[1] - $from[1] ) * $local ),
				(int) round( $from[2] + ( $to[2] - $from[2] ) * $local )
			);
		}

		return $colors;
	}

	/**
	 * Campione di colore della tabella accanto alla ciambella.
	 *
	 * @param int    $index Posizione della fetta.
	 * @param string $color Colore al posto di quello della tavolozza.
	 * @return string
	 */
	public static function swatch( int $index, string $color = '' ): string {
		return '<svg class="lfqsm-swatch" viewBox="0 0 10 10" aria-hidden="true" focusable="false"><rect width="10" height="10" fill="' . esc_attr( '' !== $color ? $color : self::PALETTE[ $index % count( self::PALETTE ) ] ) . '"/></svg>';
	}

	/**
	 * Valore fra 0 e 100.
	 *
	 * @param float $value Valore.
	 * @return float
	 */
	private static function clamp( float $value ): float {
		return max( 0.0, min( 100.0, $value ) );
	}

	/**
	 * Numero per un attributo SVG: un decimale al massimo, punto decimale.
	 *
	 * @param float $value Valore.
	 * @return string
	 */
	private static function num( float $value ): string {
		$text = number_format( round( $value, 1 ), 1, '.', '' );

		return '.0' === substr( $text, -2 ) ? substr( $text, 0, -2 ) : $text;
	}

	/**
	 * Testo dentro l'SVG.
	 *
	 * @param string $text Testo.
	 * @return string
	 */
	private static function text( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
