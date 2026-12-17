<?php
/**
 * Stato delle metriche di un form, per la pagina "Metrics" e Salute del sito.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Riassume lo stato di `FormState` in un codice (logica pura, senza WordPress):
 *
 * - `pending`: metriche accese ma la prima ricostruzione non è ancora partita (interruttore generale appena riacceso);
 * - `running`: ricostruzione in corso, con la percentuale (mai 100 prima della fine: le risposte nuove arrivate nel
 *   frattempo fanno superare il totale iniziale);
 * - `stopped`: ricostruzione interrotta (funzione spenta nel frattempo);
 * - `mismatch`: ultimo controllo con conteggi diversi, nei totali o in almeno un mese (QM-T-05);
 * - `ok`: ricostruzione finita e conteggi uguali.
 */
final class FormStatus {

	/**
	 * @param array<string, mixed> $state Stato del form (`FormState::get()`).
	 * @return array{code: string, percent: int, done: int, total: int, core: int, facts: int, months_off: int, months: string[], checked_at: string}
	 */
	public static function of( array $state ): array {
		$rebuild = is_array( $state['rebuild'] ?? null ) ? $state['rebuild'] : array();
		$verify  = is_array( $state['verify'] ?? null ) ? $state['verify'] : array();
		$status  = (string) ( $rebuild['status'] ?? '' );
		$done    = max( 0, (int) ( $rebuild['done'] ?? 0 ) );
		$total   = max( 0, (int) ( $rebuild['total'] ?? 0 ) );
		$core    = max( 0, (int) ( $verify['core'] ?? 0 ) );
		$facts   = max( 0, (int) ( $verify['facts'] ?? 0 ) );
		$off     = max( 0, (int) ( $verify['months_off'] ?? 0 ) );
		$months  = array_values( array_filter( is_array( $verify['months'] ?? null ) ? $verify['months'] : array(), array( self::class, 'is_month' ) ) );

		if ( empty( $state['live'] ) ) {
			$code = 'stopped' === $status ? 'stopped' : 'pending';
		} elseif ( 'running' === $status ) {
			$code = 'running';
		} elseif ( 'done' !== $status ) {
			$code = 'pending';
		} elseif ( ( isset( $verify['core'], $verify['facts'] ) && $core !== $facts ) || $off > 0 ) {
			$code = 'mismatch';
		} else {
			$code = 'ok';
		}

		return array(
			'code'       => $code,
			'percent'    => 'running' === $code ? self::percent( $done, $total ) : ( 'ok' === $code || 'mismatch' === $code ? 100 : 0 ),
			'done'       => $done,
			'total'      => $total,
			'core'       => $core,
			'facts'      => $facts,
			'months_off' => max( $off, count( $months ) ),
			'months'     => $months,
			'checked_at' => FormState::date_or_empty( $verify['at'] ?? null ),
		);
	}

	/**
	 * Mese `Y-m` valido.
	 *
	 * @param mixed $value Valore salvato.
	 * @return bool
	 */
	public static function is_month( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $value );
	}

	/**
	 * Percentuale di una ricostruzione in corso: da 0 a 99.
	 *
	 * @param int $done  Risposte lavorate.
	 * @param int $total Risposte all'avvio.
	 * @return int
	 */
	public static function percent( int $done, int $total ): int {
		if ( $total <= 0 ) {
			return 0;
		}

		return max( 0, min( 99, intdiv( $done * 100, $total ) ) );
	}
}
