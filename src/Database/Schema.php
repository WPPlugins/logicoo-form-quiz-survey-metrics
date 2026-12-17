<?php
/**
 * Tabelle dell'addon.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Database;

use LogicooFormQuizSurveyMetrics\Support\DependencyGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Le sei tabelle dei fatti del sito corrente (`docs/ARCHITECTURE.md` §4). Si creano e si aggiornano con `dbDelta`
 * quando la versione salvata nel sito è diversa: vale per l'attivazione, per un aggiornamento senza riattivazione e per
 * ogni sito di una rete, al suo primo caricamento (QM-T-08). Date in UTC, nessun testo libero tranne le etichette delle
 * opzioni del form. La versione si registra solo dopo aver controllato che ogni tabella esista con tutte le sue colonne
 * (QM-075). `uninstall.php` le cancella con i nomi letterali.
 */
final class Schema {

	/**
	 * Versione dello schema.
	 */
	public const VERSION = '4';

	/**
	 * Option (per sito) con la versione installata.
	 */
	public const OPTION = 'lfqsm_schema_version';

	/**
	 * Transient con gli elementi mancanti dopo l'ultimo tentativo fallito: ferma i tentativi per `RETRY_DELAY` secondi.
	 */
	public const RETRY = 'lfqsm_schema_retry';

	/**
	 * Attesa tra due tentativi falliti (secondi): `dbDelta()` non si ripete a ogni richiesta su un database che rifiuta.
	 */
	public const RETRY_DELAY = 600;

	/**
	 * Nomi delle tabelle senza prefisso del sito.
	 */
	public const ENTRIES       = 'lfqsm_entries';
	public const ANSWERS       = 'lfqsm_answers';
	public const OPTIONS       = 'lfqsm_options';
	public const QUIZ_ITEMS    = 'lfqsm_quiz_items';
	public const QUIZ_SCORES   = 'lfqsm_quiz_scores';
	public const QUIZ_OUTCOMES = 'lfqsm_quiz_outcomes';

	/**
	 * Tutte le tabelle, nell'ordine di creazione.
	 */
	public const TABLES = array( self::ENTRIES, self::ANSWERS, self::OPTIONS, self::QUIZ_ITEMS, self::QUIZ_SCORES, self::QUIZ_OUTCOMES );

	/**
	 * Tabelle con una riga (o più) per risposta: `entry_id`, `form_id`, `status` e `generation` in ognuna.
	 */
	public const FACT_TABLES = array( self::ANSWERS, self::QUIZ_ITEMS, self::QUIZ_SCORES, self::QUIZ_OUTCOMES, self::ENTRIES );

	/**
	 * Nome completo di una tabella nel sito corrente.
	 *
	 * @param string $table Una delle costanti.
	 * @return string
	 */
	public static function table( string $table ): string {
		global $wpdb;

		return $wpdb->prefix . $table;
	}

	/**
	 * @return bool
	 */
	public static function is_current(): bool {
		return self::VERSION === (string) get_option( self::OPTION, '' );
	}

	/**
	 * Crea o aggiorna le tabelle se la versione del sito non è quella attuale. Se `dbDelta()` fallisce (permessi del
	 * database, motore, spazio) non si registra nulla e si riprova dopo `RETRY_DELAY`, o subito all'attivazione.
	 *
	 * @param bool $force Ignora l'attesa tra i tentativi (attivazione).
	 * @return bool `true` se le tabelle sono alla versione attuale.
	 */
	public static function maybe_install( bool $force = false ): bool {
		if ( self::is_current() ) {
			return true;
		}

		if ( ! $force && false !== get_transient( self::RETRY ) ) {
			return false;
		}

		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$statements = self::statements( $wpdb->get_charset_collate() );
		$error      = '';
		// Un errore del database non si stampa (l'attivazione non deve produrre output): finisce nell'avviso.
		$suppress = $wpdb->suppress_errors( true );

		foreach ( $statements as $sql ) {
			dbDelta( $sql );

			if ( '' === $error && '' !== (string) $wpdb->last_error ) {
				$error = (string) $wpdb->last_error;
			}
		}

		$missing = self::missing( $statements );
		$wpdb->suppress_errors( $suppress );

		if ( array() !== $missing ) {
			set_transient(
				self::RETRY,
				array(
					'missing' => $missing,
					'error'   => substr( sanitize_text_field( $error ), 0, 200 ),
				),
				self::RETRY_DELAY
			);
			return false;
		}

		$previous = (string) get_option( self::OPTION, '' );

		update_option( self::OPTION, self::VERSION, false );
		delete_transient( self::RETRY );

		if ( '' !== $previous && version_compare( $previous, self::VERSION, '<' ) ) {
			self::upgrade( $previous );
		}

		return true;
	}

