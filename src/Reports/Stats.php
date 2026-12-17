<?php
/**
 * Statistiche del report.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Reports;

use LogicooFormQuizSurveyMetrics\Fields\NpsValue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calcoli puri del report (docs/ARCHITECTURE.md §5.1, D7, D11): percentuali, intervallo di Wilson, media e mediana da
 * una distribuzione, livello del campione, differenze fra periodi.
 */
final class Stats {

	/**
	 * Quantile della normale per il 95 %.
	 */
	public const Z95 = 1.959963984540054;

	/**
	 * Soglie di partenza del campione piccolo (D11): sotto `tiny` niente ciambella e avviso in evidenza, sotto `small`
	 * l'avviso.
	 */
	public const THRESHOLDS = array(
		'tiny'  => 5,
		'small' => 30,
	);

	/**
	 * Percentuale `part / base` (0…100), `null` con base nulla.
	 *
	 * @param int $part Parte.
	 * @param int $base Base.
	 * @return float|null
	 */
	public static function percent( int $part, int $base ): ?float {
		return $base > 0 ? 100.0 * $part / $base : null;
	}

	/**
	 * Intervallo di Wilson al 95 % per una proporzione, in percentuale.
	 *
	 * @param int $part Successi.
	 * @param int $base Prove.
	 * @return array{low: float, high: float}|null `null` con base nulla.
	 */
	public static function wilson( int $part, int $base ): ?array {
		if ( $base <= 0 ) {
			return null;
		}

		$part   = max( 0, min( $part, $base ) );
		$z2     = self::Z95 * self::Z95;
		$p      = $part / $base;
		$denom  = 1 + $z2 / $base;
		$center = ( $p + $z2 / ( 2 * $base ) ) / $denom;
		$half   = self::Z95 * sqrt( $p * ( 1 - $p ) / $base + $z2 / ( 4 * $base * $base ) ) / $denom;

		return array(
			'low'  => 100.0 * max( 0.0, $center - $half ),
			'high' => 100.0 * min( 1.0, $center + $half ),
		);
	}

	/**
	 * Net Promoter Score da una distribuzione dei voti 0–10 (QM-012, M7b): quota di promotori (9–10) meno quota di
	 * detrattori (0–6), da −100 a 100, sui soli voti interi da 0 a 10 (un valore diverso, rimasto da un campo che era
	 * un'altra domanda, resta nella distribuzione ma non nelle categorie). Margine d'errore al 95 % in punti: la
	 * risposta vale +1, 0 o −1, varianza `p + d − (p − d)²`, errore `z · √(varianza / n)`. Lead per categoria dalla
	 * distribuzione dei lead per voto (M5b). Con un periodo precedente, il suo punteggio e la variazione.
	 *
	 * @param array<int|string, int>      $now    Voti del periodo, `valore => conteggio`.
	 * @param array<int|string, int>|null $before Voti del periodo precedente (null senza confronto).
	 * @param array<int|string, int>      $leads  Lead per voto.
	 * @return array{count: int, score: float|null, margin: float|null, categories: array<int, array<string, mixed>>, previous_count: int|null, previous_score: float|null, delta: float|null}
	 */
	public static function nps( array $now, ?array $before = null, array $leads = array() ): array {
		$counts     = self::nps_counts( $now );
		$lead_count = self::nps_counts( $leads );
		$total      = array_sum( $counts );
		$categories = array();

		foreach ( NpsValue::CATEGORIES as $key => $range ) {
			$categories[] = array(
				'key'       => $key,
				'from'      => $range[0],
				'to'        => $range[1],
				'count'     => $counts[ $key ],
				'percent'   => self::percent( $counts[ $key ], $total ),
				'leads'     => $lead_count[ $key ],
				'lead_rate' => self::percent( $lead_count[ $key ], $counts[ $key ] ),
			);
		}

		$score  = null;
		$margin = null;
		if ( $total > 0 ) {
			$p      = $counts['promoters'] / $total;
			$d      = $counts['detractors'] / $total;
			$score  = 100.0 * ( $p - $d );
			$margin = 100.0 * self::Z95 * sqrt( max( 0.0, $p + $d - ( $p - $d ) * ( $p - $d ) ) / $total );
		}

		$prior       = null === $before ? null : self::nps_counts( $before );
		$prior_total = null === $prior ? null : array_sum( $prior );
		$prior_score = null === $prior || 0 === $prior_total ? null : 100.0 * ( $prior['promoters'] - $prior['detractors'] ) / $prior_total;

		return array(
			'count'          => $total,
			'score'          => $score,
			'margin'         => $margin,
			'categories'     => $categories,
			'previous_count' => $prior_total,
			'previous_score' => $prior_score,
			'delta'          => self::delta( $score, $prior_score ),
		);
	}

