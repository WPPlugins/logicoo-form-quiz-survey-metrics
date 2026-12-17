<?php
/**
 * CSV degli aggregati della vista corrente (QM-015, M9c, `ARCHITECTURE.md` §5.14).
 *
 * Un file per la scheda aperta ("Answers" o "Quiz results") con periodo, confronto, margine d'errore e righe contate
 * della vista, calcolato dagli stessi report della pagina (`SurveyReport::build()`, `QuizReport::build()`, con la
 * stessa cache): nessuna lettura delle risposte, domande nascoste fuori. Righe "lunghe" (una per cifra) sotto alcune
 * righe di contesto, così il file si filtra e si riassume in un foglio di calcolo. Formato come il CSV delle risposte
 * del core: `;`, UTF-8 con BOM, numeri col separatore decimale del sito e senza separatore delle migliaia, apostrofo
 * davanti ai valori che un foglio di calcolo leggerebbe come formula.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Admin;

use LogicooForm\Support\Capabilities;
use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;
use LogicooFormQuizSurveyMetrics\Fields\NpsValue;
use LogicooFormQuizSurveyMetrics\Form\FormState;
use LogicooFormQuizSurveyMetrics\Form\LeadRule;
use LogicooFormQuizSurveyMetrics\Indexing\QuizReader;
use LogicooFormQuizSurveyMetrics\Reports\QuizReport;
use LogicooFormQuizSurveyMetrics\Reports\SurveyReport;
use LogicooFormQuizSurveyMetrics\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Esportazione CSV del report di un form.
 */
final class ReportCsv {

	public const ACTION = 'lfqsm_csv';

	/**
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'download' ) );
	}

	/**
	 * Nonce di un form: vale solo per il form del link.
	 *
	 * @param int $form_id Id del form.
	 * @return string
	 */
	private static function nonce_action( int $form_id ): string {
		return self::ACTION . '_' . $form_id;
	}

	/**
	 * Indirizzo del download per la vista applicata.
	 *
	 * @param array<string, mixed> $request Vista (`ReportRequest::parse()`).
	 * @param string               $tab     'survey' o 'quiz'.
	 * @return string
	 */
	public static function url( array $request, string $tab ): string {
		$query = array( 'action' => self::ACTION ) + ReportRequest::to_query( array( 'tab' => $tab ) + $request );

		return wp_nonce_url( add_query_arg( $query, admin_url( 'admin-post.php' ) ), self::nonce_action( (int) $request['form'] ) );
	}

