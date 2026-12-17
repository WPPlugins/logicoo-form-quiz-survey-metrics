<?php
/**
 * Sostituto del campo NPS quando il core è troppo vecchio (contratto del core §2, punto 8).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Fields;

use LogicooForm\Fields\FieldTypeInterface;
use LogicooForm\Validation\ValidationResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tipo `lfqsm_nps` registrato al posto di `NpsField` quando il core è più vecchio della versione minima
 * (`Support\DependencyGuard`): l'addon non si avvia, ma un form con un campo NPS non deve inviarsi senza la risposta
 * (senza un tipo registrato il core salterebbe il campo). Mostra un avviso e rifiuta ogni invio in cui il campo è
 * visibile. Usa solo `FieldTypeInterface` e `ValidationResult`, presenti dal core 1.0.0, e non nomina `NpsField`, che
 * estende classi del core 1.1 (un test lo controlla).
 */
final class UnavailableNpsField implements FieldTypeInterface {

	/** Uguale a `NpsField::TYPE`, scritto qui per non caricare quella classe (un test confronta i due valori). */
	public const TYPE = 'lfqsm_nps';

	/**
	 * Filtro `logicoo_form_field_types`, solo con un core troppo vecchio.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'logicoo_form_field_types', array( self::class, 'register_field_type' ) );
	}

	/**
	 * @param mixed $types Tipi già registrati, `chiave => FieldTypeInterface`.
	 * @return mixed
	 */
	public static function register_field_type( $types ) {
		if ( ! is_array( $types ) ) {
			return $types;
		}

		$types[ self::TYPE ] = new self();

		return $types;
	}

	/**
	 * @return string
	 */
	public static function message(): string {
		return __( 'This rating question is temporarily unavailable, so this form cannot be sent. Please try again later.', 'logicoo-form-quiz-survey-metrics' );
	}

	/** {@inheritDoc} */
	public function type(): string {
		return self::TYPE;
	}

	/** {@inheritDoc} */
	public function label(): string {
		return __( 'Net Promoter Score', 'logicoo-form-quiz-survey-metrics' );
	}

	/** {@inheritDoc} */
	public function default_properties(): array {
		return array(
			'label'      => __( 'Net Promoter Score', 'logicoo-form-quiz-survey-metrics' ),
			'required'   => false,
			'cond_logic' => 'and',
			'conditions' => array(),
			'col_width'  => '1/1',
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
		unset( $field, $context );

		return is_scalar( $raw_value ) ? sanitize_text_field( (string) $raw_value ) : '';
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

		return ValidationResult::failure( array( self::message() ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $field   Configurazione del campo.
	 * @param array<string, mixed> $context Contesto di rendering (`value`).
	 * @return string
	 */
	public function render( array $field, array $context = array() ): string {
		unset( $context );

		$label = is_scalar( $field['label'] ?? null ) && '' !== (string) $field['label'] ? (string) $field['label'] : $this->label();

		// Stesse classi del contenitore di `NpsField`; nessun controllo da compilare, quindi niente `<label>`.
		return sprintf(
			'<div class="logicoo-form-field logicoo-form-field--%1$s"><p class="logicoo-form-field-label">%2$s</p><p class="lfqsm-nps-unavailable">%3$s</p></div>',
			esc_attr( self::TYPE ),
			esc_html( $label ),
			esc_html( self::message() )
		);
	}
}