	/**
	 * Conteggi per categoria NPS dei soli voti interi 0–10.
	 *
	 * @param array<int|string, int> $distribution `valore => conteggio`.
	 * @return array<string, int>
	 */
	private static function nps_counts( array $distribution ): array {
		$counts = array_fill_keys( array_keys( NpsValue::CATEGORIES ), 0 );

		foreach ( $distribution as $value => $count ) {
			$value = (string) $value;
			if ( 1 !== preg_match( '/^(?:10|[0-9])$/', $value ) ) {
				continue;
			}
			foreach ( NpsValue::CATEGORIES as $key => $range ) {
				if ( (int) $value >= $range[0] && (int) $value <= $range[1] ) {
					$counts[ $key ] += max( 0, (int) $count );
				}
			}
		}

		return $counts;
	}

	/**
	 * Cifre di un'affermazione della Likert (QM-012, M8b) dalle righe delle sue opzioni (`SurveyReport::choice_rows()`):
	 * il grado di un'opzione è la sua posizione fra i gradi attuali (righe `option`, nell'ordine della scala, da 1), così
	 * un grado rinominato resta lo stesso grado. Gradi tolti e valori non riconosciuti non hanno un grado: restano fuori
	 * da media e mediana e si contano a parte (`other`). Logica pura.
	 *
	 * @param array<int, array<string, mixed>> $options Righe delle opzioni (`kind`, `count`, `previous_count`).
	 * @return array{count: int, mean: float|null, median: float|null, other: int, previous_count: int|null, previous_mean: float|null, delta_mean: float|null}
	 */
	public static function likert( array $options ): array {
		$now     = array();
		$before  = array();
		$compare = false;
		$other   = 0;
		$point   = 0;

		foreach ( $options as $option ) {
			if ( array_key_exists( 'previous_count', $option ) && null !== $option['previous_count'] ) {
				$compare = true;
			}

			if ( 'option' !== ( $option['kind'] ?? '' ) ) {
				$other += (int) ( $option['count'] ?? 0 );
				continue;
			}

			++$point;
			$now[ (string) $point ]    = (int) ( $option['count'] ?? 0 );
			$before[ (string) $point ] = (int) ( $option['previous_count'] ?? 0 );
		}

		$current = self::describe( $now );
		$prior   = $compare ? self::describe( $before ) : null;

		return array(
			'count'          => $current['count'],
			'mean'           => $current['mean'],
			'median'         => $current['median'],
			'other'          => $other,
			'previous_count' => null === $prior ? null : $prior['count'],
			'previous_mean'  => null === $prior ? null : $prior['mean'],
			'delta_mean'     => null === $prior ? null : self::delta( $current['mean'], $prior['mean'] ),
		);
	}

	/**
	 * Media, mediana e totale da una distribuzione `valore => conteggio`.
	 *
	 * @param array<string, int> $distribution Distribuzione (chiavi numeriche come stringhe).
	 * @return array{count: int, mean: float|null, median: float|null}
	 */
	public static function describe( array $distribution ): array {
		$values = array();
		foreach ( $distribution as $value => $count ) {
			if ( is_numeric( $value ) && (int) $count > 0 ) {
				$values[] = array( (float) $value, (int) $count );
			}
		}

		usort(
			$values,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);

		$count = 0;
		$sum   = 0.0;
		foreach ( $values as $pair ) {
			$count += $pair[1];
			$sum   += $pair[0] * $pair[1];
		}

		if ( 0 === $count ) {
			return array(
				'count'  => 0,
				'mean'   => null,
				'median' => null,
			);
		}

		return array(
			'count'  => $count,
			'mean'   => $sum / $count,
			'median' => ( self::nth( $values, intdiv( $count - 1, 2 ) ) + self::nth( $values, intdiv( $count, 2 ) ) ) / 2,
		);
	}

	/**
	 * Livello del campione per un numero di risposte valide.
	 *
	 * @param int                $valid      Risposte valide.
	 * @param array<string, int> $thresholds Soglie `tiny` e `small`.
	 * @return string `none`, `tiny`, `small` o `ok`.
	 */
	public static function sample( int $valid, array $thresholds = self::THRESHOLDS ): string {
		$tiny  = max( 1, (int) ( $thresholds['tiny'] ?? self::THRESHOLDS['tiny'] ) );
		$small = max( $tiny, (int) ( $thresholds['small'] ?? self::THRESHOLDS['small'] ) );

		if ( $valid <= 0 ) {
			return 'none';
		}

		if ( $valid < $tiny ) {
			return 'tiny';
		}

		return $valid < $small ? 'small' : 'ok';
	}

	/**
	 * Differenza fra due valori (punti percentuali o media), `null` se manca uno dei due.
	 *
	 * @param float|null $now    Valore del periodo.
	 * @param float|null $before Valore del periodo precedente.
	 * @return float|null
	 */
	public static function delta( ?float $now, ?float $before ): ?float {
		return null === $now || null === $before ? null : $now - $before;
	}

