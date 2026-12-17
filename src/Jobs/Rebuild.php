<?php
/**
 * Ricostruzione dei fatti di un form dalle sue risposte.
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
use LogicooFormQuizSurveyMetrics\Form\LeadRule;
use LogicooFormQuizSurveyMetrics\Reports\Cache;
use LogicooFormQuizSurveyMetrics\Form\OptionDictionary;
use LogicooFormQuizSurveyMetrics\Form\QuestionCards;
use LogicooFormQuizSurveyMetrics\Indexing\EntryIndexer;
use LogicooFormQuizSurveyMetrics\Indexing\QuizReader;
use LogicooFormQuizSurveyMetrics\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pregresso e coerenza (docs/ARCHITECTURE.md A5 e §5, D13, QM-073). Il core non offre un cursore per id, quindi si
 * procede **per giorni** (`EntryReader::query()` con `after`/`before`, pagine da 200 in ordine di data): finito un
 * giorno, le risposte del giorno nel core si confrontano con quelle nei fatti della generazione nuova; se non tornano
 * (una cancellazione ha spostato le pagine) il giorno si rifà, al massimo due volte, poi si va avanti contando lo
 * scostamento. Il giorno successivo è quello della prima risposta dopo la fine del giorno, così i giorni vuoti non
 * costano nulla.
 *
 * Generazioni: l'avvio alza la generazione del form, quindi anche gli invii che arrivano durante la ricostruzione
 * scrivono righe nuove; alla fine spariscono le righe delle generazioni precedenti (risposte che i fatti avevano e il
 * core non ha più). Fino ad allora i report leggono righe vecchie e nuove, mai due volte la stessa risposta, perché
 * ogni scrittura sostituisce le righe della sua risposta.
 *
 * Un passo è un lavoro della coda del core (`lfqsm_rebuild`) che lavora per qualche secondo, salva il punto raggiunto
 * e mette in coda il passo successivo: un passo interrotto si riprende dal punto salvato (le scritture sono
 * idempotenti). Un avvio nuovo sostituisce quello in corso: i passi della generazione vecchia si fermano da soli.
 */
final class Rebuild {

	/**
	 * Risposte per pagina (massimo di `EntryReader::query()`).
	 */
	public const PER_PAGE = 200;

	/**
	 * Secondi di lavoro di un passo, al massimo (il giro della coda del core ne ha 20 per tutti i lavori).
	 */
	public const STEP_SECONDS = 10;

	/**
	 * Nuovi passaggi di un giorno che non torna, prima di andare avanti.
	 */
	public const DAY_RETRIES = 2;

	/**
	 * Agganci: salvataggio del form (funzione accesa o spenta) e interruttore generale.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'save_post_logicoo_form_form', array( self::class, 'on_form_saved' ), 21, 1 );
		add_action( 'update_option_' . Settings::OPTION, array( self::class, 'on_settings_updated' ), 10, 2 );
		add_action( 'add_option_' . Settings::OPTION, array( self::class, 'on_settings_added' ), 10, 2 );
	}

	/**
	 * Form salvato: funzione accesa dopo un periodo spenta (o per la prima volta) → ricostruzione; regola di lead cambiata
	 * (impronta diversa da quella dei fatti, QM-033) → ricostruzione, perché decidere chi è lead chiede i dati di ogni
	 * risposta; scala principale o della correzione del quiz cambiate (o quiz acceso, spento, Quizzes & Scoring
	 * comparso: `QuizReader::hash()`) → ricostruzione; una domanda cambiata di natura, scelta ↔ numero
	 * (`QuestionCards::kinds_hash()`, QM-094b) → ricostruzione, perché le risposte di prima si leggono col tipo della
	 * loro data; funzione spenta → i fatti smettono di seguire le risposte, e la prossima accensione ricostruisce.
	 *
	 * @param int $post_id Id del form.
	 * @return void
	 */
	public static function on_form_saved( $post_id ): void {
		$form_id = (int) $post_id;

		if ( $form_id <= 0 || wp_is_post_revision( $form_id ) || wp_is_post_autosave( $form_id ) || ! Settings::enabled() ) {
			return;
		}

		$state = FormState::get( $form_id, true );

		if ( MetricsFeature::is_active( $form_id ) ) {
			if ( ! $state['live'] || LeadRule::hash( LeadRule::of( $form_id ) ) !== $state['lead_hash'] || QuizReader::hash( QuizReader::definition( $form_id ) ) !== $state['quiz_hash'] || QuestionCards::kinds_hash( QuestionCards::get( $form_id ) ) !== $state['kinds_hash'] ) {
				self::start( $form_id );
			}
			return;
		}

		if ( $state['live'] ) {
			self::stop( $form_id );
		}
	}

