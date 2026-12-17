<?php
/**
 * Report dei sondaggi di un form.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Reports;

use LogicooForm\Form\FormRepository;
use LogicooFormQuizSurveyMetrics\Fields\LikertValue;
use LogicooFormQuizSurveyMetrics\Fields\NpsValue;
use LogicooFormQuizSurveyMetrics\Form\FormState;
use LogicooFormQuizSurveyMetrics\Form\FormStatus;
use LogicooFormQuizSurveyMetrics\Form\LeadRule;
use LogicooFormQuizSurveyMetrics\Form\OptionPlan;
use LogicooFormQuizSurveyMetrics\Form\QuestionCards;
use LogicooFormQuizSurveyMetrics\Form\QuestionSettings;
use LogicooFormQuizSurveyMetrics\Indexing\QuestionCatalog;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Report dei sondaggi (docs/ARCHITECTURE.md §5.1, QM-010…016): domande nell'ordine del form, basi (valide, non
 * risposte, non mostrate), conteggi per opzione o distribuzione dei voti, percentuali, intervallo di Wilson, campione
 * piccolo e confronto col periodo precedente. `build()` legge da WordPress; il resto è logica pura.
 */
final class SurveyReport {

	/**
	 * Tipi che non sono domande (impaginazione, valori calcolati o nascosti, il gruppo stesso).
	 */
	public const LAYOUT_TYPES = array( 'html', 'section', 'hidden', 'total', 'total_quantity', 'repeater' );

	/**
	 * Report di un form, dalla cache se c'è.
	 *
	 * @param int                  $form_id Id del form.
	 * @param array<string, mixed> $args    `period`, `from`, `to` (già ripuliti), `compare` (bool: confronto col periodo
	 *                                      precedente, a scelta perché raddoppia le letture), `include_pending` (bool),
	 *                                      `rows` (id delle domande contate per riga, oltre a quelle delle impostazioni del
	 *                                      form). Domande nascoste e righe contate vengono dalle impostazioni del form
	 *                                      (`QuestionSettings`, M9a) e fanno parte della chiave della cache.
	 * @return array<string, mixed>
	 */
	public static function build( int $form_id, array $args = array() ): array {
		$zone     = wp_timezone();
		$period   = Period::from_request( (string) ( $args['period'] ?? Period::DEFAULT_KEY ), (string) ( $args['from'] ?? '' ), (string) ( $args['to'] ?? '' ), $zone, new \DateTimeImmutable( 'now', $zone ) );
		$settings = QuestionSettings::of( $form_id );
		$rows     = array_values( array_unique( array_merge( array_map( 'strval', (array) ( $args['rows'] ?? array() ) ), QuestionSettings::ids( $settings, 'rows' ) ) ) );
		$hidden   = QuestionSettings::ids( $settings, 'exclude' );
		sort( $rows );

		$key = array(
			'period'  => $period->to_array(),
			'compare' => ! empty( $args['compare'] ) && ! $period->is_all(),
			'pending' => ! empty( $args['include_pending'] ),
			'rows'    => $rows,
			'hidden'  => $hidden,
		);

		$report = Cache::remember(
			$form_id,
			$key,
			static function () use ( $form_id, $period, $zone, $key ) {
				return self::compute( $form_id, $period, $key['compare'] ? $period->previous( $zone ) : null, $key['pending'], $key['rows'], $key['hidden'] );
			}
		);

		// Lo stato (ricostruzione, ultimo controllo) e la regola di lead cambiano senza toccare i fatti: sempre freschi.
		$state                        = FormState::get( $form_id );
		$report['coverage']['status'] = FormStatus::of( $state );
		$report['lead']               = self::lead_state( $report['lead'], LeadRule::of( $form_id ), $state );

		return $report;
	}

