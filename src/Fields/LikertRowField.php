<?php
/**
 * Una affermazione della Likert nella struttura risolta (D3, A2, M8).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Fields;

use LogicooForm\Fields\AbstractField;
use LogicooForm\Fields\FieldTextsInterface;
use LogicooForm\Fields\ItemListsInterface;
use LogicooForm\Fields\RepopulatableInterface;
use LogicooForm\Validation\ValidationResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Riga della griglia: un gruppo di radio nativi (`role="group"`) col nome "domanda + affermazione". La prima riga
 * stampa anche il titolo della domanda, la descrizione e la riga delle intestazioni dei gradi (`aria-hidden`: ogni
 * radio ha già il testo del suo grado nella propria `<label>`). Le righe sono campi del core distinti, uno sotto
 * l'altro: si allineano perché hanno la stessa griglia CSS (stessa classe `lfqsm-likert--cols-N`), non perché stiano
 * in una tabella. In uno spazio stretto (container query) ogni riga mostra l'affermazione sopra e i gradi in colonna,
 * con il loro testo visibile.
 *
 * Valore inviato: l'id del grado (`LikertValue::choice_value()`); valore salvato: il testo del grado, come la Radio del core,
 * quindi Risposte, CSV, email e PDF lo mostrano senza aiuto. Etichetta del campo (Risposte, CSV, email, PDF):
 * "Domanda — Affermazione". Nessuno script.
 *
 * Traduzioni (core 1.13.0, traccia FT): la riga dichiara la scala (`ItemListsInterface`) e i testi della domanda e
 * dell'affermazione (`FieldTextsInterface`), perché il core tiene dall'aggancio `logicoo_form_translated_field` solo
 * ciò che il tipo dichiara. La riga non si salva mai, quindi il core non registra nulla col suo id: i testi tradotti
 * li mette `LikertTranslations` partendo dalla Likert salvata. Si stampa `display_label` dei gradi se c'è.
 */
class LikertRowField extends AbstractField implements RepopulatableInterface, ItemListsInterface, FieldTextsInterface {

