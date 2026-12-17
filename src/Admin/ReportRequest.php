<?php
/**
 * Parametri della vista del report letti dall'indirizzo.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Admin;

use LogicooFormQuizSurveyMetrics\Reports\Period;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parametri GET della vista (docs/ARCHITECTURE.md A6: la pagina funziona senza JavaScript, tutto passa dall'indirizzo).
 * Riceve valori già ripuliti con `sanitize_text_field` e li riduce ai valori ammessi; tutto il resto torna al default.
 */
final class ReportRequest {

	/**
	 * Ordini delle opzioni (QM-011).
	 */
	public const SORTS = array( 'form', 'votes' );

	/**
	 * Grafici delle domande a scelta singola (D10).
	 */
	public const CHARTS = array( 'bars', 'donut' );

	/**
	 * Schede del report (M6c). '' = la scheda predefinita del form (`ReportPage`: "Quiz" per un form con un quiz).
	 */
	public const TABS = array( '', 'survey', 'quiz' );

	/**
	 * @param array<string, mixed> $query Parametri GET già ripuliti.
	 * @return array{form: int, tab: string, period: string, from: string, to: string, compare: bool, ci: bool, sort: string, chart: string}
	 */
	public static function parse( array $query ): array {
		$period = isset( $query['period'] ) && is_string( $query['period'] ) ? $query['period'] : Period::DEFAULT_KEY;
		$period = isset( Period::PRESETS[ $period ] ) || in_array( $period, array( 'all', 'custom' ), true ) ? $period : Period::DEFAULT_KEY;
		$from   = self::day( $query['from'] ?? '' );
		$to     = self::day( $query['to'] ?? '' );

		// Un intervallo personalizzato senza date valide è "tutto il periodo".
		if ( 'custom' === $period && ( '' === $from || '' === $to ) ) {
			$period = Period::DEFAULT_KEY;
		}

		return array(
			'form'    => isset( $query['form'] ) && is_scalar( $query['form'] ) ? max( 0, (int) $query['form'] ) : 0,
			'tab'     => self::choice( $query['tab'] ?? '', self::TABS ),
			'period'  => $period,
			'from'    => 'custom' === $period ? $from : '',
			'to'      => 'custom' === $period ? $to : '',
			'compare' => self::flag( $query['compare'] ?? '' ) && 'all' !== $period,
			'ci'      => self::flag( $query['ci'] ?? '' ),
			'sort'    => self::choice( $query['sort'] ?? '', self::SORTS ),
			'chart'   => self::choice( $query['chart'] ?? '', self::CHARTS ),
		);
	}

	/**
	 * Parametri dell'indirizzo della vista (solo quelli diversi dal default).
	 *
	 * @param array<string, mixed> $request Risultato di `parse()`.
	 * @return array<string, string>
	 */
	public static function to_query( array $request ): array {
		$query = array( 'form' => (string) (int) $request['form'] );

		if ( '' !== (string) ( $request['tab'] ?? '' ) ) {
			$query['tab'] = (string) $request['tab'];
		}
		if ( Period::DEFAULT_KEY !== $request['period'] ) {
			$query['period'] = (string) $request['period'];
		}
		if ( 'custom' === $request['period'] ) {
			$query['from'] = (string) $request['from'];
			$query['to']   = (string) $request['to'];
		}
		foreach ( array( 'compare', 'ci' ) as $flag ) {
			if ( ! empty( $request[ $flag ] ) ) {
				$query[ $flag ] = '1';
			}
		}
		if ( self::SORTS[0] !== $request['sort'] ) {
			$query['sort'] = (string) $request['sort'];
		}
		if ( self::CHARTS[0] !== $request['chart'] ) {
			$query['chart'] = (string) $request['chart'];
		}

		return $query;
	}

	/**
	 * Giorno `Y-m-d` valido o ''.
	 *
	 * @param mixed $value Valore.
	 * @return string
	 */
	private static function day( $value ): string {
		return is_string( $value ) && Period::valid_day( $value ) ? $value : '';
	}

	/**
	 * Casella spuntata (`1`).
	 *
	 * @param mixed $value Valore.
	 * @return bool
	 */
	private static function flag( $value ): bool {
		return is_scalar( $value ) && '1' === (string) $value;
	}

	/**
	 * Valore ammesso o il primo.
	 *
	 * @param mixed    $value   Valore.
	 * @param string[] $allowed Valori ammessi.
	 * @return string
	 */
	private static function choice( $value, array $allowed ): string {
		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : $allowed[0];
	}
}