	/**
	 * Calcolo senza cache.
	 *
	 * @param int         $form_id  Id del form.
	 * @param Period      $period   Periodo.
	 * @param Period|null $previous Periodo precedente.
	 * @param bool        $pending  Contare le risposte in attesa.
	 * @param string[]    $rows     Domande contate per riga.
	 * @param string[]    $hidden   Domande nascoste (id del campo o della Likert, M9a): fuori dal calcolo, elencate in
	 *                              `hidden`.
	 * @return array<string, mixed>
	 */
	public static function compute( int $form_id, Period $period, ?Period $previous, bool $pending, array $rows, array $hidden = array() ): array {
		$started = microtime( true );
		$fields  = ( new FormRepository() )->fields_by_id( $form_id );
		$state   = FormState::get( $form_id );
		$now     = new Repository( $period, $pending );
		$before  = null === $previous ? null : new Repository( $previous, $pending );
		$labels  = self::labels( Repository::dictionary( $form_id ), OptionPlan::options_of( $fields ) );

		$coverage               = $now->coverage( $form_id, $state['enabled_at'] );
		$coverage['enabled_at'] = $state['enabled_at'];
		$coverage['status']     = FormStatus::of( $state );
		$coverage_before        = null === $before ? null : $before->coverage( $form_id, $state['enabled_at'] );
		$entries_before         = null === $coverage_before ? 0 : $coverage_before['entries'];
		$thresholds             = (array) apply_filters( 'lfqsm_small_sample_thresholds', Stats::THRESHOLDS, $form_id );

		$data_now    = $now->aggregate( $form_id );
		$data_before = null === $before ? null : $before->aggregate( $form_id );
		// Campi con righe nei periodi letti: una domanda rimossa dal form resta finché ha risposte da mostrare, con
		// titolo e tipo della sua scheda (QM-094).
		$list = self::question_list( $fields, array_map( 'strval', array_keys( $data_now + (array) $data_before ) ), QuestionCards::get( $form_id ) );

		$questions = array();
		$skipped   = array();
		foreach ( $list['questions'] as $question ) {
			$id = $question['id'];

			if ( QuestionSettings::is_hidden( $question, $hidden ) ) {
				$likert = is_array( $question['likert'] ?? null ) ? (string) $question['likert']['parent'] : '';
				$key    = '' !== $likert ? $likert : $id;

				$skipped[ $key ] = array(
					'id'          => $key,
					'label'       => '' !== $likert ? (string) $question['likert']['question'] : (string) $question['label'],
					'group_label' => (string) $question['group_label'],
				);
				continue;
			}

			// Domanda rimossa senza scheda (tolta prima di QM-094): a scelta se il dizionario ha le sue opzioni,
			// altrimenti numerica (Stelle).
			if ( $question['removed'] && null === $question['removed_at'] && ! isset( $labels[ $id ] ) ) {
				$question['kind']     = 'number';
				$question['multiple'] = false;
			}

			$questions[] = self::question(
				$question,
				$data_now[ $id ] ?? self::blank(),
				null === $data_before ? null : ( $data_before[ $id ] ?? self::blank() ),
				$coverage['entries'],
				$entries_before,
				$labels[ $id ] ?? self::no_labels(),
				in_array( $id, $rows, true ),
				$thresholds
			);
		}

		$questions = self::likert_blocks( $questions, $thresholds );

		return array(
			'form_id'      => $form_id,
			'period'       => $period->to_array(),
			'previous'     => null === $previous ? null : $previous->to_array() + array( 'entries' => $entries_before ),
			'coverage'     => $coverage,
			'lead'         => self::lead( $coverage, $coverage_before ),
			'questions'    => $questions,
			'not_analysed' => $list['not_analysed'],
			'hidden'       => array_values( $skipped ),
			'seconds'      => round( microtime( true ) - $started, 3 ),
		);
	}

	/**
	 * Cifre dei lead del periodo (QM-031): completamenti (risposte contate, D4), lead, conversione con l'intervallo di
	 * Wilson, e il periodo precedente. Logica pura.
	 *
	 * @param array<string, mixed>      $now    Copertura del periodo (`Repository::coverage()`).
	 * @param array<string, mixed>|null $before Copertura del periodo precedente.
	 * @return array<string, mixed>
	 */
	public static function lead( array $now, ?array $before ): array {
		$completions = (int) ( $now['entries'] ?? 0 );
		$leads       = (int) ( $now['leads'] ?? 0 );
		$rate        = Stats::percent( $leads, $completions );
		$prior       = null === $before ? null : Stats::percent( (int) ( $before['leads'] ?? 0 ), (int) ( $before['entries'] ?? 0 ) );

		return array(
			'completions'          => $completions,
			'leads'                => $leads,
			'rate'                 => $rate,
			'ci'                   => Stats::wilson( $leads, $completions ),
			'previous_completions' => null === $before ? null : (int) ( $before['entries'] ?? 0 ),
			'previous_leads'       => null === $before ? null : (int) ( $before['leads'] ?? 0 ),
			'previous_rate'        => $prior,
			'delta'                => Stats::delta( $rate, $prior ),
		);
	}

