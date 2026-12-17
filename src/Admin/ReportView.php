<?php
/**
 * HTML delle domande del report dei sondaggi.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Admin;

use LogicooFormQuizSurveyMetrics\Fields\LikertValue;
use LogicooFormQuizSurveyMetrics\Fields\NpsValue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Una domanda del report (`Reports\SurveyReport`) in HTML: titolo, basi (D8), avviso di campione piccolo (D11), tabella
 * con la barra di ogni opzione o istogramma dei voti (D10), confronto col periodo precedente (QM-014). Ogni grafico è
 * `aria-hidden` e la tabella ne è l'alternativa; il colore non porta mai da solo un significato (QM-103). Restituisce
 * stringhe già sottoposte a escaping, senza leggere WordPress: si prova con i test unitari.
 */
final class ReportView {

	/**
	 * Una domanda.
	 *
	 * @param array<string, mixed> $question Domanda del report.
	 * @param array<string, mixed> $request  Vista (`ReportRequest::parse()`).
	 * @param int                  $index    Posizione (id dell'intestazione).
	 * @param bool                 $leads    Il form ha una regola di lead: colonna "Became leads" (QM-032).
	 * @return string
	 */
	public static function question( array $question, array $request, int $index, bool $leads = false ): string {
		$heading = 'lfqsm-q-' . $index;

		if ( 'likert' === $question['kind'] ) {
			return self::likert( $question, $request, $heading, $leads );
		}
		// Sezione senza nome (non un punto di riferimento): il nome della domanda va alla regione della tabella, così
		// ogni domanda ha un solo punto di riferimento con un nome unico.
		$html  = '<section class="lfqsm-question">';
		$html .= '<h2 id="' . esc_attr( $heading ) . '">' . esc_html( self::title( $question ) ) . self::removed_tag( $question ) . '</h2>';
		$html .= '<p class="lfqsm-question__meta">' . esc_html( self::describe( $question ) ) . '</p>';
		$html .= self::type_change( $question );
		$html .= self::bases( $question );
		$html .= self::sample( $question );

		if ( 'number' === $question['kind'] ) {
			$html .= self::numbers( $question, $request, $heading, $leads );
		} else {
			$html .= self::choices( $question, $request, $heading, $leads );
		}

		if ( $leads && (int) $question['base'] > 0 ) {
			$html .= '<p class="lfqsm-note">' . esc_html(
				'rows' === $question['counting'] && 'number' !== $question['kind']
					/* translators: %s: percentage. */
					? sprintf( __( 'Overall, %s of the answered rows belong to leads.', 'logicoo-form-quiz-survey-metrics' ), self::percent( $question['counts']['lead_rate'] ) )
					/* translators: %s: percentage. */
					: sprintf( __( 'Overall, %s of those who answered this question are leads.', 'logicoo-form-quiz-survey-metrics' ), self::percent( $question['counts']['lead_rate'] ) )
			) . '</p>';
		}

		return $html . '</section>';
	}

