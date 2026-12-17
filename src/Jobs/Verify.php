<?php
/**
 * Controllo periodico della coerenza dei fatti.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Jobs;

use LogicooForm\Entries\EntryReader;
use LogicooForm\Jobs\Job;
use LogicooForm\Jobs\JobQueue;
use LogicooForm\Jobs\JobResult;
use LogicooFormQuizSurveyMetrics\Database\Schema;
use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;
use LogicooFormQuizSurveyMetrics\Form\FormState;
use LogicooFormQuizSurveyMetrics\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * QM-T-05 (docs/ARCHITECTURE.md §5, M3b). Un evento WP-Cron giornaliero mette in coda `lfqsm_verify` (chiave per
 * giorno: mai due controlli lo stesso giorno); il lavoro, per ogni form con le metriche accese:
 *
 * - ricostruzione finita: confronta le risposte del core con quelle nei fatti, mese per mese, escluse quelle degli
 *   ultimi `MARGIN` secondi (un invio in corso o una scrittura che la coda sta riprovando non è uno scostamento), e salva i
 *   due numeri nello stato del form; Salute del sito e la pagina "Metrics" li mostrano;
 * - ricostruzione in corso: se il lavoro del passo raggiunto è fallito, scaduto, annullato o non esiste più, la
 *   rimette in moto (`Rebuild::resume()`), così una ricostruzione non resta ferma per sempre.
 *
 * Uno scostamento si segnala, non si corregge da solo: se lo crea un altro plugin che scrive nelle tabelle del core,
 * una ricostruzione automatica si ripeterebbe ogni giorno; il gestore decide con "Rebuild metrics".
 */
final class Verify {

	/**
	 * Evento WP-Cron giornaliero.
	 */
	public const HOOK = 'lfqsm_daily';

	/**
	 * Option con la data UTC dell'ultimo controllo completo.
	 */
	public const LAST = 'lfqsm_verify_last';

	/**
	 * Secondi più recenti esclusi dal confronto.
	 */
	public const MARGIN = 900;

	/**
	 * Mesi con conteggi diversi conservati nello stato del form (il numero totale si conserva sempre).
	 */
	public const MAX_MONTHS = 12;

	/**
	 * Agganci.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( self::HOOK, array( self::class, 'enqueue' ) );
		// Auto-guarigione: un aggiornamento dei file non passa dall'attivazione, quindi la pianificazione si ripristina da sola.
		add_action( 'admin_init', array( self::class, 'schedule' ) );
	}

	/**
	 * Pianifica l'evento giornaliero, solo con le metriche accese.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( Settings::enabled() && false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Toglie l'evento (disattivazione e disinstallazione).
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Evento giornaliero: il controllo va nella coda del core.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		if ( ! Settings::enabled() ) {
			return;
		}

		JobQueue::enqueue(
			array(
				'owner'   => Handlers::OWNER,
				'handler' => Handlers::VERIFY,
				'key'     => 'verify:' . gmdate( 'Ymd' ),
			)
		);
	}

	/**
	 * Gestore di `lfqsm_verify`.
	 *
	 * @param Job $job Lavoro.
	 * @return JobResult
	 */
	public static function run( Job $job ): JobResult {
		unset( $job );

		if ( ! Settings::enabled() ) {
			return JobResult::skipped( 'metrics_off' );
		}

		foreach ( self::form_ids() as $form_id ) {
			self::check_form( $form_id );
		}

		update_option( self::LAST, gmdate( 'Y-m-d H:i:s' ), false );

		return JobResult::done();
	}

	/**
	 * Controllo di un form.
	 *
	 * @param int $form_id Id del form.
	 * @return string `off` (metriche spente o non ancora avviate), `running` (con l'esito di `Rebuild::resume()` dopo
	 *                i due punti), `checked`.
	 */
	public static function check_form( int $form_id ): string {
		$state = FormState::get( $form_id, true );

		if ( ! $state['live'] || ! MetricsFeature::is_active( $form_id ) ) {
			return 'off';
		}

		if ( 'running' === ( $state['rebuild']['status'] ?? '' ) ) {
			return 'running:' . Rebuild::resume( $form_id );
		}

		self::record( $form_id );

		return 'checked';
	}