	/**
	 * Regola del form e accordo dei fatti con lei, fuori dalla cache: `rule` (il form ha una regola: senza, nessuna
	 * cifra di lead), `recalculating` (la ricostruzione in corso è partita da fatti scritti con un'altra regola, o i
	 * fatti non hanno la regola attuale e una ricostruzione è in corso: QM-033) e `stale` (stessa cosa, ma nessuna ricostruzione in corso: serve "Rebuild metrics").
	 *
	 * @param array<string, mixed>      $lead  Cifre di `lead()`.
	 * @param array<string, mixed>|null $rule  Regola (`LeadRule::of()`).
	 * @param array<string, mixed>      $state Stato del form (`FormState::get()`).
	 * @return array<string, mixed>
	 */
	public static function lead_state( array $lead, ?array $rule, array $state ): array {
		$running = 'running' === ( $state['rebuild']['status'] ?? '' );
		$hash    = (string) ( $state['lead_hash'] ?? '' );
		$stale   = LeadRule::hash( $rule ) !== $hash;
		// La ricostruzione registra subito l'impronta nuova: durante il lavoro conta quella da cui è partita.
		$changed = $running && (string) ( $state['rebuild']['lead_from'] ?? $hash ) !== $hash;

		return array(
			'rule'          => null !== $rule,
			'stale'         => $stale && ! $running,
			'recalculating' => null !== $rule && ( $changed || ( $stale && $running ) ),
		) + $lead;
	}

	/**
	 * Domande analizzabili nell'ordine del form (i figli di un gruppo subito dopo il gruppo), poi i campi rimossi con
	 * righe nei fatti; gli altri campi con un'etichetta in `not_analysed` (QM-010). Con le schede (QM-094) una domanda
	 * rimossa ha titolo e tipo della sua scheda e `removed_at`; senza scheda `removed_at` è null (titolo con l'id).
	 * Una domanda attuale con un cambio di tipo nella scheda ha `type_change` (`QuestionCards::last_change()`).
	 *
	 * @param array<string, array<string, mixed>> $fields     Campi del form (`fields_by_id()`, piatto).
	 * @param string[]                            $fact_ids   Campi con righe nei fatti.
	 * @param array<string, array<string, mixed>> $cards      Schede delle domande (`QuestionCards::get()`).
	 * @return array{questions: array<int, array<string, mixed>>, not_analysed: array<int, array<string, string>>}
	 */
	public static function question_list( array $fields, array $fact_ids, array $cards = array() ): array {
		$top      = QuestionCatalog::questions( $fields );
		$groups   = QuestionCatalog::group_questions( $fields );
		$children = array();

		foreach ( $fields as $field ) {
			if ( is_array( $field ) && is_array( $field['fields'] ?? null ) ) {
				foreach ( $field['fields'] as $child ) {
					if ( is_array( $child ) && isset( $child['id'] ) ) {
						$children[ (string) $child['id'] ] = true;
					}
				}
			}
		}

		$questions    = array();
		$not_analysed = array();
		$seen         = array();

		foreach ( $fields as $key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$id   = (string) ( $field['id'] ?? $key );
			$type = (string) ( $field['type'] ?? '' );

			if ( isset( $children[ $id ] ) ) {
				continue;
			}

			if ( isset( $top[ $id ] ) ) {
				$questions[] = self::question_meta( $id, $field, '' );
				$seen[ $id ] = true;
				continue;
			}

			// Gruppo ripetibile: figli analizzabili come domande, gli altri in `not_analysed` con "Gruppo — Campo".
			if ( is_array( $field['fields'] ?? null ) ) {
				foreach ( $field['fields'] as $child ) {
					$child_id   = is_array( $child ) ? (string) ( $child['id'] ?? '' ) : '';
					$child_type = is_array( $child ) ? (string) ( $child['type'] ?? '' ) : '';
					if ( isset( $groups[ $id ][ $child_id ] ) ) {
						$questions[]       = self::question_meta( $child_id, $child, (string) ( $field['label'] ?? '' ) );
						$seen[ $child_id ] = true;
					} elseif ( '' !== $child_id && '' !== $child_type && ! in_array( $child_type, self::LAYOUT_TYPES, true ) ) {
						$not_analysed[] = array(
							'id'          => $child_id,
							'label'       => (string) ( $child['label'] ?? '' ),
							'type'        => $child_type,
							'group_label' => (string) ( $field['label'] ?? '' ),
						);
					}
				}
				continue;
			}

			if ( ! in_array( $type, self::LAYOUT_TYPES, true ) && '' !== $type ) {
				$not_analysed[] = array(
					'id'          => $id,
					'label'       => (string) ( $field['label'] ?? '' ),
					'type'        => $type,
					'group_label' => '',
				);
			}
		}

		foreach ( $questions as $i => $question ) {
			$card = $cards[ $question['id'] ] ?? null;

			$questions[ $i ]['type_change'] = is_array( $card ) ? QuestionCards::last_change( $card ) : null;
		}

		$removed = array_values( array_diff( array_map( 'strval', $fact_ids ), array_keys( $seen ) ) );
		sort( $removed );

		foreach ( $removed as $id ) {
			$card = $cards[ $id ] ?? null;

			if ( is_array( $card ) ) {
				$questions[] = self::card_meta( $id, $card );
				continue;
			}

			$questions[] = array(
				'id'          => $id,
				'label'       => '',
				'group_label' => '',
				'type'        => '',
				'kind'        => 'choice',
				'multiple'    => true,
				'scale'       => 0,
				'min'         => 1,
				'removed'     => true,
				'removed_at'  => null,
				'type_change' => null,
			);
		}

		return array(
			'questions'    => $questions,
			'not_analysed' => $not_analysed,
		);
	}