	/**
	 * Likert (QM-012, M8b): una riga di barre impilate per affermazione (decorative: le cifre sono nella tabella), una
	 * legenda dei gradi e una tabella con risposte, media, mediana, eventuale periodo precedente e quota di ogni grado.
	 * Gradi tolti e valori non riconosciuti in una colonna "Other values" solo se ce ne sono.
	 *
	 * @param array<string, mixed> $question Blocco della Likert (`SurveyReport::likert_blocks()`).
	 * @param array<string, mixed> $request  Vista.
	 * @param string               $heading  Id dell'intestazione.
	 * @param bool                 $leads    Il form ha una regola di lead: tabella "Leads by choice" (M9b).
	 * @return string
	 */
	private static function likert( array $question, array $request, string $heading, bool $leads = false ): string {
		$grades     = array_map( 'strval', (array) $question['grades'] );
		$statements = (array) $question['statements'];
		$colors     = Charts::likert_colors( count( $grades ) );
		$compare    = ! empty( $request['compare'] );
		$other      = 0;

		foreach ( $statements as $statement ) {
			$other += (int) $statement['likert_stats']['other'];
		}

		$html  = '<section class="lfqsm-question lfqsm-likert-report">';
		$html .= '<h2 id="' . esc_attr( $heading ) . '">' . esc_html( self::title( $question ) ) . '</h2>';
		$html .= '<p class="lfqsm-question__meta">' . esc_html(
			count( $grades ) >= 2
				/* translators: 1: number of statements, 2: lowest choice of the scale, 3: highest choice, 4: number of choices. */
				? sprintf( _n( 'Likert scale: %1$s statement, %4$s choices from "%2$s" (1) to "%3$s" (%4$s).', 'Likert scale: %1$s statements, %4$s choices from "%2$s" (1) to "%3$s" (%4$s).', count( $statements ), 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( count( $statements ) ), $grades[0], $grades[ count( $grades ) - 1 ], number_format_i18n( count( $grades ) ) )
				: __( 'Likert scale.', 'logicoo-form-quiz-survey-metrics' )
		) . ' ' . esc_html__( 'Averages and medians use the position of each choice on the scale.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		$html .= self::sample( $question );

		// Barre impilate e legenda: solo per chi vede; le stesse cifre sono nella tabella.
		$html .= '<div class="lfqsm-chart lfqsm-chart--likert" aria-hidden="true"><ul class="lfqsm-legend">';
		foreach ( $grades as $index => $grade ) {
			$html .= '<li>' . Charts::swatch( $index, $colors[ $index ] ) . esc_html( $grade ) . '</li>';
		}
		$html .= '</ul>';
		foreach ( $statements as $statement ) {
			$counts = array();
			foreach ( (array) $statement['options'] as $option ) {
				if ( 'option' === $option['kind'] ) {
					$counts[] = (int) $option['count'];
				}
			}
			$html .= '<div class="lfqsm-likert-bar"><span class="lfqsm-likert-bar__label">' . esc_html( self::statement( $statement ) ) . '</span>' . Charts::stack( $counts, $colors ) . '</div>';
		}
		$html .= '</div>';

		$html .= '<div class="lfqsm-table-region" role="region" tabindex="0" aria-labelledby="' . esc_attr( $heading ) . '">';
		$html .= '<table class="widefat lfqsm-table lfqsm-table--likert"><caption class="screen-reader-text">' . esc_html( self::title( $question ) ) . '</caption><thead><tr>';
		$html .= '<th scope="col">' . esc_html__( 'Statement', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="num">' . esc_html__( 'Answers', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="num">' . esc_html__( 'Average', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="num">' . esc_html__( 'Median', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		if ( $compare ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Previous average', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		foreach ( $grades as $index => $grade ) {
			$html .= '<th scope="col" class="num">' . esc_html( $grade ) . ' <span class="lfqsm-muted">(' . esc_html( number_format_i18n( $index + 1 ) ) . ')</span></th>';
		}
		if ( $other > 0 ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Other values', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		foreach ( $statements as $statement ) {
			$stats = (array) $statement['likert_stats'];
			$html .= '<tr><th scope="row">' . esc_html( self::statement( $statement ) ) . '</th>';
			$html .= '<td class="num">' . esc_html( number_format_i18n( (int) $statement['base'] ) ) . '</td>';
			$html .= '<td class="num">' . esc_html( null === $stats['mean'] ? '—' : number_format_i18n( (float) $stats['mean'], 2 ) ) . '</td>';
			$html .= '<td class="num">' . esc_html( null === $stats['median'] ? '—' : number_format_i18n( (float) $stats['median'], 1 ) ) . '</td>';
			if ( $compare ) {
				$html .= '<td class="num">' . ( null === $stats['previous_mean'] ? esc_html( '—' ) : esc_html( number_format_i18n( (float) $stats['previous_mean'], 2 ) ) . ' ' . self::delta( $stats['delta_mean'], false ) ) . '</td>';
			}
			foreach ( (array) $statement['options'] as $option ) {
				if ( 'option' === $option['kind'] ) {
					$html .= '<td class="num">' . esc_html( self::percent( $option['percent'] ) ) . ' <span class="lfqsm-muted">(' . esc_html( number_format_i18n( (int) $option['count'] ) ) . ')</span></td>';
				}
			}
			if ( $other > 0 ) {
				$html .= '<td class="num">' . esc_html( number_format_i18n( (int) $stats['other'] ) ) . '</td>';
			}
			$html .= '</tr>';
		}

		$html .= '</tbody></table></div>';

		if ( $other > 0 ) {
			$html .= '<p class="lfqsm-note">' . esc_html__( 'Other values: answers with a choice that is no longer on the scale. They are not part of the averages.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		}

		if ( $leads ) {
			$html .= self::likert_leads( $question, $grades, $statements, $heading );
		}

		return $html . '</section>';
	}

	/**
	 * Testo di un'affermazione della Likert nel report, o un nome con l'id se manca.
	 *
	 * @param array<string, mixed> $statement Domanda dell'affermazione.
	 * @return string
	 */
	public static function statement( array $statement ): string {
		$text = trim( (string) ( $statement['likert']['statement'] ?? '' ) );

		/* translators: %s: field ID. */
		return '' !== $text ? $text : sprintf( __( 'Statement %s', 'logicoo-form-quiz-survey-metrics' ), (string) $statement['id'] );
	}

	/**
	 * Titolo: "Gruppo — Domanda", o un nome con l'id per una domanda rimossa senza scheda (tolta prima di QM-094) o
	 * senza etichetta.
	 *
	 * @param array<string, mixed> $question Domanda.
	 * @return string
	 */
	public static function title( array $question ): string {
		$label = trim( (string) $question['label'] );

		if ( ! empty( $question['removed'] ) && ( null === ( $question['removed_at'] ?? null ) || '' === $label ) ) {
			/* translators: %s: field ID. */
			return sprintf( __( 'Removed question (field %s)', 'logicoo-form-quiz-survey-metrics' ), (string) $question['id'] );
		}

		if ( '' === $label ) {
			/* translators: %s: field ID. */
			$label = sprintf( __( 'Question %s', 'logicoo-form-quiz-survey-metrics' ), (string) $question['id'] );
		}

		$group = trim( (string) $question['group_label'] );

		/* translators: 1: repeating group label, 2: question label. */
		return '' === $group ? $label : sprintf( __( '%1$s — %2$s', 'logicoo-form-quiz-survey-metrics' ), $group, $label );
	}

	/**
	 * Tipo di domanda e modo di contare.
	 *
	 * @param array<string, mixed> $question Domanda.
	 * @return string
	 */
	private static function describe( array $question ): string {
		if ( NpsValue::TYPE === ( $question['type'] ?? '' ) ) {
			$text = __( 'Net Promoter Score, from 0 to 10.', 'logicoo-form-quiz-survey-metrics' );
		} elseif ( 'number' === $question['kind'] ) {
			$text = (int) $question['scale'] > 0
				/* translators: %s: highest value of the scale. */
				? sprintf( __( 'Rating from 1 to %s.', 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( (int) $question['scale'] ) )
				: __( 'Rating.', 'logicoo-form-quiz-survey-metrics' );
		} elseif ( ! empty( $question['multiple'] ) ) {
			$text = __( 'Multiple choice.', 'logicoo-form-quiz-survey-metrics' );
		} else {
			$text = __( 'Single choice.', 'logicoo-form-quiz-survey-metrics' );
		}

		if ( '' !== trim( (string) $question['group_label'] ) ) {
			$text .= ' ' . ( 'rows' === $question['counting']
				? __( 'In a repeating group: every row is counted.', 'logicoo-form-quiz-survey-metrics' )
				: __( 'In a repeating group: each respondent is counted once per option, however many rows chose it.', 'logicoo-form-quiz-survey-metrics' ) );
		}

		if ( ! empty( $question['removed'] ) ) {
			$day   = self::utc_day( (string) ( $question['removed_at'] ?? '' ) );
			$text .= ' ' . ( '' === $day
				? __( 'This field is no longer in the form: its answers stay in the report.', 'logicoo-form-quiz-survey-metrics' )
				/* translators: %s: date. */
				: sprintf( __( 'This field was removed from the form on %s: its answers stay in the report.', 'logicoo-form-quiz-survey-metrics' ), $day ) );
		}

		return $text;
	}

	/**
	 * Etichetta "removed" accanto al titolo di una domanda rimossa con la sua scheda (QM-094).
	 *
	 * @param array<string, mixed> $question Domanda.
	 * @return string HTML.
	 */
	private static function removed_tag( array $question ): string {
		if ( empty( $question['removed'] ) || null === ( $question['removed_at'] ?? null ) || '' === trim( (string) $question['label'] ) ) {
			return '';
		}

		return ' <span class="lfqsm-tag">' . esc_html__( 'removed', 'logicoo-form-quiz-survey-metrics' ) . '</span>';
	}

	/**
	 * Avviso di un cambio di tipo della domanda (QM-094).
	 *
	 * @param array<string, mixed> $question Domanda.
	 * @return string HTML.
	 */
	private static function type_change( array $question ): string {
		$change = $question['type_change'] ?? null;

		if ( ! is_array( $change ) ) {
			return '';
		}

		$day  = self::utc_day( (string) $change['since'] );
		$text = '' === $day
			/* translators: %s: earlier question type, e.g. "single choice". */
			? sprintf( __( 'This question was a %s before.', 'logicoo-form-quiz-survey-metrics' ), self::type_name( (string) $change['from_type'] ) )
			/* translators: 1: earlier question type, e.g. "single choice", 2: date. */
			: sprintf( __( 'This question was a %1$s until %2$s.', 'logicoo-form-quiz-survey-metrics' ), self::type_name( (string) $change['from_type'] ), $day );

		// Natura cambiata (scelta ↔ numero): le risposte registrate col tipo di prima non entrano nelle cifre (QM-094b).
		$earlier = (int) ( $question['counts']['earlier'] ?? 0 );
		if ( ! empty( $change['kind_changed'] ) && $earlier > 0 ) {
			/* translators: %s: number of entries. */
			$text .= ' ' . sprintf( _n( '%s earlier answer, recorded with the previous type, is not included in these figures.', '%s earlier answers, recorded with the previous type, are not included in these figures.', $earlier, 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( $earlier ) );
		}

		return '<p class="lfqsm-question__meta lfqsm-question__change">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Nome di un tipo di domanda in una frase.
	 *
	 * @param string $type Tipo del campo.
	 * @return string
	 */
	private static function type_name( string $type ): string {
		$names = array(
			'radio'               => __( 'single-choice question', 'logicoo-form-quiz-survey-metrics' ),
			'select'              => __( 'dropdown', 'logicoo-form-quiz-survey-metrics' ),
			'checkbox'            => __( 'multiple-choice question', 'logicoo-form-quiz-survey-metrics' ),
			'rating'              => __( 'rating', 'logicoo-form-quiz-survey-metrics' ),
			NpsValue::TYPE        => __( 'Net Promoter Score question', 'logicoo-form-quiz-survey-metrics' ),
			LikertValue::ROW_TYPE => __( 'Likert statement', 'logicoo-form-quiz-survey-metrics' ),
		);

		return $names[ $type ] ?? __( 'different type of question', 'logicoo-form-quiz-survey-metrics' );
	}

	/**
	 * Data UTC nel formato e nel fuso del sito (solo il giorno); '' se vuota o non valida.
	 *
	 * @param string $utc Data `Y-m-d H:i:s` UTC.
	 * @return string
	 */
	private static function utc_day( string $utc ): string {
		$time = '' === $utc ? false : strtotime( $utc . ' UTC' );

		return false === $time ? '' : (string) wp_date( (string) get_option( 'date_format' ), $time );
	}

	/**
	 * Basi della domanda (D8): risposte valide, lasciate vuote, non mostrate.
	 *
	 * @param array<string, mixed> $question Domanda.
	 * @return string
	 */
	private static function bases( array $question ): string {
		$counts = (array) $question['counts'];
		$valid  = (int) $counts['valid'];
		$items  = array(
			/* translators: %s: number of respondents. */
			sprintf( esc_html( _n( '%s respondent answered', '%s respondents answered', $valid, 'logicoo-form-quiz-survey-metrics' ) ), '<strong>' . esc_html( number_format_i18n( $valid ) ) . '</strong>' ),
			/* translators: %s: number of respondents. */
			sprintf( esc_html( _n( '%s left it blank', '%s left it blank', (int) $counts['unanswered'], 'logicoo-form-quiz-survey-metrics' ) ), '<strong>' . esc_html( number_format_i18n( (int) $counts['unanswered'] ) ) . '</strong>' ),
			/* translators: %s: number of entries. */
			sprintf( esc_html( _n( '%s did not see it', '%s did not see it', (int) $counts['not_shown'], 'logicoo-form-quiz-survey-metrics' ) ), '<strong>' . esc_html( number_format_i18n( (int) $counts['not_shown'] ) ) . '</strong>' ),
		);

		if ( 'rows' === $question['counting'] && (int) $counts['valid_rows'] !== $valid ) {
			/* translators: %s: number of rows. */
			$items[] = sprintf( esc_html( _n( '%s answered row', '%s answered rows', (int) $counts['valid_rows'], 'logicoo-form-quiz-survey-metrics' ) ), '<strong>' . esc_html( number_format_i18n( (int) $counts['valid_rows'] ) ) . '</strong>' );
		}

		return '<ul class="lfqsm-bases"><li>' . implode( '</li><li>', $items ) . '</li></ul>';
	}

	/**
	 * Avviso di campione piccolo (D11, QM-016).
	 *
	 * @param array<string, mixed> $question Domanda.
	 * @return string
	 */
	private static function sample( array $question ): string {
		$base = number_format_i18n( (int) $question['base'] );

		switch ( $question['sample'] ) {
			case 'none':
				return '<p class="lfqsm-sample">' . esc_html__( 'No answers in this period.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
			case 'tiny':
				/* translators: %s: number of answers. */
				return '<p class="lfqsm-sample lfqsm-sample--tiny"><strong>' . esc_html( sprintf( __( 'Very small sample (%s):', 'logicoo-form-quiz-survey-metrics' ), $base ) ) . '</strong> ' . esc_html__( 'percentages can change a lot with a few more responses. Read them as individual answers, not as a trend.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
			case 'small':
				/* translators: %s: number of answers. */
				return '<p class="lfqsm-sample lfqsm-sample--small"><strong>' . esc_html( sprintf( __( 'Small sample (%s):', 'logicoo-form-quiz-survey-metrics' ), $base ) ) . '</strong> ' . esc_html__( 'percentages can change a lot with a few more responses.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		}

		return '';
	}

	/**
	 * Domanda a scelta: riassunto, ciambella facoltativa, tabella con barre.
	 *
	 * @param array<string, mixed> $question Domanda.
	 * @param array<string, mixed> $request  Vista.
	 * @param string               $heading  Id dell'intestazione.
	 * @param bool                 $leads    Colonna e frase dei lead (M5b).
	 * @return string
	 */
	private static function choices( array $question, array $request, string $heading, bool $leads = false ): string {
		$rows = self::sorted( (array) ( $question['options'] ?? array() ), (string) $request['sort'] );

		if ( array() === $rows ) {
			return '<p>' . esc_html__( 'This question has no options.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		}

		$people   = 'people' === $question['counting'];
		$multiple = ! empty( $question['multiple'] );
		$grouped  = $people && '' !== trim( (string) $question['group_label'] );
		// Somma oltre il 100 %: più scelte, oppure una scelta per riga di un gruppo contata per partecipante (D6, D7).
		$over    = $multiple || $grouped;
		$compare = ! empty( $request['compare'] );
		$ci      = ! empty( $request['ci'] );
		// Ciambella solo se le fette fanno il 100 % (D10) e il campione basta (D11).
		$donut = 'donut' === $request['chart'] && ! $over && in_array( $question['sample'], array( 'small', 'ok' ), true ) && count( $rows ) <= count( Charts::PALETTE );
		$html  = self::leader( $rows );

		$html .= '<div class="lfqsm-chart' . ( $donut ? ' lfqsm-chart--donut' : '' ) . '">';
		if ( $donut ) {
			$html .= Charts::donut( array_column( $rows, 'count' ) );
		}

		$html .= '<div class="lfqsm-table-region" role="region" tabindex="0" aria-labelledby="' . esc_attr( $heading ) . '">';
		$html .= '<table class="widefat lfqsm-table"><caption class="screen-reader-text">' . esc_html( self::title( $question ) ) . '</caption><thead><tr>';
		$html .= '<th scope="col">' . esc_html__( 'Option', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="num">' . esc_html( $people ? __( 'Respondents', 'logicoo-form-quiz-survey-metrics' ) : __( 'Rows', 'logicoo-form-quiz-survey-metrics' ) ) . '</th>';
		$html .= '<th scope="col" class="lfqsm-table__pct">' . esc_html( $people ? __( '% of respondents who answered', 'logicoo-form-quiz-survey-metrics' ) : __( '% of answered rows', 'logicoo-form-quiz-survey-metrics' ) ) . '</th>';
		if ( $over ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Share of all choices', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		if ( $ci ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Margin of error (95%)', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		if ( $compare ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Previous period', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
			$html .= '<th scope="col" class="num">' . esc_html__( 'Change', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		if ( $leads ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Became leads', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		foreach ( $rows as $position => $row ) {
			// Domanda rimossa: le sue opzioni escono dal dizionario insieme al campo, non una per una; basta l'etichetta
			// "removed" del titolo (QM-094).
			if ( ! empty( $question['removed'] ) && 'removed' === $row['kind'] ) {
				$row['kind'] = 'option';
			}
			$html .= '<tr class="lfqsm-row--' . esc_attr( (string) $row['kind'] ) . '"><th scope="row">';
			$html .= ( $donut ? Charts::swatch( $position ) . ' ' : '' ) . self::option_label( $row ) . '</th>';
			$html .= '<td class="num">' . esc_html( number_format_i18n( (int) $row['count'] ) ) . '</td>';
			$html .= '<td class="lfqsm-table__pct">' . Charts::bar( $row['percent'], $ci ? $row['ci'] : null ) . '<span class="lfqsm-pct">' . esc_html( self::percent( $row['percent'] ) ) . '</span></td>';
			if ( $over ) {
				$html .= '<td class="num">' . esc_html( self::percent( $row['share'] ) ) . '</td>';
			}
			if ( $ci ) {
				$html .= '<td class="num">' . esc_html( self::interval( $row['ci'] ) ) . '</td>';
			}
			if ( $compare ) {
				$html .= '<td class="num">' . esc_html( null === $row['previous_percent'] ? '—' : self::percent( $row['previous_percent'] ) . ' (' . number_format_i18n( (int) $row['previous_count'] ) . ')' ) . '</td>';
				$html .= '<td class="num">' . self::delta( $row['delta'], true ) . '</td>';
			}
			if ( $leads ) {
				$html .= '<td class="num">' . esc_html( self::became( $row ) ) . '</td>';
			}
			$html .= '</tr>';
		}

		$html .= '</tbody></table></div></div>';

		if ( $multiple ) {
			$html .= '<p class="lfqsm-note">' . esc_html__( 'Respondents could choose more than one option: percentages add up to more than 100%.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		} elseif ( $grouped ) {
			$html .= '<p class="lfqsm-note">' . esc_html__( 'Respondents could give a different answer in each row: percentages can add up to more than 100%.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		}

		return $html;
	}

	/**
	 * Domanda con un voto: media, mediana, istogramma e tabella della distribuzione.
	 *
	 * @param array<string, mixed> $question Domanda.
	 * @param array<string, mixed> $request  Vista.
	 * @param string               $heading  Id dell'intestazione.
	 * @param bool                 $leads    Colonna e frase dei lead (M5b).
	 * @return string
	 */
	private static function numbers( array $question, array $request, string $heading, bool $leads = false ): string {
		$numbers = (array) $question['numbers'];
		$stars   = 'rating' === $question['type'] && 5 === (int) $question['scale'];
		$nps     = isset( $question['nps'] ) && is_array( $question['nps'] );
		$html    = $nps ? self::nps( (array) $question['nps'], $request, $heading, $leads ) : '';

		if ( null !== $numbers['mean'] ) {
			$parts = array(
				/* translators: %s: average rating. */
				sprintf( esc_html__( 'Average: %s', 'logicoo-form-quiz-survey-metrics' ), '<strong>' . esc_html( number_format_i18n( (float) $numbers['mean'], 2 ) ) . '</strong>' ),
				/* translators: %s: median rating. */
				sprintf( esc_html__( 'Median: %s', 'logicoo-form-quiz-survey-metrics' ), '<strong>' . esc_html( number_format_i18n( (float) $numbers['median'], 1 ) ) . '</strong>' ),
			);

			if ( ! empty( $request['compare'] ) ) {
				$parts[] = null === $numbers['previous_mean']
					? esc_html__( 'Previous period: no ratings', 'logicoo-form-quiz-survey-metrics' )
					/* translators: 1: previous average rating, 2: change. */
					: sprintf( esc_html__( 'Previous period: %1$s (%2$s)', 'logicoo-form-quiz-survey-metrics' ), esc_html( number_format_i18n( (float) $numbers['previous_mean'], 2 ) ), self::delta( $numbers['delta_mean'], false ) );
			}

			$html .= '<p class="lfqsm-leader">' . implode( ' · ', $parts ) . '</p>';
		}

		$html .= '<div class="lfqsm-chart lfqsm-chart--histogram">' . Charts::histogram( (array) $numbers['distribution'] );
		$html .= '<div class="lfqsm-table-region" role="region" tabindex="0" aria-labelledby="' . esc_attr( $heading ) . '">';
		$html .= '<table class="widefat lfqsm-table"><caption class="screen-reader-text">' . esc_html( self::title( $question ) ) . '</caption><thead><tr>';
		$html .= '<th scope="col">' . ( $nps ? esc_html__( 'Score', 'logicoo-form-quiz-survey-metrics' ) : esc_html__( 'Rating', 'logicoo-form-quiz-survey-metrics' ) ) . '</th>';
		$html .= '<th scope="col" class="num">' . ( $nps ? esc_html__( 'Answers', 'logicoo-form-quiz-survey-metrics' ) : esc_html__( 'Ratings', 'logicoo-form-quiz-survey-metrics' ) ) . '</th>';
		$html .= '<th scope="col" class="lfqsm-table__pct">' . ( $nps ? esc_html__( '% of answers', 'logicoo-form-quiz-survey-metrics' ) : esc_html__( '% of ratings', 'logicoo-form-quiz-survey-metrics' ) ) . '</th>';
		if ( $leads ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Became leads', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		foreach ( (array) $numbers['distribution'] as $item ) {
			$value = (string) $item['value'];
			$label = is_numeric( $value ) ? number_format_i18n( (float) $value, floor( (float) $value ) === (float) $value ? 0 : 2 ) : $value;
			if ( $stars ) {
				/* translators: %s: number of stars. */
				$label = sprintf( _n( '%s star', '%s stars', (int) $value, 'logicoo-form-quiz-survey-metrics' ), $label );
			}

			$html .= '<tr><th scope="row">' . esc_html( $label ) . '</th>';
			$html .= '<td class="num">' . esc_html( number_format_i18n( (int) $item['count'] ) ) . '</td>';
			$html .= '<td class="lfqsm-table__pct">' . Charts::bar( $item['percent'] ) . '<span class="lfqsm-pct">' . esc_html( self::percent( $item['percent'] ) ) . '</span></td>';
			if ( $leads ) {
				$html .= '<td class="num">' . esc_html( self::became( $item ) ) . '</td>';
			}
			$html .= '</tr>';
		}

		return $html . '</tbody></table></div></div>';
	}

	/**
	 * Net Promoter Score (QM-012, M7b): punteggio con il segno, margine d'errore a richiesta, periodo precedente con la
	 * variazione, barra impilata (decorativa) e tabella delle tre categorie con "Became leads". Il punteggio è intero,
	 * come si usa per l'NPS; le quote hanno un decimale come il resto della pagina.
	 *
	 * @param array<string, mixed> $nps     `Stats::nps()`.
	 * @param array<string, mixed> $request Vista.
	 * @param string               $heading Id dell'intestazione della domanda.
	 * @param bool                 $leads   Colonna dei lead.
	 * @return string
	 */
	public static function nps( array $nps, array $request, string $heading, bool $leads = false ): string {
		if ( 0 === (int) $nps['count'] ) {
			return '';
		}

		$parts = array(
			/* translators: %s: Net Promoter Score, from -100 to +100. */
			sprintf( esc_html__( 'Net Promoter Score: %s', 'logicoo-form-quiz-survey-metrics' ), '<strong class="lfqsm-nps-score">' . esc_html( self::score( $nps['score'] ) ) . '</strong>' ),
		);

		if ( ! empty( $request['ci'] ) && null !== $nps['margin'] ) {
			/* translators: %s: margin of error in points. */
			$parts[] = esc_html( sprintf( __( 'margin of error ±%s', 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( (float) $nps['margin'], 0 ) ) );
		}

		if ( ! empty( $request['compare'] ) ) {
			$parts[] = null === $nps['previous_score']
				? esc_html__( 'Previous period: no answers', 'logicoo-form-quiz-survey-metrics' )
				/* translators: 1: previous Net Promoter Score, 2: change. */
				: sprintf( esc_html__( 'Previous period: %1$s (%2$s)', 'logicoo-form-quiz-survey-metrics' ), esc_html( self::score( $nps['previous_score'] ) ), self::nps_delta( $nps['delta'] ) );
		}

		$caption = $heading . '-nps';
		$counts  = array_map( 'intval', array_column( (array) $nps['categories'], 'count' ) );
		$names   = array(
			/* translators: %s: range of scores, e.g. "0–6". */
			'detractors' => __( 'Detractors (%s)', 'logicoo-form-quiz-survey-metrics' ),
			/* translators: %s: range of scores, e.g. "7–8". */
			'passives'   => __( 'Passives (%s)', 'logicoo-form-quiz-survey-metrics' ),
			/* translators: %s: range of scores, e.g. "9–10". */
			'promoters'  => __( 'Promoters (%s)', 'logicoo-form-quiz-survey-metrics' ),
		);

		$html  = '<div class="lfqsm-nps-summary"><p class="lfqsm-leader">' . implode( ' · ', $parts ) . '</p>';
		$html .= '<div class="lfqsm-chart lfqsm-chart--stack">' . Charts::stack( $counts, Charts::NPS_COLORS ) . '</div>';
		$html .= '<div class="lfqsm-table-region" role="region" tabindex="0" aria-labelledby="' . esc_attr( $heading . ' ' . $caption ) . '">';
		$html .= '<table class="widefat lfqsm-table"><caption class="screen-reader-text" id="' . esc_attr( $caption ) . '">' . esc_html__( 'Net Promoter Score categories', 'logicoo-form-quiz-survey-metrics' ) . '</caption><thead><tr>';
		$html .= '<th scope="col">' . esc_html__( 'Category', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="num">' . esc_html__( 'Answers', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		$html .= '<th scope="col" class="lfqsm-table__pct">' . esc_html__( '% of answers', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		if ( $leads ) {
			$html .= '<th scope="col" class="num">' . esc_html__( 'Became leads', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		foreach ( array_values( (array) $nps['categories'] ) as $index => $category ) {
			/* translators: 1: lowest score, 2: highest score. */
			$range = sprintf( __( '%1$d–%2$d', 'logicoo-form-quiz-survey-metrics' ), (int) $category['from'], (int) $category['to'] );
			$label = sprintf( (string) ( $names[ (string) $category['key'] ] ?? '%s' ), $range );

			$html .= '<tr><th scope="row">' . Charts::swatch( $index, (string) ( Charts::NPS_COLORS[ $index ] ?? '' ) ) . ' ' . esc_html( $label ) . '</th>';
			$html .= '<td class="num">' . esc_html( number_format_i18n( (int) $category['count'] ) ) . '</td>';
			$html .= '<td class="lfqsm-table__pct">' . Charts::bar( $category['percent'] ) . '<span class="lfqsm-pct">' . esc_html( self::percent( $category['percent'] ) ) . '</span></td>';
			if ( $leads ) {
				$html .= '<td class="num">' . esc_html( self::became( $category ) ) . '</td>';
			}
			$html .= '</tr>';
		}

		return $html . '</tbody></table></div></div>';
	}

	/**
	 * Punteggio NPS intero con il segno: "+32", "−14", "0".
	 *
	 * @param float|null $score Punteggio.
	 * @return string
	 */
	public static function score( ?float $score ): string {
		if ( null === $score ) {
			return '—';
		}

		$value = (int) round( $score );

		return ( $value > 0 ? '+' : ( $value < 0 ? '−' : '' ) ) . number_format_i18n( abs( $value ) );
	}

	/**
	 * Variazione del punteggio NPS in punti interi, come `delta()`: segno e freccia visibili, frase per gli screen reader.
	 *
	 * @param float|null $delta Differenza dei punteggi.
	 * @return string
	 */
	private static function nps_delta( ?float $delta ): string {
		if ( null === $delta ) {
			return self::delta( null, true );
		}

		$value  = (int) round( $delta );
		$amount = number_format_i18n( abs( $value ) );

		if ( 0 === $value ) {
			return '<span class="lfqsm-delta lfqsm-delta--same" aria-hidden="true">' . esc_html( $amount ) . '</span><span class="screen-reader-text">' . esc_html__( 'no change', 'logicoo-form-quiz-survey-metrics' ) . '</span>';
		}

		$up = $value > 0;

		return '<span class="lfqsm-delta lfqsm-delta--' . ( $up ? 'up' : 'down' ) . '" aria-hidden="true">' . esc_html( ( $up ? '▲ +' : '▼ −' ) . $amount ) . '</span><span class="screen-reader-text">'
			/* translators: %s: change of the Net Promoter Score, in points. */
			. esc_html( sprintf( $up ? __( 'up %s points', 'logicoo-form-quiz-survey-metrics' ) : __( 'down %s points', 'logicoo-form-quiz-survey-metrics' ), $amount ) ) . '</span>';
	}

	/**
	 * Righe nell'ordine scelto: del form, o per voti (a parità l'ordine del form, "Other values" sempre in fondo).
	 *
	 * @param array<int, array<string, mixed>> $rows Righe delle opzioni.
	 * @param string                           $sort `form` o `votes`.
	 * @return array<int, array<string, mixed>>
	 */
	public static function sorted( array $rows, string $sort ): array {
		$rows = array_values( $rows );

		if ( 'votes' !== $sort ) {
			return $rows;
		}

		$keys = array_keys( $rows );
		usort(
			$keys,
			static function ( $a, $b ) use ( $rows ) {
				$other = (int) ( 'other' === $rows[ $a ]['kind'] ) <=> (int) ( 'other' === $rows[ $b ]['kind'] );

				if ( 0 !== $other ) {
					return $other;
				}

				$votes = (int) $rows[ $b ]['count'] <=> (int) $rows[ $a ]['count'];

				return 0 !== $votes ? $votes : $a <=> $b;
			}
		);

		return array_map(
			static function ( $key ) use ( $rows ) {
				return $rows[ $key ];
			},
			$keys
		);
	}

	/**
	 * Riassunto testuale: l'opzione (o le opzioni a pari merito) più scelta.
	 *
	 * @param array<int, array<string, mixed>> $rows Righe.
	 * @return string
	 */
	private static function leader( array $rows ): string {
		$max = 0;
		foreach ( $rows as $row ) {
			$max = max( $max, (int) $row['count'] );
		}

		if ( 0 === $max ) {
			return '';
		}

		$names = array();
		foreach ( $rows as $row ) {
			if ( (int) $row['count'] === $max ) {
				$names[] = self::plain_label( $row );
				$percent = $row['percent'];
			}
		}

		$text = 1 === count( $names )
			/* translators: 1: option label, 2: percentage. */
			? sprintf( __( 'Most chosen: %1$s (%2$s).', 'logicoo-form-quiz-survey-metrics' ), $names[0], self::percent( $percent ) )
			/* translators: 1: option labels, 2: percentage. */
			: sprintf( __( 'Most chosen, tied: %1$s (%2$s each).', 'logicoo-form-quiz-survey-metrics' ), implode( ', ', $names ), self::percent( $percent ) );

		return '<p class="lfqsm-leader">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Etichetta di un'opzione con il suo tipo (rimossa, valore non riconosciuto) e le etichette precedenti.
	 *
	 * @param array<string, mixed> $row Riga.
	 * @return string
	 */
	private static function option_label( array $row ): string {
		$html = esc_html( self::plain_label( $row ) );

		if ( 'removed' === $row['kind'] ) {
			$html .= ' <span class="lfqsm-tag">' . esc_html__( 'removed option', 'logicoo-form-quiz-survey-metrics' ) . '</span>';
		} elseif ( 'other' === $row['kind'] ) {
			$html .= ' <span class="lfqsm-tag">' . esc_html__( 'other value', 'logicoo-form-quiz-survey-metrics' ) . '</span>';
		}

		$previous = array_values( array_filter( array_map( 'strval', (array) $row['previous_labels'] ), 'strlen' ) );
		if ( array() !== $previous ) {
			/* translators: %s: earlier labels of the option. */
			$html .= '<br><span class="lfqsm-previous">' . esc_html( sprintf( __( 'Previously: %s', 'logicoo-form-quiz-survey-metrics' ), implode( ', ', $previous ) ) ) . '</span>';
		}

		return $html;
	}

	/**
	 * Etichetta senza markup.
	 *
	 * @param array<string, mixed> $row Riga.
	 * @return string
	 */
	public static function plain_label( array $row ): string {
		$label = trim( (string) $row['label'] );

		if ( '' !== $label ) {
			return $label;
		}

		return 'other' === $row['kind'] ? __( '(empty value)', 'logicoo-form-quiz-survey-metrics' ) : __( '(no label)', 'logicoo-form-quiz-survey-metrics' );
	}

	/**
	 * Percentuale con un decimale, "—" senza base.
	 *
	 * @param float|null $value Percentuale.
	 * @return string
	 */
	public static function percent( ?float $value ): string {
		/* translators: %s: percentage number. */
		return null === $value ? '—' : sprintf( __( '%s%%', 'logicoo-form-quiz-survey-metrics' ), number_format_i18n( $value, 1 ) );
	}

	/**
	 * Cella "Became leads": percentuale e numero dei lead fra chi ha scelto l'opzione o dato il voto (QM-032).
	 *
	 * @param array<string, mixed> $row Riga con `leads`, `lead_rate`.
	 * @return string
	 */
	public static function became( array $row ): string {
		if ( null === ( $row['lead_rate'] ?? null ) ) {
			return '—';
		}

		/* translators: 1: percentage, 2: number of leads. */
		return sprintf( __( '%1$s (%2$s)', 'logicoo-form-quiz-survey-metrics' ), self::percent( (float) $row['lead_rate'] ), number_format_i18n( (int) $row['leads'] ) );
	}

	/**
	 * Lead per grado della Likert (M9b, `ARCHITECTURE.md` §5.14): per ogni affermazione e grado, quante risposte con quel
	 * grado sono diventate lead e in che percentuale, come la colonna "Became leads" delle opzioni (stessi dati, nessuna
	 * lettura in più). In un `<details>` chiuso, senza script: la tabella principale resta leggibile anche a 375 px.
	 *
	 * @param array<string, mixed>             $question   Blocco della Likert.
	 * @param string[]                         $grades     Gradi attuali.
	 * @param array<int, array<string, mixed>> $statements Affermazioni.
	 * @param string                           $heading    Id del titolo della domanda.
	 * @return string
	 */
	private static function likert_leads( array $question, array $grades, array $statements, string $heading ): string {
		$id = $heading . '-leads';
		/* translators: %s: Likert question title. */
		$caption = sprintf( __( 'Leads by choice: %s', 'logicoo-form-quiz-survey-metrics' ), self::title( $question ) );

		$html  = '<details class="lfqsm-help lfqsm-likert-leads"><summary>' . esc_html__( 'Leads by choice', 'logicoo-form-quiz-survey-metrics' ) . '</summary>';
		$html .= '<p class="lfqsm-note">' . esc_html__( 'For each statement and choice: the share of the answers with that choice that became leads, and how many leads they are.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		$html .= '<div class="lfqsm-table-region" role="region" tabindex="0" aria-labelledby="' . esc_attr( $id ) . '">';
		$html .= '<table class="widefat lfqsm-table lfqsm-table--likert"><caption id="' . esc_attr( $id ) . '" class="screen-reader-text">' . esc_html( $caption ) . '</caption><thead><tr>';
		$html .= '<th scope="col">' . esc_html__( 'Statement', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		foreach ( $grades as $index => $grade ) {
			$html .= '<th scope="col" class="num">' . esc_html( $grade ) . ' <span class="lfqsm-muted">(' . esc_html( number_format_i18n( $index + 1 ) ) . ')</span></th>';
		}
		$html .= '</tr></thead><tbody>';

		foreach ( $statements as $statement ) {
			$html .= '<tr><th scope="row">' . esc_html( self::statement( $statement ) ) . '</th>';
			foreach ( (array) $statement['options'] as $option ) {
				if ( 'option' === $option['kind'] ) {
					$html .= '<td class="num">' . esc_html( self::became( $option ) ) . '</td>';
				}
			}
			$html .= '</tr>';
		}

		return $html . '</tbody></table></div></details>';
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

	/**
	 * Differenza col periodo precedente: freccia e segno visibili, frase completa per gli screen reader. Il colore non
	 * serve: segno e freccia bastano.
	 *
	 * @param float|null $delta  Differenza.
	 * @param bool       $points Punti percentuali (altrimenti differenza della media).
	 * @return string
	 */
	public static function delta( ?float $delta, bool $points ): string {
		if ( null === $delta ) {
			return '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'no comparison: no answers in the previous period', 'logicoo-form-quiz-survey-metrics' ) . '</span>';
		}

		$rounded = round( $delta, $points ? 1 : 2 );
		$amount  = number_format_i18n( abs( $rounded ), $points ? 1 : 2 );

		if ( 0.0 === (float) $rounded ) {
			$visible = $points ? sprintf( /* translators: %s: 0 percentage points. */ __( '%s pts', 'logicoo-form-quiz-survey-metrics' ), $amount ) : $amount;
			$spoken  = __( 'no change', 'logicoo-form-quiz-survey-metrics' );
			$class   = 'same';
		} else {
			$up      = $rounded > 0;
			$sign    = $up ? '▲ +' : '▼ −';
			$visible = $sign . ( $points ? sprintf( /* translators: %s: percentage points. */ __( '%s pts', 'logicoo-form-quiz-survey-metrics' ), $amount ) : $amount );
			$spoken  = $points
				/* translators: %s: percentage points. */
				? sprintf( $up ? __( 'up %s percentage points', 'logicoo-form-quiz-survey-metrics' ) : __( 'down %s percentage points', 'logicoo-form-quiz-survey-metrics' ), $amount )
				/* translators: %s: difference of the average. */
				: sprintf( $up ? __( 'up %s', 'logicoo-form-quiz-survey-metrics' ) : __( 'down %s', 'logicoo-form-quiz-survey-metrics' ), $amount );
			$class = $up ? 'up' : 'down';
		}

		return '<span class="lfqsm-delta lfqsm-delta--' . $class . '" aria-hidden="true">' . esc_html( $visible ) . '</span><span class="screen-reader-text">' . esc_html( $spoken ) . '</span>';
	}
}