	/**
	 * Interruttore generale riacceso: ricostruzione di ogni form con la funzione accesa (le risposte arrivate a metriche
	 * spente non hanno fatti). Si avvia da un lavoro della coda, cioè in un'altra richiesta: in questa il core ha già
	 * letto l'elenco delle funzioni per form quando le metriche erano spente (la funzione non era registrata), e così il
	 * salvataggio delle impostazioni resta veloce anche con molti form.
	 *
	 * @param mixed $old_value Valore precedente.
	 * @param mixed $value     Valore nuovo.
	 * @return void
	 */
	public static function on_settings_updated( $old_value, $value ): void {
		$was = Settings::sanitize( $old_value )['enabled'];
		$now = Settings::sanitize( $value )['enabled'];

		if ( ! $was && $now ) {
			JobQueue::enqueue(
				array(
					'owner'   => Handlers::OWNER,
					'handler' => Handlers::REBUILD_ALL,
					'key'     => 'rebuild-all:' . gmdate( 'YmdHis' ),
				)
			);
		}
	}

	/**
	 * Prima scrittura delle impostazioni.
	 *
	 * @param string $option Nome dell'option.
	 * @param mixed  $value  Valore.
	 * @return void
	 */
	public static function on_settings_added( $option, $value ): void {
		self::on_settings_updated( array(), $value );
	}

