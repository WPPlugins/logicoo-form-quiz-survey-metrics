<?php
/**
 * Report del quiz di un form.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Reports;

use LogicooForm\Form\FormRepository;
use LogicooFormQuizSurveyMetrics\Form\FormState;
use LogicooFormQuizSurveyMetrics\Form\FormStatus;
use LogicooFormQuizSurveyMetrics\Form\OptionPlan;
use LogicooFormQuizSurveyMetrics\Indexing\QuizReader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Report del quiz (docs/ARCHITECTURE.md §5.6, QM-050…054, QM-032 per esito e fascia): tentativi, punteggi per scala
 * (media, mediana, istogramma), promossi, esiti e profili, fasce della scala principale ricavate leggendo con le fasce
 * attuali, e per domanda esiti, non mostrate, non registrate, distrattore, difficoltà e punto-biseriale corretta. Le
 * cifre di conversione usano `is_lead` dei fatti. `build()` legge da WordPress; `assemble()` e il resto sono logica pura.
 */
final class QuizReport {

	/**
	 * Soglie dell'analisi delle domande (A4, teoria classica dei test), modificabili con `lfqsm_item_analysis`.
	 */
	public const ITEM_THRESHOLDS = array(
		'min_attempts' => 30,
		'hard'         => 0.3,
		'easy'         => 0.9,
		'weak'         => 0.2,
		'good'         => 0.3,
	);

	/**
	 * Punteggio di una domanda per difficoltà e discriminazione (decisione 3 della M6: parziale = 0,5).
	 */
	public const ITEM_SCORE = array(
		'correct' => 1.0,
		'partial' => 0.5,
		'wrong'   => 0.0,
	);

	/**
	 * Stati dei dati del quiz di un tentativo (`lfqsm_entries.qdata_state`, tranne `none`).
	 */
	public const DATA_STATES = array( 'ok', 'truncated', 'missing', 'unknown_version' );

	/**
	 * Report del quiz, dalla cache se c'è.
	 *
	 * @param int                  $form_id Id del form.
	 * @param array<string, mixed> $args    `period`, `from`, `to` (già ripuliti), `compare`, `include_pending`.
	 * @return array<string, mixed>
	 */
	public static function build( int $form_id, array $args = array() ): array {
		$zone   = wp_timezone();
		$period = Period::from_request( (string) ( $args['period'] ?? Period::DEFAULT_KEY ), (string) ( $args['from'] ?? '' ), (string) ( $args['to'] ?? '' ), $zone, new \DateTimeImmutable( 'now', $zone ) );
		$key    = array(
			'report'  => 'quiz',
			'period'  => $period->to_array(),
			'compare' => ! empty( $args['compare'] ) && ! $period->is_all(),
			'pending' => ! empty( $args['include_pending'] ),
			// Nomi, fasce ed esiti vengono dalla descrizione di oggi: cambiarla (o spegnere Quizzes) non scrive fatti,
			// quindi non alza il contatore della cache. La sua impronta nella chiave evita un report coi nomi vecchi.
			'quiz'    => md5( (string) wp_json_encode( QuizReader::definition( $form_id ) ) ),
		);

		$report = Cache::remember(
			$form_id,
			$key,
			static function () use ( $form_id, $period, $zone, $key ) {
				return self::compute( $form_id, $period, $key['compare'] ? $period->previous( $zone ) : null, $key['pending'] );
			}
		);

		$report['status'] = FormStatus::of( FormState::get( $form_id ) );

		return self::with_bank_texts( $report, QuizReader::bank_texts_available() ? QuizReader::bank_texts( array_column( (array) $report['questions'], 'bank_id' ) ) : null );
	}

	/**
	 * Testi attuali delle domande della banca, fuori dalla cache: si modificano in Quizzes & Scoring senza che i fatti
	 * cambino. `bank_text`: il testo, `false` per una domanda cancellata, `null` se Quizzes non offre i testi (spento o
	 * 1.0.0: non si sa). Logica pura.
	 *
	 * @param array<string, mixed>    $report Report.
	 * @param array<int, string>|null $texts  `QuizReader::bank_texts()`, `null` se non disponibile.
	 * @return array<string, mixed>
	 */
	public static function with_bank_texts( array $report, ?array $texts ): array {
		foreach ( (array) $report['questions'] as $i => $question ) {
			if ( (int) $question['bank_id'] > 0 ) {
				$report['questions'][ $i ]['bank_text'] = null === $texts ? null : ( $texts[ (int) $question['bank_id'] ] ?? false );
			}
		}

		return $report;
	}