	/**
	 * Etichette e ordine delle opzioni di ogni campo (D5, docs/ARCHITECTURE.md §5.1). Chiavi: `o:{id}` opzione con id,
	 * `l:{hash}` opzione attuale senza id (form mai risalvato dal core 1.10.0), `x:{hash}` valore "Other".
	 *
	 * @param array<int, array<string, mixed>>                          $dictionary Righe di `lfqsm_options`.
	 * @param array<string, array<string, array{0: string, 1: string}>> $current    Opzioni attuali (`OptionPlan::options_of()`).
	 * @return array<string, array{order: string[], items: array<string, array<string, mixed>>, map: array<string, string>}>
	 */
	public static function labels( array $dictionary, array $current ): array {
		$result = array();

		foreach ( $current as $field_id => $options ) {
			$field_id            = (string) $field_id;
			$result[ $field_id ] = self::no_labels();

			foreach ( $options as $pair ) {
				$key = '' !== $pair[0] ? 'o:' . $pair[0] : 'l:' . md5( $pair[1] );

				$result[ $field_id ]['order'][]       = $key;
				$result[ $field_id ]['items'][ $key ] = array(
					'kind'     => 'option',
					'label'    => $pair[1],
					'previous' => array(),
				);
			}
		}

		foreach ( $dictionary as $row ) {
			$field_id = (string) ( $row['field_id'] ?? '' );
			$option   = (string) ( $row['option_id'] ?? '' );
			$other    = (string) ( $row['other_hash'] ?? '' );
			$label    = (string) ( $row['label'] ?? '' );

			if ( ! isset( $result[ $field_id ] ) ) {
				$result[ $field_id ] = self::no_labels();
			}

			$entry = &$result[ $field_id ];

			if ( '' !== $other ) {
				// Un valore "Other" uguale a un'opzione attuale senza id è quell'opzione.
				if ( isset( $entry['items'][ 'l:' . $other ] ) ) {
					$entry['map'][ 'x:' . $other ] = 'l:' . $other;
				} else {
					$entry['items'][ 'x:' . $other ] = array(
						'kind'     => 'other',
						'label'    => $label,
						'previous' => array(),
					);
				}
				unset( $entry );
				continue;
			}

			if ( '' === $option ) {
				unset( $entry );
				continue;
			}

			$key = 'o:' . $option;

			if ( ! isset( $entry['items'][ $key ] ) ) {
				// Opzione non più nel form: l'ultima etichetta vince (righe in ordine di id).
				$entry['items'][ $key ] = array(
					'kind'     => 'removed',
					'label'    => $label,
					'previous' => array(),
				);
			} elseif ( 'removed' === $entry['items'][ $key ]['kind'] ) {
				if ( $entry['items'][ $key ]['label'] !== $label ) {
					$entry['items'][ $key ]['previous'][] = $entry['items'][ $key ]['label'];
				}
				$entry['items'][ $key ]['label'] = $label;
			} elseif ( $entry['items'][ $key ]['label'] !== $label && ! in_array( $label, $entry['items'][ $key ]['previous'], true ) ) {
				$entry['items'][ $key ]['previous'][] = $label;
			}

			unset( $entry );
		}

		// Ordine: attuali nell'ordine del form, poi rimosse, poi "Other values".
		foreach ( $result as $field_id => $entry ) {
			foreach ( array( 'removed', 'other' ) as $kind ) {
				foreach ( $entry['items'] as $key => $item ) {
					if ( $kind === $item['kind'] ) {
						$result[ $field_id ]['order'][] = $key;
					}
				}
			}

			foreach ( $result[ $field_id ]['items'] as $key => $item ) {
				$result[ $field_id ]['items'][ $key ]['previous'] = array_values( array_unique( array_diff( $item['previous'], array( $item['label'] ) ) ) );
			}
		}

		return $result;
	}

