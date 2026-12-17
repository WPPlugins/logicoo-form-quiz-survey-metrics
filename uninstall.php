<?php
/**
 * Disinstallazione: rimuove solo i dati di questo addon, mai quelli del core.
 * L'autoloader dell'addon qui non è caricato: nomi di option e tabelle letterali (`src/Database/Schema.php`,
 * `src/Support/Settings.php`).
 *
 * In una rete si ripete per ogni sito, perché tabelle e option sono per sito (QM-142, QM-T-08).
 * Restano di proposito, perché appartengono al form: l'interruttore "Quiz & survey metrics" del form e gli id stabili
 * delle opzioni, che sono del core (QM-C).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Tutti i siti: uno solo fuori da una rete.
 *
 * @return void
 */
function lfqsm_uninstall() {
	if ( ! is_multisite() ) {
		lfqsm_uninstall_site();
		return;
	}

	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $site_id ) {
		switch_to_blog( (int) $site_id );
		lfqsm_uninstall_site();
		restore_current_blog();
	}
}

/**
 * Sito corrente. Il transient dei tentativi dello schema si toglie sempre; il resto salvo "conserva i dati".
 *
 * @return void
 */
function lfqsm_uninstall_site() {
	global $wpdb;

	delete_transient( 'lfqsm_schema_retry' );
	wp_clear_scheduled_hook( 'lfqsm_daily' );

	$settings = get_option( 'lfqsm_settings', array() );

	if ( is_array( $settings ) && ! empty( $settings['preserve_data_on_uninstall'] ) ) {
		return;
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- tabelle e option dell'addon, nomi interni; disinstallazione.
	foreach ( array( 'lfqsm_entries', 'lfqsm_answers', 'lfqsm_options', 'lfqsm_quiz_items', 'lfqsm_quiz_scores', 'lfqsm_quiz_outcomes' ) as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) );
	}

	// Stato per form (`lfqsm_form_{id}`, ARCHITECTURE.md §4.5), schede delle domande (`lfqsm_questions_{id}`, §5.12) e
	// cache dei report (transient `lfqsm_*`).
	foreach ( array( 'lfqsm_form_', 'lfqsm_questions_', '_transient_lfqsm_', '_transient_timeout_lfqsm_' ) as $prefix ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $prefix ) . '%' ) );
	}
	// phpcs:enable

	lfqsm_uninstall_jobs();

	delete_option( 'lfqsm_settings' );
	delete_option( 'lfqsm_schema_version' );
	delete_option( 'lfqsm_verify_last' );
	delete_option( 'lfqsm_cache_version' );
}

/**
 * Lavori di questo addon nella coda del core (indicizzazione e ricostruzione, dalle milestone M2 e M3). Con il core
 * attivo si usa la sua API; altrimenti i nomi delle tabelle, se esistono, e solo le righe `lfqsm`.
 *
 * @return void
 */
function lfqsm_uninstall_jobs() {
	global $wpdb;

	$jobs = $wpdb->prefix . 'logicoo_form_jobs';
	$log  = $wpdb->prefix . 'logicoo_form_job_log';

	if ( class_exists( '\LogicooForm\Jobs\JobQueue' ) ) {
		\LogicooForm\Jobs\JobQueue::purge_owner( 'lfqsm' );
		return;
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabelle del core, nomi interni; disinstallazione.
	if ( $jobs === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $jobs ) ) ) ) {
		$wpdb->query( $wpdb->prepare( 'DELETE l FROM %i l INNER JOIN %i j ON j.id = l.job_id WHERE j.owner = %s', $log, $jobs, 'lfqsm' ) );
		$wpdb->delete( $jobs, array( 'owner' => 'lfqsm' ) );
	}
	// phpcs:enable
}

lfqsm_uninstall();