	/**
	 * Calcolo senza cache.
	 *
	 * @param int         $form_id  Id del form.
	 * @param Period      $period   Periodo.
	 * @param Period|null $previous Periodo precedente.
	 * @param bool        $pending  Contare le risposte in attesa.
	 * @return array<string, mixed>
	 */
	public static function compute( int $form_id, Period $period, ?Period $previous, bool $pending ): array {
		$started    = microtime( true );
		$fields     = ( new FormRepository() )->fields_by_id( $form_id );
		$now        = new Repository( $period, $pending );
		$before     = null === $previous ? null : new Repository( $previous, $pending );
		$outcomes   = $now->quiz_outcomes( $form_id );
		$items      = $now->quiz_items( $form_id );
		$thresholds = array_merge( self::ITEM_THRESHOLDS, (array) apply_filters( 'lfqsm_item_analysis', self::ITEM_THRESHOLDS, $form_id ) );

		$report = self::assemble(
			array(
				'definition'     => QuizReader::definition( $form_id ),
				'questions'      => self::question_meta( $fields ),
				'labels'         => SurveyReport::labels( Repository::dictionary( $form_id ), OptionPlan::options_of( $fields ) ),
				'entries'        => $now->quiz_entries( $form_id ),
				'entries_before' => null === $before ? null : $before->quiz_entries( $form_id ),
				'scores'         => $now->quiz_scores( $form_id ),
				'outcomes'       => $outcomes['values'],
				'outcome_bases'  => $outcomes['bases'],
				'items'          => $items,
				'thresholds'     => $thresholds,
			)
		);

		return array(
			'form_id'  => $form_id,
			'period'   => $period->to_array(),
			'previous' => null === $previous ? null : $previous->to_array(),
		) + $report + array( 'seconds' => round( microtime( true ) - $started, 3 ) );
	}

	/**
	 * Report dai dati grezzi. Logica pura.
	 *
	 * @param array<string, mixed> $in `definition` (descrizione ripulita o `null`), `questions` (`question_meta()`),
	 *                                 `labels` (`SurveyReport::labels()`), `entries`, `entries_before` (o `null`),
	 *                                 `scores`, `outcomes`, `outcome_bases`, `items` (righe delle query di
	 *                                 `Repository`), `bank_texts` (`QuizReader::bank_texts()`), `thresholds`.
	 * @return array<string, mixed>
	 */
	public static function assemble( array $in ): array {
		$definition = is_array( $in['definition'] ?? null ) ? $in['definition'] : null;
		$thresholds = array_merge( self::ITEM_THRESHOLDS, (array) ( $in['thresholds'] ?? array() ) );
		$main       = self::scale( $definition, null === $definition ? '' : (string) $definition['main_scale'] );
		$attempts   = self::attempts( (array) ( $in['entries'] ?? array() ), $main );
		$before     = null === ( $in['entries_before'] ?? null ) ? null : self::attempts( (array) $in['entries_before'], $main );
		$questions  = self::questions( (array) ( $in['items'] ?? array() ), (array) ( $in['questions'] ?? array() ), (array) ( $in['labels'] ?? array() ), $attempts['counts'], $thresholds, (array) ( $in['bank_texts'] ?? array() ) );

		return array(
			'available'  => null !== $definition,
			'main_scale' => null === $main ? '' : $main['id'],
			'attempts'   => $attempts['counts'],
			'summary'    => self::summary( $attempts, $before, $main ),
			'scales'     => self::scales( (array) ( $in['scores'] ?? array() ), $definition ),
			'outcomes'   => self::outcomes( (array) ( $in['outcomes'] ?? array() ), (array) ( $in['outcome_bases'] ?? array() ), $definition, $attempts['counts']['total'] ),
			'bands'      => self::bands( $attempts, $main, $definition ),
			'questions'  => $questions,
			'problems'   => self::problems( $questions ),
			'thresholds' => $thresholds,
		);
	}

