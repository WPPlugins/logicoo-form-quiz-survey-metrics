<?php
/**
 * Indicizzazione di una risposta.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Indexing;

use LogicooForm\Entries\EntryMeta;
use LogicooForm\Entries\EntryReader;
use LogicooForm\Entries\EntryStatus;
use LogicooForm\Form\FormRepository;
use LogicooFormQuizSurveyMetrics\Database\Schema;
use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;
use LogicooFormQuizSurveyMetrics\Form\FormState;
use LogicooFormQuizSurveyMetrics\Form\LeadRule;
use LogicooFormQuizSurveyMetrics\Form\OptionDictionary;
use LogicooFormQuizSurveyMetrics\Form\QuestionCards;
use LogicooFormQuizSurveyMetrics\Reports\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Risposta → fatti (docs/ARCHITECTURE.md §5, M2b). Rilegge la risposta salvata con `EntryReader::get()`, cancella le
 * righe di quella risposta e scrive le nuove in una transazione: idempotente, quindi un invio che arriva da due hook
 * (per esempio `entry_created` con `notify` e `after_submission`) non conta due volte.
 *
 * Etichetta → opzione: la riga del dizionario valida alla data della risposta; per una risposta più vecchia del
 * dizionario del campo, la prima riga con quell'etichetta; altrimenti un valore "Other" (`other_hash`, con l'ultimo
 * testo visto nel dizionario).
 */
final class EntryIndexer {

	/**
	 * Stati che una riga può avere (`EntryStatus`).
	 */
	public const STATUSES = array( 'confirmed', 'pending', 'cancelled' );

	/**
	 * Agganci: invio (priorità 30, dopo chi mette la risposta in attesa a 5), risposte create o modificate da un addon
	 * o da una modifica con un invio; cambi di stato e cancellazioni (M2c).
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'logicoo_form_after_submission', array( self::class, 'on_entry' ), 30, 2 );
		add_action( 'logicoo_form_entry_created', array( self::class, 'on_entry' ), 10, 2 );
		add_action( 'logicoo_form_entry_updated', array( self::class, 'on_entry' ), 10, 2 );
		add_action( 'logicoo_form_entry_status_changed', array( self::class, 'on_status_changed' ), 10, 3 );
		add_action( 'logicoo_form_entries_deleted', array( self::class, 'on_deleted' ), 10, 1 );
		add_action( 'deleted_post', array( self::class, 'on_post_deleted' ), 10, 2 );
	}

	/**
	 * Form eliminato definitivamente: le sue risposte sono già uscite con `entries_deleted` (il core le cancella in
	 * `before_delete_post`); qui spariscono dizionario, eventuali righe rimaste e stato del form (QM-072).
	 *
	 * @param int           $post_id Id del post eliminato.
	 * @param \WP_Post|null $post    Post eliminato.
	 * @return void
	 */
	public static function on_post_deleted( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post || 'logicoo_form_form' !== $post->post_type ) {
			return;
		}

