<?php
/**
 * Tipo di campo Likert a matrice, come lo vede il builder (D3, M8).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Fields;

use LogicooForm\Fields\AbstractField;
use LogicooForm\Fields\ItemListsInterface;
use LogicooForm\Validation\ValidationResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Campo del builder: domanda, affermazioni e gradi della scala (`ARCHITECTURE.md` A2). Affermazioni e gradi sono
 * elenchi di voci del core (`ItemListsInterface`, core 1.12.0): al salvataggio della struttura ogni voce riceve un id
 * stabile, che dà l'id della riga di un'affermazione e il valore inviato di un grado. Nella pagina, all'invio e in
 * tutto ciò che legge la struttura risolta non compare: `LikertResolver` lo sostituisce con un `LikertRowField` per
 * affermazione. I metodi qui servono solo se la sostituzione non avviene (nessuna affermazione o scala non valida):
 * il campo non mostra nulla e non chiede nulla, come un campo vuoto.
 *
 * Non implementa `RepeatableInterface`: il core non risolve i campi dentro un gruppo ripetibile, quindi la Likert non
 * si può aggiungere a un gruppo (`RepeaterField::builder_child_types()`).
 */
class LikertField extends AbstractField implements ItemListsInterface {

	/** Chiave del tipo. */
	public const TYPE = LikertValue::TYPE;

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
		return __( 'Likert scale', 'logicoo-form-quiz-survey-metrics' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'label'                 => __( 'How much do you agree with each statement?', 'logicoo-form-quiz-survey-metrics' ),
			LikertValue::STATEMENTS => array(
				__( 'The service met my expectations', 'logicoo-form-quiz-survey-metrics' ),
				__( 'The staff were helpful', 'logicoo-form-quiz-survey-metrics' ),
				__( 'I would use the service again', 'logicoo-form-quiz-survey-metrics' ),
			),
			LikertValue::SCALE      => self::default_scale(),
		);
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
			LikertValue::STATEMENTS => array(
				'max'        => LikertValue::MAX_STATEMENTS,
				'max_length' => LikertValue::MAX_STATEMENT,
				'label'      => __( 'Statements', 'logicoo-form-quiz-survey-metrics' ),
			),
			LikertValue::SCALE      => array(
				'max'        => LikertValue::MAX_SCALE,
				'max_length' => LikertValue::MAX_LEVEL,
				'label'      => __( 'Scale', 'logicoo-form-quiz-survey-metrics' ),
			),
		);
	}

	/**
	 * Scala proposta: accordo su cinque gradi.
	 *
	 * @return array<int, string>
	 */
	public static function default_scale(): array {
		return array(
			__( 'Strongly disagree', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Disagree', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Neutral', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Agree', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Strongly agree', 'logicoo-form-quiz-survey-metrics' ),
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
		unset( $raw_value, $field, $context );

		return '';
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
		unset( $value, $field, $context );

		return ValidationResult::success();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $field   Configurazione del campo.
	 * @param array<string, mixed> $context Contesto di rendering.
	 * @return string
	 */
	public function render( array $field, array $context = array() ): string {
		unset( $field, $context );

		return '';
	}
}