	/**
	 * Domande del form attuale nell'ordine del form, con etichetta e gruppo (i figli di un gruppo subito dopo il
	 * gruppo). Logica pura.
	 *
	 * @param array<string, array<string, mixed>> $fields Campi del form (`fields_by_id()`).
	 * @return array<string, array{label: string, group_label: string, in_group: bool, order: int}>
	 */
	public static function question_meta( array $fields ): array {
		$meta  = array();
		$order = 0;

		foreach ( $fields as $key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$id = (string) ( $field['id'] ?? $key );

			if ( is_array( $field['fields'] ?? null ) ) {
				foreach ( $field['fields'] as $child ) {
					if ( is_array( $child ) && '' !== (string) ( $child['id'] ?? '' ) ) {
						$meta[ (string) $child['id'] ] = array(
							'label'       => (string) ( $child['label'] ?? '' ),
							'group_label' => (string) ( $field['label'] ?? '' ),
							'in_group'    => true,
							'order'       => $order++,
						);
					}
				}
				continue;
			}

			$meta[ $id ] = array(
				'label'       => (string) ( $field['label'] ?? '' ),
				'group_label' => '',
				'in_group'    => false,
				'order'       => $order++,
			);
		}

		return $meta;
	}

	/**
	 * Tentativi dalle righe di `quiz_entries()`: conteggi per stato dei dati, distribuzioni del punteggio e della
	 * percentuale della scala principale (con i lead per valore, per le fasce), promossi e bocciati con i loro lead.
	 *
	 * @param array<int, array<string, mixed>> $rows Righe.
	 * @param array<string, mixed>|null        $main Scala principale.
	 * @return array<string, mixed>
	 */
	private static function attempts( array $rows, ?array $main ): array {
		$counts = array(
			'total' => 0,
			'leads' => 0,
		) + array_fill_keys( self::DATA_STATES, 0 );
		$points = array();
		$pct    = array();
		$values = array();
		$pass   = array(
			'passed'        => 0,
			'failed'        => 0,
			'passed_leads'  => 0,
			'failed_leads'  => 0,
			'without_score' => 0,
		);
		$unit   = null === $main ? 'points' : $main['unit'];

		foreach ( $rows as $row ) {
			$n     = (int) ( $row['n'] ?? 0 );
			$leads = (int) ( $row['leads'] ?? 0 );
			$state = (string) ( $row['qdata_state'] ?? '' );

			if ( $n <= 0 || ! in_array( $state, self::DATA_STATES, true ) ) {
				continue;
			}

			$counts['total']  += $n;
			$counts['leads']  += $leads;
			$counts[ $state ] += $n;

			$score   = self::num( $row['quiz_score'] ?? null );
			$percent = self::num( $row['quiz_percent'] ?? null );

			if ( null !== $score ) {
				$points[ $score ] = ( $points[ $score ] ?? 0 ) + $n;
			}
			if ( null !== $percent ) {
				$pct[ $percent ] = ( $pct[ $percent ] ?? 0 ) + $n;
			}

			$value = 'percent' === $unit ? $percent : $score;
			if ( null === $value ) {
				$pass['without_score'] += $n;
			} else {
				$values[ $value ]     = $values[ $value ] ?? array( 0, 0 );
				$values[ $value ][0] += $n;
				$values[ $value ][1] += $leads;
			}

			$passed = $row['quiz_passed'] ?? null;
			if ( null !== $passed && '' !== (string) $passed ) {
				$kind                      = 1 === (int) $passed ? 'passed' : 'failed';
				$pass[ $kind ]            += $n;
				$pass[ $kind . '_leads' ] += $leads;
			}
		}

		return array(
			'counts'  => $counts,
			'points'  => $points,
			'percent' => $pct,
			'values'  => $values,
			'pass'    => $pass,
		);
	}

	/**
	 * Riepilogo (QM-050): tentativi, punteggio della scala principale (media e mediana, in punti e in percentuale),
	 * promossi col margine d'errore, lead fra promossi e bocciati, periodo precedente e variazioni.
	 *
	 * @param array<string, mixed>      $now    `attempts()` del periodo.
	 * @param array<string, mixed>|null $before `attempts()` del periodo precedente.
	 * @param array<string, mixed>|null $main   Scala principale.
	 * @return array<string, mixed>
	 */
	private static function summary( array $now, ?array $before, ?array $main ): array {
		$figures = static function ( array $a ): array {
			$with = $a['pass']['passed'] + $a['pass']['failed'];

			return array(
				'attempts'  => $a['counts']['total'],
				'points'    => Stats::describe( self::keys( $a['points'] ) ),
				'percent'   => Stats::describe( self::keys( $a['percent'] ) ),
				'with_pass' => $with,
				'passed'    => $a['pass']['passed'],
				'pass_rate' => Stats::percent( $a['pass']['passed'], $with ),
				'leads'     => $a['counts']['leads'],
				'lead_rate' => Stats::percent( $a['counts']['leads'], $a['counts']['total'] ),
			);
		};

		$current = $figures( $now );
		$prior   = null === $before ? null : $figures( $before );

		return $current + array(
			'unit'             => null === $main ? 'points' : $main['unit'],
			'pass_ci'          => Stats::wilson( $now['pass']['passed'], $current['with_pass'] ),
			'passed_leads'     => $now['pass']['passed_leads'],
			'passed_lead_rate' => Stats::percent( $now['pass']['passed_leads'], $now['pass']['passed'] ),
			'failed'           => $now['pass']['failed'],
			'failed_leads'     => $now['pass']['failed_leads'],
			'failed_lead_rate' => Stats::percent( $now['pass']['failed_leads'], $now['pass']['failed'] ),
			'previous'         => $prior,
			'delta_mean'       => null === $prior ? null : Stats::delta( $current['points']['mean'], $prior['points']['mean'] ),
			'delta_mean_pct'   => null === $prior ? null : Stats::delta( $current['percent']['mean'], $prior['percent']['mean'] ),
			'delta_pass_rate'  => null === $prior ? null : Stats::delta( $current['pass_rate'], $prior['pass_rate'] ),
			'delta_lead_rate'  => null === $prior ? null : Stats::delta( $current['lead_rate'], $prior['lead_rate'] ),
		);
	}