	/**
	 * Aggiornamento da uno schema precedente: via gli indici e le colonne sostituiti (`dbDelta()` aggiunge, non toglie),
	 * poi, da uno schema prima del 3, la ricostruzione di ogni form in coda (un lavoro, come quando si riaccendono le
	 * metriche), perché i fatti vecchi non hanno ciò che lo schema nuovo aggiunge: `marks` dallo schema 2, i dati del quiz
	 * dallo schema 3. Lo schema 4 cambia solo due indici (M6b: seguono il `GROUP BY` delle query del report dei quiz):
	 * dati invariati, nessuna ricostruzione.
	 *
	 * @param string $previous Versione da cui si aggiorna.
	 * @return void
	 */
	private static function upgrade( string $previous ): void {
		global $wpdb;

		$obsolete = array(
			array( self::ANSWERS, 'index', 'form_field_status_created' ),
			array( self::QUIZ_ITEMS, 'index', 'form_question_status_created' ),
			array( self::QUIZ_ITEMS, 'index', 'form_question_report' ),
			array( self::QUIZ_SCORES, 'index', 'form_scale' ),
			array( self::QUIZ_OUTCOMES, 'index', 'form_scale_report' ),
			array( self::ENTRIES, 'column', 'quiz_band' ),
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- tabelle proprie, aggiornamento dello schema.
		foreach ( $obsolete as $item ) {
			$table = self::table( $item[0] );

			if ( 'index' === $item[1] && null !== $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $item[2] ) ) ) {
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table, $item[2] ) );
			}

			if ( 'column' === $item[1] && null !== $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $item[2] ) ) ) {
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $table, $item[2] ) );
			}
		}
		// phpcs:enable

		if ( version_compare( $previous, '3', '<' ) && class_exists( \LogicooForm\Jobs\JobQueue::class ) ) {
			\LogicooForm\Jobs\JobQueue::enqueue(
				array(
					'owner'   => \LogicooFormQuizSurveyMetrics\Jobs\Handlers::OWNER,
					'handler' => \LogicooFormQuizSurveyMetrics\Jobs\Handlers::REBUILD_ALL,
					'key'     => 'rebuild-all:schema-' . self::VERSION,
				)
			);
		}
	}

	/**
	 * Elementi che mancano nel database: `tabella` se la tabella non c'è, `tabella.colonna` per una colonna assente.
	 *
	 * @param array<int, string> $statements Istruzioni di `statements()`.
	 * @return array<int, string>
	 */
	public static function missing( array $statements ): array {
		global $wpdb;

		$missing = array();

		foreach ( self::expected_columns( $statements ) as $table => $columns ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- controllo dello schema, subito dopo dbDelta().
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				$missing[] = $table;
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- come sopra.
			$present = array_map( 'strtolower', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );

			foreach ( array_diff( $columns, $present ) as $column ) {
				$missing[] = $table . '.' . $column;
			}
		}

		foreach ( self::expected_keys( $statements ) as $table => $keys ) {
			if ( in_array( $table, $missing, true ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- come sopra.
			$present = array_map( 'strtolower', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), 2 ) );

			foreach ( array_diff( $keys, $present ) as $key ) {
				$missing[] = $table . '#' . $key;
			}
		}

		return $missing;
	}

	/**
	 * Colonne attese per tabella, lette dalle istruzioni (una colonna per riga, come vuole `dbDelta()`).
	 *
	 * @param array<int, string> $statements Istruzioni di `statements()`.
	 * @return array<string, array<int, string>>
	 */
	public static function expected_columns( array $statements ): array {
		$tables = array();

		foreach ( $statements as $sql ) {
			if ( ! preg_match( '/^CREATE TABLE (\S+) \(/', $sql, $match ) ) {
				continue;
			}

			$columns = array();

			foreach ( array_slice( explode( "\n", $sql ), 1 ) as $line ) {
				if ( preg_match( '/^\s*([a-z_][a-z0-9_]*) [A-Z]/', $line, $column ) ) {
					$columns[] = $column[1];
				}
			}

			$tables[ $match[1] ] = $columns;
		}

		return $tables;
	}

	/**
	 * Indici con nome attesi per tabella (righe `KEY nome (`): un indice che `dbDelta()` non è riuscito a creare
	 * lascerebbe il report lento senza errori.
	 *
	 * @param array<int, string> $statements Istruzioni di `statements()`.
	 * @return array<string, array<int, string>>
	 */
	public static function expected_keys( array $statements ): array {
		$tables = array();

		foreach ( $statements as $sql ) {
			if ( ! preg_match( '/^CREATE TABLE (\S+) \(/', $sql, $match ) || ! preg_match_all( '/^\s*KEY ([a-z_][a-z0-9_]*) \(/m', $sql, $keys ) ) {
				continue;
			}

			$tables[ $match[1] ] = $keys[1];
		}

		return $tables;
	}

	/**
	 * Avviso a chi può attivare i plugin, solo su Bacheca, Plugin e schermate di Logicoo Form, quando le tabelle non
	 * si sono potute creare: l'addon resta fermo (`Plugin::boot()` registra solo questo avviso e la Salute del sito).
	 *
	 * @return void
	 */
	public static function render_notice(): void {
		if ( ! DependencyGuard::can_show_notice() ) {
			return;
		}

		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( self::failure_message() ) );
	}

	/**
	 * Testo dell'ultimo tentativo fallito (avviso e Salute del sito).
	 *
	 * @return string
	 */
	public static function failure_message(): string {
		$failure = get_transient( self::RETRY );
		$missing = is_array( $failure ) && is_array( $failure['missing'] ?? null ) ? array_slice( array_map( 'sanitize_text_field', $failure['missing'] ), 0, 5 ) : array();
		$error   = is_array( $failure ) ? sanitize_text_field( (string) ( $failure['error'] ?? '' ) ) : '';

		$message = sprintf(
			/* translators: %s: list of missing database tables or columns. */
			__( 'Logicoo Form Quiz & Survey Metrics could not create its database tables (missing: %s), so it is paused. Check that the database user can create and alter tables: the add-on tries again every 10 minutes, or when you deactivate and activate it again.', 'logicoo-form-quiz-survey-metrics' ),
			array() !== $missing ? implode( ', ', $missing ) : __( 'unknown', 'logicoo-form-quiz-survey-metrics' )
		);

		if ( '' !== $error ) {
			/* translators: %s: error message returned by the database. */
			$message .= ' ' . sprintf( __( 'Database error: %s', 'logicoo-form-quiz-survey-metrics' ), $error );
		}

		return $message;
	}

	/**
	 * Istruzioni `CREATE TABLE` nel formato di `dbDelta` (due spazi dopo `PRIMARY KEY`, una colonna per riga).
	 *
	 * `field_id` e `question_id` arrivano a 80 caratteri: un id di campo del core ne ha al massimo 64, più il suffisso
	 * delle righe della Likert (`_s{n}`, A2). `option_id` è l'id stabile del core (`[a-z0-9]{8}`, QM-C). La colonna
	 * `generation` serve alla ricostruzione (A5): alla fine si tolgono le righe delle generazioni vecchie.
	 *
	 * @param string $charset Collazione del sito.
	 * @return array<int, string>
	 */
	public static function statements( string $charset ): array {
		$entries = self::table( self::ENTRIES );
		$answers = self::table( self::ANSWERS );
		$options = self::table( self::OPTIONS );
		$items   = self::table( self::QUIZ_ITEMS );
		$scores  = self::table( self::QUIZ_SCORES );
		$results = self::table( self::QUIZ_OUTCOMES );

		return array(
			// Una riga per risposta analizzata (§4.1): stato, lead e risultato principale del quiz.
			"CREATE TABLE {$entries} (
			entry_id BIGINT UNSIGNED NOT NULL,
			form_id BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'confirmed',
			is_lead TINYINT(1) NOT NULL DEFAULT 0,
			quiz_score DECIMAL(14,4) NULL,
			quiz_percent DECIMAL(7,4) NULL,
			quiz_outcome VARCHAR(64) NOT NULL DEFAULT '',
			quiz_passed TINYINT(1) NULL,
			attempt INT UNSIGNED NOT NULL DEFAULT 0,
			qdata_state VARCHAR(20) NOT NULL DEFAULT 'none',
			generation INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (entry_id),
			KEY form_status_created (form_id,status,created_at),
			KEY form_lead_created (form_id,is_lead,created_at),
			KEY form_quiz_report (form_id,status,created_at,qdata_state,quiz_score,quiz_percent,quiz_passed,is_lead)
		) {$charset};",
			// Una riga per risposta × domanda × scelta (§4.2); "non mostrato" non si salva (QM-013). L'indice del report
			// copre la sua query (schema 2, §5.1) e segue il suo GROUP BY: si leggono solo le pagine dell'indice, in ordine.
			"CREATE TABLE {$answers} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			form_id BIGINT UNSIGNED NOT NULL,
			entry_id BIGINT UNSIGNED NOT NULL,
			field_id VARCHAR(80) NOT NULL,
			row_no SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			state VARCHAR(10) NOT NULL DEFAULT 'answered',
			option_id CHAR(8) NULL,
			other_hash CHAR(32) NULL,
			num_value DECIMAL(14,4) NULL,
			created_at DATETIME NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'confirmed',
			generation INT UNSIGNED NOT NULL DEFAULT 0,
			marks TINYINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY form_field_report (form_id,field_id,state,option_id,other_hash,num_value,status,created_at,marks),
			KEY entry_id (entry_id)
		) {$charset};",
			// Dizionario e storia delle opzioni (§4.3), più i valori non riconosciuti ("Other values": `other_hash` con
			// l'ultimo testo visto, `option_id` vuoto). `label_hash` cerca l'opzione di un'etichetta a una data.
			"CREATE TABLE {$options} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			form_id BIGINT UNSIGNED NOT NULL,
			field_id VARCHAR(80) NOT NULL,
			option_id CHAR(8) NOT NULL DEFAULT '',
			other_hash CHAR(32) NOT NULL DEFAULT '',
			label TEXT NOT NULL,
			label_hash CHAR(32) NOT NULL,
			valid_from DATETIME NOT NULL,
			valid_to DATETIME NULL,
			removed_at DATETIME NULL,
			PRIMARY KEY  (id),
			KEY form_field_option (form_id,field_id,option_id),
			KEY form_field_label (form_id,field_id,label_hash)
		) {$charset};",
			// Una riga per tentativo × domanda del quiz (§4.4).
			"CREATE TABLE {$items} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			form_id BIGINT UNSIGNED NOT NULL,
			entry_id BIGINT UNSIGNED NOT NULL,
			question_id VARCHAR(80) NOT NULL,
			row_no SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			bank_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			shown TINYINT(1) NOT NULL DEFAULT 1,
			result VARCHAR(10) NOT NULL DEFAULT 'unscored',
			points DECIMAL(14,4) NULL,
			total DECIMAL(14,4) NULL,
			chosen_option_id CHAR(8) NULL,
			created_at DATETIME NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'confirmed',
			generation INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY form_question_group (form_id,question_id,bank_id,shown,result,chosen_option_id,status,created_at,points,total),
			KEY entry_id (entry_id)
		) {$charset};",
			// Punteggio di ogni scala a punti del quiz (§4.4), principale compresa.
			"CREATE TABLE {$scores} (
			entry_id BIGINT UNSIGNED NOT NULL,
			form_id BIGINT UNSIGNED NOT NULL,
			scale VARCHAR(64) NOT NULL,
			points DECIMAL(14,4) NULL,
			percent DECIMAL(7,4) NULL,
			created_at DATETIME NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'confirmed',
			generation INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (entry_id,scale),
			KEY form_scale_report (form_id,scale,status,created_at,points,percent)
		) {$charset};",
			// Esiti e profili di ogni scala (§4.4): una riga per valore, perché un pareggio ne dà più di uno.
			"CREATE TABLE {$results} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			form_id BIGINT UNSIGNED NOT NULL,
			entry_id BIGINT UNSIGNED NOT NULL,
			scale VARCHAR(64) NOT NULL,
			kind VARCHAR(10) NOT NULL DEFAULT 'outcome',
			value_id VARCHAR(64) NOT NULL,
			created_at DATETIME NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'confirmed',
			is_lead TINYINT(1) NOT NULL DEFAULT 0,
			generation INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY form_value_group (form_id,scale,kind,value_id,status,created_at,is_lead,entry_id),
			KEY entry_id (entry_id)
		) {$charset};",
		);
	}
}