	/**
	 * Una domanda del report da conteggi grezzi.
	 *
	 * @param array<string, mixed>      $question       Domanda (`question_list()`).
	 * @param array<string, mixed>      $now            Conteggi del periodo (`bases`, `options` o `numbers`).
	 * @param array<string, mixed>|null $before         Conteggi del periodo precedente.
	 * @param int                       $entries        Risposte contate nel periodo.
	 * @param int                       $entries_before Risposte contate nel periodo precedente.
	 * @param array<string, mixed>      $labels         Etichette del campo (`labels()`).
	 * @param bool                      $by_row         Contare per riga (D6).
	 * @param array<string, int>        $thresholds     Soglie del campione.
	 * @return array<string, mixed>
	 */
	public static function question( array $question, array $now, ?array $before, int $entries, int $entries_before, array $labels, bool $by_row, array $thresholds ): array {
		$number = 'number' === $question['kind'];
		$by_row = $by_row || $number;
		$counts = self::counts( $now['bases'], $entries, $by_row );
		$prior  = null === $before ? null : self::counts( $before['bases'], $entries_before, $by_row );

		$result = $question + array(
			'counting' => $by_row ? 'rows' : 'people',
			'counts'   => $counts,
			'base'     => $counts['base'],
			'sample'   => Stats::sample( $counts['base'], $thresholds ),
		);

		if ( $number ) {
			$result['numbers'] = self::numbers( $now['numbers'] ?? array(), null === $before ? null : ( $before['numbers'] ?? array() ), (int) $question['scale'], $now['number_leads'] ?? array(), (int) ( $question['min'] ?? 1 ) );

			if ( NpsValue::TYPE === ( $question['type'] ?? '' ) ) {
				$result['nps'] = Stats::nps( $now['numbers'] ?? array(), null === $before ? null : ( $before['numbers'] ?? array() ), $now['number_leads'] ?? array() );
			}

			return $result;
		}

		$result['options'] = self::choice_rows( $labels, $now['options'] ?? array(), null === $before ? null : ( $before['options'] ?? array() ), $counts['base'], null === $prior ? 0 : $prior['base'], $by_row );

		return $result;
	}

	/**
	 * Basi di una domanda (D8): valide, non risposte, non mostrate; la base è per partecipante o per riga.
	 *
	 * @param array<string, int> $bases   Conteggi di `Repository::bases()`.
	 * @param int                $entries Risposte contate.
	 * @param bool               $by_row  Base per riga.
	 * @return array<string, int>
	 */
	public static function counts( array $bases, int $entries, bool $by_row ): array {
		$with  = (int) ( $bases['with_question'] ?? 0 );
		$valid = (int) ( $bases['valid'] ?? 0 );
		// Risposte registrate col tipo di prima di un cambio di natura (QM-094b): né mostrate né nascoste, solo escluse.
		$early = (int) ( $bases['earlier'] ?? 0 );
		$rows  = (int) ( $bases['rows'] ?? 0 );
		$vrows = (int) ( $bases['valid_rows'] ?? 0 );
		$base  = $by_row ? $vrows : $valid;
		$leads = (int) ( $by_row ? ( $bases['valid_rows_leads'] ?? 0 ) : ( $bases['valid_leads'] ?? 0 ) );

		return array(
			'entries'       => $entries,
			'with_question' => $with,
			'valid'         => $valid,
			'unanswered'    => max( 0, $with - $valid ),
			'not_shown'     => max( 0, $entries - $early - $with ),
			'earlier'       => $early,
			'rows'          => $rows,
			'valid_rows'    => $vrows,
			'base'          => $base,
			// Lead fra chi ha risposto (o fra le righe valide): termine di paragone della conversione per opzione.
			'leads'         => $leads,
			'lead_rate'     => Stats::percent( $leads, $base ),
		);
	}