	/**
	 * Conta le risposte del core e dei fatti fino a `MARGIN` secondi fa, **mese per mese** (UTC), e salva il risultato
	 * nello stato del form: totali, numero di mesi con conteggi diversi e i primi `MAX_MONTHS` di quei mesi. Il confronto
	 * per mese vede anche due differenze che si compensano nei totali (una risposta in meno in un mese e una in più in
	 * un altro); costa una query di conteggio del core per mese coperto dalle risposte, una volta al giorno.
	 *
	 * @param int $form_id Id del form.
	 * @return array{at: string, core: int, facts: int, months_off: int, months: string[]}
	 */
	public static function record( int $form_id ): array {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::MARGIN );
		$table  = Schema::table( Schema::ENTRIES );
		$first  = EntryReader::query(
			$form_id,
			array(
				'per_page' => 1,
				'order'    => 'asc',
				'before'   => $cutoff,
			)
		);
		$core   = (int) $first['total'];

		// Una riga per risposta (`entry_id` è la chiave): alla fine di una ricostruzione le generazioni vecchie non ci sono più.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabella propria (nome da costante), lettura sempre fresca.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT LEFT(created_at, 7) AS ym, COUNT(*) AS n FROM %i WHERE form_id = %d AND created_at < %s GROUP BY LEFT(created_at, 7)', $table, $form_id, $cutoff ), ARRAY_A );
		$facts = array();

		foreach ( $rows as $row ) {
			$facts[ (string) $row['ym'] ] = (int) $row['n'];
		}

		// Primo mese per data, non per id (`Rebuild::first_day_after()`): una risposta importata con una data vecchia conta.
		$starts = array_filter( array( substr( $core > 0 ? Rebuild::first_day_after( $form_id, '' ) : '', 0, 7 ), (string) ( array() === $facts ? '' : min( array_keys( $facts ) ) ) ) );
		$off    = array();

		if ( array() !== $starts ) {
			foreach ( self::months( min( $starts ), substr( $cutoff, 0, 7 ) ) as $month ) {
				$window = self::month_window( $month, $cutoff );
				$count  = (int) EntryReader::query(
					$form_id,
					array(
						'per_page' => 1,
						'after'    => $window[0],
						'before'   => $window[1],
					)
				)['total'];

				if ( ( $facts[ $month ] ?? 0 ) !== $count ) {
					$off[] = $month;
				}
			}
		}

		$verify = array(
			'at'         => gmdate( 'Y-m-d H:i:s' ),
			'core'       => $core,
			'facts'      => array_sum( $facts ),
			'months_off' => count( $off ),
			'months'     => array_slice( $off, 0, self::MAX_MONTHS ),
		);

		FormState::set( $form_id, array( 'verify' => $verify ) );

		return $verify;
	}

	/**
	 * Mesi `Y-m` da `$from` a `$to` compresi (logica pura).
	 *
	 * @param string $from Primo mese `Y-m`.
	 * @param string $to   Ultimo mese `Y-m`.
	 * @return string[] Vuoto se un mese non è valido o `$from` viene dopo `$to`.
	 */
	public static function months( string $from, string $to ): array {
		if ( 1 !== preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $from ) || 1 !== preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $to ) || $from > $to ) {
			return array();
		}

		$out  = array();
		$year = (int) substr( $from, 0, 4 );
		$mon  = (int) substr( $from, 5, 2 );

		do {
			$month = sprintf( '%04d-%02d', $year, $mon );
			$out[] = $month;
			if ( 12 === $mon ) {
				++$year;
				$mon = 1;
			} else {
				++$mon;
			}
		} while ( $month < $to );

		return $out;
	}

	/**
	 * Estremi esclusi di un mese UTC per `EntryReader::query()`, fermati a `$cutoff` (logica pura).
	 *
	 * @param string $month  Mese `Y-m`.
	 * @param string $cutoff Data UTC `Y-m-d H:i:s` oltre la quale non si conta.
	 * @return array{0: string, 1: string} `[ ultimo secondo del mese prima, inizio del mese dopo o $cutoff ]`.
	 */
	public static function month_window( string $month, string $cutoff ): array {
		$start = strtotime( $month . '-01 00:00:00 UTC' );
		$next  = strtotime( '+1 month', (int) $start );
		$end   = gmdate( 'Y-m-d H:i:s', (int) $next );

		return array( gmdate( 'Y-m-d H:i:s', (int) $start - 1 ), $end < $cutoff ? $end : $cutoff );
	}

	/**
	 * Id dei form con la funzione accesa (le metriche del sito sono già accese per chi chiama).
	 *
	 * @return int[]
	 */
	public static function form_ids(): array {
		$ids = get_posts(
			array(
				'post_type'      => 'logicoo_form_form',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);

		return array_values( array_filter( array_map( 'intval', $ids ), array( MetricsFeature::class, 'is_active' ) ) );
	}
}
