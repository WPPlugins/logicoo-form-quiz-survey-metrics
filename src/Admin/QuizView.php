<?php
/**
 * HTML della scheda "Quiz" del report.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scheda "Quiz" (M6c, QM-050…054, QM-032 per esiti e fasce): riepilogo, distribuzione dei punteggi per scala, esiti e
 * profili, fasce con la conversione, domande con quelle da rivedere in cima. Dati di `Reports\QuizReport`. Come
 * `ReportView`: grafici `aria-hidden` con la tabella come alternativa, il colore non porta mai da solo un significato,
 * stringhe già sottoposte a escaping, nessuna lettura di WordPress (si prova con i test unitari).
 */
final class QuizView {

	/**
	 * Tutta la scheda, dopo avvisi e opzioni della vista (scritti da `ReportPage`).
	 *
	 * @param array<string, mixed> $report  `QuizReport::build()`.
	 * @param array<string, mixed> $request Vista (`ReportRequest::parse()`).
	 * @param bool                 $leads   Il form ha una regola di lead.
	 * @return string
	 */
	public static function render( array $report, array $request, bool $leads ): string {
		$total = (int) $report['attempts']['total'];

		if ( 0 === $total ) {
			$all = 'all' === ( $report['period']['key'] ?? 'all' );

			return '<p class="lfqsm-empty">' . esc_html( $all ? __( 'No quiz attempts yet: results appear after the first submission of the quiz.', 'logicoo-form-quiz-survey-metrics' ) : __( 'No quiz attempts in this period. Choose a longer period or "All time".', 'logicoo-form-quiz-survey-metrics' ) ) . '</p>';
		}

		$main = self::main_name( $report );
		$html = self::summary( $report, $request, $leads, $main );

		foreach ( (array) $report['scales'] as $index => $scale ) {
			$html .= self::scale( $scale, $index + 1 );
		}

		$html .= self::bands( (array) $report['bands'], $request, $leads, $main );

		foreach ( (array) $report['outcomes'] as $index => $group ) {
			$html .= self::outcomes( $group, $request, $leads, $index + 1 );
		}

		return $html . self::questions( $report );
	}

	/**
	 * Riepilogo (QM-050): tentativi, media e mediana della scala principale, promossi, lead, periodo precedente.
	 *
	 * @param array<string, mixed> $report  Report.
	 * @param array<string, mixed> $request Vista.
	 * @param bool                 $leads   Cifre dei lead.
	 * @param string               $main    Nome della scala principale.
	 * @return string
	 */
	private static function summary( array $report, array $request, bool $leads, string $main ): string {
		$s       = (array) $report['summary'];
		$percent = 'percent' === $s['unit'];
		$tiles   = array(
			__( 'Attempts', 'logicoo-form-quiz-survey-metrics' ) => esc_html( number_format_i18n( (int) $s['attempts'] ) ),
		);

		if ( null !== $s['points']['mean'] || null !== $s['percent']['mean'] ) {
			$tiles[ __( 'Average score', 'logicoo-form-quiz-survey-metrics' ) ] = esc_html( self::pair( $s, 'mean', $percent ) );
			$tiles[ __( 'Median score', 'logicoo-form-quiz-survey-metrics' ) ]  = esc_html( self::pair( $s, 'median', $percent ) );
		}

		if ( (int) $s['with_pass'] > 0 ) {
			$tiles[ __( 'Passed', 'logicoo-form-quiz-survey-metrics' ) ] = esc_html(
				sprintf(
					/* translators: 1: percentage, 2: attempts passed, 3: attempts with a pass or fail result. */
					__( '%1$s (%2$s of %3$s)', 'logicoo-form-quiz-survey-metrics' ),
					ReportView::percent( $s['pass_rate'] ),
					number_format_i18n( (int) $s['passed'] ),
					number_format_i18n( (int) $s['with_pass'] )
				)
			);

			if ( ! empty( $request['ci'] ) && is_array( $s['pass_ci'] ) ) {
				$tiles[ __( 'Passed: margin of error (95%)', 'logicoo-form-quiz-survey-metrics' ) ] = esc_html( self::interval( $s['pass_ci'] ) );
			}
		}

		if ( $leads ) {
			$tiles[ __( 'Leads', 'logicoo-form-quiz-survey-metrics' ) ] = esc_html( self::count_rate( (int) $s['leads'], $s['lead_rate'] ) );

			if ( (int) $s['passed'] > 0 ) {
				$tiles[ __( 'Leads among those who passed', 'logicoo-form-quiz-survey-metrics' ) ] = esc_html( self::count_rate( (int) $s['passed_leads'], $s['passed_lead_rate'] ) );
			}
			if ( (int) $s['failed'] > 0 ) {
				$tiles[ __( 'Leads among those who failed', 'logicoo-form-quiz-survey-metrics' ) ] = esc_html( self::count_rate( (int) $s['failed_leads'], $s['failed_lead_rate'] ) );
			}
		}

		if ( is_array( $s['previous'] ?? null ) ) {
			$tiles[ __( 'Previous period', 'logicoo-form-quiz-survey-metrics' ) ] = self::previous( $s, $percent, $leads );
		}

		$html  = '<section class="lfqsm-quiz-summary" aria-labelledby="lfqsm-quiz-title"><h2 id="lfqsm-quiz-title">' . esc_html__( 'Quiz summary', 'logicoo-form-quiz-survey-metrics' ) . '</h2>';
		$html .= '' === $main ? '' : '<p class="lfqsm-question__meta">' . esc_html(
			sprintf(
				/* translators: %s: name of the main scale of the quiz. */
				$percent ? __( 'Scores of the main scale, %s, as a percentage of the maximum.', 'logicoo-form-quiz-survey-metrics' ) : __( 'Scores of the main scale, %s, in points (percentage of the maximum in brackets).', 'logicoo-form-quiz-survey-metrics' ),
				$main
			)
		) . '</p>';
		$html .= '<dl class="lfqsm-kpis">';
		foreach ( $tiles as $term => $value ) {
			$html .= '<div class="lfqsm-kpi"><dt>' . esc_html( $term ) . '</dt><dd>' . $value . '</dd></div>';
		}
		$html .= '</dl>';

		$html .= self::data_note( (array) $report['attempts'] );
		$html .= self::sample_note( (int) $s['attempts'] );

		return $html . '</section>';
	}