	/**
	 * Righe delle opzioni: conteggio, percentuale sulla base, quota sulle scelte, Wilson, confronto.
	 *
	 * @param array<string, mixed>                  $labels      Etichette del campo.
	 * @param array<int, array<string, mixed>>      $now         Conteggi del periodo (`Repository::options()`).
	 * @param array<int, array<string, mixed>>|null $before      Conteggi del periodo precedente.
	 * @param int                                   $base        Base del periodo.
	 * @param int                                   $base_before Base del periodo precedente.
	 * @param bool                                  $by_row      Contare per riga.
	 * @return array<int, array<string, mixed>>
	 */
	public static function choice_rows( array $labels, array $now, ?array $before, int $base, int $base_before, bool $by_row ): array {
		$current = self::by_key( $labels, $now );
		$prior   = null === $before ? array() : self::by_key( $labels, $before );
		$choices = 0;

		foreach ( $current as $pair ) {
			$choices += $pair['rows'];
		}

		$rows = array();
		foreach ( $labels['order'] as $key ) {
			$item = $labels['items'][ $key ];
			$has  = isset( $current[ $key ] ) || isset( $prior[ $key ] );

			if ( 'option' !== $item['kind'] && ! $has ) {
				continue;
			}

			$rows[] = self::choice_row( $key, $item, $current[ $key ] ?? null, $prior[ $key ] ?? null, $base, $base_before, $by_row, $choices, null !== $before );
		}

		// Conteggi senza riga nel dizionario (dizionario incompleto): mai persi, in coda come "Other".
		foreach ( array_keys( $current + $prior ) as $key ) {
			if ( ! isset( $labels['items'][ $key ] ) ) {
				$item   = array(
					'kind'     => 0 === strpos( $key, 'o:' ) ? 'removed' : 'other',
					'label'    => '',
					'previous' => array(),
				);
				$rows[] = self::choice_row( $key, $item, $current[ $key ] ?? null, $prior[ $key ] ?? null, $base, $base_before, $by_row, $choices, null !== $before );
			}
		}

		return $rows;
	}

	/**
	 * Distribuzione dei voti con media, mediana e confronto della media; la scala piena (1…5, 1…10 o 0…10 per l'NPS)
	 * con i valori senza voti.
	 *
	 * @param array<string, int>      $now    Distribuzione del periodo.
	 * @param array<string, int>|null $before Distribuzione del periodo precedente.
	 * @param int                     $scale  Valore massimo della scala (0 se non nota).
	 * @param array<string, int>      $leads  Lead per valore (M5b).
	 * @param int                     $min    Primo valore della scala (0 per l'NPS).
	 * @return array<string, mixed>
	 */
	public static function numbers( array $now, ?array $before, int $scale, array $leads = array(), int $min = 1 ): array {
		$distribution = array();
		for ( $value = $scale > 0 ? $min : 1; $value <= $scale; $value++ ) {
			$distribution[ (string) $value ] = 0;
		}
		foreach ( $now as $value => $count ) {
			$distribution[ (string) $value ] = (int) $count;
		}
		uksort(
			$distribution,
			static function ( $a, $b ) {
				return (float) $a <=> (float) $b;
			}
		);

		$stats = Stats::describe( $now );
		$prior = null === $before ? null : Stats::describe( $before );
		$total = $stats['count'];

		$items = array();
		foreach ( $distribution as $value => $count ) {
			$lead    = (int) ( $leads[ (string) $value ] ?? 0 );
			$items[] = array(
				'value'     => (string) $value,
				'count'     => $count,
				'percent'   => Stats::percent( $count, $total ),
				'leads'     => $lead,
				'lead_rate' => Stats::percent( $lead, $count ),
			);
		}

		return array(
			'distribution'  => $items,
			'count'         => $total,
			'mean'          => $stats['mean'],
			'median'        => $stats['median'],
			'previous_mean' => null === $prior ? null : $prior['mean'],
			'delta_mean'    => null === $prior ? null : Stats::delta( $stats['mean'], $prior['mean'] ),
		);
	}

	/**
	 * Conteggi di una domanda senza righe nel periodo.
	 *
	 * @return array{bases: array<string, int>, options: array<int, mixed>, numbers: array<string, int>}
	 */
	private static function blank(): array {
		return array(
			'bases'        => array(
				'with_question' => 0,
				'valid'         => 0,
				'rows'          => 0,
				'valid_rows'    => 0,
			),
			'options'      => array(),
			'numbers'      => array(),
			'number_leads' => array(),
		);
	}

