<?php
/**
 * Segni delle righe dei fatti.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Indexing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Colonna `marks` di `lfqsm_answers` (schema 2, docs/ARCHITECTURE.md §5.1): bit che segnano la prima riga di una
 * risposta per domanda, per domanda con una risposta valida, per opzione o valore e per riga di un gruppo. Così il
 * report conta partecipanti e righe con `SUM()` su un indice che copre la query, senza `COUNT(DISTINCT …)`, che con
 * 100 000 risposte costava decine di secondi. Logica pura: le righe di una sola risposta.
 */
final class Marks {

	/**
	 * Prima riga della risposta per la domanda (risposte con la domanda).
	 */
	public const QUESTION = 1;

	/**
	 * Prima riga `answered` della risposta per la domanda (risposte valide).
	 */
	public const VALID = 2;

	/**
	 * Prima riga `answered` della risposta per l'opzione, il valore "Other" o il numero (partecipanti per opzione).
	 */
	public const OPTION = 4;

	/**
	 * Prima riga della risposta per la domanda e la riga del gruppo (righe; una riga è tutta vuota o tutta risposta).
	 */
	public const ROW = 8;

	/**
	 * Risposta lead (M5): su tutte le righe della risposta, così la stessa query conta anche i lead per opzione.
	 * Non lo mette `apply()`: lo aggiunge `EntryIndexer` dopo la regola del form.
	 */
	public const LEAD = 16;

	/**
	 * Righe con `marks` calcolato.
	 *
	 * @param array<int, array<string, mixed>> $rows Righe di una risposta (`field_id`, `row_no`, `state`, `option_id`,
	 *                                               `other_hash`, `num_value`).
	 * @return array<int, array<string, mixed>>
	 */
	public static function apply( array $rows ): array {
		$seen = array();

		foreach ( $rows as $i => $row ) {
			$field = (string) $row['field_id'];
			$marks = 0;
			$keys  = array(
				self::QUESTION => 'q|' . $field,
				self::ROW      => 'r|' . $field . '|' . (int) $row['row_no'],
			);

			if ( 'answered' === $row['state'] ) {
				$keys[ self::VALID ]  = 'v|' . $field;
				$keys[ self::OPTION ] = 'o|' . $field . '|' . (string) ( $row['option_id'] ?? '' ) . '|' . (string) ( $row['other_hash'] ?? '' ) . '|' . (string) ( $row['num_value'] ?? '' );
			}

			foreach ( $keys as $bit => $key ) {
				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ] = true;
					$marks       |= $bit;
				}
			}

			$rows[ $i ]['marks'] = $marks;
		}

		return $rows;
	}
}
