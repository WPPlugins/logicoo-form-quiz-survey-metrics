<?php
/**
 * Domande analizzabili di un form e fatti di una risposta.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Indexing;

use LogicooFormQuizSurveyMetrics\Fields\LikertValue;
use LogicooFormQuizSurveyMetrics\Fields\NpsValue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Logica pura dell'indicizzazione (docs/ARCHITECTURE.md §4.2, M2b): quali campi sono domande e quali fatti scrivere
 * per una risposta, senza database.
 *
 * Domande: Radio, Select, Checkbox e le affermazioni della Likert (opzioni; per la Likert i gradi, M8b), Rating e NPS
 * (valore numerico), fuori dai gruppi (`questions()`) e dentro i
 * gruppi ripetibili (`group_questions()`, M2c). Un campo senza chiave nei dati della risposta non è stato mostrato
 * (D8): nessun fatto. Chiave presente ma vuota: un fatto `empty`. Nei gruppi i dati salvati sono a righe
 * (`gruppo → [ posizione → { figlio: valore } ]`): ogni riga dà i suoi fatti con `row_no` = posizione da 1; fuori dai
 * gruppi `row_no` è 0.
 */
final class QuestionCatalog {

	/**
	 * Tipi con opzioni.
	 */
	public const CHOICE_TYPES = array( 'radio', 'select', 'checkbox', LikertValue::ROW_TYPE );

	/**
	 * Tipi con un valore numerico.
	 */
	public const NUMERIC_TYPES = array( 'rating', NpsValue::TYPE );

	/**
	 * Stato di una riga scritta col tipo di prima di un cambio di natura della domanda (QM-094b): valore e opzione
	 * restano, la riga non entra nelle cifre.
	 */
	public const EARLIER = 'earlier';

	/**
	 * Tipo del gruppo ripetibile del core.
	 */
	public const GROUP_TYPE = 'repeater';

	/**
	 * Domande analizzabili: id del campo → tipo.
	 *
	 * @param array<string, array<string, mixed>> $fields Campi del form per id (`FormRepository::fields_by_id()`, piatto).
	 * @return array<string, string>
	 */
	public static function questions( array $fields ): array {
		$children = array();

		foreach ( $fields as $field ) {
			if ( is_array( $field ) && is_array( $field['fields'] ?? null ) ) {
				foreach ( $field['fields'] as $child ) {
					if ( is_array( $child ) && isset( $child['id'] ) ) {
						$children[ (string) $child['id'] ] = true;
					}
				}
			}
		}

		$questions = array();

		foreach ( $fields as $field_id => $field ) {
			$type     = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
			$field_id = (string) ( $field['id'] ?? $field_id );

			if ( isset( $children[ $field_id ] ) || ! in_array( $type, array_merge( self::CHOICE_TYPES, self::NUMERIC_TYPES ), true ) ) {
				continue;
			}

			$questions[ $field_id ] = $type;
		}

		return $questions;
	}

	/**
	 * Domande dentro i gruppi ripetibili: id del gruppo → id del figlio → tipo.
	 *
	 * @param array<string, array<string, mixed>> $fields Campi del form per id (`FormRepository::fields_by_id()`).
	 * @return array<string, array<string, string>>
	 */
	public static function group_questions( array $fields ): array {
		$groups = array();

		foreach ( $fields as $group_id => $field ) {
			if ( ! is_array( $field ) || self::GROUP_TYPE !== ( $field['type'] ?? '' ) || ! is_array( $field['fields'] ?? null ) ) {
				continue;
			}

			$group_id = (string) ( $field['id'] ?? $group_id );

			foreach ( $field['fields'] as $child ) {
				$type = is_array( $child ) ? (string) ( $child['type'] ?? '' ) : '';

				if ( isset( $child['id'] ) && in_array( $type, array_merge( self::CHOICE_TYPES, self::NUMERIC_TYPES ), true ) ) {
					$groups[ $group_id ][ (string) $child['id'] ] = $type;
				}
			}
		}

		return $groups;
	}