	/**
	 * Scale a punti (QM-050): quelle del quiz attuale nel suo ordine, poi quelle che hanno punteggi nei fatti ma non sono
	 * più nel quiz (`removed`). Per ognuna tentativi con un punteggio, media e mediana, istogramma nell'unità della
	 * scala (percentuale o punti).
	 *
	 * @param array<int, array<string, mixed>> $rows       Righe di `quiz_scores()`.
	 * @param array<string, mixed>|null        $definition Descrizione.
	 * @return list<array<string, mixed>>
	 */
	private static function scales( array $rows, ?array $definition ): array {
		$data = array();
		foreach ( $rows as $row ) {
			$id = (string) ( $row['scale'] ?? '' );
			$n  = (int) ( $row['n'] ?? 0 );

			if ( '' === $id || $n <= 0 ) {
				continue;
			}

			$data[ $id ] = $data[ $id ] ?? array(
				'points'  => array(),
				'percent' => array(),
			);

			$points  = self::num( $row['points'] ?? null );
			$percent = self::num( $row['percent'] ?? null );

			if ( null !== $points ) {
				$data[ $id ]['points'][ $points ] = ( $data[ $id ]['points'][ $points ] ?? 0 ) + $n;
			}
			if ( null !== $percent ) {
				$data[ $id ]['percent'][ $percent ] = ( $data[ $id ]['percent'][ $percent ] ?? 0 ) + $n;
			}
		}

		$known  = null === $definition ? array() : $definition['scales'];
		$ids    = array_column( $known, 'id' );
		$extra  = array_diff( array_keys( $data ), $ids );
		$result = array();

		sort( $extra );

		foreach ( array_merge( $ids, array_map( 'strval', $extra ) ) as $id ) {
			$scale = self::scale( $definition, $id );

			// Una scala a profili non ha un punteggio da riassumere.
			if ( null !== $scale && 'profiles' === $scale['type'] ) {
				continue;
			}

			$unit    = null === $scale ? 'points' : $scale['unit'];
			$points  = self::keys( $data[ $id ]['points'] ?? array() );
			$percent = self::keys( $data[ $id ]['percent'] ?? array() );

			$result[] = array(
				'id'        => $id,
				'name'      => null === $scale ? $id : $scale['name'],
				'unit'      => $unit,
				'removed'   => null === $scale,
				'points'    => Stats::describe( $points ),
				'percent'   => Stats::describe( $percent ),
				'histogram' => Stats::histogram( 'percent' === $unit ? $percent : $points, $unit ),
			);
		}

		return $result;
	}