	/**
	 * Etichette vuote.
	 *
	 * @return array{order: string[], items: array<string, mixed>, map: array<string, string>}
	 */
	private static function no_labels(): array {
		return array(
			'order' => array(),
			'items' => array(),
			'map'   => array(),
		);
	}

	/**
	 * Metadati di una domanda.
	 *
	 * @param string               $id          Id del campo.
	 * @param array<string, mixed> $field       Campo.
	 * @param string               $group_label Etichetta del gruppo ripetibile ('' fuori dai gruppi).
	 * @return array<string, mixed>
	 */
	private static function question_meta( string $id, array $field, string $group_label ): array {
		$type   = (string) ( $field['type'] ?? '' );
		$number = in_array( $type, QuestionCatalog::NUMERIC_TYPES, true );

		return array(
			'id'          => $id,
			'label'       => (string) ( $field['label'] ?? '' ),
			'group_label' => $group_label,
			'type'        => $type,
			'kind'        => $number ? 'number' : 'choice',
			'multiple'    => 'checkbox' === $type,
			'scale'       => $number ? ( NpsValue::TYPE === $type || 'slider' === (string) ( $field['rating_mode'] ?? 'stars' ) ? 10 : 5 ) : 0,
			'min'         => NpsValue::TYPE === $type ? 0 : 1,
			'removed'     => false,
			'removed_at'  => null,
			'type_change' => null,
			'likert'      => LikertValue::ROW_TYPE === $type
				? array(
					'parent'    => (string) ( $field[ LikertValue::ROW_PARENT ] ?? '' ),
					'statement' => (string) ( $field[ LikertValue::ROW_STATEMENT ] ?? '' ),
					'question'  => (string) ( $field[ LikertValue::ROW_QUESTION ] ?? '' ),
				)
				: null,
		);
	}

	/**
	 * Domanda rimossa dalla sua scheda (QM-094): titolo, gruppo e ultimo tipo registrato. Un'affermazione Likert tolta
	 * resta fuori dal blocco della sua Likert (`likert` null): il suo titolo è già "Domanda — Affermazione".
	 *
	 * @param string               $id   Id del campo.
	 * @param array<string, mixed> $card Scheda (`QuestionCards`).
	 * @return array<string, mixed>
	 */
	private static function card_meta( string $id, array $card ): array {
		$types  = QuestionCards::types( $card );
		$latest = array() === $types
			? array(
				'type'  => (string) ( $card['type'] ?? '' ),
				'kind'  => 'choice',
				'scale' => 0,
				'min'   => 1,
			)
			: end( $types );

		return array(
			'id'          => $id,
			'label'       => (string) ( $card['label'] ?? '' ),
			'group_label' => (string) ( $card['group'] ?? '' ),
			'type'        => $latest['type'],
			'kind'        => $latest['kind'],
			'multiple'    => 'checkbox' === $latest['type'],
			'scale'       => $latest['scale'],
			'min'         => $latest['min'],
			'removed'     => true,
			'removed_at'  => (string) ( $card['removed_at'] ?? '' ),
			'type_change' => QuestionCards::last_change( $card ),
			'likert'      => null,
		);
	}

	/**
	 * Likert (QM-012, M8b): le affermazioni dello stesso campo diventano un blocco solo, al posto della prima, con le
	 * cifre di ogni affermazione (`Stats::likert()`) e i gradi attuali. Ogni affermazione resta la domanda a scelta già
	 * calcolata (`statements`), così distribuzione, confronto e lead sono quelli delle altre domande. Logica pura.
	 *
	 * @param array<int, array<string, mixed>> $questions  Domande calcolate (`question()`).
	 * @param array<string, int>               $thresholds Soglie del campione.
	 * @return array<int, array<string, mixed>>
	 */
	public static function likert_blocks( array $questions, array $thresholds = Stats::THRESHOLDS ): array {
		$result = array();
		$blocks = array();

		foreach ( $questions as $question ) {
			$likert = $question['likert'] ?? null;

			if ( ! is_array( $likert ) || '' === $likert['parent'] ) {
				$result[] = $question;
				continue;
			}

			$question['likert_stats'] = Stats::likert( (array) ( $question['options'] ?? array() ) );
			$parent                   = $likert['parent'];

			if ( ! isset( $blocks[ $parent ] ) ) {
				$blocks[ $parent ] = count( $result );
				$result[]          = array(
					'id'          => $parent,
					'label'       => $likert['question'],
					'group_label' => '',
					'type'        => LikertValue::TYPE,
					'kind'        => 'likert',
					'removed'     => false,
					'counting'    => 'people',
					'grades'      => array_values(
						array_map(
							static function ( array $option ): string {
								return (string) $option['label'];
							},
							array_filter(
								(array) ( $question['options'] ?? array() ),
								static function ( array $option ): bool {
									return 'option' === $option['kind'];
								}
							)
						)
					),
					'statements'  => array(),
				);
			}

			$result[ $blocks[ $parent ] ]['statements'][] = $question;
		}

		foreach ( $blocks as $index ) {
			$bases = array_map(
				static function ( array $statement ): int {
					return (int) $statement['base'];
				},
				$result[ $index ]['statements']
			);

			// Il campione più piccolo decide l'avviso: un'affermazione con poche risposte non va letta come tendenza.
			$result[ $index ]['base']   = array() === $bases ? 0 : min( $bases );
			$result[ $index ]['sample'] = Stats::sample( $result[ $index ]['base'], $thresholds );
		}

		return $result;
	}