	/**
	 * Id di tutte le domande attuali, dentro e fuori dai gruppi: le righe dei fatti di altri campi sono di campi tolti
	 * dal form (o diventati non analizzabili) e restano con il tipo dell'epoca (QM-091).
	 *
	 * @param array<string, string>                $questions Risultato di `questions()`.
	 * @param array<string, array<string, string>> $groups    Risultato di `group_questions()`.
	 * @return array<int, string>
	 */
	public static function question_ids( array $questions, array $groups ): array {
		$ids = array_map( 'strval', array_keys( $questions ) );

		foreach ( $groups as $children ) {
			$ids = array_merge( $ids, array_map( 'strval', array_keys( $children ) ) );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Fatti di una risposta: una voce per domanda mostrata e, per le scelte multiple, una per scelta; nei gruppi, per
	 * ogni riga.
	 *
	 * @param array<string, string>                $questions  Risultato di `questions()`.
	 * @param array<string, mixed>                 $entry_data Dati salvati della risposta.
	 * @param array<string, array<string, string>> $groups     Risultato di `group_questions()`.
	 * @return array<int, array{field_id: string, row_no: int, state: string, label: ?string, num: ?string}>
	 */
	public static function facts( array $questions, array $entry_data, array $groups = array() ): array {
		$facts = self::row_facts( $questions, $entry_data, 0 );

		foreach ( $groups as $group_id => $children ) {
			if ( ! isset( $entry_data[ $group_id ] ) || ! is_array( $entry_data[ $group_id ] ) ) {
				continue;
			}

			$row_no = 0;
			foreach ( $entry_data[ $group_id ] as $row ) {
				++$row_no;

				if ( is_array( $row ) ) {
					$facts = array_merge( $facts, self::row_facts( $children, $row, $row_no ) );
				}
			}
		}

		return $facts;
	}

	/**
	 * Fatti di un insieme di domande sugli stessi dati (la risposta, o una riga di un gruppo).
	 *
	 * @param array<string, string> $questions Id del campo → tipo.
	 * @param array<string, mixed>  $data      Valori per id.
	 * @param int                   $row_no    0 fuori dai gruppi, posizione della riga da 1 altrimenti.
	 * @return array<int, array{field_id: string, row_no: int, state: string, label: ?string, num: ?string}>
	 */
	private static function row_facts( array $questions, array $data, int $row_no ): array {
		$facts = array();

		foreach ( $questions as $field_id => $type ) {
			$field_id = (string) $field_id;

			if ( ! array_key_exists( $field_id, $data ) ) {
				continue;
			}

			$value = $data[ $field_id ];

			if ( in_array( $type, self::NUMERIC_TYPES, true ) ) {
				$num     = is_scalar( $value ) && is_numeric( trim( (string) $value ) ) ? trim( (string) $value ) : null;
				$facts[] = self::fact( $field_id, $row_no, null, $num );
				continue;
			}

			$labels = array();
			foreach ( is_array( $value ) ? $value : array( $value ) as $label ) {
				if ( is_scalar( $label ) && '' !== trim( (string) $label ) ) {
					$labels[ (string) $label ] = true;
				}
			}

			if ( array() === $labels ) {
				$facts[] = self::fact( $field_id, $row_no, null, null );
				continue;
			}

			foreach ( array_keys( $labels ) as $label ) {
				$facts[] = self::fact( $field_id, $row_no, (string) $label, null );
			}
		}

		return $facts;
	}

	/**
	 * Un fatto; senza etichetta né numero è una risposta vuota.
	 *
	 * @param string      $field_id Id del campo.
	 * @param int         $row_no   Riga del gruppo (0 fuori dai gruppi).
	 * @param string|null $label    Etichetta scelta.
	 * @param string|null $num      Valore numerico.
	 * @return array{field_id: string, row_no: int, state: string, label: ?string, num: ?string}
	 */
	private static function fact( string $field_id, int $row_no, ?string $label, ?string $num ): array {
		return array(
			'field_id' => $field_id,
			'row_no'   => $row_no,
			'state'    => null === $label && null === $num ? 'empty' : 'answered',
			'label'    => $label,
			'num'      => $num,
		);
	}
}