	/**
	 * Esiti e profili per scala (QM-050, QM-032): conteggio e percentuale sui tentativi, lead e conversione con il
	 * margine d'errore, tentativi senza valore. Un pareggio dà più valori allo stesso tentativo: le percentuali di una
	 * scala possono superare il 100 % (`ties`). Ordine: quello del quiz, poi i valori che il quiz non ha più.
	 *
	 * @param array<int, array<string, mixed>> $values     Righe per valore.
	 * @param array<int, array<string, mixed>> $bases      Tentativi con almeno un valore per scala e tipo.
	 * @param array<string, mixed>|null        $definition Descrizione.
	 * @param int                              $attempts   Tentativi del periodo.
	 * @return list<array<string, mixed>>
	 */
	private static function outcomes( array $values, array $bases, ?array $definition, int $attempts ): array {
		$groups = array();

		foreach ( $values as $row ) {
			$scale = (string) ( $row['scale'] ?? '' );
			$kind  = 'profile' === ( $row['kind'] ?? '' ) ? 'profile' : 'outcome';
			$value = (string) ( $row['value_id'] ?? '' );

			if ( '' !== $scale && '' !== $value ) {
				$groups[ $scale . '|' . $kind ]['values'][ $value ] = array( (int) ( $row['n'] ?? 0 ), (int) ( $row['leads'] ?? 0 ) );
			}
		}

		foreach ( $bases as $row ) {
			$key = (string) ( $row['scale'] ?? '' ) . '|' . ( 'profile' === ( $row['kind'] ?? '' ) ? 'profile' : 'outcome' );
			if ( isset( $groups[ $key ] ) ) {
				$groups[ $key ]['with']  = (int) ( $row['n'] ?? 0 );
				$groups[ $key ]['leads'] = (int) ( $row['leads'] ?? 0 );
			}
		}

		$labels = array();
		foreach ( null === $definition ? array() : $definition['outcomes'] as $outcome ) {
			$labels['outcome'][ $outcome['id'] ] = $outcome;
		}

		// Ordine delle scale: quello del quiz, poi le altre.
		$order = array_flip( null === $definition ? array() : array_column( $definition['scales'], 'id' ) );
		uksort(
			$groups,
			static function ( $a, $b ) use ( $order ) {
				list( $sa, $ka ) = explode( '|', (string) $a );
				list( $sb, $kb ) = explode( '|', (string) $b );

				return array( $order[ $sa ] ?? PHP_INT_MAX, $sa, $ka ) <=> array( $order[ $sb ] ?? PHP_INT_MAX, $sb, $kb );
			}
		);

		$result = array();

		foreach ( $groups as $key => $group ) {
			list( $scale_id, $kind ) = explode( '|', (string) $key );
			$scale                   = self::scale( $definition, $scale_id );
			$known                   = array();

			if ( 'profile' === $kind ) {
				foreach ( null === $scale ? array() : $scale['profiles'] as $profile ) {
					$known[ $profile['id'] ] = array(
						'label'  => $profile['name'],
						'status' => '',
					);
				}
			} else {
				foreach ( $labels['outcome'] ?? array() as $id => $outcome ) {
					$known[ $id ] = array(
						'label'  => $outcome['label'],
						'status' => $outcome['status'],
					);
				}
			}

			$rows  = array();
			$total = 0;
			$ids   = array_merge( array_keys( array_intersect_key( $known, $group['values'] ) ), array_keys( array_diff_key( $group['values'], $known ) ) );

			foreach ( $ids as $id ) {
				$id                = (string) $id;
				list( $n, $leads ) = $group['values'][ $id ];
				$total            += $n;
				$rows[]            = array(
					'id'        => $id,
					'label'     => $known[ $id ]['label'] ?? $id,
					'status'    => $known[ $id ]['status'] ?? '',
					'removed'   => ! isset( $known[ $id ] ),
					'count'     => $n,
					'percent'   => Stats::percent( $n, $attempts ),
					'ci'        => Stats::wilson( $n, $attempts ),
					'leads'     => $leads,
					'lead_rate' => Stats::percent( $leads, $n ),
					'lead_ci'   => Stats::wilson( $leads, $n ),
				);
			}

			$with     = (int) ( $group['with'] ?? $total );
			$result[] = array(
				'scale'      => $scale_id,
				'scale_name' => null === $scale ? $scale_id : $scale['name'],
				'kind'       => $kind,
				'attempts'   => $attempts,
				'with_value' => $with,
				'none'       => max( 0, $attempts - $with ),
				'ties'       => $total > $with,
				'rows'       => $rows,
			);
		}

		return $result;
	}

