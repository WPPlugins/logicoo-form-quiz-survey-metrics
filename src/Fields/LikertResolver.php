<?php
/**
 * Sostituzione della Likert con un campo per affermazione (A2, M8).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filtro `logicoo_form_resolve_field` del core (campi risolti, core ≥ 1.5.0, contratto §1.1): per un campo
 * `lfqsm_likert` restituisce un `lfqsm_likert_row` per affermazione, con id `{id}_{chiave}` ed etichetta
 * "Domanda — Affermazione". Ogni riga riprende obbligatorietà, condizioni, larghezza ed esclusione dai dati della
 * domanda, perché il core non fonde proprietà: una condizione su tutta la Likert nasconde tutte le righe insieme.
 * Senza affermazioni o con una scala non valida il campo resta com'è (non mostra nulla).
 *
 * Il risultato dipende solo dal campo salvato: stesso campo, stesse righe (regola del contratto).
 */
final class LikertResolver {

	/** Proprietà copiate dalla domanda su ogni riga. */
	private const INHERITED = array( 'required', 'cond_logic', 'conditions', 'col_width', 'exclude_from_data' );

	/**
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'logicoo_form_resolve_field', array( self::class, 'resolve' ), 10, 2 );
	}

	/**
	 * @param mixed $fields Campi che prendono il posto di `$field` (di solito `array( $field )`).
	 * @param mixed $field  Campo salvato.
	 * @return mixed
	 */
	public static function resolve( $fields, $field ) {
		if ( ! is_array( $field ) || LikertValue::TYPE !== ( $field['type'] ?? '' ) ) {
			return $fields;
		}

		$rows = self::rows( $field );

		return array() !== $rows ? $rows : $fields;
	}

	/**
	 * Righe di una Likert; vuoto se mancano affermazioni o la scala non è valida.
	 *
	 * @param array<string, mixed> $field Campo `lfqsm_likert` salvato.
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows( array $field ): array {
		$id         = (string) ( $field['id'] ?? '' );
		$statements = LikertValue::statements( $field[ LikertValue::STATEMENTS ] ?? '' );
		$scale      = LikertValue::scale( $field[ LikertValue::SCALE ] ?? '' );

		if ( '' === $id || array() === $statements || array() === $scale ) {
			return array();
		}

		$question = LikertValue::text( $field['label'] ?? '' );
		$rows     = array();

		foreach ( $statements as $index => $statement ) {
			$row = array(
				'id'                       => LikertValue::row_id( $id, $statement['id'], $index + 1 ),
				'type'                     => LikertValue::ROW_TYPE,
				'label'                    => '' !== $question
					/* translators: 1: question of a Likert scale, 2: one of its statements. */
					? sprintf( __( '%1$s — %2$s', 'logicoo-form-quiz-survey-metrics' ), $question, $statement['label'] )
					: $statement['label'],
				LikertValue::ROW_STATEMENT => $statement['label'],
				LikertValue::ROW_KEY       => $statement['id'],
				LikertValue::ROW_PARENT    => $id,
				LikertValue::ROW_INDEX     => $index + 1,
				LikertValue::ROW_QUESTION  => $question,
				LikertValue::SCALE         => $scale,
			);

			if ( 0 === $index && isset( $field['description'] ) && is_string( $field['description'] ) ) {
				$row[ LikertValue::ROW_QUESTION_DESC ] = $field['description'];
			}

			foreach ( self::INHERITED as $key ) {
				if ( array_key_exists( $key, $field ) ) {
					$row[ $key ] = $field[ $key ];
				}
			}

			$rows[] = $row;
		}

		return $rows;
	}
}