	/**
	 * Correlazione di Pearson da somme (A4: con `x` = punteggio della domanda 1/0,5/0 e `y` = punteggio del resto del
	 * quiz è la punto-biseriale corretta). `null` con meno di due valori o una delle due varianze nulla (tutti uguali:
	 * nessuna differenza da spiegare).
	 *
	 * @param float $n   Coppie.
	 * @param float $sx  Σx.
	 * @param float $sxx Σx².
	 * @param float $sy  Σy.
	 * @param float $syy Σy².
	 * @param float $sxy Σxy.
	 * @return float|null Fra −1 e 1.
	 */
	public static function correlation( float $n, float $sx, float $sxx, float $sy, float $syy, float $sxy ): ?float {
		if ( $n < 2 ) {
			return null;
		}

		$vx = $n * $sxx - $sx * $sx;
		$vy = $n * $syy - $sy * $sy;

		// Sotto questa soglia la differenza è un resto di arrotondamento: varianza nulla.
		if ( $vx <= 1e-9 * max( 1.0, $n * $sxx ) || $vy <= 1e-9 * max( 1.0, $n * $syy ) ) {
			return null;
		}

		return max( -1.0, min( 1.0, ( $n * $sxy - $sx * $sy ) / sqrt( $vx * $vy ) ) );
	}

	/**
	 * Istogramma di una distribuzione `valore => conteggio`: per le percentuali dieci classi da 10 (100 nell'ultima, i
	 * valori fuori da 0…100 nella classe più vicina); per i punti una barra per valore fino a 20 valori diversi,
	 * altrimenti classi di ampiezza 1, 2 o 5 × 10^k, circa dieci.
	 *
	 * @param array<string, int> $distribution Distribuzione.
	 * @param string             $unit         `percent` o `points`.
	 * @return list<array{from: float, to: float, count: int}> `from` compreso; `to` escluso, tranne nell'ultima classe
	 *                                                        (e `from` = `to` per le barre di un valore).
	 */
	public static function histogram( array $distribution, string $unit ): array {
		$values = array();
		foreach ( $distribution as $value => $count ) {
			if ( is_numeric( $value ) && (int) $count > 0 ) {
				$values[ (string) $value ] = ( $values[ (string) $value ] ?? 0 ) + (int) $count;
			}
		}

		if ( array() === $values ) {
			return array();
		}

		if ( 'percent' === $unit ) {
			$bins = array();
			for ( $i = 0; $i < 10; $i++ ) {
				$bins[] = array(
					'from'  => (float) ( $i * 10 ),
					'to'    => (float) ( ( $i + 1 ) * 10 ),
					'count' => 0,
				);
			}

			foreach ( $values as $value => $count ) {
				$index                    = max( 0, min( 9, (int) floor( (float) $value / 10 ) ) );
				$bins[ $index ]['count'] += $count;
			}

			return $bins;
		}

		$keys = array_map( 'floatval', array_keys( $values ) );
		sort( $keys );

		if ( count( $keys ) <= 20 ) {
			$bins = array();
			foreach ( $keys as $key ) {
				foreach ( $values as $value => $count ) {
					if ( (float) $value === $key ) {
						$bins[] = array(
							'from'  => $key,
							'to'    => $key,
							'count' => $count,
						);
						break;
					}
				}
			}

			return $bins;
		}

		$min   = $keys[0];
		$max   = $keys[ count( $keys ) - 1 ];
		$step  = self::nice_step( ( $max - $min ) / 10 );
		$start = floor( $min / $step ) * $step;
		$size  = max( 1, (int) floor( ( $max - $start ) / $step ) + 1 );
		$bins  = array();

		for ( $i = 0; $i < $size; $i++ ) {
			$bins[] = array(
				'from'  => round( $start + $i * $step, 4 ),
				'to'    => round( $start + ( $i + 1 ) * $step, 4 ),
				'count' => 0,
			);
		}

		foreach ( $values as $value => $count ) {
			$index                    = max( 0, min( $size - 1, (int) floor( ( (float) $value - $start ) / $step + 1e-9 ) ) );
			$bins[ $index ]['count'] += $count;
		}

		return $bins;
	}

	/**
	 * Ampiezza "rotonda" (1, 2 o 5 × 10^k) non minore di `raw`.
	 *
	 * @param float $raw Ampiezza grezza.
	 * @return float
	 */
	private static function nice_step( float $raw ): float {
		if ( $raw <= 0 ) {
			return 1.0;
		}

		$power = pow( 10, floor( log10( $raw ) ) );

		foreach ( array( 1, 2, 5, 10 ) as $factor ) {
			if ( $factor * $power >= $raw - 1e-12 ) {
				return $factor * $power;
			}
		}

		return 10 * $power;
	}

	/**
	 * Valore in posizione `index` (da 0) di una distribuzione ordinata.
	 *
	 * @param array<int, array{0: float, 1: int}> $values Coppie valore/conteggio in ordine.
	 * @param int                                 $index  Posizione.
	 * @return float
	 */
	private static function nth( array $values, int $index ): float {
		foreach ( $values as $pair ) {
			if ( $index < $pair[1] ) {
				return $pair[0];
			}
			$index -= $pair[1];
		}

		return $values[ count( $values ) - 1 ][0];
	}
}