	/**
	 * Fasce della scala principale ricavate leggendo con le fasce **attuali** (decisione 2 della M6), con la stessa
	 * regola di Quizzes & Scoring (`BandResolver`: vale l'ultima fascia la cui soglia non supera il valore; quella "dal
	 * minimo" ha soglia `null`), nell'unità della scala. Conteggi, quota sui tentativi con un punteggio e conversione
	 * (QM-032). Senza fasce: lista vuota.
	 *
	 * @param array<string, mixed>      $attempts   `attempts()`.
	 * @param array<string, mixed>|null $main       Scala principale.
	 * @param array<string, mixed>|null $definition Descrizione.
	 * @return array{unit: string, scored: int, rows: list<array<string, mixed>>}
	 */
	private static function bands( array $attempts, ?array $main, ?array $definition ): array {
		$result = array(
			'unit'   => null === $main ? 'points' : $main['unit'],
			'scored' => 0,
			'rows'   => array(),
		);

		if ( null === $main || array() === $main['bands'] ) {
			return $result;
		}

		$labels = array();
		foreach ( (array) ( $definition['outcomes'] ?? array() ) as $outcome ) {
			$labels[ $outcome['id'] ] = $outcome['label'];
		}

		$bands = array_values( $main['bands'] );
		$rows  = array();
		$below = array( 0, 0 );

		foreach ( $bands as $i => $band ) {
			$rows[ $i ] = array(
				'from'       => $band['from'],
				'to'         => $bands[ $i + 1 ]['from'] ?? null,
				'outcome_id' => $band['outcome_id'],
				'label'      => '' === $band['outcome_id'] ? '' : ( $labels[ $band['outcome_id'] ] ?? $band['outcome_id'] ),
				'count'      => 0,
				'leads'      => 0,
			);
		}

		foreach ( $attempts['values'] as $value => $pair ) {
			$index = self::band_of( $bands, (float) $value );

			if ( null === $index ) {
				$below[0] += $pair[0];
				$below[1] += $pair[1];
				continue;
			}

			$rows[ $index ]['count'] += $pair[0];
			$rows[ $index ]['leads'] += $pair[1];
		}

		$scored = array_sum( array_column( $rows, 'count' ) ) + $below[0];

		foreach ( $rows as $i => $row ) {
			$rows[ $i ] += array(
				'percent'   => Stats::percent( $row['count'], $scored ),
				'lead_rate' => Stats::percent( $row['leads'], $row['count'] ),
				'lead_ci'   => Stats::wilson( $row['leads'], $row['count'] ),
			);
		}

		$result['scored'] = $scored;
		$result['rows']   = array_values( $rows );
		$result['below']  = $below[0];

		return $result;
	}

	/**
	 * Fascia di un valore (indice), `null` se è sotto la prima soglia e non c'è una fascia "dal minimo".
	 *
	 * @param list<array{from: float|null, outcome_id: string}> $bands Fasce dalla più bassa.
	 * @param float                                             $value Valore.
	 * @return int|null
	 */
	public static function band_of( array $bands, float $value ): ?int {
		$index = null;

		foreach ( $bands as $i => $band ) {
			// Confronto in centesimi, come il motore di Quizzes & Scoring (`Points`).
			if ( null !== $band['from'] && (int) round( $value * 100 ) < (int) round( $band['from'] * 100 ) ) {
				break;
			}

			$index = $i;
		}

		return $index;
	}

