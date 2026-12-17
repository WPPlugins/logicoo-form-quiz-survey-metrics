<?php
/**
 * Riquadro "Quiz & survey metrics" nella modifica del form.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Admin;

use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;
use LogicooForm\Form\FormRepository;
use LogicooFormQuizSurveyMetrics\Form\LeadRule;
use LogicooFormQuizSurveyMetrics\Form\QuestionCards;
use LogicooFormQuizSurveyMetrics\Form\QuestionSettings;
use LogicooFormQuizSurveyMetrics\Reports\Repository;
use LogicooFormQuizSurveyMetrics\Reports\SurveyReport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Meta box della modifica del form (QM-101), riempita da `assets/js/builder.js`: regola di lead (D9) con l'editor delle
 * condizioni del core (QC-026), consegnata al core con `LFB.Features.setConfig()` (QC-022) e salvata con il form (nonce
 * e capability del core, ripulita da `LeadRule::sanitize_config()`). Il riquadro si vede solo con la funzione del form
 * accesa (evento `logicoo-form-builder:feature-changed`). Il builder richiede JavaScript: senza, la meta box lo dice.
 * Registrata solo con le metriche del sito accese.
 */
final class BuilderPanel {

	private const POST_TYPE = 'logicoo_form_form';

	/**
	 * Script dei campi del builder del core (contratto §1.1): c'è solo nella modifica di un form.
	 */
	private const CORE_FIELDS_HANDLE = 'logicoo-form-builder-fields';

	/**
	 * `LogicooForm\Admin\Assets::CONDITIONS_EDITOR_HANDLE` (contratto §1.1, core 1.6.0).
	 */
	private const CONDITIONS_HANDLE = 'logicoo-form-conditions-editor';

	public const ID = 'lfqsm-metrics-panel';

	public const HANDLE = 'lfqsm-builder';

	/**
	 * @return void
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes_' . self::POST_TYPE, array( self::class, 'add' ) );
		// Dopo il core, che accoda i suoi script a priorità 10.
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
	}

	/**
	 * @return void
	 */
	public static function add(): void {
		add_meta_box( self::ID, __( 'Quiz & survey metrics', 'logicoo-form-quiz-survey-metrics' ), array( self::class, 'render' ), self::POST_TYPE, 'normal', 'default' );
	}

