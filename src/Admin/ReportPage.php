<?php
/**
 * Vista del report di un form nella pagina "Metrics".
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Admin;

use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;
use LogicooFormQuizSurveyMetrics\Fields\NpsValue;
use LogicooFormQuizSurveyMetrics\Form\FormState;
use LogicooFormQuizSurveyMetrics\Form\LeadRule;
use LogicooFormQuizSurveyMetrics\Indexing\QuizReader;
use LogicooFormQuizSurveyMetrics\Reports\QuizReport;
use LogicooFormQuizSurveyMetrics\Reports\Stats;
use LogicooFormQuizSurveyMetrics\Reports\SurveyReport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Report di un form in due schede (M6c): "Answers", il report dei sondaggi (QM-100…103), e "Quiz results"
 * (`QuizView`), solo per un form che ha o ha avuto un quiz, ed è la scheda predefinita di quel form. Report dei sondaggi: opzioni della vista in un modulo GET (periodo, intervallo, confronto,
 * margine d'errore, ordine, grafico), copertura (D13), stato dei fatti, domande (`ReportView`), campi non analizzati.
 * Funziona senza JavaScript (A6); lo script aggiunge solo comodità (date nascoste fuori da "Custom range", pulsante
 * di stampa). Lettura senza nonce, come la pagina "Statistiche" del core (docs/ARCHITECTURE.md §6).
 */
final class ReportPage {