	/**
	 * Domande (QM-051…054). Per ognuna: righe (tentativi × riga del gruppo), mostrate, non mostrate, esiti, non
	 * registrate (solo fuori dai gruppi: tentativi coi dati incompleti che non hanno la domanda), distrattore,
	 * difficoltà (quota di giuste con le parziali a metà) e discriminazione (punto-biseriale corretta: correlazione fra
	 * il punteggio della domanda e quello del resto del quiz, A4), con le etichette delle soglie. Nell'ordine del form,
	 * le domande non più nel form in fondo; `problems` (in `assemble()`) le domande a discriminazione negativa.
	 *
	 * @param array<int, array<string, mixed>>    $rows       Righe di `quiz_items()`.
	 * @param array<string, array<string, mixed>> $meta       `question_meta()`.
	 * @param array<string, array<string, mixed>> $labels     Etichette delle opzioni (`SurveyReport::labels()`).
	 * @param array<string, int>                  $attempts   Conteggi dei tentativi.
	 * @param array<string, float|int>            $thresholds Soglie.
	 * @param array<int, string>                  $bank_texts Testi attuali delle domande della banca.
	 * @return list<array<string, mixed>>
	 */
	private static function questions( array $rows, array $meta, array $labels, array $attempts, array $thresholds, array $bank_texts = array() ): array {
		$items = array();

		foreach ( $rows as $row ) {
			$id   = (string) ( $row['question_id'] ?? '' );
			$bank = (int) ( $row['bank_id'] ?? 0 );
			$n    = (int) ( $row['n'] ?? 0 );

			if ( '' === $id || $n <= 0 ) {
				continue;
			}

			$key = $id . '|' . $bank;

			if ( ! isset( $items[ $key ] ) ) {
				$items[ $key ] = array(
					'id'          => $id,
					'bank_id'     => $bank,
					'rows'        => 0,
					'shown'       => 0,
					'correct'     => 0,
					'partial'     => 0,
					'wrong'       => 0,
					'unscored'    => 0,
					'sums'        => array_fill_keys( array( 'n', 'sx', 'sxx', 'sy', 'syy', 'sxy' ), 0.0 ),
					'distractors' => array(),
				);
			}

			$item          = &$items[ $key ];
			$item['rows'] += $n;

			if ( 1 !== (int) ( $row['shown'] ?? 0 ) ) {
				unset( $item );
				continue;
			}

			$item['shown'] += $n;
			$result         = (string) ( $row['result'] ?? '' );

			if ( ! isset( self::ITEM_SCORE[ $result ] ) ) {
				$item['unscored'] += $n;
				unset( $item );
				continue;
			}

			$item[ $result ] += $n;

			$x   = self::ITEM_SCORE[ $result ];
			$ny  = (float) ( $row['ny'] ?? 0 );
			$sy  = (float) ( $row['sy'] ?? 0 );
			$syy = (float) ( $row['syy'] ?? 0 );

			$item['sums']['n']   += $ny;
			$item['sums']['sx']  += $x * $ny;
			$item['sums']['sxx'] += $x * $x * $ny;
			$item['sums']['sy']  += $sy;
			$item['sums']['syy'] += $syy;
			$item['sums']['sxy'] += $x * $sy;

			$option = (string) ( $row['chosen_option_id'] ?? '' );
			if ( 'wrong' === $result && '' !== $option ) {
				$item['distractors'][ $option ] = ( $item['distractors'][ $option ] ?? 0 ) + $n;
			}

			unset( $item );
		}

		$min        = max( 1, (int) $thresholds['min_attempts'] );
		$incomplete = (int) ( $attempts['truncated'] ?? 0 ) + (int) ( $attempts['missing'] ?? 0 ) + (int) ( $attempts['unknown_version'] ?? 0 );
		$total      = (int) ( $attempts['total'] ?? 0 );
		$result     = array();

		// Solo le domande con righe nel periodo: una domanda senza righe non ha dati di cui parlare.
		uasort(
			$items,
			static function ( array $a, array $b ) use ( $meta ) {
				$oa = $meta[ $a['id'] ]['order'] ?? PHP_INT_MAX;
				$ob = $meta[ $b['id'] ]['order'] ?? PHP_INT_MAX;

				return array( $oa, $a['id'], $a['bank_id'] ) <=> array( $ob, $b['id'], $b['bank_id'] );
			}
		);

		foreach ( $items as $item ) {
			$info     = $meta[ $item['id'] ] ?? null;
			$in_group = null !== $info && $info['in_group'];
			$scored   = $item['correct'] + $item['partial'] + $item['wrong'];
			$s        = $item['sums'];

			// Fuori dai gruppi una riga per tentativo: i tentativi coi dati che mancano della domanda sono "non
			// registrati" fino al numero dei tentativi incompleti, gli altri non l'avevano nel quiz (non mostrata).
			$absent       = $in_group ? 0 : max( 0, $total - $item['rows'] );
			$not_recorded = min( $absent, $incomplete );
			$not_shown    = $item['rows'] - $item['shown'] + ( $absent - $not_recorded );
			$difficulty   = $scored > 0 ? ( $item['correct'] + 0.5 * $item['partial'] ) / $scored : null;
			$enough       = $scored >= $min;
			$r            = $s['n'] >= $min ? Stats::correlation( $s['n'], $s['sx'], $s['sxx'], $s['sy'], $s['syy'], $s['sxy'] ) : null;

			$distractor = null;
			if ( array() !== $item['distractors'] ) {
				arsort( $item['distractors'] );
				$option     = (string) array_key_first( $item['distractors'] );
				$count      = $item['distractors'][ $option ];
				$distractor = array(
					'option_id' => $option,
					'label'     => (string) ( $labels[ $item['id'] ]['items'][ 'o:' . $option ]['label'] ?? '' ),
					'count'     => $count,
					'of_wrong'  => Stats::percent( $count, $item['wrong'] ),
					'tied'      => count( array_keys( $item['distractors'], $count, true ) ) > 1,
				);
			}

			$result[] = array(
				'id'                 => $item['id'],
				'bank_id'            => $item['bank_id'],
				'label'              => null === $info ? '' : $info['label'],
				'group_label'        => null === $info ? '' : $info['group_label'],
				'in_group'           => $in_group,
				'removed'            => null === $info,
				// Domanda della banca: testo attuale, `null` se la domanda non c'è più (o Quizzes non lo offre).
				'bank_text'          => $item['bank_id'] > 0 ? ( $bank_texts[ $item['bank_id'] ] ?? null ) : null,
				'rows'               => $item['rows'],
				'base'               => $item['rows'] + $absent,
				'shown'              => $item['shown'],
				'not_shown'          => $not_shown,
				'not_recorded'       => $not_recorded,
				'scored'             => $scored,
				'unscored'           => $item['unscored'],
				'correct'            => $item['correct'],
				'partial'            => $item['partial'],
				'wrong'              => $item['wrong'],
				'correct_pct'        => Stats::percent( $item['correct'], $scored ),
				'partial_pct'        => Stats::percent( $item['partial'], $scored ),
				'wrong_pct'          => Stats::percent( $item['wrong'], $scored ),
				'difficulty'         => $difficulty,
				'difficulty_tag'     => $enough && null !== $difficulty ? self::difficulty_tag( $difficulty, $thresholds ) : '',
				'pairs'              => (int) $s['n'],
				'discrimination'     => $r,
				'discrimination_tag' => self::discrimination_tag( $r, (int) $s['n'], $min, $thresholds ),
				'distractor'         => $distractor,
			);
		}

		return $result;
	}

