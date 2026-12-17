<?php
/**
 * Controlli e informazioni nella Salute del sito di WordPress.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Diagnostics;

use LogicooFormQuizSurveyMetrics\Admin\SettingsPage;
use LogicooFormQuizSurveyMetrics\Database\Schema;
use LogicooFormQuizSurveyMetrics\Form\FormState;
use LogicooFormQuizSurveyMetrics\Form\FormStatus;
use LogicooFormQuizSurveyMetrics\Jobs\Verify;
use LogicooFormQuizSurveyMetrics\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Un controllo diretto (tabelle create o addon fermo) e una sezione di informazioni con soli numeri e impostazioni.
 * Registrati anche quando le tabelle mancano, perché è proprio lì che servono, e anche fuori da wp-admin (WordPress
 * ripete i controlli da WP-Cron). Il confronto periodico fra fatti e risposte (QM-T-05) si aggiunge in M3.
 */
final class SiteHealth {

	public const TEST = 'lfqsm_tables';

	/**
	 * Id del controllo della coerenza dei fatti (QM-T-05).
	 */
	public const CONSISTENCY = 'lfqsm_consistency';

	/**
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'site_status_tests', array( self::class, 'tests' ) );
		add_filter( 'debug_information', array( self::class, 'debug_information' ) );
	}

	/**
	 * @param mixed $tests Controlli di WordPress.
	 * @return mixed
	 */
	public static function tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}

		$tests['direct'][ self::TEST ] = array(
			'label' => __( 'Quiz & Survey Metrics database tables', 'logicoo-form-quiz-survey-metrics' ),
			'test'  => array( self::class, 'tables_test' ),
		);

		// Coerenza dei fatti: solo con le metriche accese e le tabelle pronte (altrimenti non c'è nulla da confrontare).
		if ( Settings::enabled() && Schema::is_current() ) {
			$tests['direct'][ self::CONSISTENCY ] = array(
				'label' => __( 'Quiz & Survey Metrics data matches the entries', 'logicoo-form-quiz-survey-metrics' ),
				'test'  => array( self::class, 'consistency_test' ),
			);
		}

		return $tests;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function tables_test(): array {
		$badge = array(
			'label' => __( 'Logicoo Form', 'logicoo-form-quiz-survey-metrics' ),
			'color' => 'blue',
		);

		if ( Schema::is_current() ) {
			return array(
				'label'       => __( 'Quiz & Survey Metrics database tables are ready', 'logicoo-form-quiz-survey-metrics' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'The tables used to calculate metrics exist and are up to date.', 'logicoo-form-quiz-survey-metrics' ) . '</p>',
				'test'        => self::TEST,
			);
		}

		return array(
			'label'       => __( 'Quiz & Survey Metrics is paused: its database tables are missing', 'logicoo-form-quiz-survey-metrics' ),
			'status'      => 'critical',
			'badge'       => $badge,
			'description' => '<p>' . esc_html( Schema::failure_message() ) . '</p>',
			'test'        => self::TEST,
		);
	}

	/**
	 * Esito dell'ultimo controllo dei conteggi (`Jobs\Verify`) per ogni form con le metriche accese.
	 *
	 * @return array<string, mixed>
	 */
	public static function consistency_test(): array {
		$badge = array(
			'label' => __( 'Logicoo Form', 'logicoo-form-quiz-survey-metrics' ),
			'color' => 'blue',
		);
		$items = array();

		foreach ( Verify::form_ids() as $form_id ) {
			$status = FormStatus::of( FormState::get( $form_id ) );

			if ( 'mismatch' === $status['code'] ) {
				$title   = get_the_title( $form_id );
				$items[] = ( '' !== $title ? $title : '#' . $form_id ) . ': ' . SettingsPage::mismatch_text( $status );
			}
		}

		if ( array() === $items ) {
			return array(
				'label'       => __( 'Quiz & Survey Metrics data matches the entries', 'logicoo-form-quiz-survey-metrics' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'A daily check compares the entries of each form with the data used for its metrics. The last check found no difference.', 'logicoo-form-quiz-survey-metrics' ) . '</p>',
				'test'        => self::CONSISTENCY,
			);
		}

		$list = '';
		foreach ( $items as $item ) {
			$list .= '<li>' . esc_html( $item ) . '</li>';
		}

		return array(
			'label'       => __( 'Quiz & Survey Metrics data differs from the entries of some forms', 'logicoo-form-quiz-survey-metrics' ),
			'status'      => 'recommended',
			'badge'       => $badge,
			'description' => '<p>' . esc_html__( 'The daily check found forms whose metrics do not count the same entries as the form. Another plugin may have changed the entries directly in the database. Metrics of these forms may be inaccurate:', 'logicoo-form-quiz-survey-metrics' ) . '</p><ul>' . $list . '</ul>',
			'actions'     => '<p><a href="' . esc_url( SettingsPage::url() ) . '">' . esc_html__( 'Rebuild the metrics of these forms', 'logicoo-form-quiz-survey-metrics' ) . '</a></p>',
			'test'        => self::CONSISTENCY,
		);
	}

	/**
	 * @param mixed $info Informazioni di WordPress.
	 * @return mixed
	 */
	public static function debug_information( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}

		$settings = Settings::get();
		$yes      = __( 'Yes', 'logicoo-form-quiz-survey-metrics' );
		$no       = __( 'No', 'logicoo-form-quiz-survey-metrics' );
		$last     = FormState::date_or_empty( get_option( Verify::LAST, '' ) );
		$next     = wp_next_scheduled( Verify::HOOK );

		$info['logicoo-form-quiz-survey-metrics'] = array(
			'label'  => __( 'Logicoo Form Quiz & Survey Metrics', 'logicoo-form-quiz-survey-metrics' ),
			'fields' => array(
				'version'  => array(
					'label' => __( 'Version', 'logicoo-form-quiz-survey-metrics' ),
					'value' => defined( 'LFQSM_VERSION' ) ? (string) LFQSM_VERSION : '',
				),
				'schema'   => array(
					'label' => __( 'Database schema', 'logicoo-form-quiz-survey-metrics' ),
					'value' => Schema::is_current() ? Schema::VERSION : __( 'Missing', 'logicoo-form-quiz-survey-metrics' ),
					'debug' => (string) get_option( Schema::OPTION, '' ),
				),
				'enabled'  => array(
					'label' => __( 'Metrics on', 'logicoo-form-quiz-survey-metrics' ),
					'value' => $settings['enabled'] ? $yes : $no,
					'debug' => $settings['enabled'] ? 'yes' : 'no',
				),
				'preserve' => array(
					'label' => __( 'Keep data on uninstall', 'logicoo-form-quiz-survey-metrics' ),
					'value' => $settings['preserve_data_on_uninstall'] ? $yes : $no,
					'debug' => $settings['preserve_data_on_uninstall'] ? 'yes' : 'no',
				),
				'verified' => array(
					'label' => __( 'Last daily check (UTC)', 'logicoo-form-quiz-survey-metrics' ),
					'value' => '' !== $last ? $last : __( 'Not yet', 'logicoo-form-quiz-survey-metrics' ),
				),
				'next'     => array(
					'label' => __( 'Next daily check (UTC)', 'logicoo-form-quiz-survey-metrics' ),
					'value' => false !== $next ? gmdate( 'Y-m-d H:i:s', (int) $next ) : __( 'Not scheduled', 'logicoo-form-quiz-survey-metrics' ),
				),
			),
		);

		return $info;
	}
}
