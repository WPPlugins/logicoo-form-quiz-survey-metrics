<?php
/**
 * Testo proposto per l'informativa sulla privacy (QM-122).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guida ai criteri di riservatezza di WordPress. Esportazione e cancellazione dei dati personali restano al core: i
 * fatti escono con le loro risposte (`EntryIndexer::forget()`).
 */
final class PrivacyPolicy {

	/**
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'add' ) );
	}

	/**
	 * @return void
	 */
	public static function add(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content = '';

		foreach ( self::paragraphs() as $paragraph ) {
			$content .= '<p>' . esc_html( $paragraph ) . '</p>';
		}

		wp_add_privacy_policy_content( __( 'Logicoo Form Quiz & Survey Metrics', 'logicoo-form-quiz-survey-metrics' ), wp_kses_post( $content ) );
	}

	/**
	 * Paragrafi del testo.
	 *
	 * @return string[]
	 */
	public static function paragraphs(): array {
		return array(
			__( 'For forms with metrics turned on, the site keeps, for each saved entry, its date and status, the choices made, the ratings and scores given, the quiz results and whether the entry counts as a lead. These records are linked to the entry by its ID; text fields, email addresses and IP addresses are not copied.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'These records are deleted together with the entry they belong to, also when it is erased with the WordPress personal data tools. Calculated reports, which contain only totals and the texts of questions and choices, can stay in a temporary cache for up to one day.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'The add-on sets no cookies, makes no remote calls and includes no tracking.', 'logicoo-form-quiz-survey-metrics' ),
		);
	}
}