	/**
	 * @param array<string, mixed> $request Vista (`ReportRequest::parse()`).
	 * @param bool                 $manage  L'utente può gestire (impostazioni, ricostruzione).
	 * @return void
	 */
	public static function render( array $request, bool $manage ): void {
		$form_id = (int) $request['form'];
		$back    = '<p class="lfqsm-noprint"><a href="' . esc_url( SettingsPage::url() ) . '">' . esc_html__( '← All forms', 'logicoo-form-quiz-survey-metrics' ) . '</a></p>';

		echo '<div class="wrap lfqsm-report">';

		if ( $form_id <= 0 || 'logicoo_form_form' !== get_post_type( $form_id ) || ! MetricsFeature::is_active( $form_id ) ) {
			echo '<h1>' . esc_html__( 'Quiz & Survey Metrics', 'logicoo-form-quiz-survey-metrics' ) . '</h1>';
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This form does not exist or does not use metrics. Turn on "Quiz & survey metrics" in the Features settings of the form.', 'logicoo-form-quiz-survey-metrics' ) . '</p></div>';
			echo $back . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- costruito sopra con esc_url ed esc_html.
			return;
		}

		$title = SettingsPage::form_title( $form_id );
		$state = FormState::get( $form_id );
		// Un form ha la scheda del quiz se ha un quiz o se i fatti ne hanno (Quizzes spento dopo: QM-140).
		$quiz = null !== QuizReader::definition( $form_id ) || '' !== $state['quiz_hash'];
		$tab  = $quiz && 'survey' !== $request['tab'] ? 'quiz' : 'survey';

		echo $back; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- costruito sopra con esc_url ed esc_html.
		/* translators: %s: form title. */
		echo '<h1>' . esc_html( sprintf( __( 'Results: %s', 'logicoo-form-quiz-survey-metrics' ), $title ) ) . '</h1>';
		echo '<hr class="wp-header-end">';

		if ( $quiz ) {
			self::tabs( $request, $tab );
		}

		if ( 'quiz' === $tab ) {
			self::quiz( $request, $form_id, $state, $manage );
			echo '</div>';
			return;
		}

		$report = SurveyReport::build(
			$form_id,
			array(
				'period'  => $request['period'],
				'from'    => $request['from'],
				'to'      => $request['to'],
				'compare' => $request['compare'],
			)
		);

		self::status( (array) $report['coverage']['status'], $manage );
		self::controls( $request, (array) $report['period'], $quiz ? 'survey' : '' );
		self::summary( $report );
		self::leads( (array) $report['lead'], $request, $form_id, $manage );
		self::glossary( ! empty( $report['lead']['rule'] ), in_array( NpsValue::TYPE, array_column( (array) $report['questions'], 'type' ), true ) );

		$entries  = (int) $report['coverage']['entries'];
		$previous = is_array( $report['previous'] ) ? (int) $report['previous']['entries'] : 0;

		if ( 0 === $entries && 0 === $previous ) {
			echo '<p class="lfqsm-empty">' . esc_html( 'all' === $report['period']['key'] ? __( 'No entries yet: results appear after the first submission.', 'logicoo-form-quiz-survey-metrics' ) : __( 'No entries in this period. Choose a longer period or "All time".', 'logicoo-form-quiz-survey-metrics' ) ) . '</p>';
		} elseif ( array() === $report['questions'] && array() !== (array) ( $report['hidden'] ?? array() ) ) {
			echo '<p class="lfqsm-empty">' . esc_html__( 'All the questions of this form are hidden from this report.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		} elseif ( array() === $report['questions'] ) {
			echo '<p class="lfqsm-empty">' . esc_html__( 'This form has no questions that can be analyzed yet: radio buttons, dropdowns, checkboxes, ratings, Net Promoter Score and Likert scale questions are.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		} else {
			foreach ( array_values( $report['questions'] ) as $index => $question ) {
				echo ReportView::question( $question, $request, $index + 1, ! empty( $report['lead']['rule'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ReportView applica l'escaping a ogni valore.
			}
		}

		self::hidden( (array) ( $report['hidden'] ?? array() ), $form_id );
		self::not_analysed( (array) $report['not_analysed'] );

		echo '</div>';
	}

	/**
	 * Stato dei fatti: ricostruzione, scostamento, in attesa (letto fresco, fuori dalla cache).
	 *
	 * @param array<string, mixed> $status `FormStatus::of()`.
	 * @param bool                 $manage L'utente può ricostruire.
	 * @return void
	 */
	private static function status( array $status, bool $manage ): void {
		$link = $manage ? ' <a href="' . esc_url( SettingsPage::url() ) . '">' . esc_html__( 'Open the list of forms', 'logicoo-form-quiz-survey-metrics' ) . '</a>' : '';

		switch ( $status['code'] ?? '' ) {
			case 'running':
				/* translators: %s: percentage. */
				echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( __( 'The metrics of this form are being rebuilt from the saved entries (%s%% done): the figures below may be incomplete until it ends. Reload the page to update them.', 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( (int) $status['percent'] ) ) ) . '</p></div>';
				break;
			case 'mismatch':
				echo '<div class="notice notice-warning inline"><p>' . esc_html( SettingsPage::mismatch_text( $status ) . ' ' . __( 'Rebuild the metrics of this form to correct the figures.', 'logicoo-form-quiz-survey-metrics' ) ) . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link costruito sopra con esc_url ed esc_html.
				break;
			case 'stopped':
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The rebuild of these metrics was interrupted: the figures may be incomplete. Start it again with "Rebuild metrics".', 'logicoo-form-quiz-survey-metrics' ) . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link costruito sopra con esc_url ed esc_html.
				break;
			case 'pending':
				echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The metrics of this form are waiting to be calculated from the saved entries: the figures may be incomplete for a few minutes.', 'logicoo-form-quiz-survey-metrics' ) . '</p></div>';
				break;
		}
	}

	/**
	 * Modulo GET con le opzioni della vista.
	 *
	 * @param array<string, mixed> $request Vista.
	 * @param array<string, mixed> $period  Periodo del report (date proposte per l'intervallo).
	 * @param string               $tab     Scheda da conservare ('' senza schede); "quiz" senza ordine e grafico delle
	 *                                      opzioni, che restano nascosti per tornare alla stessa vista.
	 * @return void
	 */
	private static function controls( array $request, array $period, string $tab = '' ): void {
		$periods = array(
			'all'    => __( 'All time', 'logicoo-form-quiz-survey-metrics' ),
			'7d'     => __( 'Last 7 days', 'logicoo-form-quiz-survey-metrics' ),
			'30d'    => __( 'Last 30 days', 'logicoo-form-quiz-survey-metrics' ),
			'90d'    => __( 'Last 90 days', 'logicoo-form-quiz-survey-metrics' ),
			'12m'    => __( 'Last 12 months', 'logicoo-form-quiz-survey-metrics' ),
			'custom' => __( 'Custom range', 'logicoo-form-quiz-survey-metrics' ),
		);
		$sorts   = array(
			'form'  => __( 'Form order', 'logicoo-form-quiz-survey-metrics' ),
			'votes' => __( 'Most chosen first', 'logicoo-form-quiz-survey-metrics' ),
		);
		$charts  = array(
			'bars'  => __( 'Bars', 'logicoo-form-quiz-survey-metrics' ),
			'donut' => __( 'Donut and bars', 'logicoo-form-quiz-survey-metrics' ),
		);

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="lfqsm-controls lfqsm-noprint" aria-label="' . esc_attr__( 'Report options', 'logicoo-form-quiz-survey-metrics' ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( SettingsPage::SLUG ) . '">';
		echo '<input type="hidden" name="form" value="' . esc_attr( (string) (int) $request['form'] ) . '">';
		if ( '' !== $tab ) {
			echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		}
		if ( 'quiz' === $tab ) {
			echo '<input type="hidden" name="sort" value="' . esc_attr( (string) $request['sort'] ) . '"><input type="hidden" name="chart" value="' . esc_attr( (string) $request['chart'] ) . '">';
		}
		echo '<div class="lfqsm-controls__fields">';

		self::select( 'lfqsm-period', 'period', __( 'Period', 'logicoo-form-quiz-survey-metrics' ), $periods, (string) $request['period'] );

		echo '<fieldset class="lfqsm-custom"><legend>' . esc_html__( 'Custom range', 'logicoo-form-quiz-survey-metrics' ) . ' <span class="lfqsm-custom__hint">' . esc_html__( '(used with "Custom range")', 'logicoo-form-quiz-survey-metrics' ) . '</span></legend>';
		echo '<label for="lfqsm-from">' . esc_html__( 'From', 'logicoo-form-quiz-survey-metrics' ) . '</label> <input type="date" id="lfqsm-from" name="from" value="' . esc_attr( (string) $period['from'] ) . '"> ';
		echo '<label for="lfqsm-to">' . esc_html__( 'To', 'logicoo-form-quiz-survey-metrics' ) . '</label> <input type="date" id="lfqsm-to" name="to" value="' . esc_attr( (string) $period['to'] ) . '">';
		echo '</fieldset>';

		if ( 'quiz' !== $tab ) {
			self::select( 'lfqsm-sort', 'sort', __( 'Order of options', 'logicoo-form-quiz-survey-metrics' ), $sorts, (string) $request['sort'] );
			self::select( 'lfqsm-chart', 'chart', __( 'Single-choice charts', 'logicoo-form-quiz-survey-metrics' ), $charts, (string) $request['chart'] );
		}

		echo '<p class="lfqsm-controls__check"><input type="checkbox" id="lfqsm-compare" name="compare" value="1" aria-describedby="lfqsm-compare-help"' . checked( (bool) $request['compare'], true, false ) . '> <label for="lfqsm-compare">' . esc_html__( 'Compare with the previous period', 'logicoo-form-quiz-survey-metrics' ) . '</label>';
		echo '<br><span class="description" id="lfqsm-compare-help">' . esc_html__( 'Same number of days just before. Not available with "All time".', 'logicoo-form-quiz-survey-metrics' ) . '</span></p>';
		echo '<p class="lfqsm-controls__check"><input type="checkbox" id="lfqsm-ci" name="ci" value="1"' . checked( (bool) $request['ci'], true, false ) . '> <label for="lfqsm-ci">' . esc_html__( 'Show the margin of error', 'logicoo-form-quiz-survey-metrics' ) . '</label></p>';

		echo '</div><p class="lfqsm-controls__submit">';
		submit_button( __( 'Apply', 'logicoo-form-quiz-survey-metrics' ), 'primary', '', false );
		echo ' <button type="button" class="button lfqsm-print" hidden>' . esc_html__( 'Print', 'logicoo-form-quiz-survey-metrics' ) . '</button>';
		// CSV della vista applicata (M9c, QM-015): un link, così funziona anche senza JavaScript.
		echo ' <a class="button lfqsm-csv" href="' . esc_url( ReportCsv::url( $request, 'quiz' === $tab ? 'quiz' : 'survey' ) ) . '">' . esc_html__( 'Download CSV', 'logicoo-form-quiz-survey-metrics' ) . '</a>';
		echo '</p></form>';
	}

	/**
	 * Un elenco a discesa con etichetta.
	 *
	 * @param string                $id       Id HTML.
	 * @param string                $name     Nome del parametro.
	 * @param string                $label    Etichetta.
	 * @param array<string, string> $options  Valori ed etichette.
	 * @param string                $selected Valore scelto.
	 * @return void
	 */
	private static function select( string $id, string $name, string $label, array $options, string $selected ): void {
		echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><br><select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $selected, (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></p>';
	}

	/**
	 * Periodo, copertura (D13) e periodo di confronto.
	 *
	 * @param array<string, mixed> $report Report.
	 * @return void
	 */
	private static function summary( array $report ): void {
		$period   = (array) $report['period'];
		$coverage = (array) $report['coverage'];
		$entries  = (int) $coverage['entries'];
		$lines    = array();

		$lines[] = 'all' === $period['key']
			? __( 'Period: all time.', 'logicoo-form-quiz-survey-metrics' )
			/* translators: 1: first day, 2: last day. */
			: sprintf( __( 'Period: %1$s – %2$s.', 'logicoo-form-quiz-survey-metrics' ), self::day( (string) $period['from'] ), self::day( (string) $period['to'] ) );

		if ( $entries > 0 ) {
			$lines[] = sprintf(
				/* translators: 1: number of entries, 2: date of the first entry, 3: date of the last entry. */
				_n( 'Includes %1$s entry, from %2$s to %3$s.', 'Includes %1$s entries, from %2$s to %3$s.', $entries, 'logicoo-form-quiz-survey-metrics' ),
				number_format_i18n( $entries ),
				self::utc_day( (string) $coverage['first'] ),
				self::utc_day( (string) $coverage['last'] )
			);

			if ( (int) $coverage['before_enabled'] > 0 ) {
				$lines[] = sprintf(
					/* translators: %s: number of entries. */
					_n( '%s of them arrived before metrics were turned on for this form and was added from the saved entries.', '%s of them arrived before metrics were turned on for this form and were added from the saved entries.', (int) $coverage['before_enabled'], 'logicoo-form-quiz-survey-metrics' ),
					number_format_i18n( (int) $coverage['before_enabled'] )
				);
			}
		}

		if ( is_array( $report['previous'] ) ) {
			$lines[] = sprintf(
				/* translators: 1: first day, 2: last day, 3: number of entries. */
				_n( 'Compared with %1$s – %2$s (%3$s entry).', 'Compared with %1$s – %2$s (%3$s entries).', (int) $report['previous']['entries'], 'logicoo-form-quiz-survey-metrics' ),
				self::day( (string) $report['previous']['from'] ),
				self::day( (string) $report['previous']['to'] ),
				number_format_i18n( (int) $report['previous']['entries'] )
			);
		}

		echo '<div class="lfqsm-summary"><p>' . implode( '<br>', array_map( 'esc_html', $lines ) ) . '</p></div>';
	}

	/**
	 * Cifre dei lead (QM-031): completamenti, lead, conversione col margine d'errore a scelta e il confronto, con gli
	 * avvisi del ricalcolo (QM-033). Senza regola, una riga che dice dove impostarla.
	 *
	 * @param array<string, mixed> $lead    `SurveyReport::lead()` più `lead_state()`.
	 * @param array<string, mixed> $request Vista.
	 * @param int                  $form_id Id del form.
	 * @param bool                 $manage  L'utente può ricostruire.
	 * @return void
	 */
	private static function leads( array $lead, array $request, int $form_id, bool $manage ): void {
		if ( empty( $lead['rule'] ) ) {
			$edit = current_user_can( 'edit_post', $form_id ) ? get_edit_post_link( $form_id, 'raw' ) : '';
			echo '<p class="lfqsm-leads-off">' . esc_html__( 'No lead rule: to see completions, leads and the conversion rate, set a rule in the "Quiz & survey metrics" box of the form.', 'logicoo-form-quiz-survey-metrics' );
			if ( is_string( $edit ) && '' !== $edit ) {
				echo ' <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit the form', 'logicoo-form-quiz-survey-metrics' ) . '</a>';
			}
			echo '</p>';
			return;
		}

		self::lead_notices( $lead, $manage );

		$completions = (int) $lead['completions'];
		$tiles       = array(
			__( 'Completions', 'logicoo-form-quiz-survey-metrics' )     => esc_html( number_format_i18n( $completions ) ),
			__( 'Leads', 'logicoo-form-quiz-survey-metrics' )           => esc_html( number_format_i18n( (int) $lead['leads'] ) ),
			__( 'Conversion rate', 'logicoo-form-quiz-survey-metrics' ) => esc_html( ReportView::percent( $lead['rate'] ) ),
		);

		if ( ! empty( $request['ci'] ) && is_array( $lead['ci'] ) ) {
			/* translators: 1: lower bound, 2: upper bound (percentages). */
			$tiles[ __( 'Margin of error (95%)', 'logicoo-form-quiz-survey-metrics' ) ] = esc_html( sprintf( __( '%1$s–%2$s%%', 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( (float) $lead['ci']['low'], 1 ), number_format_i18n( (float) $lead['ci']['high'], 1 ) ) );
		}

		if ( null !== $lead['previous_completions'] ) {
			$tiles[ __( 'Previous period', 'logicoo-form-quiz-survey-metrics' ) ] = null === $lead['previous_rate']
				? esc_html__( 'No entries', 'logicoo-form-quiz-survey-metrics' )
				: esc_html(
					sprintf(
						/* translators: 1: conversion rate, 2: number of leads, 3: number of entries. */
						__( '%1$s (%2$s of %3$s)', 'logicoo-form-quiz-survey-metrics' ),
						ReportView::percent( $lead['previous_rate'] ),
						number_format_i18n( (int) $lead['previous_leads'] ),
						number_format_i18n( (int) $lead['previous_completions'] )
					)
				) . ' ' . ReportView::delta( $lead['delta'], true );
		}

		echo '<section class="lfqsm-leads" aria-labelledby="lfqsm-leads-title"><h2 id="lfqsm-leads-title">' . esc_html__( 'Leads', 'logicoo-form-quiz-survey-metrics' ) . '</h2><dl class="lfqsm-kpis">';
		foreach ( $tiles as $term => $value ) {
			echo '<div class="lfqsm-kpi"><dt>' . esc_html( $term ) . '</dt><dd>' . $value . '</dd></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ogni valore è passato da esc_html o da ReportView::delta().
		}
		echo '</dl>';

		if ( in_array( Stats::sample( $completions, (array) apply_filters( 'lfqsm_small_sample_thresholds', Stats::THRESHOLDS, $form_id ) ), array( 'tiny', 'small' ), true ) ) {
			/* translators: %s: number of entries. */
			echo '<p class="lfqsm-note">' . esc_html( sprintf( _n( 'Small sample (%s entry): the conversion rate can change a lot with a few more entries.', 'Small sample (%s entries): the conversion rate can change a lot with a few more entries.', $completions, 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( $completions ) ) ) . '</p>';
		}

		echo '</section>';
	}

	/**
	 * Avvisi del ricalcolo dei lead (QM-033).
	 *
	 * @param array<string, mixed> $lead   `SurveyReport::lead_state()`.
	 * @param bool                 $manage L'utente può ricostruire.
	 * @return void
	 */
	private static function lead_notices( array $lead, bool $manage ): void {
		if ( ! empty( $lead['recalculating'] ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Lead figures are being recalculated with the new rule: until the rebuild finishes they mix the old and the new rule.', 'logicoo-form-quiz-survey-metrics' ) . '</p></div>';
		} elseif ( ! empty( $lead['stale'] ) ) {
			$link = $manage ? ' <a href="' . esc_url( SettingsPage::url() ) . '">' . esc_html__( 'Open the list of forms', 'logicoo-form-quiz-survey-metrics' ) . '</a>' : '';
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Lead figures were counted with a previous rule. Use "Rebuild metrics" for this form in the list of forms.', 'logicoo-form-quiz-survey-metrics' ) . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link costruito sopra con esc_url ed esc_html.
		}
	}

	/**
	 * Schede del report: collegamenti (funzionano senza JavaScript), la scheda aperta con `aria-current`.
	 *
	 * @param array<string, mixed> $request Vista.
	 * @param string               $tab     Scheda aperta.
	 * @return void
	 */
	private static function tabs( array $request, string $tab ): void {
		$tabs = array(
			'quiz'   => __( 'Quiz results', 'logicoo-form-quiz-survey-metrics' ),
			'survey' => __( 'Answers', 'logicoo-form-quiz-survey-metrics' ),
		);

		echo '<nav class="nav-tab-wrapper lfqsm-tabs lfqsm-noprint" aria-label="' . esc_attr__( 'Report sections', 'logicoo-form-quiz-survey-metrics' ) . '">';
		foreach ( $tabs as $key => $label ) {
			$url = SettingsPage::url( ReportRequest::to_query( array( 'tab' => $key ) + $request ) );
			echo '<a href="' . esc_url( $url ) . '" class="nav-tab' . ( $key === $tab ? ' nav-tab-active" aria-current="page' : '' ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Scheda "Quiz results" (M6c): avvisi (QM-140, quiz spento, fatti contati con un altro quiz), opzioni della vista,
	 * periodo, cifre (`QuizView`) e spiegazione.
	 *
	 * @param array<string, mixed> $request Vista.
	 * @param int                  $form_id Id del form.
	 * @param array<string, mixed> $state   `FormState::get()`.
	 * @param bool                 $manage  L'utente può ricostruire.
	 * @return void
	 */
	private static function quiz( array $request, int $form_id, array $state, bool $manage ): void {
		$report = QuizReport::build(
			$form_id,
			array(
				'period'  => $request['period'],
				'from'    => $request['from'],
				'to'      => $request['to'],
				'compare' => $request['compare'],
			)
		);
		$rule   = LeadRule::of( $form_id );
		$status = (array) $report['status'];
		$link   = $manage ? ' <a href="' . esc_url( SettingsPage::url() ) . '">' . esc_html__( 'Open the list of forms', 'logicoo-form-quiz-survey-metrics' ) . '</a>' : '';

		self::status( $status, $manage );

		if ( ! QuizReader::available() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Quiz results need Quizzes & Scoring 1.1.0 or later, active on this site. Until then, the figures below are the ones already counted, with the IDs of scales and outcomes instead of their names, and new entries are counted without quiz details.', 'logicoo-form-quiz-survey-metrics' ) . '</p></div>';
		} elseif ( empty( $report['available'] ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The quiz is turned off for this form: these are the results of earlier attempts.', 'logicoo-form-quiz-survey-metrics' ) . '</p></div>';
		}

		if ( QuizReader::available() && ! in_array( $status['code'] ?? '', array( 'running', 'pending' ), true ) && QuizReader::hash( QuizReader::definition( $form_id ) ) !== (string) $state['quiz_hash'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The quiz changed after these figures were counted (Quizzes & Scoring turned on or off, or another main or scoring scale): use "Rebuild metrics" for this form to count them again.', 'logicoo-form-quiz-survey-metrics' ) . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link costruito sopra con esc_url ed esc_html.
		}

		if ( null !== $rule ) {
			self::lead_notices( SurveyReport::lead_state( array(), $rule, $state ), $manage );
		}

		self::controls( $request, (array) $report['period'], 'quiz' );
		self::quiz_period( $report );
		echo QuizView::glossary( (array) $report['thresholds'], null !== $rule ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- QuizView applica l'escaping a ogni valore.
		echo QuizView::render( $report, $request, null !== $rule ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- QuizView applica l'escaping a ogni valore.
	}

	/**
	 * Periodo e periodo di confronto della scheda del quiz.
	 *
	 * @param array<string, mixed> $report `QuizReport::build()`.
	 * @return void
	 */
	private static function quiz_period( array $report ): void {
		$period = (array) $report['period'];
		$lines  = array(
			'all' === $period['key']
				? __( 'Period: all time.', 'logicoo-form-quiz-survey-metrics' )
				/* translators: 1: first day, 2: last day. */
				: sprintf( __( 'Period: %1$s – %2$s.', 'logicoo-form-quiz-survey-metrics' ), self::day( (string) $period['from'] ), self::day( (string) $period['to'] ) ),
		);

		if ( is_array( $report['previous'] ) && is_array( $report['summary']['previous'] ?? null ) ) {
			$before  = (int) $report['summary']['previous']['attempts'];
			$lines[] = sprintf(
				/* translators: 1: first day, 2: last day, 3: number of attempts. */
				_n( 'Compared with %1$s – %2$s (%3$s attempt).', 'Compared with %1$s – %2$s (%3$s attempts).', $before, 'logicoo-form-quiz-survey-metrics' ),
				self::day( (string) $report['previous']['from'] ),
				self::day( (string) $report['previous']['to'] ),
				number_format_i18n( $before )
			);
		}

		echo '<div class="lfqsm-summary"><p>' . implode( '<br>', array_map( 'esc_html', $lines ) ) . '</p></div>';
	}

	/**
	 * Spiegazione delle cifre (QM-102), chiusa all'inizio; si apre senza JavaScript.
	 *
	 * @param bool $leads Il form ha una regola di lead: spiegazione delle cifre dei lead.
	 * @param bool $nps   Il report ha una domanda NPS: voce del Net Promoter Score.
	 * @return void
	 */
	private static function glossary( bool $leads, bool $nps = false ): void {
		$terms = array(
			__( 'Entries counted', 'logicoo-form-quiz-survey-metrics' )         => __( 'Completed entries of the period. Entries waiting for a payment or cancelled are not counted; deleted entries leave the results at once.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Answered', 'logicoo-form-quiz-survey-metrics' )                => __( 'Respondents who saw the question and answered it. Percentages are calculated on this number.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Left it blank', 'logicoo-form-quiz-survey-metrics' )           => __( 'Respondents who saw the question and did not answer it.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Did not see it', 'logicoo-form-quiz-survey-metrics' )          => __( 'Entries without the question: hidden by a condition, on a skipped page, or added to the form later.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Margin of error (95%)', 'logicoo-form-quiz-survey-metrics' )   => __( 'The range where the real percentage most likely lies (Wilson interval). It narrows as answers grow.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Small sample', 'logicoo-form-quiz-survey-metrics' )            => __( 'Fewer than 30 answers: a few more responses can change the percentages a lot.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Change', 'logicoo-form-quiz-survey-metrics' )                  => __( 'Difference with the previous period, in percentage points (pts) for options and in rating points for averages.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Removed option, other value', 'logicoo-form-quiz-survey-metrics' ) => __( 'Answers to options deleted from the form, and values that match no option (for example imported entries). A renamed option keeps its answers and shows its earlier labels.', 'logicoo-form-quiz-survey-metrics' ),
		);

		if ( $nps ) {
			$terms[ __( 'Net Promoter Score (NPS)', 'logicoo-form-quiz-survey-metrics' ) ] = __( 'Promoters (scores 9 and 10) minus detractors (0 to 6), as a share of everyone who answered: from −100 (all detractors) to +100 (all promoters). Passives (7 and 8) count only in the total. Its margin of error and its change are in points.', 'logicoo-form-quiz-survey-metrics' );
		}

		if ( $leads ) {
			$terms[ __( 'Completions, leads, conversion rate', 'logicoo-form-quiz-survey-metrics' ) ] = __( 'Completions are the entries counted. Leads are the completions that match the lead rule of the form; the conversion rate is leads divided by completions.', 'logicoo-form-quiz-survey-metrics' );
			$terms[ __( 'Became leads', 'logicoo-form-quiz-survey-metrics' ) ]                        = __( 'For each option, the share of the respondents who chose it and are leads. Compare it with the overall rate under the table: an option well above it brings more leads.', 'logicoo-form-quiz-survey-metrics' );
		}

		echo '<details class="lfqsm-help"><summary>' . esc_html__( 'How to read these results', 'logicoo-form-quiz-survey-metrics' ) . '</summary><dl>';
		foreach ( $terms as $term => $text ) {
			echo '<dt>' . esc_html( $term ) . '</dt><dd>' . esc_html( $text ) . '</dd>';
		}
		echo '</dl></details>';
	}

	/**
	 * Domande nascoste dal gestore (QM-017, M9a): elencate, con il rimando al riquadro del form dove si rimostrano.
	 *
	 * @param array<int, array<string, string>> $questions Domande nascoste (`SurveyReport::compute()`).
	 * @param int                               $form_id   Id del form.
	 * @return void
	 */
	private static function hidden( array $questions, int $form_id ): void {
		if ( array() === $questions ) {
			return;
		}

		$edit = current_user_can( 'edit_post', $form_id ) ? get_edit_post_link( $form_id, 'raw' ) : '';

		echo '<h2>' . esc_html__( 'Hidden from this report', 'logicoo-form-quiz-survey-metrics' ) . '</h2>';
		echo '<p>' . esc_html__( 'These questions keep their data: show them again in the "Quiz & survey metrics" box of the form and their figures come back at once.', 'logicoo-form-quiz-survey-metrics' );
		if ( is_string( $edit ) && '' !== $edit ) {
			echo ' <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit the form', 'logicoo-form-quiz-survey-metrics' ) . '</a>';
		}
		echo '</p><ul class="lfqsm-not-analysed">';
		foreach ( $questions as $question ) {
			$label = '' !== trim( (string) $question['label'] ) ? (string) $question['label'] : (string) $question['id'];
			$group = trim( (string) ( $question['group_label'] ?? '' ) );
			/* translators: 1: repeating group label, 2: field label. */
			echo '<li>' . esc_html( '' === $group ? $label : sprintf( __( '%1$s — %2$s', 'logicoo-form-quiz-survey-metrics' ), $group, $label ) ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Campi che questa versione non analizza (QM-010).
	 *
	 * @param array<int, array<string, string>> $fields Campi.
	 * @return void
	 */
	private static function not_analysed( array $fields ): void {
		if ( array() === $fields ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Not analyzed in this version', 'logicoo-form-quiz-survey-metrics' ) . '</h2>';
		echo '<p>' . esc_html__( 'Text, numbers, dates and other free answers are not summarized here; read them in Entries.', 'logicoo-form-quiz-survey-metrics' ) . '</p><ul class="lfqsm-not-analysed">';
		foreach ( $fields as $field ) {
			$label = '' !== trim( (string) $field['label'] ) ? (string) $field['label'] : (string) $field['id'];
			$group = trim( (string) ( $field['group_label'] ?? '' ) );
			/* translators: 1: repeating group label, 2: field label. */
			echo '<li>' . esc_html( '' === $group ? $label : sprintf( __( '%1$s — %2$s', 'logicoo-form-quiz-survey-metrics' ), $group, $label ) ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Giorno locale `Y-m-d` nel formato del sito.
	 *
	 * @param string $day Giorno.
	 * @return string
	 */
	private static function day( string $day ): string {
		try {
			return (string) wp_date( (string) get_option( 'date_format' ), ( new \DateTimeImmutable( $day . ' 12:00:00', wp_timezone() ) )->getTimestamp() );
		} catch ( \Exception $e ) {
			return $day;
		}
	}

	/**
	 * Data UTC nel formato e nel fuso del sito (solo il giorno).
	 *
	 * @param string $utc Data `Y-m-d H:i:s` UTC.
	 * @return string
	 */
	private static function utc_day( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );

		return false === $time ? '' : (string) wp_date( (string) get_option( 'date_format' ), $time );
	}
}