	/**
	 * Ricostruzione di tutti i form con le metriche accese.
	 *
	 * @return int Form avviati.
	 */
	public static function start_all(): int {
		$started = 0;
		$forms   = get_posts(
			array(
				'post_type'      => 'logicoo_form_form',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		foreach ( $forms as $form_id ) {
			if ( self::start( (int) $form_id ) ) {
				++$started;
			}
		}

		return $started;
	}

	/**
	 * Avvia (o riavvia) la ricostruzione di un form.
	 *
	 * @param int $form_id Id del form.
	 * @return bool Falso se le metriche del form sono spente o il primo passo non è entrato in coda.
	 */
	public static function start( int $form_id ): bool {
		if ( $form_id <= 0 || ! MetricsFeature::is_active( $form_id ) ) {
			return false;
		}

		OptionDictionary::sync( $form_id );
		QuestionCards::sync( $form_id );
		FormState::mark_enabled( $form_id );

		$before     = FormState::get( $form_id, true );
		$generation = $before['generation'] + 1;
		$first      = EntryReader::query(
			$form_id,
			array(
				'per_page' => 1,
				'order'    => 'asc',
			)
		);
		$first_date = self::first_day_after( $form_id, '' );

		$progress = array(
			'gen'       => $generation,
			'status'    => 'running',
			'day'       => $first_date,
			'page'      => 1,
			'tries'     => 0,
			'step'      => 0,
			'done'      => 0,
			'total'     => (int) $first['total'],
			'mismatch'  => 0,
			'longest'   => 0,
			'started'   => gmdate( 'Y-m-d H:i:s' ),
			'finished'  => '',
			// Impronta della regola dei fatti di prima: se è diversa, la ricostruzione ricalcola i lead (QM-033).
			'lead_from' => $before['lead_hash'],
		);

		FormState::set(
			$form_id,
			array(
				'generation' => $generation,
				'live'       => true,
				'rebuild'    => $progress,
				// Regola con cui la nuova generazione scrive i fatti: un salvataggio con un'altra regola ricostruisce.
				'lead_hash'  => LeadRule::hash( LeadRule::of( $form_id ) ),
				// Scala principale e della correzione con cui la nuova generazione scrive i fatti del quiz (M6a).
				'quiz_hash'  => QuizReader::hash( QuizReader::definition( $form_id ) ),
				// Cambi di natura delle domande con cui la nuova generazione scrive i fatti (QM-094b).
				'kinds_hash' => QuestionCards::kinds_hash( QuestionCards::get( $form_id ) ),
			)
		);

		if ( '' === $first_date ) {
			self::finish( $form_id, $progress );
			return true;
		}

		return self::enqueue( $form_id, $generation, 0 ) > 0;
	}

	/**
	 * Funzione spenta: i fatti restano, smettono di seguire le risposte; una ricostruzione in corso si ferma.
	 *
	 * @param int $form_id Id del form.
	 * @return void
	 */
	public static function stop( int $form_id ): void {
		$rebuild = FormState::get( $form_id, true )['rebuild'];

		if ( 'running' === ( $rebuild['status'] ?? '' ) ) {
			$rebuild['status'] = 'stopped';
		}

		FormState::set(
			$form_id,
			array(
				'live'    => false,
				'rebuild' => $rebuild,
			)
		);
	}

	/**
	 * Gestore di `lfqsm_rebuild`: un passo.
	 *
	 * @param Job $job Lavoro (`payload`: `form_id`, `gen`, `step`).
	 * @return JobResult
	 */
	public static function run_step( Job $job ): JobResult {
		$form_id    = (int) ( $job->payload['form_id'] ?? 0 );
		$generation = (int) ( $job->payload['gen'] ?? 0 );
		$progress   = FormState::get( $form_id, true )['rebuild'];

		if ( $form_id <= 0 || ! self::current( $form_id, $generation ) ) {
			return JobResult::skipped( 'superseded' );
		}

		if ( ! MetricsFeature::is_active( $form_id ) ) {
			self::stop( $form_id );
			return JobResult::skipped( 'metrics_off' );
		}

		$begin    = microtime( true );
		$deadline = $begin + self::step_seconds( (int) ini_get( 'max_execution_time' ) );

		do {
			$window = self::window( (string) $progress['day'] );
			$page   = EntryReader::query(
				$form_id,
				array(
					'page'     => (int) $progress['page'],
					'per_page' => self::PER_PAGE,
					'after'    => $window[0],
					'before'   => $window[1],
					'order'    => 'asc',
				)
			);

			foreach ( $page['items'] as $entry ) {
				if ( ! EntryIndexer::write( $entry, false ) ) {
					Handlers::retry_index( (int) $entry['id'] );
				}
			}

			$progress['done'] += count( $page['items'] );

			if ( self::PER_PAGE === count( $page['items'] ) ) {
				++$progress['page'];
				continue;
			}

			// Giorno finito: le risposte del giorno nel core e nei fatti della generazione nuova devono tornare.
			if ( self::indexed_in( $form_id, $generation, $window ) !== (int) $page['total'] ) {
				if ( (int) $progress['tries'] < self::DAY_RETRIES ) {
					++$progress['tries'];
					$progress['page'] = 1;
					continue;
				}

				++$progress['mismatch'];
			}

			$next = self::next_day( $form_id, (string) $progress['day'] );

			if ( '' === $next ) {
				if ( ! self::current( $form_id, $generation ) ) {
					return JobResult::skipped( 'superseded' );
				}

				$progress['longest'] = max( (float) ( $progress['longest'] ?? 0 ), round( microtime( true ) - $begin, 2 ) );
				self::finish( $form_id, $progress );
				return JobResult::done();
			}

			$progress['day']   = $next;
			$progress['page']  = 1;
			$progress['tries'] = 0;
		} while ( microtime( true ) < $deadline );

		// Un avvio nuovo arrivato durante il passo vince: questo non salva e non continua.
		if ( ! self::current( $form_id, $generation ) ) {
			return JobResult::skipped( 'superseded' );
		}

		++$progress['step'];
		$progress['longest'] = max( (float) ( $progress['longest'] ?? 0 ), round( microtime( true ) - $begin, 2 ) );
		FormState::set( $form_id, array( 'rebuild' => $progress ) );
		Cache::bump();

		return self::enqueue( $form_id, $generation, (int) $progress['step'] ) > 0 ? JobResult::done() : JobResult::retry( 'enqueue_failed' );
	}

	/**
	 * Fine: via le righe delle generazioni precedenti, stato "done".
	 *
	 * @param int                  $form_id  Id del form.
	 * @param array<string, mixed> $progress Avanzamento.
	 * @return void
	 */
	private static function finish( int $form_id, array $progress ): void {
		global $wpdb;

		foreach ( Schema::FACT_TABLES as $name ) {
			$table = Schema::table( $name );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabella propria (nome da costante), scrittura.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE form_id = %d AND generation < %d', $table, $form_id, (int) $progress['gen'] ) );
		}

		EntryIndexer::forget_unused_others( $form_id );

		$progress['status']   = 'done';
		$progress['day']      = '';
		$progress['finished'] = gmdate( 'Y-m-d H:i:s' );

		FormState::set( $form_id, array( 'rebuild' => $progress ) );
		Cache::bump();

		// Conteggi subito, così Salute del sito e la pagina "Metrics" non mostrano un controllo di prima della ricostruzione.
		Verify::record( $form_id );
	}

	/**
	 * Rimette in moto una ricostruzione ferma (controllo periodico). Il passo raggiunto ha una chiave fissa nella coda:
	 * chiederlo di nuovo restituisce il lavoro esistente, o lo crea se è andato perso (un errore fra il salvataggio
	 * dell'avanzamento e la messa in coda); un lavoro fallito, scaduto, annullato o saltato mentre la ricostruzione è
	 * ancora a quel passo torna in coda. Le scritture sono idempotenti: rifare un passo non cambia i fatti.
	 *
	 * @param int $form_id Id del form.
	 * @return string `waiting` (il passo è in coda o in corso), `retried`, `not_running`, `failed`.
	 */
	public static function resume( int $form_id ): string {
		$progress = FormState::get( $form_id, true )['rebuild'];

		if ( 'running' !== ( $progress['status'] ?? '' ) ) {
			return 'not_running';
		}

		$id  = self::enqueue( $form_id, (int) ( $progress['gen'] ?? 0 ), (int) ( $progress['step'] ?? 0 ) );
		$job = $id > 0 ? JobQueue::get( $id ) : null;

		if ( null === $job ) {
			return 'failed';
		}

		if ( in_array( $job['status'], array( JobQueue::STATUS_FAILED, JobQueue::STATUS_EXPIRED, JobQueue::STATUS_CANCELLED, JobQueue::STATUS_SKIPPED ), true ) ) {
			return JobQueue::retry( $id ) ? 'retried' : 'failed';
		}

		return 'waiting';
	}

	/**
	 * La generazione del passo è ancora quella della ricostruzione in corso.
	 *
	 * @param int $form_id    Id del form.
	 * @param int $generation Generazione del passo.
	 * @return bool
	 */
	private static function current( int $form_id, int $generation ): bool {
		$progress = FormState::get( $form_id, true )['rebuild'];

		return 'running' === ( $progress['status'] ?? '' ) && (int) ( $progress['gen'] ?? 0 ) === $generation;
	}

	/**
	 * Mette in coda un passo (chiave per form, generazione e passo: mai due volte lo stesso passo).
	 *
	 * @param int $form_id    Id del form.
	 * @param int $generation Generazione.
	 * @param int $step       Numero del passo.
	 * @return int Id del lavoro, 0 se non è entrato in coda.
	 */
	private static function enqueue( int $form_id, int $generation, int $step ): int {
		$job = JobQueue::enqueue(
			array(
				'owner'   => Handlers::OWNER,
				'handler' => Handlers::REBUILD,
				'key'     => 'rebuild:' . $form_id . ':' . $generation . ':' . $step,
				'payload' => array(
					'form_id' => $form_id,
					'gen'     => $generation,
					'step'    => $step,
				),
			)
		);

		return is_wp_error( $job ) ? 0 : max( 0, (int) $job );
	}

	/**
	 * Risposte del giorno nei fatti della generazione.
	 *
	 * @param int                         $form_id    Id del form.
	 * @param int                         $generation Generazione.
	 * @param array{0: string, 1: string} $window     Estremi esclusi.
	 * @return int
	 */
	private static function indexed_in( int $form_id, int $generation, array $window ): int {
		global $wpdb;

		$table = Schema::table( Schema::ENTRIES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabella propria (nome da costante), lettura sempre fresca.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE form_id = %d AND generation = %d AND created_at > %s AND created_at < %s', $table, $form_id, $generation, $window[0], $window[1] ) );
	}

	/**
	 * Giorno della prima risposta dopo la fine di un giorno.
	 *
	 * @param int    $form_id Id del form.
	 * @param string $day     Giorno `Y-m-d`.
	 * @return string Giorno `Y-m-d`, vuoto se non ce ne sono altre.
	 */
	private static function next_day( int $form_id, string $day ): string {
		return self::first_day_after( $form_id, $day . ' 23:59:59' );
	}

	/**
	 * Giorno UTC della risposta con la data più vecchia dopo `$after` (escluso; vuoto = dall'inizio).
	 *
	 * `EntryReader::query()` ordina per id, non per data: la prima risposta per id non è sempre la più vecchia (risposte
	 * importate o create da un addon con una data passata). Si cerca quindi il giorno con una ricerca binaria sui
	 * conteggi, che dipendono solo dalle date: il giorno della prima risposta per id è un limite superiore, e il giorno
	 * cercato è il primo per cui "risposte dopo `$after` e prima della fine del giorno" non è zero. Circa 15 conteggi.
	 *
	 * @param int    $form_id Id del form.
	 * @param string $after   Data UTC `Y-m-d H:i:s` esclusa, o vuoto.
	 * @return string Giorno `Y-m-d`, vuoto se non ci sono risposte dopo `$after`.
	 */
	public static function first_day_after( int $form_id, string $after ): string {
		$args = array(
			'per_page' => 1,
			'order'    => 'asc',
		);

		if ( '' !== $after ) {
			$args['after'] = $after;
		}

		$probe = EntryReader::query( $form_id, $args );
		$upper = (string) ( $probe['items'][0]['created_at'] ?? '' );

		if ( '' === $upper ) {
			return '';
		}

		$lo = '' === $after ? 0 : intdiv( (int) strtotime( substr( $after, 0, 10 ) . ' 00:00:00 UTC' ), DAY_IN_SECONDS );
		$hi = intdiv( (int) strtotime( substr( $upper, 0, 10 ) . ' 00:00:00 UTC' ), DAY_IN_SECONDS );

		while ( $lo < $hi ) {
			$mid            = intdiv( $lo + $hi, 2 );
			$args['before'] = gmdate( 'Y-m-d H:i:s', ( $mid + 1 ) * DAY_IN_SECONDS );

			if ( (int) EntryReader::query( $form_id, $args )['total'] > 0 ) {
				$hi = $mid;
			} else {
				$lo = $mid + 1;
			}
		}

		return gmdate( 'Y-m-d', $hi * DAY_IN_SECONDS );
	}

	/**
	 * Estremi esclusi di un giorno UTC per `EntryReader::query()`.
	 *
	 * @param string $day Giorno `Y-m-d`.
	 * @return array{0: string, 1: string} `[ giorno prima 23:59:59, giorno dopo 00:00:00 ]`, vuoti se il giorno non è valido.
	 */
	public static function window( string $day ): array {
		$time = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ? strtotime( $day . ' 00:00:00 UTC' ) : false;

		if ( false === $time ) {
			return array( '', '' );
		}

		return array( gmdate( 'Y-m-d H:i:s', $time - 1 ), gmdate( 'Y-m-d H:i:s', $time + 86400 ) );
	}

	/**
	 * Secondi di un passo: al massimo `STEP_SECONDS`, e non più di un terzo del tempo massimo di PHP.
	 *
	 * @param int $max_execution_time Valore di `max_execution_time` (0 = illimitato).
	 * @return int
	 */
	public static function step_seconds( int $max_execution_time ): int {
		return $max_execution_time > 0 ? max( 1, min( self::STEP_SECONDS, intdiv( $max_execution_time, 3 ) ) ) : self::STEP_SECONDS;
	}
}