		self::forget_form( (int) $post_id );
	}

	/**
	 * Toglie tutti i dati di un form.
	 *
	 * @param int $form_id Id del form.
	 * @return void
	 */
	public static function forget_form( int $form_id ): void {
		global $wpdb;

		if ( $form_id <= 0 ) {
			return;
		}

		foreach ( array_merge( Schema::FACT_TABLES, array( Schema::OPTIONS ) ) as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabella propria, scrittura.
			$wpdb->delete( Schema::table( $name ), array( 'form_id' => $form_id ), array( '%d' ) );
		}

		delete_option( 'lfqsm_form_' . $form_id );
		QuestionCards::forget( $form_id );
		Cache::bump();
	}

	/**
	 * Cambio di stato: aggiorna `status` nelle righe della risposta, nient'altro (docs/ARCHITECTURE.md §5). Una
	 * risposta non ancora indicizzata (metriche accese dopo l'invio, o stato cambiato prima dell'indicizzazione) si
	 * indicizza per intero, se il form ha la funzione accesa.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param int    $form_id  Id del form.
	 * @param string $status   Stato nuovo.
	 * @return void
	 */
	public static function on_status_changed( $entry_id, $form_id, $status ): void {
		$entry_id = (int) $entry_id;
		$form_id  = (int) $form_id;
		$status   = sanitize_key( (string) $status );

		if ( $entry_id <= 0 || $form_id <= 0 ) {
			return;
		}

		if ( ! in_array( $status, self::STATUSES, true ) ) {
			$status = EntryStatus::get( $entry_id );
		}

		if ( self::set_status( $entry_id, $status ) ) {
			return;
		}

		if ( MetricsFeature::is_active( $form_id ) ) {
			self::index( $entry_id );
		}
	}

	/**
	 * Stato nuovo nelle righe di una risposta già indicizzata.
	 *
	 * @param int    $entry_id Id della risposta.
	 * @param string $status   Stato.
	 * @return bool Falso se la risposta non è indicizzata o la scrittura è fallita.
	 */
	public static function set_status( int $entry_id, string $status ): bool {
		global $wpdb;

		$entries = Schema::table( Schema::ENTRIES );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabelle proprie (nomi da costanti), in una transazione.
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT entry_id FROM %i WHERE entry_id = %d', $entries, $entry_id ) ) ) {
			return false;
		}

		$wpdb->query( 'START TRANSACTION' );

		$ok = true;
		foreach ( Schema::FACT_TABLES as $name ) {
			$ok = $ok && false !== $wpdb->update( Schema::table( $name ), array( 'status' => $status ), array( 'entry_id' => $entry_id ), array( '%s' ), array( '%d' ) );
		}

		if ( $ok ) {
			$wpdb->query( 'COMMIT' );
			Cache::bump();
		} else {
			$wpdb->query( 'ROLLBACK' );
		}
		// phpcs:enable

		return $ok;
	}

	/**
	 * Cancellazione di risposte (a mano, in blocco, Autoclean, privacy, form eliminato): i loro fatti escono subito,
	 * anche con le metriche spente (D4, QM-072).
	 *
	 * @param int[] $entry_ids Id delle risposte eliminate.
	 * @return void
	 */
	public static function on_deleted( $entry_ids ): void {
		self::forget( array_map( 'intval', (array) $entry_ids ) );
	}

	/**
	 * Toglie tutti i fatti di alcune risposte, e i testi "Other" che usavano solo loro.
	 *
	 * @param int[] $entry_ids Id delle risposte.
	 * @return void
	 */
	public static function forget( array $entry_ids ): void {
		global $wpdb;

		$entry_ids = array_values( array_unique( array_filter( $entry_ids ) ) );

		foreach ( array_chunk( $entry_ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$others       = self::others_of( $chunk );

			foreach ( Schema::FACT_TABLES as $name ) {
				$table = Schema::table( $name );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- tabella propria (nome da costante); {$placeholders} è una sequenza di %d, uno per id intero.
				$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE entry_id IN ({$placeholders})", array_merge( array( $table ), $chunk ) ) );
			}

			self::forget_others( $others );
		}

		if ( array() !== $entry_ids ) {
			Cache::bump();
		}
	}

	/**
	 * Valori "Other" usati da alcune risposte.
	 *
	 * @param int[] $entry_ids Id delle risposte (al massimo qualche centinaio).
	 * @return array<int, array<string, string>> Righe `form_id`, `field_id`, `other_hash`.
	 */
	private static function others_of( array $entry_ids ): array {
		global $wpdb;

		$table        = Schema::table( Schema::ANSWERS );
		$placeholders = implode( ',', array_fill( 0, count( $entry_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- tabella propria (nome da costante); {$placeholders} è una sequenza di %d, uno per id intero.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT form_id, field_id, other_hash FROM %i WHERE entry_id IN ({$placeholders}) AND other_hash IS NOT NULL", array_merge( array( $table ), $entry_ids ) ), ARRAY_A );
	}

	/**
	 * Toglie dal dizionario i testi "Other" che nessuna risposta usa più: il testo viene da una risposta, quindi sparisce
	 * con l'ultima che lo contiene (QM-122).
	 *
	 * @param array<int, array<string, string>> $others Righe di `others_of()`.
	 * @return void
	 */
	private static function forget_others( array $others ): void {
		global $wpdb;

		$options = Schema::table( Schema::OPTIONS );
		$answers = Schema::table( Schema::ANSWERS );
		$forms   = array();

		foreach ( $others as $other ) {
			$form_id  = (int) $other['form_id'];
			$field_id = (string) $other['field_id'];
			$hash     = (string) $other['other_hash'];

			// Stato e opzione nella condizione: così la ricerca usa tutto l'inizio dell'indice `form_field_report`.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabelle proprie (nomi da costanti), scrittura.
			$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE form_id = %d AND field_id = %s AND other_hash = %s AND NOT EXISTS ( SELECT 1 FROM %i a WHERE a.form_id = %d AND a.field_id = %s AND a.state IN ( 'answered', 'earlier' ) AND a.option_id IS NULL AND a.other_hash = %s )", $options, $form_id, $field_id, $hash, $answers, $form_id, $field_id, $hash ) );

			if ( (int) $removed > 0 ) {
				$forms[ $form_id ] = true;
			}
		}

		// Anche dai report già calcolati.
		array_map( array( Cache::class, 'purge' ), array_keys( $forms ) );
	}

	/**
	 * Testi "Other" di un form che nessuna risposta usa (fine della ricostruzione; una scrittura fallita può lasciarne).
	 * Non quelli dell'ultima ora: un invio in corso scrive il testo prima della sua riga.
	 *
	 * @param int $form_id Id del form.
	 * @return void
	 */
	public static function forget_unused_others( int $form_id ): void {
		global $wpdb;

		$options = Schema::table( Schema::OPTIONS );
		$answers = Schema::table( Schema::ANSWERS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabelle proprie (nomi da costanti), scrittura.
		$wpdb->query( $wpdb->prepare( "DELETE o FROM %i o LEFT JOIN %i a ON a.form_id = o.form_id AND a.field_id = o.field_id AND a.state IN ( 'answered', 'earlier' ) AND a.option_id IS NULL AND a.other_hash = o.other_hash WHERE o.form_id = %d AND o.other_hash <> '' AND o.valid_from < %s AND a.id IS NULL", $options, $answers, $form_id, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
	}

	/**
	 * Gestore comune degli hook.
	 *
	 * @param int $entry_id Id della risposta (0 se il form non salva).
	 * @param int $form_id  Id del form.
	 * @return void
	 */
	public static function on_entry( $entry_id, $form_id ): void {
		$entry_id = (int) $entry_id;
		$form_id  = (int) $form_id;

		if ( $entry_id <= 0 || $form_id <= 0 || ! MetricsFeature::is_active( $form_id ) ) {
			return;
		}

		self::index( $entry_id );
	}

	/**
	 * Scrive i fatti di una risposta. Se la scrittura fallisce (database occupato, transazione interrotta) un lavoro
	 * della coda del core riprova più tardi (A3, `lfqsm_index`).
	 *
	 * @param int $entry_id Id della risposta.
	 * @return bool Falso se la risposta non esiste o una scrittura è fallita (nulla resta a metà).
	 */
	public static function index( int $entry_id ): bool {
		$entry = EntryReader::get( $entry_id );
		if ( null === $entry ) {
			return false;
		}

		if ( self::write( $entry, true ) ) {
			return true;
		}

		\LogicooFormQuizSurveyMetrics\Jobs\Handlers::retry_index( $entry_id );

		return false;
	}

	/**
	 * Scrive i fatti di una risposta già letta (forma di `EntryReader::get()`/`query()`).
	 *
	 * @param array<string, mixed> $entry Risposta.
	 * @param bool                 $sync  Allinea prima il dizionario (falso nella ricostruzione, che lo allinea una volta).
	 * @return bool
	 */
	public static function write( array $entry, bool $sync ): bool {
		global $wpdb;

		$entry_id = (int) ( $entry['id'] ?? 0 );
		$form_id  = (int) ( $entry['form_id'] ?? 0 );
		$created  = (string) ( $entry['created_at'] ?? '' );
		$data     = is_array( $entry['entry_data'] ?? null ) ? $entry['entry_data'] : array();

		if ( $entry_id <= 0 || $form_id <= 0 ) {
			return false;
		}

		// Dizionario allineato prima di leggerlo: form importati o metriche accese dopo l'ultimo salvataggio.
		if ( $sync ) {
			OptionDictionary::sync( $form_id );
			FormState::mark_enabled( $form_id );
		}

		$generation = FormState::get( $form_id )['generation'];
		$status     = EntryStatus::get( $entry_id );
		$fields     = ( new FormRepository() )->fields_by_id( $form_id );
		$questions  = QuestionCatalog::questions( $fields );
		$groups     = QuestionCatalog::group_questions( $fields );
		// Una domanda che ha cambiato natura (scelta ↔ numero) si legge col tipo della data della risposta; le sue righe
		// di una natura diversa da quella attuale sono `earlier` e restano fuori dalle cifre (QM-094b).
		$types = QuestionCards::entry_types( $questions, $groups, QuestionCards::get( $form_id ), $created );
		$facts = QuestionCatalog::facts( $types['questions'], $data, $types['groups'] );

		foreach ( $facts as $i => $fact ) {
			if ( isset( $types['earlier'][ $fact['field_id'] ] ) ) {
				$facts[ $i ]['state'] = QuestionCatalog::EARLIER;
			}
		}

		$rows = array();
		foreach ( $facts as $fact ) {
			$option_id  = null;
			$other_hash = null;

			if ( null !== $fact['label'] ) {
				$option_id = self::option_at( $form_id, $fact['field_id'], $fact['label'], $created );
				if ( null === $option_id ) {
					$other_hash = self::remember_other( $form_id, $fact['field_id'], $fact['label'] );
				}
			}

			$rows[] = array(
				'form_id'    => $form_id,
				'entry_id'   => $entry_id,
				'field_id'   => $fact['field_id'],
				'row_no'     => $fact['row_no'],
				'state'      => $fact['state'],
				'option_id'  => $option_id,
				'other_hash' => $other_hash,
				'num_value'  => $fact['num'],
				'created_at' => $created,
				'status'     => $status,
				'generation' => $generation,
			);
		}

		$rows = Marks::apply( $rows );

		// Lead (D9, QM-030): regola del form sulla risposta salvata, nella riga della risposta e in ogni sua riga dei fatti.
		$lead = LeadRule::matches( $form_id, $data, LeadRule::of( $form_id ) );
		if ( $lead ) {
			foreach ( $rows as $i => $row ) {
				$rows[ $i ]['marks'] = (int) $row['marks'] | Marks::LEAD;
			}
		}

		$quiz   = self::quiz_facts( $entry_id, $form_id, $sync ? -1 : $generation, $rows );
		$common = array(
			'form_id'    => $form_id,
			'entry_id'   => $entry_id,
			'created_at' => $created,
			'status'     => $status,
			'generation' => $generation,
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabelle proprie, in una transazione.
		$wpdb->query( 'START TRANSACTION' );

		$ok     = true;
		$others = array();
		foreach ( Schema::FACT_TABLES as $name ) {
			if ( Schema::ANSWERS !== $name ) {
				$deleted = $wpdb->delete( Schema::table( $name ), array( 'entry_id' => $entry_id ), array( '%d' ) );
				$ok      = $ok && false !== $deleted;

				// Risposta già nei fatti (modifica): i suoi valori "Other" di prima possono restare senza risposte. La
				// ricostruzione li controlla tutti alla fine.
				if ( $sync && Schema::ENTRIES === $name && (int) $deleted > 0 ) {
					$others = self::others_of( array( $entry_id ) );
				}
			}
		}

		$ok = $ok && self::replace_answers( $entry_id, QuestionCatalog::question_ids( $questions, $groups ), $common, $lead );

		$ok = $ok && self::insert_rows(
			Schema::ENTRIES,
			array( array_merge( $common, array( 'is_lead' => $lead ? 1 : 0 ), $quiz['entry'] ) ),
			array( '%d', '%d', '%s', '%s', '%d', '%d', '%f', '%f', '%s', '%d', '%d', '%s' )
		);
		$ok = $ok && self::insert_rows( Schema::ANSWERS, $rows, array( '%d', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d' ) );
		$ok = $ok && self::insert_rows(
			Schema::QUIZ_SCORES,
			array_map(
				static function ( array $score ) use ( $common ): array {
					return array_merge( $common, $score );
				},
				$quiz['scores']
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s', '%f', '%f' )
		);
		$ok = $ok && self::insert_rows(
			Schema::QUIZ_OUTCOMES,
			array_map(
				static function ( array $outcome ) use ( $common, $lead ): array {
					return array_merge( $common, $outcome, array( 'is_lead' => $lead ? 1 : 0 ) );
				},
				$quiz['outcomes']
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%d' )
		);
		$ok = $ok && self::insert_rows(
			Schema::QUIZ_ITEMS,
			array_map(
				static function ( array $item ) use ( $common ): array {
					return array_merge( $common, $item );
				},
				$quiz['items']
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s', '%d', '%d', '%d', '%s', '%f', '%f', '%s' )
		);

		if ( $ok ) {
			$wpdb->query( 'COMMIT' );
		} else {
			$wpdb->query( 'ROLLBACK' );
		}
		// phpcs:enable

		if ( $ok ) {
			self::forget_others( $others );

			// Risposta cancellata mentre se ne scrivevano i fatti: `on_deleted()` è passato prima di queste righe, che
			// resterebbero per sempre. Una cancellazione successiva a questo controllo trova le righe già scritte.
			if ( null === EntryReader::get( $entry_id ) ) {
				self::forget( array( $entry_id ) );
			}
		}

		// La ricostruzione (`$sync` falso) invalida la cache una volta per passo, non per risposta.
		if ( $ok && $sync ) {
			Cache::bump();
		}

		return $ok;
	}

	/**
	 * Prepara `lfqsm_answers` per le righe nuove di una risposta: via quelle delle domande attuali (si riscrivono), e le
	 * altre, di campi tolti dal form, restano (QM-091: il tipo di un campo tolto non è registrato, quindi non si può
	 * indicizzarlo di nuovo) con generazione, stato, data e segno di lead della scrittura. Gli altri segni dipendono solo
	 * dal campo. Dentro la transazione di `write()`.
	 *
	 * @param int                  $entry_id Id della risposta.
	 * @param array<int, string>   $current  Id delle domande attuali (`QuestionCatalog::question_ids()`).
	 * @param array<string, mixed> $common   `form_id`, `entry_id`, `created_at`, `status`, `generation`.
	 * @param bool                 $lead     Risposta lead.
	 * @return bool
	 */
	private static function replace_answers( int $entry_id, array $current, array $common, bool $lead ): bool {
		global $wpdb;

		$table = Schema::table( Schema::ANSWERS );
		// Un id di campo non è mai vuoto: '' rende valida la lista anche senza domande.
		$ids = array_merge( array( '' ), $current );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria (nome da costante), scritture in una transazione.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE entry_id = %d AND field_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')',
				array_merge( array( $table, $entry_id ), $ids )
			)
		);
		$kept    = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET generation = %d, status = %s, created_at = %s, marks = ( marks & %d ) | %d WHERE entry_id = %d',
				$table,
				(int) $common['generation'],
				(string) $common['status'],
				(string) $common['created_at'],
				255 & ~Marks::LEAD,
				$lead ? Marks::LEAD : 0,
				$entry_id
			)
		);
		// phpcs:enable

		return false !== $deleted && false !== $kept;
	}

	/**
	 * Righe di una tabella dei fatti in un solo `INSERT` (una risposta ne ha decine: una query per riga costava più del
	 * resto dell'indicizzazione). Ogni riga ha le stesse chiavi nello stesso ordine; `null` diventa `NULL`.
	 *
	 * @param string                           $name    Costante di Schema.
	 * @param array<int, array<string, mixed>> $rows    Righe.
	 * @param array<int, string>               $formats Formato di ogni colonna (`%d`, `%f`, `%s`).
	 * @return bool
	 */
	private static function insert_rows( string $name, array $rows, array $formats ): bool {
		global $wpdb;

		if ( array() === $rows ) {
			return true;
		}

		$columns = array_keys( reset( $rows ) );
		$tuples  = array();
		$values  = array();

		foreach ( $rows as $row ) {
			$placeholders = array();
			foreach ( array_values( $row ) as $i => $value ) {
				if ( null === $value ) {
					$placeholders[] = 'NULL';
					continue;
				}
				$placeholders[] = $formats[ $i ];
				$values[]       = $value;
			}
			$tuples[] = '(' . implode( ',', $placeholders ) . ')';
		}

		$names = implode( ',', array_fill( 0, count( $columns ), '%i' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- solo segnaposto (e `NULL`) uniti, un valore per ognuno; scrittura nella tabella propria.
		return false !== $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (' . $names . ') VALUES ' . implode( ',', $tuples ), array_merge( array( Schema::table( $name ) ), $columns, $values ) ) );
	}

	/**
	 * Fatti del quiz di una risposta (§5.5, M6a): nulla se il form non ha un quiz o Quizzes & Scoring non lo descrive.
	 * Una scelta singola prende l'id della sua opzione dalle righe delle risposte appena calcolate (stessa domanda, stessa
	 * riga del gruppo): nessuna lettura in più del dizionario. Le domande della banca non sono campi del form: senza.
	 *
	 * @param int                              $entry_id Id della risposta.
	 * @param int                              $form_id  Id del form.
	 * @param int                              $cached   Generazione della ricostruzione, che legge la descrizione una
	 *                                                   volta per form e generazione (un salvataggio che la cambia avvia
	 *                                                   una generazione nuova); -1 fuori dalla ricostruzione.
	 * @param array<int, array<string, mixed>> $rows     Righe delle risposte della stessa risposta.
	 * @return array{entry: array<string, mixed>, scores: list<array<string, mixed>>, outcomes: list<array<string, string>>, items: list<array<string, mixed>>}
	 */
	private static function quiz_facts( int $entry_id, int $form_id, int $cached, array $rows ): array {
		static $definitions = array();

		$key = $form_id . ':' . $cached;
		if ( $cached < 0 || ! array_key_exists( $key, $definitions ) ) {
			$definitions[ $key ] = QuizReader::definition( $form_id );
		}

		$definition = $definitions[ $key ];
		$meta       = null !== $definition ? EntryMeta::get_all( $entry_id, QuizReader::ADDON ) : array();
		$facts      = QuizReader::facts( $meta, null !== $definition ? $definition : QuizReader::EMPTY_DEFINITION );

		$chosen = array();
		foreach ( $rows as $row ) {
			if ( 'answered' === $row['state'] && null !== $row['option_id'] ) {
				$chosen[ $row['field_id'] . '#' . $row['row_no'] ][] = $row['option_id'];
			}
		}

		foreach ( $facts['items'] as $i => $item ) {
			$options = $chosen[ $item['question_id'] . '#' . $item['row_no'] ] ?? array();
			unset( $facts['items'][ $i ]['answer'] );

			$facts['items'][ $i ]['chosen_option_id'] = null !== $item['answer'] && 0 === $item['bank_id'] && 1 === count( $options ) ? $options[0] : null;
		}

		return $facts;
	}

	/**
	 * Opzione di un'etichetta alla data della risposta.
	 *
	 * @param int    $form_id  Id del form.
	 * @param string $field_id Id del campo.
	 * @param string $label    Etichetta salvata nella risposta.
	 * @param string $created  Data UTC della risposta.
	 * @return string|null Id dell'opzione, `null` se l'etichetta non è un'opzione del form.
	 */
	private static function option_at( int $form_id, string $field_id, string $label, string $created ): ?string {
		global $wpdb;

		$table = Schema::table( Schema::OPTIONS );
		$hash  = md5( $label );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria (nome da costante), letture sempre fresche.
		$option = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM %i WHERE form_id = %d AND field_id = %s AND label_hash = %s AND other_hash = '' AND valid_from <= %s AND ( valid_to IS NULL OR valid_to > %s ) ORDER BY id DESC LIMIT 1", $table, $form_id, $field_id, $hash, $created, $created ) );

		if ( null === $option ) {
			$first = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(valid_from) FROM %i WHERE form_id = %d AND field_id = %s AND other_hash = ''", $table, $form_id, $field_id ) );

			if ( null !== $first && $created < $first ) {
				$option = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM %i WHERE form_id = %d AND field_id = %s AND label_hash = %s AND other_hash = '' ORDER BY valid_from ASC, id ASC LIMIT 1", $table, $form_id, $field_id, $hash ) );
			}
		}
		// phpcs:enable

		return null === $option || '' === $option ? null : (string) $option;
	}

	/**
	 * Valore non riconosciuto: una riga "Other" nel dizionario con l'ultimo testo visto.
	 *
	 * @param int    $form_id  Id del form.
	 * @param string $field_id Id del campo.
	 * @param string $label    Testo salvato.
	 * @return string Hash del valore.
	 */
	private static function remember_other( int $form_id, string $field_id, string $label ): string {
		global $wpdb;

		$table = Schema::table( Schema::OPTIONS );
		$hash  = md5( $label );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella propria (nome da costante).
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE form_id = %d AND field_id = %s AND other_hash = %s LIMIT 1', $table, $form_id, $field_id, $hash ) );

		if ( null === $id ) {
			$wpdb->insert(
				$table,
				array(
					'form_id'    => $form_id,
					'field_id'   => $field_id,
					'option_id'  => '',
					'other_hash' => $hash,
					'label'      => $label,
					'label_hash' => $hash,
					'valid_from' => gmdate( 'Y-m-d H:i:s' ),
				),
				array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
		}
		// phpcs:enable

		return $hash;
	}
}
