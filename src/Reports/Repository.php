<?php
/**
 * Query del report.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Reports;

use LogicooFormQuizSurveyMetrics\Database\Schema;
use LogicooFormQuizSurveyMetrics\Indexing\QuestionCatalog;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabelle proprie (`%i`); {$where} viene da `where()` e contiene solo nomi di colonna fissi e segnaposto, i valori passano tutti da prepare(); cache in Reports\Cache.

/**
 * Query aggregate e preparate sui fatti (docs/ARCHITECTURE.md §5.1). Ignorano `generation`: una risposta ha righe di una
 * sola generazione (ogni scrittura cancella prima le sue righe).
 */
final class Repository {

	/**
	 * Stati contati.
	 *
	 * @var string[]
	 */
	private $statuses;

	/**
	 * Periodo.
	 *
	 * @var Period
	 */
	private $period;

	/**
	 * Costruttore.
	 *
	 * @param Period $period          Periodo.
	 * @param bool   $include_pending Contare anche le risposte in attesa (D4).
	 */
	public function __construct( Period $period, bool $include_pending = false ) {
		$this->period   = $period;
		$this->statuses = $include_pending ? array( 'confirmed', 'pending' ) : array( 'confirmed' );
	}

	/**
	 * Risposte contate nel periodo, prima e ultima data, quante arrivate prima dell'accensione (D13), quante lead
	 * (M5b: `is_lead` fuori dall'indice, +2 ms su 100 000 risposte con MariaDB, misurato il 2026-12-04).
	 *
	 * @param int    $form_id    Id del form.
	 * @param string $enabled_at Data UTC dell'accensione (vuota se mai).
	 * @return array{entries: int, first: string, last: string, before_enabled: int, leads: int}
	 */
	public function coverage( int $form_id, string $enabled_at ): array {
		global $wpdb;

		$table                = Schema::table( Schema::ENTRIES );
		list( $where, $args ) = $this->where( $form_id );

		// La data sta nella prima colonna che la usa, prima del nome della tabella.
		$args = array_merge( array( '' === $enabled_at ? '1000-01-01 00:00:00' : $enabled_at, $table ), $args );

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT COUNT(*) AS n, MIN(created_at) AS first, MAX(created_at) AS last, SUM( CASE WHEN created_at < %s THEN 1 ELSE 0 END ) AS before_enabled, SUM(is_lead) AS leads FROM %i WHERE {$where}", $args ),
			ARRAY_A
		);

