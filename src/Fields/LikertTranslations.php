<?php
/**
 * Righe della Likert nella lingua del visitatore (core 1.13.0, traccia FT).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Fields;

use LogicooForm\I18n\Translations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Aggancio `logicoo_form_translated_field` del core (contratto §1.1, "Dal core 1.13.0"). Una riga `lfqsm_likert_row`
 * è un campo risolto e non si salva mai, quindi il core non ha traduzioni registrate col suo id: le registra per la
 * Likert salvata (titolo, descrizione, affermazioni e gradi, `field:{id}:…`) e qui la riga le riprende da lì con
 * `Translations::field_text()` e `item_text()`, partendo dai testi di `original` (il campo prima della traduzione): quelli
 * di `$field` possono essere già tradotti e un motore che traduce per testo (TranslatePress) li salverebbe come originali:
 *
 * - domanda, descrizione e affermazione tradotte; titolo della riga ricomposto ("Domanda — Affermazione"), che è anche
 *   il nome del gruppo per gli screen reader e l'etichetta nei messaggi di errore, nelle email e nel PDF;
 * - `display_label` di ogni grado (testo stampato nella pagina); id e testo originale restano, quindi valore inviato,
 *   valore salvato e validazione non cambiano;
 * - `display_values` (testo originale del grado => tradotto): email e PDF nella lingua della notifica mostrano il
 *   grado tradotto; Risposte, CSV e report restano sui testi originali.
 *
 * Il core chiama l'aggancio solo quando serve una traduzione (plugin multilingue e lingua diversa da quella del
 * sito) e tiene dal risultato solo i testi dichiarati da `LikertRowField` (`FormTexts::guard()`).
 */
final class LikertTranslations {

	/**
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'logicoo_form_translated_field', array( self::class, 'translate' ), 10, 2 );
	}

	/**
	 * @param mixed $field   Campo della copia tradotta.
	 * @param mixed $context `{ form_id, locale, group, original }`.
	 * @return mixed
	 */
	public static function translate( $field, $context ) {
		if ( ! is_array( $field ) || LikertValue::ROW_TYPE !== ( $field['type'] ?? '' ) || ! is_array( $context ) ) {
			return $field;
		}

		$form_id = (int) ( $context['form_id'] ?? 0 );
		$locale  = is_string( $context['locale'] ?? null ) ? $context['locale'] : '';
		$parent  = is_string( $field[ LikertValue::ROW_PARENT ] ?? null ) ? $field[ LikertValue::ROW_PARENT ] : '';

		if ( $form_id <= 0 || '' === $parent || ! class_exists( Translations::class ) || ! method_exists( Translations::class, 'item_text' ) ) {
			return $field;
		}

		$original    = is_array( $context['original'] ?? null ) ? $context['original'] : $field;
		$key         = is_string( $field[ LikertValue::ROW_KEY ] ?? null ) ? $field[ LikertValue::ROW_KEY ] : '';
		$question    = LikertValue::text( $original[ LikertValue::ROW_QUESTION ] ?? '' );
		$statement   = LikertValue::text( $original[ LikertValue::ROW_STATEMENT ] ?? '' );
		$description = $original[ LikertValue::ROW_QUESTION_DESC ] ?? null;

		if ( '' !== $question ) {
			$question                           = LikertValue::text( Translations::field_text( $form_id, $parent, 'label', $question, $locale ) );
			$field[ LikertValue::ROW_QUESTION ] = $question;
		}

		if ( '' !== $statement && '' !== $key ) {
			$statement                           = LikertValue::text( Translations::item_text( $form_id, $parent, LikertValue::STATEMENTS, $key, $statement, $locale ) );
			$field[ LikertValue::ROW_STATEMENT ] = $statement;
		}

		if ( is_string( $description ) && '' !== $description ) {
			$field[ LikertValue::ROW_QUESTION_DESC ] = LikertValue::text( Translations::field_text( $form_id, $parent, 'description', $description, $locale ) );
		}

		if ( '' !== $statement ) {
			$field['label'] = '' !== $question
				/* translators: 1: question of a Likert scale, 2: one of its statements. */
				? sprintf( __( '%1$s — %2$s', 'logicoo-form-quiz-survey-metrics' ), $question, $statement )
				: $statement;
		}

		if ( isset( $field[ LikertValue::SCALE ] ) && is_array( $field[ LikertValue::SCALE ] ) ) {
			$shown = array();

			foreach ( $field[ LikertValue::SCALE ] as $index => $level ) {
				if ( ! is_array( $level ) || ! is_string( $level['id'] ?? null ) || '' === $level['id'] || ! is_string( $level['label'] ?? null ) || '' === $level['label'] ) {
					continue;
				}

				$text = LikertValue::text( Translations::item_text( $form_id, $parent, LikertValue::SCALE, $level['id'], $level['label'], $locale ) );

				if ( '' !== $text && $text !== $level['label'] ) {
					$field[ LikertValue::SCALE ][ $index ]['display_label'] = $text;
					$shown[ $level['label'] ]                               = $text;
				}
			}

			if ( array() !== $shown ) {
				$field['display_values'] = $shown;
			}
		}

		return $field;
	}
}
