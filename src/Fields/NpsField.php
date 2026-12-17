<?php
/**
 * Tipo di campo NPS (Net Promoter Score, D3, M7a).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Fields;

use LogicooForm\Fields\AbstractField;
use LogicooForm\Fields\FieldTextsInterface;
use LogicooForm\Fields\RepeatableInterface;
use LogicooForm\Fields\RepopulatableInterface;
use LogicooForm\Validation\ValidationResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Domanda "quanto ci consiglieresti" con un voto da 0 a 10 (`ARCHITECTURE.md` §3.1).
 *
 * Undici `<input type="radio">` nativi sullo stesso nome, visivamente nascosti dietro la propria `<label>` col numero:
 * clic, tastiera (frecce del gruppo di radio) e screen reader funzionano senza JavaScript. Il titolo è un
 * `role="group"` (`render_wrapper( …, true )`). I testi degli estremi ("Not at all likely", "Extremely likely") sono
 * visibili sotto la scala e, per gli screen reader, fanno parte del nome di 0 e di 10 (la riga visibile è
 * `aria-hidden`, letta una volta sola). Nessun colore per promotori o detrattori: chi risponde non deve vedere le
 * categorie.
 *
 * Valore salvato: un intero da 0 a 10; `''` se non c'è risposta. 0 è una risposta valida, quindi ogni controllo usa il
 * confronto con `''`, mai `empty()`. Funziona anche in un gruppo ripetibile (`RepeatableInterface`): nomi e id vengono
 * da `field_name()` e `field_input_id()`, e il campo non ha script. Dopo un invio senza JavaScript rifiutato il voto
 * scelto resta selezionato (`RepopulatableInterface`: `sanitize_value()` non ha effetti collaterali).
 *
 * Con un plugin multilingue i testi degli estremi si traducono come gli altri testi del form (core 1.13.0,
 * `FieldTextsInterface`): il core li registra e li mette tradotti nella copia del campo che riceve `render()`.
 */
class NpsField extends AbstractField implements RepeatableInterface, RepopulatableInterface, FieldTextsInterface {

	/** Chiave del tipo, con il prefisso dell'addon. */
	public const TYPE = NpsValue::TYPE;

	/** Proprietà del testo sotto lo 0. */
	public const LOW = NpsValue::LOW;

	/** Proprietà del testo sotto il 10. */
	public const HIGH = NpsValue::HIGH;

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
		return __( 'Net Promoter Score', 'logicoo-form-quiz-survey-metrics' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'label'    => __( 'How likely are you to recommend us to a friend or colleague?', 'logicoo-form-quiz-survey-metrics' ),
			self::LOW  => __( 'Not at all likely', 'logicoo-form-quiz-survey-metrics' ),
			self::HIGH => __( 'Extremely likely', 'logicoo-form-quiz-survey-metrics' ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Solo un intero scritto con cifre (`NpsValue::score()`): "7" diventa 7; "7.5", "-1", "abc" o un array diventano
	 * `''`. Un numero fuori scala ("11") resta e lo rifiuta `validate()`, come fa la Valutazione del core.
	 *
	 * @param mixed                $raw_value Valore inviato.
	 * @param array<string, mixed> $field     Configurazione del campo.
	 * @param array<string, mixed> $context   Contesto dell'invio.
	 * @return mixed
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $field, $context );

		return NpsValue::score( $raw_value ) ?? '';
	}

	/**
	 * Testi d'errore anche per il browser (catalogo della pagina, VE del core).
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array {
		return array(
			'nps_range' => sprintf(
				/* translators: %s: field label. */
				__( 'The field "%s" must be a score between 0 and 10.', 'logicoo-form-quiz-survey-metrics' ),
				NpsValue::text( $field['label'] ?? '' )
			),
		);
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

		$score = NpsValue::score( $value );

		if ( null === $score ) {
			if ( ! empty( $field['required'] ) ) {
				return ValidationResult::failure(
					array(
						sprintf(
							/* translators: %s: field label. */
							__( 'The field "%s" is required.', 'logicoo-form-quiz-survey-metrics' ),
							NpsValue::text( $field['label'] ?? '' )
						),
					)
				);
			}

			return ValidationResult::success();
		}

		if ( $score > 10 ) {
			return ValidationResult::failure( array( $this->client_error_texts( $field )['nps_range'] ) );
		}

		return ValidationResult::success();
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
			NpsValue::LOW  => array( 'label' => __( 'Text under 0', 'logicoo-form-quiz-survey-metrics' ) ),
			NpsValue::HIGH => array( 'label' => __( 'Text under 10', 'logicoo-form-quiz-survey-metrics' ) ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $field   Configurazione del campo.
	 * @param array<string, mixed> $context Contesto di rendering (`value`).
	 * @return string
	 */
	public function render( array $field, array $context = array() ): string {
		$selected = NpsValue::score( $context['value'] ?? '' );
		$name     = $this->field_name( $field );
		$base_id  = $this->field_input_id( $field );
		$required = ! empty( $field['required'] ) ? ' required' : '';
		$ends     = NpsValue::end_labels( $field );
		$html     = '';

		for ( $score = 0; $score <= 10; $score++ ) {
			$input_id = 0 === $score ? $base_id : $base_id . '-' . $score;
			$hint     = 0 === $score ? $ends['low'] : ( 10 === $score ? $ends['high'] : '' );

			$html .= sprintf(
				'<input type="radio" class="lfqsm-nps__input logicoo-form-visually-hidden" id="%1$s" name="%2$s" value="%3$d"%4$s%5$s>' .
				'<label for="%1$s" class="lfqsm-nps__score">%3$d%6$s</label>',
				esc_attr( $input_id ),
				esc_attr( $name ),
				$score,
				$selected === $score ? ' checked' : '',
				$required,
				'' !== $hint ? '<span class="logicoo-form-visually-hidden">, ' . esc_html( $hint ) . '</span>' : ''
			);
		}

		$legend = '' !== $ends['low'] || '' !== $ends['high']
			? sprintf(
				'<div class="lfqsm-nps__ends" aria-hidden="true"><span class="lfqsm-nps__end lfqsm-nps__end--low">%1$s</span><span class="lfqsm-nps__end lfqsm-nps__end--high">%2$s</span></div>',
				esc_html( $ends['low'] ),
				esc_html( $ends['high'] )
			)
			: '';

		return $this->render_wrapper( $field, '<div class="lfqsm-nps"><div class="lfqsm-nps__scale">' . $html . '</div>' . $legend . '</div>', true );
	}
}