	/**
	 * Conteggi grezzi per chiave del report (`o:`, `l:`, `x:`), con i valori "Other" fusi nelle opzioni senza id.
	 *
	 * @param array<string, mixed>             $labels Etichette del campo.
	 * @param array<int, array<string, mixed>> $rows   Conteggi di `Repository::options()`.
	 * @return array<string, array{people: int, rows: int, people_leads: int, rows_leads: int}>
	 */
	private static function by_key( array $labels, array $rows ): array {
		$result = array();

		foreach ( $rows as $row ) {
			$option = (string) ( $row['option_id'] ?? '' );
			$key    = '' !== $option ? 'o:' . $option : 'x:' . (string) ( $row['other_hash'] ?? '' );
			$key    = $labels['map'][ $key ] ?? $key;

			if ( ! isset( $result[ $key ] ) ) {
				$result[ $key ] = array(
					'people'       => 0,
					'rows'         => 0,
					'people_leads' => 0,
					'rows_leads'   => 0,
				);
			}

			$result[ $key ]['people']       += (int) $row['people'];
			$result[ $key ]['rows']         += (int) $row['rows'];
			$result[ $key ]['people_leads'] += (int) ( $row['people_leads'] ?? 0 );
			$result[ $key ]['rows_leads']   += (int) ( $row['rows_leads'] ?? 0 );
		}

		return $result;
	}

	/**
	 * Una riga di opzione.
	 *
	 * @param string                  $key         Chiave.
	 * @param array<string, mixed>    $item        Etichetta e tipo.
	 * @param array<string, int>|null $now         Conteggi del periodo.
	 * @param array<string, int>|null $before      Conteggi del periodo precedente.
	 * @param int                     $base        Base del periodo.
	 * @param int                     $base_before Base del periodo precedente.
	 * @param bool                    $by_row      Contare per riga.
	 * @param int                     $choices     Scelte del periodo (somma delle righe).
	 * @param bool                    $compare     C'è un periodo precedente.
	 * @return array<string, mixed>
	 */
	private static function choice_row( string $key, array $item, ?array $now, ?array $before, int $base, int $base_before, bool $by_row, int $choices, bool $compare ): array {
		$field   = $by_row ? 'rows' : 'people';
		$count   = (int) ( $now[ $field ] ?? 0 );
		$percent = Stats::percent( $count, $base );
		$prior   = $compare ? Stats::percent( (int) ( $before[ $field ] ?? 0 ), $base_before ) : null;
		$leads   = (int) ( $now[ $field . '_leads' ] ?? 0 );

		return array(
			'key'              => $key,
			'kind'             => $item['kind'],
			'label'            => $item['label'],
			'previous_labels'  => $item['previous'],
			'count'            => $count,
			'percent'          => $percent,
			'share'            => Stats::percent( (int) ( $now['rows'] ?? 0 ), $choices ),
			'ci'               => Stats::wilson( $count, $base ),
			'previous_count'   => $compare ? (int) ( $before[ $field ] ?? 0 ) : null,
			'previous_percent' => $prior,
			'delta'            => Stats::delta( $percent, $prior ),
			// QM-032: quanti di chi ha scelto l'opzione sono lead ("chi sceglie B diventa lead nel 48 % dei casi").
			'leads'            => $leads,
			'lead_rate'        => Stats::percent( $leads, $count ),
			'lead_ci'          => Stats::wilson( $leads, $count ),
		);
	}
}