	/** Chiave del tipo. */
	public const TYPE = LikertValue::ROW_TYPE;

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Likert statement', 'logicoo-form-quiz-survey-metrics' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, array{max?: int, max_length?: int, label?: string}>
	 */
	public function item_lists( array $field ): array {
		unset( $field );

		return array(
			LikertValue::SCALE => array(
				'max'        => LikertValue::MAX_SCALE,
				'max_length' => LikertValue::MAX_LEVEL,
				'label'      => __( 'Scale', 'logicoo-form-quiz-survey-metrics' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, array{kind?: string, label?: string}>
	 */
	public function translatable_texts( array $field ): array {
		unset( $field );

		return array(
			LikertValue::ROW_STATEMENT     => array( 'label' => __( 'Statement', 'logicoo-form-quiz-survey-metrics' ) ),
			LikertValue::ROW_QUESTION      => array( 'label' => __( 'Question', 'logicoo-form-quiz-survey-metrics' ) ),
			LikertValue::ROW_QUESTION_DESC => array(
				'kind'  => 'area',
				'label' => __( 'Description', 'logicoo-form-quiz-survey-metrics' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param mixed                $raw_value Valore inviato.
	 * @param array<string, mixed> $field     Configurazione del campo.
	 * @param array<string, mixed> $context   Contesto dell'invio.
	 * @return mixed
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $context );

		$scale = LikertValue::scale( $field[ LikertValue::SCALE ] ?? array() );
		$point = LikertValue::point( $raw_value, $scale );

		if ( null !== $point ) {
			return $scale[ $point - 1 ]['label'];
		}

		// Un valore sconosciuto resta (accorciato) e lo rifiuta `validate()`; vuoto = nessuna risposta.
		return is_scalar( $raw_value ) ? mb_substr( LikertValue::text( $raw_value ), 0, LikertValue::MAX_LEVEL ) : '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param mixed                $value   Valore ripulito.
	 * @param array<string, mixed> $field   Configurazione del campo.
	 * @param array<string, mixed> $context Contesto dell'invio.
	 * @return ValidationResult
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		// Stessi testi del core, con l'etichetta "Domanda — Affermazione": uguali a quelli del controllo nel browser.
		$label = LikertValue::text( $field['label'] ?? '' );

		if ( '' === $value || null === $value ) {
			if ( ! empty( $field['required'] ) ) {
				return ValidationResult::failure(
					array(
						/* translators: %s: field label. */
						sprintf( __( 'The field "%s" is required.', 'logicoo-form-quiz-survey-metrics' ), $label ),
					)
				);
			}

			return ValidationResult::success();
		}

		if ( null === LikertValue::point( $value, LikertValue::scale( $field[ LikertValue::SCALE ] ?? array() ) ) ) {
			return ValidationResult::failure(
				array(
					/* translators: %s: field label. */
					sprintf( __( 'The field "%s" contains an invalid value.', 'logicoo-form-quiz-survey-metrics' ), $label ),
				)
			);
		}

		return ValidationResult::success();
	}

	/**
	 * {@inheritDoc}
	 *
	 * Markup secondo la convenzione dei campi a gruppo del core (`render_wrapper( …, true )`), così il controllo nel
	 * browser e l'esito senza JavaScript mettono l'errore sotto la riga: `.logicoo-form-field` con `role="group"` e
	 * `aria-labelledby="{id}-label"`, primo radio con l'id del campo, errore `{id}-error`. Il nome del gruppo comprende
	 * la domanda, scritta in un testo nascosto a schermo prima dell'affermazione. Il titolo della domanda e le
	 * intestazioni dei gradi (solo nella prima riga) stanno fuori dal gruppo, nello stesso contenitore della griglia.
	 *
	 * @param array<string, mixed> $field   Configurazione del campo.
	 * @param array<string, mixed> $context Contesto di rendering (`value`).
	 * @return string
	 */
	public function render( array $field, array $context = array() ): string {
		$scale = LikertValue::scale( $field[ LikertValue::SCALE ] ?? array() );

		if ( array() === $scale ) {
			return '';
		}

		$selected = LikertValue::point( $context['value'] ?? '', $scale );
		$name     = $this->field_name( $field );
		$base_id  = $this->field_input_id( $field );
		$required = ! empty( $field['required'] ) ? ' required' : '';
		$first    = 1 === (int) ( $field[ LikertValue::ROW_INDEX ] ?? 0 );
		$question = LikertValue::text( $field[ LikertValue::ROW_QUESTION ] ?? '' );

		$errors     = array_filter( array_map( 'strval', (array) ( $field['_errors'] ?? array() ) ), 'strlen' );
		$error_id   = $base_id . '-error';
		$error_html = array() !== $errors
			? '<p class="logicoo-form-field-error" id="' . esc_attr( $error_id ) . '">' . esc_html( implode( ' ', $errors ) ) . '</p>'
			: '';
		$described  = '' !== $error_html ? ' aria-describedby="' . esc_attr( $error_id ) . '"' : '';

		$choices = '';

		foreach ( $scale as $index => $level ) {
			$point    = $index + 1;
			$input_id = 1 === $point ? $base_id : $base_id . '-' . $point;

			$choices .= sprintf(
				'<label class="lfqsm-likert__choice" for="%1$s"><input type="radio" class="lfqsm-likert__input" id="%1$s" name="%2$s" value="%3$s"%4$s%5$s%6$s><span class="lfqsm-likert__level">%7$s</span></label>',
				esc_attr( $input_id ),
				esc_attr( $name ),
				esc_attr( LikertValue::choice_value( $scale, $point ) ),
				$selected === $point ? ' checked' : '',
				$required,
				1 === $point ? $described : '',
				esc_html( LikertValue::shown( $level ) )
			);
		}

		$head = '';

		if ( $first ) {
			$description = LikertValue::text( $field[ LikertValue::ROW_QUESTION_DESC ] ?? '' );
			$headings    = '';

			foreach ( $scale as $level ) {
				$headings .= '<span class="lfqsm-likert__heading">' . esc_html( LikertValue::shown( $level ) ) . '</span>';
			}

			$head = sprintf(
				'<div class="lfqsm-likert__head"><p class="logicoo-form-field-label lfqsm-likert__question">%1$s%2$s</p>%3$s<div class="lfqsm-likert__grid lfqsm-likert__headings" aria-hidden="true"><span class="lfqsm-likert__corner"></span>%4$s</div></div>',
				esc_html( $question ),
				$this->required_mark( $field ),
				'' !== $description ? '<p class="logicoo-form-field-description">' . esc_html( $description ) . '</p>' : '',
				$headings
			);
		}

		return sprintf(
			'<div class="lfqsm-likert %1$s%2$s">%3$s<div class="logicoo-form-field logicoo-form-field--%4$s%5$s" role="group" aria-labelledby="%6$s-label"%7$s><div class="lfqsm-likert__grid lfqsm-likert__row"><span class="lfqsm-likert__statement" id="%6$s-label">%8$s%9$s</span>%10$s</div>%11$s</div></div>',
			esc_attr( 'lfqsm-likert--cols-' . count( $scale ) ),
			$first ? ' lfqsm-likert--first' : '',
			$head,
			esc_attr( self::TYPE ),
			'' !== $error_html ? ' logicoo-form-field--invalid' : '',
			esc_attr( $base_id ),
			'' !== $error_html ? $described . ' aria-invalid="true"' : '',
			'' !== $question ? '<span class="logicoo-form-visually-hidden">' . esc_html( $question ) . ' </span>' : '',
			esc_html( LikertValue::text( $field[ LikertValue::ROW_STATEMENT ] ?? '' ) ),
			$choices,
			$error_html
		);
	}
}