	/**
	 * @return void
	 */
	public static function render(): void {
		echo '<div class="lfqsm-panel" data-lfqsm-panel>';
		echo '<p>' . esc_html__( 'The metrics settings are edited with JavaScript, like the rest of the form builder.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Domande del report per il riquadro (M9a): quelle analizzabili del form salvato, una Likert come domanda unica, poi
	 * quelle rimosse che hanno ancora righe nei fatti. "Count every row" solo per i figli a scelta di un gruppo.
	 *
	 * @param int $form_id Id del form.
	 * @return array<int, array{id: string, label: string, rows: bool, removed: bool}>
	 */
	public static function questions( int $form_id ): array {
		$list   = SurveyReport::question_list( ( new FormRepository() )->fields_by_id( $form_id ), Repository::field_ids( $form_id ), QuestionCards::get( $form_id ) );
		$result = array();

		foreach ( $list['questions'] as $question ) {
			$likert = is_array( $question['likert'] ?? null ) ? (string) $question['likert']['parent'] : '';
			$id     = '' !== $likert ? $likert : (string) $question['id'];

			if ( isset( $result[ $id ] ) ) {
				continue;
			}

			$label = '' !== $likert ? (string) $question['likert']['question'] : (string) $question['label'];
			$label = '' !== trim( $label ) ? $label : $id;
			$group = trim( (string) $question['group_label'] );

			$result[ $id ] = array(
				'id'      => $id,
				/* translators: 1: repeating group label, 2: field label. */
				'label'   => '' === $group ? $label : sprintf( __( '%1$s — %2$s', 'logicoo-form-quiz-survey-metrics' ), $group, $label ),
				'rows'    => '' !== $group && 'choice' === $question['kind'] && empty( $question['removed'] ),
				'removed' => ! empty( $question['removed'] ),
			);
		}

		return array_values( $result );
	}

	/**
	 * @return void
	 */
	public static function enqueue(): void {
		if ( ! wp_script_is( self::CORE_FIELDS_HANDLE, 'enqueued' ) ) {
			return;
		}

		$post    = get_post();
		$form_id = $post instanceof \WP_Post ? (int) $post->ID : 0;
		$deps    = array( self::CORE_FIELDS_HANDLE );
		$version = defined( 'LFQSM_VERSION' ) ? LFQSM_VERSION : null;
		$base    = plugins_url( '', dirname( __DIR__, 2 ) . '/logicoo-form-quiz-survey-metrics.php' );

		if ( wp_script_is( self::CONDITIONS_HANDLE, 'registered' ) ) {
			$deps[] = self::CONDITIONS_HANDLE;
		}

		wp_enqueue_script( self::HANDLE, $base . '/assets/js/builder.js', $deps, $version, true );
		wp_enqueue_style( self::HANDLE, $base . '/assets/css/builder.css', array(), $version );

		$rule = $form_id > 0 ? LeadRule::of( $form_id ) : null;

		wp_localize_script(
			self::HANDLE,
			'LogicooFormMetricsBuilderData',
			array(
				'feature'   => MetricsFeature::ID,
				'lead'      => null === $rule ? array(
					'logic'      => 'and',
					'conditions' => array(),
				) : $rule,
				'max'       => LeadRule::MAX,
				'questions' => $form_id > 0 ? self::questions( $form_id ) : array(),
				'settings'  => $form_id > 0 ? (object) QuestionSettings::of( $form_id ) : (object) array(),
				'reportUrl' => $form_id > 0 ? SettingsPage::url( array( 'form' => (string) $form_id ) ) : '',
				'i18n'      => array(
					'noScript'        => __( 'The metrics settings could not be loaded. Reload the page.', 'logicoo-form-quiz-survey-metrics' ),
					'off'             => __( 'Turn on "Quiz & survey metrics" in the Features settings of this form to set up its metrics.', 'logicoo-form-quiz-survey-metrics' ),
					'leadTitle'       => __( 'Leads', 'logicoo-form-quiz-survey-metrics' ),
					'leadIntro'       => __( 'An entry counts as a lead when it matches these conditions, for example when the email field is filled in or consent is checked. Leave the rule empty if this form does not collect leads.', 'logicoo-form-quiz-survey-metrics' ),
					'leadRecalc'      => __( 'When you change the rule and update the form, the existing entries are recalculated in the background.', 'logicoo-form-quiz-survey-metrics' ),
					'conditionsTitle' => __( 'Lead rule', 'logicoo-form-quiz-survey-metrics' ),
					'noConditions'    => __( 'No rule: this form shows no lead figures.', 'logicoo-form-quiz-survey-metrics' ),
					/* translators: %s: label of the email field. */
					'suggest'         => __( 'Use the suggested rule: "%s" is filled in', 'logicoo-form-quiz-survey-metrics' ),
					'limit'           => __( 'The rule can have up to 50 conditions.', 'logicoo-form-quiz-survey-metrics' ),
					'noEditor'        => __( 'The condition editor of Logicoo Form is not available. Update Logicoo Form.', 'logicoo-form-quiz-survey-metrics' ),
					'report'          => __( 'View the results of this form', 'logicoo-form-quiz-survey-metrics' ),
					'questionsTitle'  => __( 'Questions in the report', 'logicoo-form-quiz-survey-metrics' ),
					'questionsIntro'  => __( 'A hidden question keeps its data: show it again at any time and its figures come back at once.', 'logicoo-form-quiz-survey-metrics' ),
					'rowsIntro'       => __( 'In a repeating group an answer counts once per entry, even when an option is chosen in several rows. "Count every row" counts each row instead.', 'logicoo-form-quiz-survey-metrics' ),
					'questionsNew'    => __( 'Questions added since the last update appear here after you update the form.', 'logicoo-form-quiz-survey-metrics' ),
					'noQuestions'     => __( 'This form has no questions that can be analyzed yet.', 'logicoo-form-quiz-survey-metrics' ),
					'colQuestion'     => __( 'Question', 'logicoo-form-quiz-survey-metrics' ),
					'colHide'         => __( 'Hide from report', 'logicoo-form-quiz-survey-metrics' ),
					'colRows'         => __( 'Count every row', 'logicoo-form-quiz-survey-metrics' ),
					'removed'         => __( '(removed from the form)', 'logicoo-form-quiz-survey-metrics' ),
				),
			)
		);
	}
}