	/**
	 * Download (`admin-post.php`): capability del report, nonce del form, poi la vista, ripulita nella stessa istruzione
	 * che la legge. Prima del nonce si legge solo il numero del form, che fa parte della sua azione.
	 *
	 * @return void
	 */
	public static function download(): void {
		if ( ! current_user_can( SettingsPage::view_capability( Capabilities::required() ) ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see these results.', 'logicoo-form-quiz-survey-metrics' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- serve a comporre l'azione del nonce, verificato nella riga dopo.
		$form_id = isset( $_GET['form'] ) ? absint( wp_unslash( $_GET['form'] ) ) : 0;

		check_admin_referer( self::nonce_action( $form_id ) );

		$request = array_merge( ReportRequest::parse( map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ) ), array( 'form' => $form_id ) );

		if ( $form_id <= 0 || ! Settings::get()['enabled'] || 'logicoo_form_form' !== get_post_type( $form_id ) || ! MetricsFeature::is_active( $form_id ) ) {
			wp_die( esc_html__( 'This form does not exist or does not use metrics.', 'logicoo-form-quiz-survey-metrics' ), 404 );
		}

		$quiz = null !== QuizReader::definition( $form_id ) || '' !== (string) FormState::get( $form_id )['quiz_hash'];
		$tab  = $quiz && 'survey' !== $request['tab'] ? 'quiz' : 'survey';
		$args = array(
			'period'  => $request['period'],
			'from'    => $request['from'],
			'to'      => $request['to'],
			'compare' => $request['compare'],
		);
		// `get_the_title()` dà entità HTML (`&#8217;`): nel file va il testo. La protezione contro le formule viene dopo (`cell()`).
		$title = html_entity_decode( SettingsPage::form_title( $form_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$now   = (string) wp_date( 'Y-m-d H:i' );
		$rule  = null !== LeadRule::of( $form_id );
		$rows  = 'quiz' === $tab
			? self::quiz_rows( QuizReport::build( $form_id, $args ), $request, $title, $rule, $now )
			: self::survey_rows( SurveyReport::build( $form_id, $args ), $request, $title, $now );

		self::send( $rows, sprintf( 'metrics-form-%d-%s-%s.csv', $form_id, 'quiz' === $tab ? 'quiz' : 'answers', (string) wp_date( 'Y-m-d' ) ) );
		exit;
	}

	/**
	 * Scrive il file: intestazioni HTTP del CSV delle risposte del core, BOM, `;`, nessun carattere di escape (un
	 * valore con `\` resta intatto).
	 *
	 * @param array<int, array<int, string>> $rows     Righe.
	 * @param string                         $filename Nome del file.
	 * @return void
	 */
	private static function send( array $rows, string $filename ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: default-src 'none'" );
		header( 'Referrer-Policy: no-referrer' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flusso diretto verso l'output HTTP (download), non un file su disco: `WP_Filesystem` non si applica.
		fwrite( $out, chr( 0xEF ) . chr( 0xBB ) . chr( 0xBF ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- flusso diretto verso l'output HTTP.
		foreach ( $rows as $row ) {
			fputcsv( $out, array_map( array( self::class, 'cell' ), $row ), ';', '"', '' );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- flusso aperto sopra.
	}

	/**
	 * Protezione contro le formule, come il CSV delle risposte del core: apostrofo davanti a un valore che inizia con
	 * `=`, `+`, `-`, `@`, TAB o CR, tranne i numeri (anche col segno e col separatore decimale) e i numeri di telefono.
	 *
	 * @param string $value Valore.
	 * @return string
	 */
	public static function cell( string $value ): string {
		if ( '' === $value || ! in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return $value;
		}

		if ( 1 === preg_match( '/^[+-]?[0-9]+(?:[.,][0-9]+)*$/', $value ) || 1 === preg_match( '/^\+(?=(?:\D*\d){6})[0-9 ().-]+$/', $value ) ) {
			return $value;
		}

		return "'" . $value;
	}

	/**
	 * Numero col separatore decimale del sito e senza separatore delle migliaia (un foglio di calcolo con la stessa
	 * lingua lo legge come numero); vuoto senza valore.
	 *
	 * @param float|int|null $value    Valore.
	 * @param int            $decimals Decimali.
	 * @return string
	 */
	public static function number( $value, int $decimals = 1 ): string {
		if ( null === $value || ! is_numeric( $value ) ) {
			return '';
		}

		global $wp_locale;
		$point = isset( $wp_locale->number_format['decimal_point'] ) && '' !== (string) $wp_locale->number_format['decimal_point'] ? (string) $wp_locale->number_format['decimal_point'] : '.';

		return number_format( (float) $value, $decimals, $point, '' );
	}

	/**
	 * Righe di contesto comuni: form, scheda, periodo, confronto, data dell'esportazione.
	 *
	 * @param array<string, mixed> $report Report.
	 * @param string               $title  Titolo del form.
	 * @param int                  $form   Id del form.
	 * @param string               $tab    Nome della scheda.
	 * @param string               $count  Etichetta del numero di risposte o tentativi.
	 * @param int                  $total  Risposte o tentativi del periodo.
	 * @param int|null             $before Risposte o tentativi del periodo precedente.
	 * @param string               $now    Data e ora dell'esportazione.
	 * @return array<int, array<int, string>>
	 */
	private static function context( array $report, string $title, int $form, string $tab, string $count, int $total, ?int $before, string $now ): array {
		$period = (array) $report['period'];
		$rows   = array(
			/* translators: 1: form title, 2: form ID. */
			array( __( 'Form', 'logicoo-form-quiz-survey-metrics' ), sprintf( __( '%1$s (ID %2$d)', 'logicoo-form-quiz-survey-metrics' ), $title, $form ) ),
			array( __( 'Report', 'logicoo-form-quiz-survey-metrics' ), $tab ),
			array( __( 'Period', 'logicoo-form-quiz-survey-metrics' ), 'all' === ( $period['key'] ?? '' ) ? __( 'All time', 'logicoo-form-quiz-survey-metrics' ) : (string) $period['from'] . ' – ' . (string) $period['to'] ),
			array( $count, (string) $total ),
		);

		if ( is_array( $report['previous'] ?? null ) && null !== $before ) {
			/* translators: 1: first day, 2: last day, 3: number of entries or attempts. */
			$rows[] = array( __( 'Compared with', 'logicoo-form-quiz-survey-metrics' ), sprintf( __( '%1$s – %2$s (%3$s)', 'logicoo-form-quiz-survey-metrics' ), (string) $report['previous']['from'], (string) $report['previous']['to'], (string) $before ) );
		}

		$rows[] = array( __( 'Exported', 'logicoo-form-quiz-survey-metrics' ), $now );

		return $rows;
	}

	/**
	 * Righe della scheda "Answers": contesto, cifre dei lead, poi una riga per cifra di ogni domanda visibile.
	 *
	 * @param array<string, mixed> $report  `SurveyReport::build()`.
	 * @param array<string, mixed> $request Vista.
	 * @param string               $title   Titolo del form.
	 * @param string               $now     Data e ora dell'esportazione.
	 * @return array<int, array<int, string>>
	 */
	public static function survey_rows( array $report, array $request, string $title, string $now ): array {
		$lead    = (array) $report['lead'];
		$leads   = ! empty( $lead['rule'] );
		$compare = is_array( $report['previous'] ?? null );
		$ci      = ! empty( $request['ci'] );
		$rows    = self::context( $report, $title, (int) $request['form'], __( 'Answers', 'logicoo-form-quiz-survey-metrics' ), __( 'Entries', 'logicoo-form-quiz-survey-metrics' ), (int) $report['coverage']['entries'], $compare ? (int) $report['previous']['entries'] : null, $now );

		if ( $leads ) {
			$rows[] = array( __( 'Completions', 'logicoo-form-quiz-survey-metrics' ), (string) (int) $lead['completions'] );
			$rows[] = array( __( 'Leads', 'logicoo-form-quiz-survey-metrics' ), (string) (int) $lead['leads'] );
			$rows[] = array( __( 'Conversion rate (%)', 'logicoo-form-quiz-survey-metrics' ), self::number( $lead['rate'] ) );
			if ( $ci && is_array( $lead['ci'] ?? null ) ) {
				$rows[] = array( __( 'Conversion rate: margin of error (95%)', 'logicoo-form-quiz-survey-metrics' ), self::number( $lead['ci']['low'] ) . ' – ' . self::number( $lead['ci']['high'] ) );
			}
			if ( null !== ( $lead['previous_completions'] ?? null ) ) {
				$rows[] = array( __( 'Previous conversion rate (%)', 'logicoo-form-quiz-survey-metrics' ), self::number( $lead['previous_rate'] ) );
			}
		}

		$hidden = array_map( array( ReportView::class, 'title' ), (array) ( $report['hidden'] ?? array() ) );
		if ( array() !== $hidden ) {
			$rows[] = array( __( 'Hidden from this report', 'logicoo-form-quiz-survey-metrics' ), implode( '; ', $hidden ) );
		}

		$columns = array(
			'question'  => __( 'Question', 'logicoo-form-quiz-survey-metrics' ),
			'statement' => __( 'Statement', 'logicoo-form-quiz-survey-metrics' ),
			'answer'    => __( 'Answer', 'logicoo-form-quiz-survey-metrics' ),
			'kind'      => __( 'Kind', 'logicoo-form-quiz-survey-metrics' ),
			'value'     => __( 'Value', 'logicoo-form-quiz-survey-metrics' ),
			'count'     => __( 'Count', 'logicoo-form-quiz-survey-metrics' ),
			'percent'   => __( 'Percent', 'logicoo-form-quiz-survey-metrics' ),
			'base'      => __( 'Base', 'logicoo-form-quiz-survey-metrics' ),
			'counted'   => __( 'Counted as', 'logicoo-form-quiz-survey-metrics' ),
			'share'     => __( 'Share of all choices (%)', 'logicoo-form-quiz-survey-metrics' ),
		);
		if ( $ci ) {
			$columns['ci_low']  = __( 'Margin of error (95%): low', 'logicoo-form-quiz-survey-metrics' );
			$columns['ci_high'] = __( 'Margin of error (95%): high', 'logicoo-form-quiz-survey-metrics' );
		}
		if ( $compare ) {
			$columns['prev_value']   = __( 'Previous value', 'logicoo-form-quiz-survey-metrics' );
			$columns['prev_count']   = __( 'Previous count', 'logicoo-form-quiz-survey-metrics' );
			$columns['prev_percent'] = __( 'Previous percent', 'logicoo-form-quiz-survey-metrics' );
			$columns['change']       = __( 'Change', 'logicoo-form-quiz-survey-metrics' );
		}
		if ( $leads ) {
			$columns['leads']     = __( 'Leads', 'logicoo-form-quiz-survey-metrics' );
			$columns['lead_rate'] = __( 'Became leads (%)', 'logicoo-form-quiz-survey-metrics' );
		}

		$rows[] = array();
		$rows[] = array_values( $columns );

		foreach ( (array) $report['questions'] as $question ) {
			foreach ( self::question_items( (array) $question, $request, $leads ) as $item ) {
				$rows[] = self::line( $columns, $item );
			}
		}

		return $rows;
	}

	/**
	 * Cifre di una domanda come righe con chiavi di colonna.
	 *
	 * @param array<string, mixed> $question Domanda o blocco della Likert.
	 * @param array<string, mixed> $request  Vista.
	 * @param bool                 $leads    Il form ha una regola di lead.
	 * @return array<int, array<string, string>>
	 */
	private static function question_items( array $question, array $request, bool $leads ): array {
		$title = ReportView::title( $question );
		$items = array();
		$stat  = __( 'statistic', 'logicoo-form-quiz-survey-metrics' );

		if ( 'likert' === $question['kind'] ) {
			$grades = array_map( 'strval', (array) $question['grades'] );
			foreach ( (array) $question['statements'] as $statement ) {
				$stats    = (array) $statement['likert_stats'];
				$text     = ReportView::statement( (array) $statement );
				$base     = (string) (int) $statement['base'];
				$items[]  = array(
					'statement' => $text,
					'answer'    => __( 'Answers', 'logicoo-form-quiz-survey-metrics' ),
					'kind'      => $stat,
					'value'     => $base,
				);
				$items[]  = array(
					'statement'  => $text,
					'answer'     => __( 'Average', 'logicoo-form-quiz-survey-metrics' ),
					'kind'       => $stat,
					'value'      => self::number( $stats['mean'], 2 ),
					'prev_value' => self::number( $stats['previous_mean'] ?? null, 2 ),
					'change'     => self::number( $stats['delta_mean'] ?? null, 2 ),
				);
				$items[]  = array(
					'statement' => $text,
					'answer'    => __( 'Median', 'logicoo-form-quiz-survey-metrics' ),
					'kind'      => $stat,
					'value'     => self::number( $stats['median'], 1 ),
				);
				$position = 0;
				foreach ( (array) $statement['options'] as $option ) {
					if ( 'option' !== $option['kind'] ) {
						continue;
					}
					/* translators: 1: choice of the Likert scale, 2: its position on the scale. */
					$label   = sprintf( __( '%1$s (%2$s)', 'logicoo-form-quiz-survey-metrics' ), $grades[ $position ] ?? (string) $option['label'], (string) ( $position + 1 ) );
					$items[] = array(
						'statement' => $text,
						'answer'    => $label,
						'kind'      => __( 'choice', 'logicoo-form-quiz-survey-metrics' ),
						'count'     => (string) (int) $option['count'],
						'percent'   => self::number( $option['percent'] ),
						'base'      => $base,
					) + self::lead_cells( $option, $leads );
					++$position;
				}
				if ( (int) $stats['other'] > 0 ) {
					$items[] = array(
						'statement' => $text,
						'answer'    => __( 'Other values', 'logicoo-form-quiz-survey-metrics' ),
						'kind'      => $stat,
						'count'     => (string) (int) $stats['other'],
					);
				}
			}

			return self::with_question( $items, $title );
		}

		$counts  = (array) $question['counts'];
		$rows    = 'rows' === $question['counting'] && 'number' !== $question['kind'];
		$counted = $rows ? __( 'rows', 'logicoo-form-quiz-survey-metrics' ) : __( 'respondents', 'logicoo-form-quiz-survey-metrics' );
		$base    = (string) (int) $question['base'];

		$items[] = array(
			'answer' => __( 'Respondents who answered', 'logicoo-form-quiz-survey-metrics' ),
			'kind'   => $stat,
			'value'  => (string) (int) $counts['valid'],
		);
		$items[] = array(
			'answer' => __( 'Left it blank', 'logicoo-form-quiz-survey-metrics' ),
			'kind'   => $stat,
			'value'  => (string) (int) $counts['unanswered'],
		);
		$items[] = array(
			'answer' => __( 'Did not see it', 'logicoo-form-quiz-survey-metrics' ),
			'kind'   => $stat,
			'value'  => (string) (int) $counts['not_shown'],
		);
		if ( $rows ) {
			$items[] = array(
				'answer' => __( 'Answered rows', 'logicoo-form-quiz-survey-metrics' ),
				'kind'   => $stat,
				'value'  => (string) (int) $counts['valid_rows'],
			);
		}
		if ( $leads && (int) $question['base'] > 0 ) {
			$items[] = array(
				'answer' => $rows ? __( 'Answered rows that belong to leads (%)', 'logicoo-form-quiz-survey-metrics' ) : __( 'Respondents who are leads (%)', 'logicoo-form-quiz-survey-metrics' ),
				'kind'   => $stat,
				'value'  => self::number( $counts['lead_rate'] ?? null ),
			);
		}

		if ( 'number' === $question['kind'] ) {
			$numbers = (array) $question['numbers'];
			if ( isset( $question['nps'] ) && is_array( $question['nps'] ) && (int) $question['nps']['count'] > 0 ) {
				$nps  = (array) $question['nps'];
				$item = array(
					'answer'     => __( 'Net Promoter Score', 'logicoo-form-quiz-survey-metrics' ),
					'kind'       => $stat,
					'value'      => self::number( $nps['score'], 0 ),
					'prev_value' => self::number( $nps['previous_score'] ?? null, 0 ),
					'change'     => self::number( $nps['delta'] ?? null, 0 ),
				);
				if ( ! empty( $request['ci'] ) && null !== ( $nps['margin'] ?? null ) ) {
					$item['ci_low']  = self::number( (float) $nps['score'] - (float) $nps['margin'], 0 );
					$item['ci_high'] = self::number( (float) $nps['score'] + (float) $nps['margin'], 0 );
				}
				$items[] = $item;
				$names   = array(
					'detractors' => __( 'Detractors', 'logicoo-form-quiz-survey-metrics' ),
					'passives'   => __( 'Passives', 'logicoo-form-quiz-survey-metrics' ),
					'promoters'  => __( 'Promoters', 'logicoo-form-quiz-survey-metrics' ),
				);
				foreach ( (array) $nps['categories'] as $category ) {
					$items[] = array(
						/* translators: 1: Net Promoter Score category, 2: lowest score, 3: highest score. */
						'answer'  => sprintf( __( '%1$s (%2$d–%3$d)', 'logicoo-form-quiz-survey-metrics' ), $names[ (string) $category['key'] ] ?? (string) $category['key'], (int) $category['from'], (int) $category['to'] ),
						'kind'    => __( 'NPS category', 'logicoo-form-quiz-survey-metrics' ),
						'count'   => (string) (int) $category['count'],
						'percent' => self::number( $category['percent'] ),
						'base'    => (string) (int) $nps['count'],
					) + self::lead_cells( (array) $category, $leads );
				}
			}
			$items[]  = array(
				'answer'     => __( 'Average', 'logicoo-form-quiz-survey-metrics' ),
				'kind'       => $stat,
				'value'      => self::number( $numbers['mean'], 2 ),
				'prev_value' => self::number( $numbers['previous_mean'] ?? null, 2 ),
				'change'     => self::number( $numbers['delta_mean'] ?? null, 2 ),
			);
			$items[]  = array(
				'answer' => __( 'Median', 'logicoo-form-quiz-survey-metrics' ),
				'kind'   => $stat,
				'value'  => self::number( $numbers['median'], 1 ),
			);
			$nps_type = NpsValue::TYPE === ( $question['type'] ?? '' );
			foreach ( (array) $numbers['distribution'] as $value ) {
				$items[] = array(
					'answer'  => (string) $value['value'],
					'kind'    => $nps_type ? __( 'score', 'logicoo-form-quiz-survey-metrics' ) : __( 'rating', 'logicoo-form-quiz-survey-metrics' ),
					'count'   => (string) (int) $value['count'],
					'percent' => self::number( $value['percent'] ),
					'base'    => $base,
				) + self::lead_cells( (array) $value, $leads );
			}

			return self::with_question( $items, $title, $counted );
		}

		$over = ! empty( $question['multiple'] ) || ( ! $rows && '' !== trim( (string) $question['group_label'] ) );
		foreach ( ReportView::sorted( (array) ( $question['options'] ?? array() ), (string) $request['sort'] ) as $option ) {
			$kind = (string) $option['kind'];
			if ( ! empty( $question['removed'] ) && 'removed' === $kind ) {
				$kind = 'option';
			}
			$item = array(
				'answer'  => ReportView::plain_label( (array) $option ),
				'kind'    => 'removed' === $kind ? __( 'removed option', 'logicoo-form-quiz-survey-metrics' ) : ( 'other' === $kind ? __( 'other value', 'logicoo-form-quiz-survey-metrics' ) : __( 'option', 'logicoo-form-quiz-survey-metrics' ) ),
				'count'   => (string) (int) $option['count'],
				'percent' => self::number( $option['percent'] ),
				'base'    => $base,
				'share'   => $over ? self::number( $option['share'] ?? null ) : '',
			);
			if ( ! empty( $request['ci'] ) && is_array( $option['ci'] ?? null ) ) {
				$item['ci_low']  = self::number( $option['ci']['low'] );
				$item['ci_high'] = self::number( $option['ci']['high'] );
			}
			if ( array_key_exists( 'previous_percent', $option ) && null !== $option['previous_percent'] ) {
				$item['prev_count']   = (string) (int) $option['previous_count'];
				$item['prev_percent'] = self::number( $option['previous_percent'] );
				$item['change']       = self::number( $option['delta'] ?? null );
			}
			$items[] = $item + self::lead_cells( (array) $option, $leads );
		}

		return self::with_question( $items, $title, $counted );
	}

	/**
	 * Lead e quota di lead di una riga (QM-032), solo con una regola.
	 *
	 * @param array<string, mixed> $row   Riga con `leads`, `lead_rate`.
	 * @param bool                 $leads Il form ha una regola di lead.
	 * @return array<string, string>
	 */
	private static function lead_cells( array $row, bool $leads ): array {
		if ( ! $leads || null === ( $row['lead_rate'] ?? null ) ) {
			return array();
		}

		return array(
			'leads'     => (string) (int) $row['leads'],
			'lead_rate' => self::number( $row['lead_rate'] ),
		);
	}

	/**
	 * Aggiunge titolo della domanda e modo di contare a ogni riga.
	 *
	 * @param array<int, array<string, string>> $items   Righe.
	 * @param string                            $title   Titolo.
	 * @param string                            $counted Modo di contare ('' per la Likert).
	 * @return array<int, array<string, string>>
	 */
	private static function with_question( array $items, string $title, string $counted = '' ): array {
		foreach ( $items as $index => $item ) {
			$items[ $index ] = array( 'question' => $title ) + $item + ( '' !== $counted && isset( $item['count'] ) ? array( 'counted' => $counted ) : array() );
		}

		return $items;
	}

	/**
	 * Una riga nell'ordine delle colonne; le celle di colonne assenti (margine, confronto, lead) si perdono.
	 *
	 * @param array<string, string> $columns Colonne.
	 * @param array<string, string> $item    Celle.
	 * @return array<int, string>
	 */
	private static function line( array $columns, array $item ): array {
		$line = array();
		foreach ( array_keys( $columns ) as $key ) {
			$line[] = (string) ( $item[ $key ] ?? '' );
		}

		return $line;
	}

	/**
	 * Righe della scheda "Quiz results": riepilogo, distribuzione dei punteggi, fasce, esiti e profili, domande.
	 *
	 * @param array<string, mixed> $report  `QuizReport::build()`.
	 * @param array<string, mixed> $request Vista.
	 * @param string               $title   Titolo del form.
	 * @param bool                 $leads   Il form ha una regola di lead.
	 * @param string               $now     Data e ora dell'esportazione.
	 * @return array<int, array<int, string>>
	 */
	public static function quiz_rows( array $report, array $request, string $title, bool $leads, string $now ): array {
		$s       = (array) $report['summary'];
		$compare = is_array( $report['previous'] ?? null ) && is_array( $s['previous'] ?? null );
		$ci      = ! empty( $request['ci'] );
		$rows    = self::context( $report, $title, (int) $request['form'], __( 'Quiz results', 'logicoo-form-quiz-survey-metrics' ), __( 'Attempts', 'logicoo-form-quiz-survey-metrics' ), (int) $report['attempts']['total'], $compare ? (int) $s['previous']['attempts'] : null, $now );

		$columns = array(
			'section' => __( 'Section', 'logicoo-form-quiz-survey-metrics' ),
			'item'    => __( 'Item', 'logicoo-form-quiz-survey-metrics' ),
			'answer'  => __( 'Answer', 'logicoo-form-quiz-survey-metrics' ),
			'value'   => __( 'Value', 'logicoo-form-quiz-survey-metrics' ),
			'count'   => __( 'Count', 'logicoo-form-quiz-survey-metrics' ),
			'percent' => __( 'Percent', 'logicoo-form-quiz-survey-metrics' ),
			'base'    => __( 'Base', 'logicoo-form-quiz-survey-metrics' ),
			'note'    => __( 'Note', 'logicoo-form-quiz-survey-metrics' ),
		);
		if ( $ci ) {
			$columns['ci_low']  = __( 'Margin of error (95%): low', 'logicoo-form-quiz-survey-metrics' );
			$columns['ci_high'] = __( 'Margin of error (95%): high', 'logicoo-form-quiz-survey-metrics' );
		}
		if ( $compare ) {
			$columns['prev_value'] = __( 'Previous value', 'logicoo-form-quiz-survey-metrics' );
			$columns['change']     = __( 'Change', 'logicoo-form-quiz-survey-metrics' );
		}
		if ( $leads ) {
			$columns['leads']     = __( 'Leads', 'logicoo-form-quiz-survey-metrics' );
			$columns['lead_rate'] = __( 'Became leads (%)', 'logicoo-form-quiz-survey-metrics' );
		}

		$rows[] = array();
		$rows[] = array_values( $columns );

		if ( 0 === (int) $report['attempts']['total'] ) {
			return $rows;
		}

		foreach ( self::quiz_items( $report, $ci, $compare, $leads ) as $item ) {
			$rows[] = self::line( $columns, $item );
		}

		return $rows;
	}

	/**
	 * Cifre della scheda del quiz come righe con chiavi di colonna.
	 *
	 * @param array<string, mixed> $report  Report.
	 * @param bool                 $ci      Margine d'errore.
	 * @param bool                 $compare Confronto col periodo precedente.
	 * @param bool                 $leads   Cifre dei lead.
	 * @return array<int, array<string, string>>
	 */
	private static function quiz_items( array $report, bool $ci, bool $compare, bool $leads ): array {
		$s       = (array) $report['summary'];
		$percent = 'percent' === $s['unit'];
		$items   = array();
		$sec     = __( 'Quiz summary', 'logicoo-form-quiz-survey-metrics' );
		$p       = $compare ? (array) $s['previous'] : array();

		$items[] = array(
			'section'    => $sec,
			'item'       => __( 'Attempts', 'logicoo-form-quiz-survey-metrics' ),
			'value'      => (string) (int) $s['attempts'],
			'prev_value' => $compare ? (string) (int) $p['attempts'] : '',
		);
		foreach ( array(
			'mean'   => __( 'Average score', 'logicoo-form-quiz-survey-metrics' ),
			'median' => __( 'Median score', 'logicoo-form-quiz-survey-metrics' ),
		) as $key => $name ) {
			if ( null !== $s['points'][ $key ] ) {
				$items[] = array(
					'section'    => $sec,
					'item'       => $name,
					'answer'     => __( 'points', 'logicoo-form-quiz-survey-metrics' ),
					'value'      => self::number( $s['points'][ $key ], 2 ),
					'prev_value' => 'mean' === $key && $compare ? self::number( $p['points']['mean'] ?? null, 2 ) : '',
					'change'     => 'mean' === $key ? self::number( $s['delta_mean'] ?? null, 2 ) : '',
				);
			}
			if ( null !== $s['percent'][ $key ] ) {
				$items[] = array(
					'section'    => $sec,
					'item'       => $name,
					'answer'     => __( '% of the maximum', 'logicoo-form-quiz-survey-metrics' ),
					'value'      => self::number( $s['percent'][ $key ] ),
					'prev_value' => 'mean' === $key && $compare ? self::number( $p['percent']['mean'] ?? null ) : '',
					'change'     => 'mean' === $key ? self::number( $s['delta_mean_pct'] ?? null ) : '',
				);
			}
		}
		if ( (int) $s['with_pass'] > 0 ) {
			$item = array(
				'section'    => $sec,
				'item'       => __( 'Passed', 'logicoo-form-quiz-survey-metrics' ),
				'count'      => (string) (int) $s['passed'],
				'percent'    => self::number( $s['pass_rate'] ),
				'base'       => (string) (int) $s['with_pass'],
				'prev_value' => $compare ? self::number( $p['pass_rate'] ?? null ) : '',
				'change'     => self::number( $s['delta_pass_rate'] ?? null ),
			);
			if ( $ci && is_array( $s['pass_ci'] ?? null ) ) {
				$item['ci_low']  = self::number( $s['pass_ci']['low'] );
				$item['ci_high'] = self::number( $s['pass_ci']['high'] );
			}
			$items[] = $item;
		}
		if ( $leads ) {
			$items[] = array(
				'section'    => $sec,
				'item'       => __( 'Leads', 'logicoo-form-quiz-survey-metrics' ),
				'count'      => (string) (int) $s['leads'],
				'percent'    => self::number( $s['lead_rate'] ),
				'base'       => (string) (int) $s['attempts'],
				'prev_value' => $compare ? self::number( $p['lead_rate'] ?? null ) : '',
				'change'     => self::number( $s['delta_lead_rate'] ?? null ),
			);
			if ( (int) $s['passed'] > 0 ) {
				$items[] = array(
					'section' => $sec,
					'item'    => __( 'Leads among those who passed', 'logicoo-form-quiz-survey-metrics' ),
					'count'   => (string) (int) $s['passed_leads'],
					'percent' => self::number( $s['passed_lead_rate'] ),
					'base'    => (string) (int) $s['passed'],
				);
			}
			if ( (int) $s['failed'] > 0 ) {
				$items[] = array(
					'section' => $sec,
					'item'    => __( 'Leads among those who failed', 'logicoo-form-quiz-survey-metrics' ),
					'count'   => (string) (int) $s['failed_leads'],
					'percent' => self::number( $s['failed_lead_rate'] ),
					'base'    => (string) (int) $s['failed'],
				);
			}
		}

		foreach ( (array) $report['scales'] as $scale ) {
			$bins  = array_values( (array) $scale['histogram'] );
			$total = array_sum( array_column( $bins, 'count' ) );
			if ( 0 === $total ) {
				continue;
			}
			$in_pct = 'percent' === $scale['unit'];
			$stats  = $in_pct ? $scale['percent'] : $scale['points'];
			/* translators: %s: scale name. */
			$sec     = sprintf( __( 'Score distribution: %s', 'logicoo-form-quiz-survey-metrics' ), (string) $scale['name'] );
			$note    = empty( $scale['removed'] ) ? '' : __( 'no longer in the quiz', 'logicoo-form-quiz-survey-metrics' );
			$items[] = array(
				'section' => $sec,
				'item'    => __( 'Average', 'logicoo-form-quiz-survey-metrics' ),
				'value'   => self::number( $stats['mean'], 2 ),
				'base'    => (string) (int) $stats['count'],
				'note'    => $note,
			);
			$items[] = array(
				'section' => $sec,
				'item'    => __( 'Median', 'logicoo-form-quiz-survey-metrics' ),
				'value'   => self::number( $stats['median'], 2 ),
				'base'    => (string) (int) $stats['count'],
				'note'    => $note,
			);
			$last    = count( $bins ) - 1;
			foreach ( $bins as $i => $bin ) {
				$items[] = array(
					'section' => $sec,
					'item'    => self::range( (float) $bin['from'], (float) $bin['to'], $i === $last, $in_pct ),
					'count'   => (string) (int) $bin['count'],
					'percent' => self::number( 100.0 * (int) $bin['count'] / $total ),
					'base'    => (string) $total,
					'note'    => $note,
				);
			}
		}

		$bands = (array) $report['bands'];
		if ( array() !== (array) ( $bands['rows'] ?? array() ) && (int) $bands['scored'] > 0 ) {
			$sec    = __( 'Score bands', 'logicoo-form-quiz-survey-metrics' );
			$in_pct = 'percent' === $bands['unit'];
			foreach ( (array) $bands['rows'] as $row ) {
				$item = array(
					'section' => $sec,
					'item'    => self::band( $row['from'], $row['to'], $in_pct ),
					'answer'  => (string) $row['label'],
					'count'   => (string) (int) $row['count'],
					'percent' => self::number( $row['percent'] ),
					'base'    => (string) (int) $bands['scored'],
				) + self::lead_cells( (array) $row, $leads );
				if ( $ci && $leads && is_array( $row['lead_ci'] ?? null ) ) {
					$item['note']    = __( 'margin of error of the leads', 'logicoo-form-quiz-survey-metrics' );
					$item['ci_low']  = self::number( $row['lead_ci']['low'] );
					$item['ci_high'] = self::number( $row['lead_ci']['high'] );
				}
				$items[] = $item;
			}
			if ( (int) ( $bands['below'] ?? 0 ) > 0 ) {
				$items[] = array(
					'section' => $sec,
					'item'    => __( 'Below the first band', 'logicoo-form-quiz-survey-metrics' ),
					'count'   => (string) (int) $bands['below'],
					'base'    => (string) (int) $bands['scored'],
				);
			}
		}

		foreach ( (array) $report['outcomes'] as $group ) {
			$profile = 'profile' === $group['kind'];
			$sec     = $profile
				/* translators: %s: scale name. */
				? sprintf( __( 'Profiles: %s', 'logicoo-form-quiz-survey-metrics' ), (string) $group['scale_name'] )
				/* translators: %s: scale name. */
				: sprintf( __( 'Outcomes: %s', 'logicoo-form-quiz-survey-metrics' ), (string) $group['scale_name'] );
			foreach ( (array) $group['rows'] as $row ) {
				$notes = array();
				if ( 'passed' === $row['status'] ) {
					$notes[] = __( 'pass', 'logicoo-form-quiz-survey-metrics' );
				} elseif ( 'failed' === $row['status'] ) {
					$notes[] = __( 'fail', 'logicoo-form-quiz-survey-metrics' );
				}
				if ( ! empty( $row['removed'] ) ) {
					$notes[] = $profile ? __( 'removed profile', 'logicoo-form-quiz-survey-metrics' ) : __( 'removed outcome', 'logicoo-form-quiz-survey-metrics' );
				}
				$item = array(
					'section' => $sec,
					'item'    => '' !== trim( (string) $row['label'] ) ? (string) $row['label'] : (string) $row['id'],
					'count'   => (string) (int) $row['count'],
					'percent' => self::number( $row['percent'] ),
					'base'    => (string) (int) $s['attempts'],
					'note'    => implode( ', ', $notes ),
				) + self::lead_cells( (array) $row, $leads );
				if ( $ci && is_array( $row['ci'] ?? null ) ) {
					$item['ci_low']  = self::number( $row['ci']['low'] );
					$item['ci_high'] = self::number( $row['ci']['high'] );
				}
				$items[] = $item;
			}
			if ( (int) $group['none'] > 0 ) {
				$items[] = array(
					'section' => $sec,
					'item'    => $profile ? __( 'No profile', 'logicoo-form-quiz-survey-metrics' ) : __( 'No outcome', 'logicoo-form-quiz-survey-metrics' ),
					'count'   => (string) (int) $group['none'],
					'base'    => (string) (int) $s['attempts'],
				);
			}
		}

		$sec = __( 'Questions', 'logicoo-form-quiz-survey-metrics' );
		foreach ( self::quiz_questions( $report ) as $q ) {
			$name   = QuizView::title( $q );
			$scored = (string) (int) $q['scored'];
			$notes  = array();
			if ( 'negative' === $q['discrimination_tag'] ) {
				$notes[] = __( 'to review', 'logicoo-form-quiz-survey-metrics' );
			}
			if ( (int) $q['bank_id'] > 0 ) {
				$notes[] = __( 'question bank', 'logicoo-form-quiz-survey-metrics' );
			}
			if ( ! empty( $q['removed'] ) ) {
				$notes[] = __( 'no longer in the form', 'logicoo-form-quiz-survey-metrics' );
			}
			if ( 0 === (int) $q['scored'] && (int) $q['unscored'] > 0 ) {
				$notes[] = __( 'not scored: no correct answer is set', 'logicoo-form-quiz-survey-metrics' );
			}
			$note = implode( ', ', $notes );

			$items[] = array(
				'section' => $sec,
				'item'    => $name,
				'answer'  => __( 'Correct', 'logicoo-form-quiz-survey-metrics' ),
				'count'   => (string) (int) $q['correct'],
				'percent' => self::number( $q['correct_pct'] ),
				'base'    => $scored,
				'note'    => $note,
			);
			$items[] = array(
				'section' => $sec,
				'item'    => $name,
				'answer'  => __( 'Partly correct', 'logicoo-form-quiz-survey-metrics' ),
				'count'   => (string) (int) $q['partial'],
				'percent' => self::number( $q['partial_pct'] ),
				'base'    => $scored,
				'note'    => $note,
			);
			$items[] = array(
				'section' => $sec,
				'item'    => $name,
				'answer'  => __( 'Wrong', 'logicoo-form-quiz-survey-metrics' ),
				'count'   => (string) (int) $q['wrong'],
				'percent' => self::number( $q['wrong_pct'] ),
				'base'    => $scored,
				'note'    => $note,
			);
			$items[] = array(
				'section' => $sec,
				'item'    => $name,
				'answer'  => __( 'Difficulty', 'logicoo-form-quiz-survey-metrics' ),
				'value'   => self::number( $q['difficulty'], 2 ),
				'note'    => self::tag( (string) $q['difficulty_tag'] ),
			);
			$items[] = array(
				'section' => $sec,
				'item'    => $name,
				'answer'  => __( 'Discrimination', 'logicoo-form-quiz-survey-metrics' ),
				'value'   => self::number( $q['discrimination'] ?? null, 2 ),
				'note'    => self::tag( (string) $q['discrimination_tag'] ),
			);
			if ( is_array( $q['distractor'] ?? null ) ) {
				$d       = (array) $q['distractor'];
				$items[] = array(
					'section' => $sec,
					'item'    => $name,
					'answer'  => __( 'Most common wrong answer', 'logicoo-form-quiz-survey-metrics' ),
					'value'   => '' !== trim( (string) $d['label'] ) ? (string) $d['label'] : __( '(removed option)', 'logicoo-form-quiz-survey-metrics' ),
					'percent' => self::number( $d['of_wrong'] ),
					'base'    => (string) (int) $q['wrong'],
					'note'    => empty( $d['tied'] ) ? '' : __( 'tied with another option', 'logicoo-form-quiz-survey-metrics' ),
				);
			}
			$items[] = array(
				'section' => $sec,
				'item'    => $name,
				'answer'  => __( 'Not shown', 'logicoo-form-quiz-survey-metrics' ),
				'count'   => (string) (int) $q['not_shown'],
			);
			if ( (int) $q['not_recorded'] > 0 ) {
				$items[] = array(
					'section' => $sec,
					'item'    => $name,
					'answer'  => __( 'Not recorded', 'logicoo-form-quiz-survey-metrics' ),
					'count'   => (string) (int) $q['not_recorded'],
				);
			}
		}

		return $items;
	}

	/**
	 * Domande del quiz nell'ordine della pagina: prima quelle da rivedere (`problems`), poi le altre.
	 *
	 * @param array<string, mixed> $report Report.
	 * @return array<int, array<string, mixed>>
	 */
	private static function quiz_questions( array $report ): array {
		$keys  = array_flip( (array) $report['problems'] );
		$first = array();
		$rest  = array();

		foreach ( (array) $report['questions'] as $q ) {
			$key = $q['id'] . '|' . $q['bank_id'];
			if ( isset( $keys[ $key ] ) ) {
				$first[ $keys[ $key ] ] = $q;
			} else {
				$rest[] = $q;
			}
		}
		ksort( $first );

		return array_merge( array_values( $first ), $rest );
	}

	/**
	 * Etichetta di difficoltà o capacità di discriminare.
	 *
	 * @param string $tag Etichetta interna.
	 * @return string
	 */
	private static function tag( string $tag ): string {
		$labels = array(
			'hard'     => __( 'hard', 'logicoo-form-quiz-survey-metrics' ),
			'easy'     => __( 'easy', 'logicoo-form-quiz-survey-metrics' ),
			'ok'       => __( 'medium', 'logicoo-form-quiz-survey-metrics' ),
			'negative' => __( 'negative', 'logicoo-form-quiz-survey-metrics' ),
			'weak'     => __( 'weak', 'logicoo-form-quiz-survey-metrics' ),
			'fair'     => __( 'fair', 'logicoo-form-quiz-survey-metrics' ),
			'good'     => __( 'good', 'logicoo-form-quiz-survey-metrics' ),
			'same'     => __( 'not measurable: same result for everyone', 'logicoo-form-quiz-survey-metrics' ),
		);

		return $labels[ $tag ] ?? '';
	}

	/**
	 * Intervallo di un istogramma, come nella pagina: estremo superiore escluso tranne nell'ultimo.
	 *
	 * @param float $from    Inizio.
	 * @param float $to      Fine.
	 * @param bool  $last    Ultimo intervallo (fine compresa).
	 * @param bool  $percent Percentuale del massimo.
	 * @return string
	 */
	private static function range( float $from, float $to, bool $last, bool $percent ): string {
		if ( $from === $to ) {
			return self::score( $from, $percent );
		}

			return $last
			/* translators: 1: lower score, 2: upper score. */
			? sprintf( __( '%1$s to %2$s', 'logicoo-form-quiz-survey-metrics' ), self::score( $from, $percent ), self::score( $to, $percent ) )
			/* translators: 1: lower score, 2: upper score (not included). */
			: sprintf( __( '%1$s to under %2$s', 'logicoo-form-quiz-survey-metrics' ), self::score( $from, $percent ), self::score( $to, $percent ) );
	}

	/**
	 * Fascia di punteggio, come nella pagina: dalla sua soglia a quella della fascia successiva, esclusa.
	 *
	 * @param float|int|null $from    Soglia (`null` = dal minimo).
	 * @param float|int|null $to      Soglia della fascia successiva (`null` = fino al massimo).
	 * @param bool           $percent Percentuale del massimo.
	 * @return string
	 */
	private static function band( $from, $to, bool $percent ): string {
		if ( null === $from && null === $to ) {
			return __( 'Any score', 'logicoo-form-quiz-survey-metrics' );
		}
		if ( null === $from ) {
			/* translators: %s: score. */
			return sprintf( __( 'Under %s', 'logicoo-form-quiz-survey-metrics' ), self::score( (float) $to, $percent ) );
		}
		if ( null === $to ) {
			/* translators: %s: score. */
			return sprintf( __( '%s and above', 'logicoo-form-quiz-survey-metrics' ), self::score( (float) $from, $percent ) );
		}

		/* translators: 1: lower score, 2: upper score (not included). */
		return sprintf( __( '%1$s to under %2$s', 'logicoo-form-quiz-survey-metrics' ), self::score( (float) $from, $percent ), self::score( (float) $to, $percent ) );
	}

	/**
	 * Punteggio in un'etichetta: decimali solo se servono, "%" per la percentuale del massimo.
	 *
	 * @param float $value   Valore.
	 * @param bool  $percent Percentuale.
	 * @return string
	 */
	private static function score( float $value, bool $percent ): string {
		$text = self::number( $value, floor( $value ) === $value ? 0 : 2 );

		return $percent ? $text . '%' : $text;
	}
}