	/**
	 * Cifre del periodo precedente con le variazioni.
	 *
	 * @param array<string, mixed> $s       Riepilogo.
	 * @param bool                 $percent Scala in percentuale.
	 * @param bool                 $leads   Cifre dei lead.
	 * @return string HTML.
	 */
	private static function previous( array $s, bool $percent, bool $leads ): string {
		$p = (array) $s['previous'];

		if ( 0 === (int) $p['attempts'] ) {
			return esc_html__( 'No attempts', 'logicoo-form-quiz-survey-metrics' );
		}

		/* translators: %s: number of attempts. */
		$parts = array( esc_html( sprintf( _n( '%s attempt', '%s attempts', (int) $p['attempts'], 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( (int) $p['attempts'] ) ) ) );

		if ( null !== ( $percent ? $p['percent']['mean'] : $p['points']['mean'] ) ) {
			$parts[] = sprintf(
				/* translators: 1: average score, 2: change. */
				esc_html__( 'average %1$s %2$s', 'logicoo-form-quiz-survey-metrics' ),
				esc_html( $percent ? ReportView::percent( (float) $p['percent']['mean'] ) : self::number( (float) $p['points']['mean'] ) ),
				$percent ? ReportView::delta( $s['delta_mean_pct'], true ) : ReportView::delta( $s['delta_mean'], false )
			);
		}

		if ( (int) $p['with_pass'] > 0 ) {
			/* translators: 1: percentage passed, 2: change. */
			$parts[] = sprintf( esc_html__( 'passed %1$s %2$s', 'logicoo-form-quiz-survey-metrics' ), esc_html( ReportView::percent( $p['pass_rate'] ) ), ReportView::delta( $s['delta_pass_rate'], true ) );
		}

		if ( $leads ) {
			/* translators: 1: conversion rate, 2: change. */
			$parts[] = sprintf( esc_html__( 'leads %1$s %2$s', 'logicoo-form-quiz-survey-metrics' ), esc_html( ReportView::percent( $p['lead_rate'] ) ), ReportView::delta( $s['delta_lead_rate'], true ) );
		}

		return implode( '<br>', $parts );
	}

	/**
	 * Media o mediana nell'unità della scala principale (in punti con la percentuale fra parentesi).
	 *
	 * @param array<string, mixed> $s       Riepilogo.
	 * @param string               $key     `mean` o `median`.
	 * @param bool                 $percent Scala in percentuale.
	 * @return string
	 */
	private static function pair( array $s, string $key, bool $percent ): string {
		$pct = $s['percent'][ $key ];
		$pts = $s['points'][ $key ];

		if ( $percent || null === $pts ) {
			return ReportView::percent( null === $pct ? null : (float) $pct );
		}

		/* translators: %s: score in points. */
		$text = sprintf( _n( '%s point', '%s points', (int) ( 1.0 === (float) $pts ), 'logicoo-form-quiz-survey-metrics' ), self::number( (float) $pts ) );

		return null === $pct ? $text : $text . ' (' . ReportView::percent( (float) $pct ) . ')';
	}

	/**
	 * Tentativi coi dati del quiz incompleti (QM-054).
	 *
	 * @param array<string, int> $attempts Conteggi per stato dei dati.
	 * @return string
	 */
	private static function data_note( array $attempts ): string {
		$incomplete = (int) $attempts['truncated'] + (int) $attempts['missing'] + (int) $attempts['unknown_version'];

		if ( 0 === $incomplete ) {
			return '';
		}

		return '<p class="lfqsm-note">' . esc_html(
			sprintf(
				/* translators: %s: number of attempts. */
				_n( '%s attempt has incomplete answer details (cut short, missing, or in a format this version cannot read): scores and outcomes count, but its answers to single questions may be missing below.', '%s attempts have incomplete answer details (cut short, missing, or in a format this version cannot read): scores and outcomes count, but their answers to single questions may be missing below.', $incomplete, 'logicoo-form-quiz-survey-metrics' ),
				number_format_i18n( $incomplete )
			)
		) . '</p>';
	}

	/**
	 * Nota del campione piccolo (soglia `small` di D11, `Stats::THRESHOLDS`).
	 *
	 * @param int $n Tentativi.
	 * @return string
	 */
	private static function sample_note( int $n ): string {
		if ( $n >= 30 ) {
			return '';
		}

		/* translators: %s: number of attempts. */
		return '<p class="lfqsm-sample lfqsm-sample--small"><strong>' . esc_html( sprintf( _n( 'Small sample (%s attempt):', 'Small sample (%s attempts):', $n, 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( $n ) ) ) . '</strong> ' . esc_html__( 'averages and percentages can change a lot with a few more attempts.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
	}

	/**
	 * Distribuzione dei punteggi di una scala: media, mediana, istogramma e tabella.
	 *
	 * @param array<string, mixed> $scale Scala (`QuizReport::scales()`).
	 * @param int                  $index Posizione (id dell'intestazione).
	 * @return string
	 */
	private static function scale( array $scale, int $index ): string {
		$percent = 'percent' === $scale['unit'];
		$stats   = $percent ? $scale['percent'] : $scale['points'];
		$bins    = (array) $scale['histogram'];
		$heading = 'lfqsm-scale-' . $index;
		$total   = array_sum( array_column( $bins, 'count' ) );

		if ( 0 === $total ) {
			return '';
		}

		/* translators: %s: scale name. */
		$html  = '<section class="lfqsm-question"><h2 id="' . esc_attr( $heading ) . '">' . esc_html( sprintf( __( 'Score distribution: %s', 'logicoo-form-quiz-survey-metrics' ), (string) $scale['name'] ) ) . '</h2>';
		$html .= empty( $scale['removed'] ) ? '' : '<p class="lfqsm-question__meta">' . esc_html__( 'This scale is no longer in the quiz: its scores stay in the report.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';

		if ( null !== $stats['mean'] ) {
			$html .= '<p class="lfqsm-leader">' . sprintf(
				/* translators: 1: average score, 2: median score, 3: number of attempts. */
				esc_html__( 'Average: %1$s · Median: %2$s · %3$s with a score', 'logicoo-form-quiz-survey-metrics' ),
				'<strong>' . esc_html( $percent ? ReportView::percent( (float) $stats['mean'] ) : self::number( (float) $stats['mean'] ) ) . '</strong>',
				'<strong>' . esc_html( $percent ? ReportView::percent( (float) $stats['median'] ) : self::number( (float) $stats['median'] ) ) . '</strong>',
				esc_html( number_format_i18n( (int) $stats['count'] ) )
			) . '</p>';
		}

		$items = array();
		foreach ( $bins as $bin ) {
			$items[] = array(
				'value' => self::short( (float) $bin['from'], $percent ),
				'count' => (int) $bin['count'],
			);
		}

		$html .= '<div class="lfqsm-chart lfqsm-chart--histogram">' . Charts::histogram( $items );
		$html .= self::table_open( $heading, sprintf( /* translators: %s: scale name. */ __( 'Score distribution: %s', 'logicoo-form-quiz-survey-metrics' ), (string) $scale['name'] ) );
		$html .= '<th scope="col">' . esc_html( $percent ? __( 'Score (%)', 'logicoo-form-quiz-survey-metrics' ) : __( 'Score (points)', 'logicoo-form-quiz-survey-metrics' ) ) . '</th>';
		$html .= '<th scope="col" class="num">' . esc_html__( 'Attempts', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="lfqsm-table__pct">' . esc_html__( '% of attempts with a score', 'logicoo-form-quiz-survey-metrics' ) . '</th></tr></thead><tbody>';

		$last = count( $bins ) - 1;
		foreach ( array_values( $bins ) as $i => $bin ) {
			$share = 100.0 * (int) $bin['count'] / $total;
			$html .= '<tr><th scope="row">' . esc_html( self::bin_label( (float) $bin['from'], (float) $bin['to'], $percent, $i === $last ) ) . '</th>';
			$html .= '<td class="num">' . esc_html( number_format_i18n( (int) $bin['count'] ) ) . '</td>';
			$html .= '<td class="lfqsm-table__pct">' . Charts::bar( $share ) . '<span class="lfqsm-pct">' . esc_html( ReportView::percent( $share ) ) . '</span></td></tr>';
		}

		return $html . '</tbody></table></div></div></section>';
	}

	/**
	 * Fasce della scala principale con le fasce attuali (QM-032, decisione 2 della M6).
	 *
	 * @param array<string, mixed> $bands   `QuizReport::bands()`.
	 * @param array<string, mixed> $request Vista.
	 * @param bool                 $leads   Colonna dei lead.
	 * @param string               $main    Nome della scala principale.
	 * @return string
	 */
	private static function bands( array $bands, array $request, bool $leads, string $main ): string {
		$rows = (array) ( $bands['rows'] ?? array() );

		if ( array() === $rows || 0 === (int) $bands['scored'] ) {
			return '';
		}

		$percent = 'percent' === $bands['unit'];
		$ci      = $leads && ! empty( $request['ci'] );
		$heading = 'lfqsm-bands';
		/* translators: %s: name of the main scale. */
		$title = '' === $main ? __( 'Score bands', 'logicoo-form-quiz-survey-metrics' ) : sprintf( __( 'Score bands: %s', 'logicoo-form-quiz-survey-metrics' ), $main );

		$html  = '<section class="lfqsm-question"><h2 id="' . $heading . '">' . esc_html( $title ) . '</h2>';
		$html .= '<p class="lfqsm-question__meta">' . esc_html__( 'Every attempt is placed in the bands the quiz has today, from its score: a band changed later applies to earlier attempts too.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		$html .= '<div class="lfqsm-chart">' . self::table_open( $heading, $title );
		$html .= '<th scope="col">' . esc_html( $percent ? __( 'Score (%)', 'logicoo-form-quiz-survey-metrics' ) : __( 'Score (points)', 'logicoo-form-quiz-survey-metrics' ) ) . '</th>';
		$html .= '<th scope="col">' . esc_html__( 'Outcome', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="num">' . esc_html__( 'Attempts', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="lfqsm-table__pct">' . esc_html__( '% of attempts with a score', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		if ( $leads ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Became leads', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		if ( $ci ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Leads: margin of error (95%)', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$html .= '<tr><th scope="row">' . esc_html( self::band_label( $row['from'], $row['to'], $percent ) ) . '</th>';
			$html .= '<td>' . esc_html( '' === (string) $row['label'] ? '—' : (string) $row['label'] ) . '</td>';
			$html .= '<td class="num">' . esc_html( number_format_i18n( (int) $row['count'] ) ) . '</td>';
			$html .= '<td class="lfqsm-table__pct">' . Charts::bar( $row['percent'] ) . '<span class="lfqsm-pct">' . esc_html( ReportView::percent( $row['percent'] ) ) . '</span></td>';
			if ( $leads ) {
				$html .= '<td class="num">' . esc_html( ReportView::became( $row ) ) . '</td>';
			}
			if ( $ci ) {
				$html .= '<td class="num">' . esc_html( self::interval( $row['lead_ci'] ) ) . '</td>';
			}
			$html .= '</tr>';
		}

		$html .= '</tbody></table></div></div>';

		if ( (int) ( $bands['below'] ?? 0 ) > 0 ) {
			/* translators: %s: number of attempts. */
			$html .= '<p class="lfqsm-note">' . esc_html( sprintf( _n( '%s attempt scored below the first band.', '%s attempts scored below the first band.', (int) $bands['below'], 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( (int) $bands['below'] ) ) ) . '</p>';
		}

		return $html . '</section>';
	}

	/**
	 * Esiti o profili di una scala (QM-050, QM-032).
	 *
	 * @param array<string, mixed> $group   Gruppo (`QuizReport::outcomes()`).
	 * @param array<string, mixed> $request Vista.
	 * @param bool                 $leads   Colonna dei lead.
	 * @param int                  $index   Posizione (id dell'intestazione).
	 * @return string
	 */
	private static function outcomes( array $group, array $request, bool $leads, int $index ): string {
		$rows = (array) $group['rows'];

		if ( array() === $rows ) {
			return '';
		}

		$profile = 'profile' === $group['kind'];
		$ci      = ! empty( $request['ci'] );
		$heading = 'lfqsm-outcomes-' . $index;
		$title   = $profile
			/* translators: %s: scale name. */
			? sprintf( __( 'Profiles: %s', 'logicoo-form-quiz-survey-metrics' ), (string) $group['scale_name'] )
			/* translators: %s: scale name. */
			: sprintf( __( 'Outcomes: %s', 'logicoo-form-quiz-survey-metrics' ), (string) $group['scale_name'] );

		$html  = '<section class="lfqsm-question"><h2 id="' . esc_attr( $heading ) . '">' . esc_html( $title ) . '</h2>';
		$html .= '<div class="lfqsm-chart">' . self::table_open( $heading, $title );
		$html .= '<th scope="col">' . esc_html( $profile ? __( 'Profile', 'logicoo-form-quiz-survey-metrics' ) : __( 'Outcome', 'logicoo-form-quiz-survey-metrics' ) ) . '</th>';
		$html .= '<th scope="col" class="num">' . esc_html__( 'Attempts', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="lfqsm-table__pct">' . esc_html__( '% of attempts', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		if ( $ci ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Margin of error (95%)', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		if ( $leads ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Became leads', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$label = '' !== trim( (string) $row['label'] ) ? (string) $row['label'] : (string) $row['id'];
			$html .= '<tr' . ( empty( $row['removed'] ) ? '' : ' class="lfqsm-row--removed"' ) . '><th scope="row">' . esc_html( $label );
			if ( 'passed' === $row['status'] ) {
				$html .= ' <span class="lfqsm-tag">' . esc_html__( 'pass', 'logicoo-form-quiz-survey-metrics' ) . '</span>';
			} elseif ( 'failed' === $row['status'] ) {
				$html .= ' <span class="lfqsm-tag">' . esc_html__( 'fail', 'logicoo-form-quiz-survey-metrics' ) . '</span>';
			}
			if ( ! empty( $row['removed'] ) ) {
				$html .= ' <span class="lfqsm-tag">' . esc_html( $profile ? __( 'removed profile', 'logicoo-form-quiz-survey-metrics' ) : __( 'removed outcome', 'logicoo-form-quiz-survey-metrics' ) ) . '</span>';
			}
			$html .= '</th><td class="num">' . esc_html( number_format_i18n( (int) $row['count'] ) ) . '</td>';
			$html .= '<td class="lfqsm-table__pct">' . Charts::bar( $row['percent'], $ci ? $row['ci'] : null ) . '<span class="lfqsm-pct">' . esc_html( ReportView::percent( $row['percent'] ) ) . '</span></td>';
			if ( $ci ) {
				$html .= '<td class="num">' . esc_html( self::interval( $row['ci'] ) ) . '</td>';
			}
			if ( $leads ) {
				$html .= '<td class="num">' . esc_html( ReportView::became( $row ) ) . '</td>';
			}
			$html .= '</tr>';
		}

		$html .= '</tbody></table></div></div>';

		if ( ! empty( $group['ties'] ) ) {
			$html .= '<p class="lfqsm-note">' . esc_html( $profile ? __( 'A tie gives an attempt more than one profile: percentages can add up to more than 100%.', 'logicoo-form-quiz-survey-metrics' ) : __( 'A tie gives an attempt more than one outcome: percentages can add up to more than 100%.', 'logicoo-form-quiz-survey-metrics' ) ) . '</p>';
		}
		if ( (int) $group['none'] > 0 ) {
			$html .= '<p class="lfqsm-note">' . esc_html(
				sprintf(
					/* translators: %s: number of attempts. */
					$profile ? _n( '%s attempt has no profile on this scale.', '%s attempts have no profile on this scale.', (int) $group['none'], 'logicoo-form-quiz-survey-metrics' ) : _n( '%s attempt has no outcome on this scale.', '%s attempts have no outcome on this scale.', (int) $group['none'], 'logicoo-form-quiz-survey-metrics' ),
					number_format_i18n( (int) $group['none'] )
				)
			) . '</p>';
		}

		return $html . '</section>';
	}

	/**
	 * Domande (QM-051…054): quelle da rivedere in cima (QM-053), poi le altre nell'ordine del form.
	 *
	 * @param array<string, mixed> $report Report.
	 * @return string
	 */
	public static function questions( array $report ): string {
		$questions = (array) $report['questions'];

		if ( array() === $questions ) {
			return '';
		}

		$keys    = array_flip( (array) $report['problems'] );
		$min     = (int) $report['thresholds']['min_attempts'];
		$first   = array();
		$rest    = array();
		$missing = false;

		foreach ( $questions as $q ) {
			$key = $q['id'] . '|' . $q['bank_id'];
			if ( isset( $keys[ $key ] ) ) {
				$first[ $keys[ $key ] ] = $q;
			} else {
				$rest[] = $q;
			}
			$missing = $missing || (int) $q['not_recorded'] > 0;
		}

		ksort( $first );

		$html  = '<section class="lfqsm-question lfqsm-question--items"><h2 id="lfqsm-items">' . esc_html__( 'Questions', 'logicoo-form-quiz-survey-metrics' ) . '</h2>';
		$html .= self::problems( $first );
		$html .= '<div class="lfqsm-chart">' . self::table_open( 'lfqsm-items', __( 'Questions', 'logicoo-form-quiz-survey-metrics' ) );
		$html .= '<th scope="col">' . esc_html__( 'Question', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="num">' . esc_html__( 'Answered', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="lfqsm-table__pct">' . esc_html__( 'Correct', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="num">' . esc_html__( 'Partly correct', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="num">' . esc_html__( 'Wrong', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col">' . esc_html__( 'Difficulty', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col">' . esc_html__( 'Discrimination', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col">' . esc_html__( 'Most common wrong answer', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="num">' . esc_html__( 'Not shown', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		if ( $missing ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Not recorded', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		foreach ( array_merge( array_values( $first ), $rest ) as $q ) {
			$html .= self::question_row( $q, $missing );
		}

		$html .= '</tbody></table></div></div>';
		/* translators: %s: minimum number of answers. */
		$html .= '<p class="lfqsm-note">' . esc_html( sprintf( __( 'Difficulty and discrimination labels appear from %s answers to a question; partly correct answers count as half.', 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( $min ) ) ) . '</p>';

		return $html . '</section>';
	}

	/**
	 * Riquadro delle domande da rivedere (QM-053).
	 *
	 * @param array<int, array<string, mixed>> $problems Domande, dalla più negativa.
	 * @return string
	 */
	private static function problems( array $problems ): string {
		if ( array() === $problems ) {
			return '';
		}

		$html  = '<div class="lfqsm-problems"><h3>' . esc_html__( 'Questions to review', 'logicoo-form-quiz-survey-metrics' ) . '</h3>';
		$html .= '<p>' . esc_html__( 'Respondents who did well on the rest of the quiz got these questions wrong more often than the others: check the correct answer, the points and the wording. They are first in the table.', 'logicoo-form-quiz-survey-metrics' ) . '</p><ul>';
		foreach ( $problems as $q ) {
			/* translators: 1: question, 2: discrimination index (negative number). */
			$html .= '<li>' . esc_html( sprintf( __( '%1$s (discrimination %2$s)', 'logicoo-form-quiz-survey-metrics' ), self::title( $q ), self::index( (float) $q['discrimination'] ) ) ) . '</li>';
		}

		return $html . '</ul></div>';
	}

	/**
	 * Riga di una domanda.
	 *
	 * @param array<string, mixed> $q       Domanda.
	 * @param bool                 $missing Colonna "Not recorded".
	 * @return string
	 */
	private static function question_row( array $q, bool $missing ): string {
		$review = 'negative' === $q['discrimination_tag'];
		$html   = '<tr' . ( $review ? ' class="lfqsm-row--review"' : '' ) . '><th scope="row">' . esc_html( self::title( $q ) );

		if ( $review ) {
			$html .= ' <span class="lfqsm-tag lfqsm-tag--review">' . esc_html__( 'to review', 'logicoo-form-quiz-survey-metrics' ) . '</span>';
		}
		if ( (int) $q['bank_id'] > 0 ) {
			$html .= ' <span class="lfqsm-tag">' . esc_html__( 'question bank', 'logicoo-form-quiz-survey-metrics' ) . '</span>';
			if ( ! empty( $q['removed'] ) ) {
				$html .= ' <span class="lfqsm-tag">' . esc_html__( 'no longer in the form', 'logicoo-form-quiz-survey-metrics' ) . '</span>';
			}
		}
		if ( 0 === (int) $q['scored'] && (int) $q['unscored'] > 0 ) {
			$html .= '<br><span class="lfqsm-previous">' . esc_html__( 'Not scored: no correct answer is set.', 'logicoo-form-quiz-survey-metrics' ) . '</span>';
		}

		$html .= '</th><td class="num">' . esc_html( number_format_i18n( (int) $q['scored'] ) ) . '</td>';
		$html .= '<td class="lfqsm-table__pct">' . Charts::bar( $q['correct_pct'] ) . '<span class="lfqsm-pct">' . esc_html( ReportView::percent( $q['correct_pct'] ) ) . '</span></td>';
		$html .= '<td class="num">' . esc_html( self::count_pct( (int) $q['partial'], $q['partial_pct'] ) ) . '</td>';
		$html .= '<td class="num">' . esc_html( self::count_pct( (int) $q['wrong'], $q['wrong_pct'] ) ) . '</td>';
		$html .= '<td>' . esc_html( self::difficulty( $q ) ) . '</td>';
		$html .= '<td>' . esc_html( self::discrimination( $q ) ) . '</td>';
		$html .= '<td>' . esc_html( self::distractor( $q['distractor'] ) ) . '</td>';
		$html .= '<td class="num">' . esc_html( number_format_i18n( (int) $q['not_shown'] ) ) . '</td>';
		if ( $missing ) {
			$html .= '<td class="num">' . esc_html( number_format_i18n( (int) $q['not_recorded'] ) ) . '</td>';
		}

		return $html . '</tr>';
	}

	/**
	 * Titolo di una domanda: testo della domanda della banca, "Gruppo — Domanda", o un nome con l'id.
	 *
	 * @param array<string, mixed> $q Domanda.
	 * @return string
	 */
	public static function title( array $q ): string {
		if ( (int) $q['bank_id'] > 0 ) {
			// Testo di oggi dalla banca; senza (Quizzes spento) l'etichetta del form, che per un riferimento risolto è
			// lo stesso testo; `false`: domanda cancellata.
			$text  = $q['bank_text'] ?? null;
			$label = is_string( $text ) && '' !== trim( $text ) ? $text : ( empty( $q['removed'] ) ? trim( (string) $q['label'] ) : '' );
			if ( '' === $label ) {
				$label = false === $text
					/* translators: %s: question ID in the question bank. */
					? sprintf( __( 'Question #%s of the question bank (deleted)', 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( (int) $q['bank_id'] ) )
					/* translators: %s: question ID in the question bank. */
					: sprintf( __( 'Question #%s of the question bank', 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( (int) $q['bank_id'] ) );
			}
		} elseif ( ! empty( $q['removed'] ) ) {
			/* translators: %s: field ID. */
			return sprintf( __( 'Removed question (field %s)', 'logicoo-form-quiz-survey-metrics' ), (string) $q['id'] );
		} else {
			$label = trim( (string) $q['label'] );
			/* translators: %s: field ID. */
			$label = '' === $label ? sprintf( __( 'Question %s', 'logicoo-form-quiz-survey-metrics' ), (string) $q['id'] ) : $label;
		}

		$group = trim( (string) $q['group_label'] );

		/* translators: 1: repeating group label, 2: question label. */
		return '' === $group ? $label : sprintf( __( '%1$s — %2$s', 'logicoo-form-quiz-survey-metrics' ), $group, $label );
	}

	/**
	 * Difficoltà: indice e etichetta.
	 *
	 * @param array<string, mixed> $q Domanda.
	 * @return string
	 */
	private static function difficulty( array $q ): string {
		if ( null === $q['difficulty'] ) {
			return '—';
		}

		$labels = array(
			'hard' => __( 'hard', 'logicoo-form-quiz-survey-metrics' ),
			'easy' => __( 'easy', 'logicoo-form-quiz-survey-metrics' ),
			'ok'   => __( 'medium', 'logicoo-form-quiz-survey-metrics' ),
		);
		$value  = number_format_i18n( (float) $q['difficulty'], 2 );

		/* translators: 1: difficulty index, 2: label. */
		return isset( $labels[ $q['difficulty_tag'] ] ) ? sprintf( __( '%1$s, %2$s', 'logicoo-form-quiz-survey-metrics' ), $value, $labels[ $q['difficulty_tag'] ] ) : $value;
	}

	/**
	 * Discriminazione: indice e etichetta, o perché manca.
	 *
	 * @param array<string, mixed> $q Domanda.
	 * @return string
	 */
	private static function discrimination( array $q ): string {
		$tag = (string) $q['discrimination_tag'];

		if ( '' === $tag ) {
			return __( '— (too few answers)', 'logicoo-form-quiz-survey-metrics' );
		}
		if ( 'same' === $tag ) {
			return __( 'not measurable: same result for everyone', 'logicoo-form-quiz-survey-metrics' );
		}

		$labels = array(
			'negative' => __( 'negative', 'logicoo-form-quiz-survey-metrics' ),
			'weak'     => __( 'weak', 'logicoo-form-quiz-survey-metrics' ),
			'fair'     => __( 'fair', 'logicoo-form-quiz-survey-metrics' ),
			'good'     => __( 'good', 'logicoo-form-quiz-survey-metrics' ),
		);

		/* translators: 1: discrimination index, 2: label. */
		return sprintf( __( '%1$s, %2$s', 'logicoo-form-quiz-survey-metrics' ), self::index( (float) $q['discrimination'] ), $labels[ $tag ] ?? $tag );
	}

	/**
	 * Risposta sbagliata più scelta (QM-051).
	 *
	 * @param array<string, mixed>|null $d Distrattore.
	 * @return string
	 */
	private static function distractor( ?array $d ): string {
		if ( null === $d ) {
			return '—';
		}

		$label = '' !== trim( (string) $d['label'] ) ? (string) $d['label'] : __( '(removed option)', 'logicoo-form-quiz-survey-metrics' );
		/* translators: 1: option label, 2: percentage of the wrong answers. */
		$text = sprintf( __( '%1$s (%2$s of wrong answers)', 'logicoo-form-quiz-survey-metrics' ), $label, ReportView::percent( $d['of_wrong'] ) );

		return empty( $d['tied'] ) ? $text : $text . ' ' . __( '— tied with another option', 'logicoo-form-quiz-survey-metrics' );
	}

	/**
	 * Spiegazione delle cifre della scheda (QM-102), con le soglie in uso.
	 *
	 * @param array<string, float|int> $t     Soglie (`lfqsm_item_analysis`).
	 * @param bool                     $leads Cifre dei lead.
	 * @return string
	 */
	public static function glossary( array $t, bool $leads ): string {
		$terms = array(
			__( 'Attempts', 'logicoo-form-quiz-survey-metrics' )                 => __( 'Completed entries of the quiz in the period. Entries waiting for a payment or cancelled are not counted.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Passed', 'logicoo-form-quiz-survey-metrics' )                   => __( 'Attempts whose outcome is marked as a pass, out of those with a pass or fail outcome.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Score bands', 'logicoo-form-quiz-survey-metrics' )              => __( 'The bands of the main scale as they are now, applied to the score of every attempt. The outcomes table shows instead the outcome each attempt received when it was submitted.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Difficulty', 'logicoo-form-quiz-survey-metrics' )               => sprintf(
				/* translators: 1: threshold for hard questions, 2: threshold for easy questions. */
				__( 'Share of correct answers, from 0 to 1, with partly correct answers as half. Hard below %1$s, easy above %2$s.', 'logicoo-form-quiz-survey-metrics' ),
				number_format_i18n( (float) $t['hard'], 2 ),
				number_format_i18n( (float) $t['easy'], 2 )
			),
			__( 'Discrimination', 'logicoo-form-quiz-survey-metrics' )           => sprintf(
				/* translators: 1: threshold for weak, 2: threshold for good. */
				__( 'How well the question separates strong and weak respondents: the correlation between the answer to this question and the score on the rest of the quiz, from -1 to 1. Negative means that strong respondents get it wrong more often: check it. Weak below %1$s, good from %2$s.', 'logicoo-form-quiz-survey-metrics' ),
				number_format_i18n( (float) $t['weak'], 2 ),
				number_format_i18n( (float) $t['good'], 2 )
			),
			__( 'Most common wrong answer', 'logicoo-form-quiz-survey-metrics' ) => __( 'The wrong option chosen most often, for single-choice questions. A wrong option chosen very often may be ambiguous.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Not shown', 'logicoo-form-quiz-survey-metrics' )                => __( 'Attempts without the question: hidden by a condition, left out by a random selection, or added to the quiz later.', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Not recorded', 'logicoo-form-quiz-survey-metrics' )             => __( 'Attempts whose answer details are incomplete and do not include the question. For questions from the question bank or removed from the form it is an upper limit.', 'logicoo-form-quiz-survey-metrics' ),
		);

		if ( $leads ) {
			$terms[ __( 'Became leads', 'logicoo-form-quiz-survey-metrics' ) ] = __( 'For each outcome or band, the share of its attempts that match the lead rule of the form.', 'logicoo-form-quiz-survey-metrics' );
		}

		$html = '<details class="lfqsm-help"><summary>' . esc_html__( 'How to read these results', 'logicoo-form-quiz-survey-metrics' ) . '</summary><dl>';
		foreach ( $terms as $term => $text ) {
			$html .= '<dt>' . esc_html( $term ) . '</dt><dd>' . esc_html( $text ) . '</dd>';
		}

		return $html . '</dl></details>';
	}

	/**
	 * Apertura di una tabella in una regione scorrevole col nome della sezione, fino alla riga d'intestazione aperta.
	 *
	 * @param string $heading Id dell'intestazione.
	 * @param string $caption Didascalia (per gli screen reader).
	 * @return string
	 */
	private static function table_open( string $heading, string $caption ): string {
		return '<div class="lfqsm-table-region" role="region" tabindex="0" aria-labelledby="' . esc_attr( $heading ) . '"><table class="widefat lfqsm-table"><caption class="screen-reader-text">' . esc_html( $caption ) . '</caption><thead><tr>';
	}

	/**
	 * Nome della scala principale, '' se non c'è.
	 *
	 * @param array<string, mixed> $report Report.
	 * @return string
	 */
	private static function main_name( array $report ): string {
		foreach ( (array) $report['scales'] as $scale ) {
			if ( $scale['id'] === $report['main_scale'] ) {
				return (string) $scale['name'];
			}
		}

		return (string) $report['main_scale'];
	}

	/**
	 * Etichetta di una classe dell'istogramma.
	 *
	 * @param float $from    Inizio (compreso).
	 * @param float $to      Fine (esclusa, tranne nell'ultima classe).
	 * @param bool  $percent Percentuale.
	 * @param bool  $last    Ultima classe.
	 * @return string
	 */
	private static function bin_label( float $from, float $to, bool $percent, bool $last ): string {
		if ( $from === $to ) {
			return self::value( $from, $percent );
		}

		return $last
			/* translators: 1: lower score, 2: upper score. */
			? sprintf( __( '%1$s to %2$s', 'logicoo-form-quiz-survey-metrics' ), self::value( $from, $percent ), self::value( $to, $percent ) )
			/* translators: 1: lower score, 2: upper score (not included). */
			: sprintf( __( '%1$s to under %2$s', 'logicoo-form-quiz-survey-metrics' ), self::value( $from, $percent ), self::value( $to, $percent ) );
	}

	/**
	 * Etichetta di una fascia.
	 *
	 * @param float|null $from    Soglia (`null` = dal minimo).
	 * @param float|null $to      Soglia della fascia successiva (`null` = fino al massimo).
	 * @param bool       $percent Percentuale.
	 * @return string
	 */
	private static function band_label( $from, $to, bool $percent ): string {
		if ( null === $from && null === $to ) {
			return __( 'Any score', 'logicoo-form-quiz-survey-metrics' );
		}
		if ( null === $from ) {
			/* translators: %s: score. */
			return sprintf( __( 'Under %s', 'logicoo-form-quiz-survey-metrics' ), self::value( (float) $to, $percent ) );
		}
		if ( null === $to ) {
			/* translators: %s: score. */
			return sprintf( __( '%s and above', 'logicoo-form-quiz-survey-metrics' ), self::value( (float) $from, $percent ) );
		}

		/* translators: 1: lower score, 2: upper score (not included). */
		return sprintf( __( '%1$s to under %2$s', 'logicoo-form-quiz-survey-metrics' ), self::value( (float) $from, $percent ), self::value( (float) $to, $percent ) );
	}

	/**
	 * Valore di un punteggio: percentuale o numero.
	 *
	 * @param float $value   Valore.
	 * @param bool  $percent Percentuale.
	 * @return string
	 */
	private static function value( float $value, bool $percent ): string {
		/* translators: %s: percentage number. */
		return $percent ? sprintf( __( '%s%%', 'logicoo-form-quiz-survey-metrics' ), self::number( $value ) ) : self::number( $value );
	}

	/**
	 * Etichetta breve sotto una colonna dell'istogramma.
	 *
	 * @param float $value   Valore.
	 * @param bool  $percent Percentuale.
	 * @return string
	 */
	private static function short( float $value, bool $percent ): string {
		return self::number( $value ) . ( $percent ? '%' : '' );
	}

	/**
	 * Numero con al più due decimali, senza zeri inutili.
	 *
	 * @param float $value Valore.
	 * @return string
	 */
	private static function number( float $value ): string {
		$value = round( $value, 2 );
		$dec   = round( $value ) === $value ? 0 : ( round( $value, 1 ) === $value ? 1 : 2 );

		return number_format_i18n( $value, $dec );
	}

	/**
	 * Indice da -1 a 1 con due decimali e il segno meno tipografico.
	 *
	 * @param float $value Valore.
	 * @return string
	 */
	private static function index( float $value ): string {
		$text = number_format_i18n( abs( $value ), 2 );

		return $value < 0 && '0.00' !== number_format( abs( $value ), 2 ) ? '−' . $text : $text;
	}

	/**
	 * Numero e percentuale: "12 (40.0%)".
	 *
	 * @param int        $count   Numero.
	 * @param float|null $percent Percentuale.
	 * @return string
	 */
	private static function count_pct( int $count, ?float $percent ): string {
		/* translators: 1: number, 2: percentage. */
		return null === $percent ? number_format_i18n( $count ) : sprintf( __( '%1$s (%2$s)', 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( $count ), ReportView::percent( $percent ) );
	}

	/**
	 * Numero e quota: "12 (40.0%)" con la percentuale prima, come "Became leads".
	 *
	 * @param int        $count Numero.
	 * @param float|null $rate  Percentuale.
	 * @return string
	 */
	private static function count_rate( int $count, ?float $rate ): string {
		/* translators: 1: percentage, 2: number. */
		return null === $rate ? '—' : sprintf( __( '%1$s (%2$s)', 'logicoo-form-quiz-survey-metrics' ), ReportView::percent( $rate ), number_format_i18n( $count ) );
	}

	/**
	 * Intervallo di confidenza.
	 *
	 * @param array{low: float, high: float}|null $ci Intervallo.
	 * @return string
	 */
	private static function interval( ?array $ci ): string {
		/* translators: 1: lower bound, 2: upper bound (percentages). */
		return null === $ci ? '—' : sprintf( __( '%1$s–%2$s%%', 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( $ci['low'], 1 ), number_format_i18n( $ci['high'], 1 ) );
	}
}
