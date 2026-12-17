<?php
/**
 * Funzione per form "Quiz & survey metrics".
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Feature;

use LogicooForm\Form\FormFeatures;
use LogicooFormQuizSurveyMetrics\Form\LeadRule;
use LogicooFormQuizSurveyMetrics\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interruttore per form (`logicoo_form_features`, QC-001), registrato solo con le metriche accese nel sito (QM-T-01):
 * spente, nessun pannello nel builder. Non è una funzione necessaria (`required`): un form che la ha accesa continua a
 * funzionare anche con l'addon o le metriche spenti. Configurazione guidata (tipo di uso, regola di lead, domande
 * escluse, conteggio delle righe, QM-101) nelle milestone successive.
 */
final class MetricsFeature {

	public const ID = 'lfqsm-metrics';

	/**
	 * @return void
	 */
	public static function register_hooks(): void {
		if ( Settings::enabled() ) {
			add_filter( 'logicoo_form_features', array( self::class, 'register' ) );
		}
	}

	/**
	 * @param mixed $features Funzioni già registrate.
	 * @return mixed
	 */
	public static function register( $features ) {
		if ( ! is_array( $features ) ) {
			return $features;
		}

		$features[ self::ID ] = array(
			'label'       => __( 'Quiz & survey metrics', 'logicoo-form-quiz-survey-metrics' ),
			'description' => __( 'Count the answers of this form and show survey results, lead conversion and quiz statistics in Logicoo Form > Metrics.', 'logicoo-form-quiz-survey-metrics' ),
			'settings'    => array(),
			// Regola di lead (D9) salvata con il form; poi domande escluse e conteggio delle righe (M9).
			'config'      => array(
				'sanitize' => array( LeadRule::class, 'sanitize_config' ),
				'version'  => LeadRule::VERSION,
			),
		);

		return $features;
	}

	/**
	 * Metriche attive per il form: interruttore generale e interruttore del form.
	 *
	 * @param int $form_id Id del form.
	 * @return bool
	 */
	public static function is_active( int $form_id ): bool {
		return Settings::enabled() && FormFeatures::is_enabled( $form_id, self::ID );
	}
}
