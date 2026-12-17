<?php
/**
 * Confronto fra il dizionario attuale e le opzioni del form salvato.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Form;

use LogicooFormQuizSurveyMetrics\Fields\LikertValue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Logica pura del dizionario delle opzioni (docs/ARCHITECTURE.md §4.3, M2a): dice quali righe attuali chiudere e
 * quali aggiungere, senza toccare il database.
 *
 * Un'opzione si riconosce dal suo id stabile (core 1.10.0); un'opzione senza id (form non più salvato dalla 1.10.0)
 * si riconosce dall'etichetta. Etichetta cambiata: la riga attuale si chiude e ne nasce una nuova con lo stesso id.
 * Opzione o campo spariti: la riga si chiude come rimossa.
 */
final class OptionPlan {

	/**
	 * Tipi di campo con opzioni analizzate.
	 */
	public const TYPES = array( 'radio', 'select', 'checkbox', LikertValue::ROW_TYPE );

	/**
	 * Opzioni attuali del form, per chiave: `field_id` → chiave dell'opzione → `[ option_id, label ]`.
	 *
	 * @param array<string, array<string, mixed>> $fields Campi del form per id (`FormRepository::fields_by_id()`).
	 * @return array<string, array<string, array{0: string, 1: string}>>
	 */
	public static function options_of( array $fields ): array {
		$result = array();

		// Figli dei gruppi ripetibili (M2c): hanno id propri nel form, si analizzano come gli altri campi.
		foreach ( $fields as $field ) {
			if ( is_array( $field ) && \LogicooFormQuizSurveyMetrics\Indexing\QuestionCatalog::GROUP_TYPE === ( $field['type'] ?? '' ) && is_array( $field['fields'] ?? null ) ) {
				foreach ( $field['fields'] as $child ) {
					if ( is_array( $child ) && isset( $child['id'] ) && ! isset( $fields[ (string) $child['id'] ] ) ) {
						$fields[ (string) $child['id'] ] = $child;
					}
				}
			}
		}

		foreach ( $fields as $field_id => $field ) {
			if ( ! is_array( $field ) || ! in_array( $field['type'] ?? '', self::TYPES, true ) ) {
				continue;
			}

			// Affermazione della Likert (M8b): le opzioni sono i gradi della scala, con i loro id stabili (core 1.12.0).
			$options = LikertValue::ROW_TYPE === $field['type']
				? LikertValue::scale( $field[ LikertValue::SCALE ] ?? array() )
				: ( $field['options'] ?? null );

			if ( ! is_array( $options ) ) {
				continue;
			}

			$field_id = (string) ( $field['id'] ?? $field_id );

			foreach ( $options as $option ) {
				if ( ! is_array( $option ) || ! is_scalar( $option['label'] ?? null ) ) {
					continue;
				}

				$label     = (string) $option['label'];
				$option_id = is_string( $option['id'] ?? null ) && preg_match( '/^[a-z0-9]{8}$/', $option['id'] ) ? $option['id'] : '';

				$result[ $field_id ][ self::key( $option_id, $label ) ] = array( $option_id, $label );
			}
		}

		return $result;
	}

	/**
	 * Operazioni per portare il dizionario allo stato del form.
	 *
	 * @param array<int, array<string, mixed>>                          $current Righe attuali (`valid_to` vuoto): `id`, `field_id`, `option_id`, `label`.
	 * @param array<string, array<string, array{0: string, 1: string}>> $options Risultato di `options_of()`.
	 * @return array{close: array<int, array{id: int, removed: bool}>, insert: array<int, array{field_id: string, option_id: string, label: string}>}
	 */
	public static function plan( array $current, array $options ): array {
		$close  = array();
		$insert = array();
		$seen   = array();

		foreach ( $current as $row ) {
			$field_id = (string) ( $row['field_id'] ?? '' );
			$key      = self::key( (string) ( $row['option_id'] ?? '' ), (string) ( $row['label'] ?? '' ) );

			// Una seconda riga attuale per la stessa opzione (scrittura interrotta) si chiude: ne resta una.
			if ( isset( $seen[ $field_id ][ $key ] ) ) {
				$close[] = array(
					'id'      => (int) $row['id'],
					'removed' => false,
				);
				continue;
			}

			if ( ! isset( $options[ $field_id ][ $key ] ) ) {
				$close[] = array(
					'id'      => (int) $row['id'],
					'removed' => true,
				);
				continue;
			}

			$seen[ $field_id ][ $key ] = true;

			if ( $options[ $field_id ][ $key ][1] !== (string) $row['label'] ) {
				$close[]                   = array(
					'id'      => (int) $row['id'],
					'removed' => false,
				);
				$seen[ $field_id ][ $key ] = false;
			}
		}

		foreach ( $options as $field_id => $field_options ) {
			foreach ( $field_options as $key => $option ) {
				if ( true === ( $seen[ $field_id ][ $key ] ?? null ) ) {
					continue;
				}

				$insert[] = array(
					'field_id'  => (string) $field_id,
					'option_id' => $option[0],
					'label'     => $option[1],
				);
			}
		}

		return array(
			'close'  => $close,
			'insert' => $insert,
		);
	}

	/**
	 * Chiave di un'opzione nel campo: l'id stabile, o l'etichetta per le opzioni senza id.
	 *
	 * @param string $option_id Id stabile, anche vuoto.
	 * @param string $label     Etichetta.
	 * @return string
	 */
	public static function key( string $option_id, string $label ): string {
		return '' !== $option_id ? $option_id : 'l:' . md5( $label );
	}
}
