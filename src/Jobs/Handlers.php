<?php
/**
 * Gestori dei lavori dell'addon nella coda del core.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Jobs;

use LogicooForm\Entries\EntryReader;
use LogicooForm\Jobs\Job;
use LogicooForm\Jobs\JobQueue;
use LogicooForm\Jobs\JobResult;
use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;
use LogicooFormQuizSurveyMetrics\Indexing\EntryIndexer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lavori con `owner` `lfqsm` (docs/ARCHITECTURE.md §3 `Jobs/`): `lfqsm_index` riprova la scrittura dei fatti di una
 * risposta (A3), `lfqsm_rebuild` è un passo della ricostruzione di un form (A5, `Rebuild`), `lfqsm_verify` il controllo
 * periodico (QM-T-05, `Verify`).
 */
final class Handlers {

	/**
	 * Proprietario dei lavori nella coda del core (lo stesso che la disinstallazione toglie).
	 */
	public const OWNER = 'lfqsm';

	/**
	 * Nuovo tentativo di scrittura dei fatti di una risposta.
	 */
	public const INDEX = 'lfqsm_index';

	/**
	 * Passo della ricostruzione.
	 */
	public const REBUILD = 'lfqsm_rebuild';

	/**
	 * Avvio della ricostruzione di tutti i form con le metriche accese (interruttore generale riacceso).
	 */
	public const REBUILD_ALL = 'lfqsm_rebuild_all';

	/**
	 * Controllo periodico dei conteggi (`Verify`).
	 */
	public const VERIFY = 'lfqsm_verify';

	/**
	 * Agganci.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_filter( 'logicoo_form_job_handlers', array( self::class, 'register' ) );
	}

	/**
	 * Filtro `logicoo_form_job_handlers`.
	 *
	 * @param mixed $handlers Gestori registrati.
	 * @return mixed
	 */
	public static function register( $handlers ) {
		if ( ! is_array( $handlers ) ) {
			return $handlers;
		}

		$handlers[ self::INDEX ]       = array( self::class, 'run_index' );
		$handlers[ self::REBUILD ]     = array( Rebuild::class, 'run_step' );
		$handlers[ self::REBUILD_ALL ] = array( self::class, 'run_rebuild_all' );
		$handlers[ self::VERIFY ]      = array( Verify::class, 'run' );

		return $handlers;
	}

	/**
	 * Mette in coda un nuovo tentativo per una risposta (chiave per minuto: un altro errore più tardi riprova ancora).
	 *
	 * @param int $entry_id Id della risposta.
	 * @return void
	 */
	public static function retry_index( int $entry_id ): void {
		if ( $entry_id <= 0 ) {
			return;
		}

		JobQueue::enqueue(
			array(
				'owner'    => self::OWNER,
				'handler'  => self::INDEX,
				'key'      => 'index:' . $entry_id . ':' . gmdate( 'YmdHi' ),
				'entry_id' => $entry_id,
				'delay'    => MINUTE_IN_SECONDS,
			)
		);
	}

	/**
	 * Gestore di `lfqsm_index`.
	 *
	 * @param Job $job Lavoro.
	 * @return JobResult
	 */
	public static function run_index( Job $job ): JobResult {
		$entry = EntryReader::get( $job->entry_id );

		if ( null === $entry ) {
			return JobResult::skipped( 'entry_gone' );
		}

		if ( ! MetricsFeature::is_active( (int) $entry['form_id'] ) ) {
			return JobResult::skipped( 'metrics_off' );
		}

		return EntryIndexer::write( $entry, true ) ? JobResult::done() : JobResult::retry( 'write_failed' );
	}

	/**
	 * Gestore di `lfqsm_rebuild_all`.
	 *
	 * @param Job $job Lavoro.
	 * @return JobResult
	 */
	public static function run_rebuild_all( Job $job ): JobResult {
		unset( $job );

		Rebuild::start_all();

		return JobResult::done();
	}
}