	/**
	 * Domande problematiche (QM-053): discriminazione negativa, dalla più negativa.
	 *
	 * @param list<array<string, mixed>> $questions Domande di `assemble()`.
	 * @return list<string> Chiavi `id|bank_id`.
	 */
	public static function problems( array $questions ): array {
		$negative = array_values(
			array_filter(
				$questions,
				static function ( array $q ): bool {
					return 'negative' === $q['discrimination_tag'];
				}
			)
		);

		usort(
			$negative,
			static function ( array $a, array $b ): int {
				return $a['discrimination'] <=> $b['discrimination'];
			}
		);

		return array_map(
			static function ( array $q ): string {
				return $q['id'] . '|' . $q['bank_id'];
			},
			$negative
		);
	}

	/**
	 * @param float                    $difficulty Quota di giuste (0…1).
	 * @param array<string, float|int> $thresholds Soglie.
	 * @return string `hard`, `easy` o `ok`.
	 */
	private static function difficulty_tag( float $difficulty, array $thresholds ): string {
		if ( $difficulty < (float) $thresholds['hard'] ) {
			return 'hard';
		}

		return $difficulty > (float) $thresholds['easy'] ? 'easy' : 'ok';
	}

	/**
	 * @param float|null               $r          Correlazione.
	 * @param int                      $pairs      Coppie usate.
	 * @param int                      $min        Tentativi minimi.
	 * @param array<string, float|int> $thresholds Soglie.
	 * @return string `''` (pochi tentativi), `same` (tutti la stessa risposta o lo stesso resto: non calcolabile),
	 *                `negative`, `weak`, `fair`, `good`.
	 */
	private static function discrimination_tag( ?float $r, int $pairs, int $min, array $thresholds ): string {
		if ( $pairs < $min ) {
			return '';
		}

		if ( null === $r ) {
			return 'same';
		}

		if ( $r < 0 ) {
			return 'negative';
		}

		if ( $r < (float) $thresholds['weak'] ) {
			return 'weak';
		}

		return $r < (float) $thresholds['good'] ? 'fair' : 'good';
	}

	/**
	 * Scala della descrizione per id.
	 *
	 * @param array<string, mixed>|null $definition Descrizione.
	 * @param string                    $id         Id.
	 * @return array<string, mixed>|null
	 */
	private static function scale( ?array $definition, string $id ): ?array {
		foreach ( null === $definition ? array() : $definition['scales'] as $scale ) {
			if ( $scale['id'] === $id ) {
				return $scale;
			}
		}

		return null;
	}

	/**
	 * `DECIMAL` del database come chiave leggibile, `null` se vuoto.
	 *
	 * @param mixed $value Valore.
	 * @return string|null
	 */
	private static function num( $value ): ?string {
		return null === $value || '' === (string) $value || ! is_numeric( $value ) ? null : Repository::number_key( (string) $value );
	}

	/**
	 * Chiavi della distribuzione come stringhe (PHP converte in intero le chiavi numeriche intere).
	 *
	 * @param array<int|string, int> $distribution Distribuzione.
	 * @return array<string, int>
	 */
	private static function keys( array $distribution ): array {
		$result = array();
		foreach ( $distribution as $key => $count ) {
			$result[ (string) $key ] = $count;
		}

		return $result;
	}
}