		return array(
			'entries'        => (int) ( $row['n'] ?? 0 ),
			'first'          => (string) ( $row['first'] ?? '' ),
			'last'           => (string) ( $row['last'] ?? '' ),
			'before_enabled' => (int) ( $row['before_enabled'] ?? 0 ),
			'leads'          => (int) ( $row['leads'] ?? 0 ),
		);
	}

	/**
	 * Tutti i conteggi del form nel periodo in **una** query (docs/ARCHITECTURE.md §5.1): gruppi per campo, stato della
	 * riga, opzione, valore "Other" e numero, con le somme dei segni (`Indexing\Marks`). L'indice `form_field_report`
	 * copre la query e ne segue l'ordine di raggruppamento.
	 *
	 * @param int $form_id Id del form.
	 * @return array<string, array<string, mixed>> Per campo, la forma di `fold()`.
	 */
	public function aggregate( int $form_id ): array {
		global $wpdb;

		$table                = Schema::table( Schema::ANSWERS );
		list( $where, $args ) = $this->where( $form_id );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT field_id, state, option_id, other_hash, num_value, COUNT(*) AS n,
					SUM(marks & 1) AS m_question, SUM((marks >> 1) & 1) AS m_valid, SUM((marks >> 2) & 1) AS m_option, SUM((marks >> 3) & 1) AS m_row,
					SUM((marks & 18) = 18) AS l_valid, SUM((marks & 20) = 20) AS l_option, SUM((marks & 24) = 24) AS l_row, SUM((marks >> 4) & 1) AS l_n
				FROM %i WHERE {$where}
				GROUP BY field_id, state, option_id, other_hash, num_value",
				array_merge( array( $table ), $args )
			),
			ARRAY_A
		);

		return self::fold( (array) $rows );
	}

	/**
	 * Gruppi di `aggregate()` → per campo: basi (`with_question`, `valid`, `rows`, `valid_rows` e i lead fra le valide,
	 * `valid_leads` e `valid_rows_leads`), conteggi per opzione (`people`, `rows`, `people_leads`, `rows_leads`) e
	 * distribuzione dei numeri (`numbers`, con i lead in `number_leads`), più `earlier` (risposte registrate col tipo di
	 * prima di un cambio di natura, QM-094b). I lead vengono dal bit 16 di `marks` (M5a):
	 * stessa query, nessuna lettura in più. Logica pura.
	 *
	 * @param array<int, array<string, mixed>> $groups Gruppi.
	 * @return array<string, array{bases: array<string, int>, options: array<int, array<string, mixed>>, numbers: array<string, int>, number_leads: array<string, int>}>
	 */
	public static function fold( array $groups ): array {
		$fields = array();

		foreach ( $groups as $group ) {
			$field = (string) $group['field_id'];

			if ( ! isset( $fields[ $field ] ) ) {
				$fields[ $field ] = array(
					'bases'        => array(
						'with_question'    => 0,
						'valid'            => 0,
						'rows'             => 0,
						'valid_rows'       => 0,
						'valid_leads'      => 0,
						'valid_rows_leads' => 0,
						'earlier'          => 0,
					),
					'options'      => array(),
					'numbers'      => array(),
					'number_leads' => array(),
				);
			}

			$f   = &$fields[ $field ];
			$n   = (int) $group['n'];
			$row = (int) $group['m_row'];

			// Righe scritte col tipo di prima di un cambio di natura (QM-094b): solo contate, fuori da basi e cifre.
			if ( QuestionCatalog::EARLIER === $group['state'] ) {
				$f['bases']['earlier'] += (int) $group['m_question'];
				unset( $f );
				continue;
			}

			$f['bases']['with_question'] += (int) $group['m_question'];
			$f['bases']['valid']         += (int) $group['m_valid'];
			$f['bases']['rows']          += $row;
			$f['bases']['valid_leads']   += (int) ( $group['l_valid'] ?? 0 );

			if ( 'answered' === $group['state'] ) {
				$f['bases']['valid_rows']       += $row;
				$f['bases']['valid_rows_leads'] += (int) ( $group['l_row'] ?? 0 );

				$option = (string) ( $group['option_id'] ?? '' );
				$other  = (string) ( $group['other_hash'] ?? '' );

				if ( '' !== $option || '' !== $other ) {
					$f['options'][] = array(
						'option_id'    => $option,
						'other_hash'   => $other,
						'people'       => (int) $group['m_option'],
						'rows'         => $n,
						'people_leads' => (int) ( $group['l_option'] ?? 0 ),
						'rows_leads'   => (int) ( $group['l_n'] ?? 0 ),
					);
				} elseif ( null !== $group['num_value'] && '' !== (string) $group['num_value'] ) {
					$key                       = self::number_key( (string) $group['num_value'] );
					$f['numbers'][ $key ]      = ( $f['numbers'][ $key ] ?? 0 ) + $n;
					$f['number_leads'][ $key ] = ( $f['number_leads'][ $key ] ?? 0 ) + (int) ( $group['l_n'] ?? 0 );
				}
			}

			unset( $f );
		}

		return $fields;
	}

	/**
	 * Tentativi del quiz (risposte con dati del quiz, `qdata_state` diverso da `none`) raggruppati per stato dei dati,
	 * punteggio e percentuale della scala principale e promosso, con i lead (M6b, §5.6). Letta dall'indice
	 * `form_quiz_report`, che ha tutte le colonne.
	 *
	 * @param int $form_id Id del form.
	 * @return array<int, array<string, string|null>> Righe `qdata_state`, `quiz_score`, `quiz_percent`, `quiz_passed`,
	 *                                                `n`, `leads`.
	 */
	public function quiz_entries( int $form_id ): array {
		global $wpdb;

		$table                = Schema::table( Schema::ENTRIES );
		list( $where, $args ) = $this->where( $form_id );

		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT qdata_state, quiz_score, quiz_percent, quiz_passed, COUNT(*) AS n, SUM(is_lead) AS leads FROM %i WHERE {$where} AND qdata_state <> 'none' GROUP BY qdata_state, quiz_score, quiz_percent, quiz_passed", array_merge( array( $table ), $args ) ),
			ARRAY_A
		);
	}

	/**
	 * Distribuzione dei punteggi di ogni scala a punti (indice `form_scale_report`).
	 *
	 * @param int $form_id Id del form.
	 * @return array<int, array<string, string|null>> Righe `scale`, `points`, `percent`, `n`.
	 */
	public function quiz_scores( int $form_id ): array {
		global $wpdb;

		$table                = Schema::table( Schema::QUIZ_SCORES );
		list( $where, $args ) = $this->where( $form_id );

		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT scale, points, percent, COUNT(*) AS n FROM %i WHERE {$where} GROUP BY scale, points, percent", array_merge( array( $table ), $args ) ),
			ARRAY_A
		);
	}

	/**
	 * Esiti e profili per scala: righe per valore con i lead e, per scala e tipo, i tentativi con almeno un valore (un
	 * pareggio dà più valori allo stesso tentativo); entrambe dall'indice `form_value_group` (schema 4), che segue il
	 * `GROUP BY` e ha anche `entry_id`.
	 *
	 * @param int $form_id Id del form.
	 * @return array{values: array<int, array<string, string|null>>, bases: array<int, array<string, string|null>>}
	 */
	public function quiz_outcomes( int $form_id ): array {
		global $wpdb;

		$table                = Schema::table( Schema::QUIZ_OUTCOMES );
		list( $where, $args ) = $this->where( $form_id );

		return array(
			'values' => (array) $wpdb->get_results(
				$wpdb->prepare( "SELECT scale, kind, value_id, COUNT(*) AS n, SUM(is_lead) AS leads FROM %i WHERE {$where} GROUP BY scale, kind, value_id ORDER BY NULL", array_merge( array( $table ), $args ) ),
				ARRAY_A
			),
			'bases'  => (array) $wpdb->get_results(
				$wpdb->prepare( "SELECT scale, kind, COUNT(DISTINCT entry_id) AS n, COUNT(DISTINCT CASE WHEN is_lead = 1 THEN entry_id END) AS leads FROM %i WHERE {$where} GROUP BY scale, kind ORDER BY NULL", array_merge( array( $table ), $args ) ),
				ARRAY_A
			),
		);
	}

	/**
	 * Domande del quiz in **una** query (indice `form_question_group` dello schema 4, che la copre e segue il suo
	 * `GROUP BY`: niente tabella temporanea né ordinamento; con 100 000 tentativi da 1,8 a 0,4 s, M6b): gruppi per
	 * domanda, domanda della banca, mostrata, esito e opzione scelta, con le somme del resto del quiz (`total − points`, A4) per
	 * la correlazione. Dentro un gruppo l'esito è uno solo, quindi il punteggio della domanda (1, 0,5, 0) è costante e
	 * bastano `Σy` e `Σy²`; le somme di `DECIMAL` sono esatte.
	 *
	 * @param int $form_id Id del form.
	 * @return array<int, array<string, string|null>> Righe `question_id`, `bank_id`, `shown`, `result`,
	 *                                                `chosen_option_id`, `n`, `ny`, `sy`, `syy`.
	 */
	public function quiz_items( int $form_id ): array {
		global $wpdb;

		$table                = Schema::table( Schema::QUIZ_ITEMS );
		list( $where, $args ) = $this->where( $form_id );

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT question_id, bank_id, shown, result, chosen_option_id, COUNT(*) AS n, COUNT(total) AS ny,
					SUM(total - COALESCE(points, 0)) AS sy, SUM((total - COALESCE(points, 0)) * (total - COALESCE(points, 0))) AS syy
				FROM %i WHERE {$where}
				GROUP BY question_id, bank_id, shown, result, chosen_option_id ORDER BY NULL",
				array_merge( array( $table ), $args )
			),
			ARRAY_A
		);
	}

	/**
	 * Dizionario delle opzioni di un form (righe attuali e storiche, valori "Other").
	 *
	 * @param int $form_id Id del form.
	 * @return array<int, array<string, string|null>>
	 */
	public static function dictionary( int $form_id ): array {
		global $wpdb;

		$table = Schema::table( Schema::OPTIONS );

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT field_id, option_id, other_hash, label, label_hash, valid_from, valid_to, removed_at FROM %i WHERE form_id = %d ORDER BY id', $table, $form_id ), ARRAY_A );
	}

	/**
	 * Campi con righe nei fatti del form, in ogni periodo e stato (M9a: domande rimosse da elencare nel riquadro). Letta
	 * dall'indice `form_field_report`, che comincia con `form_id, field_id`.
	 *
	 * @param int $form_id Id del form.
	 * @return string[]
	 */
	public static function field_ids( int $form_id ): array {
		global $wpdb;

		$table = Schema::table( Schema::ANSWERS );

		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT field_id FROM %i WHERE form_id = %d', $table, $form_id ) ) );
	}

	/**
	 * `DECIMAL(14,4)` come chiave leggibile: `4.0000` → `4`, `2.5000` → `2.5`, `0.0000` → `0` (un voto NPS: togliere
	 * gli zeri e poi il punto lo lasciava vuoto, M7b).
	 *
	 * @param string $value Valore dal database.
	 * @return string
	 */
	public static function number_key( string $value ): string {
		return false === strpos( $value, '.' ) ? $value : (string) preg_replace( '/\.?0+$/', '', $value );
	}

	/**
	 * Condizione comune (form, campo, stati, periodo) e i suoi valori.
	 *
	 * @param int         $form_id  Id del form.
	 * @param string|null $field_id Id del campo (solo per `lfqsm_answers`).
	 * @return array{0: string, 1: array<int, int|string>}
	 */
	private function where( int $form_id, ?string $field_id = null ): array {
		$where = 'form_id = %d';
		$args  = array( $form_id );

		if ( null !== $field_id ) {
			$where .= ' AND field_id = %s';
			$args[] = $field_id;
		}

		$where .= ' AND status IN (' . implode( ',', array_fill( 0, count( $this->statuses ), '%s' ) ) . ')';
		$args   = array_merge( $args, $this->statuses );

		if ( ! $this->period->is_all() ) {
			$where .= ' AND created_at >= %s AND created_at < %s';
			$args[] = $this->period->start;
			$args[] = $this->period->end;
		}

		return array( $where, $args );
	}
}
