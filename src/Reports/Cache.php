<?php
/**
 * Cache dei report.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Reports;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Report in un transient (docs/ARCHITECTURE.md §5.1). La chiave contiene un contatore globale alzato da ogni scrittura
 * dei fatti: una scrittura rende vecchi tutti i report senza cancellarli (scadono da soli). Un contatore unico perché
 * una cancellazione conosce le risposte, non i form.
 */
final class Cache {

	/**
	 * Option del contatore.
	 */
	public const VERSION_OPTION = 'lfqsm_cache_version';

	/**
	 * Durata di un report in cache.
	 */
	public const TTL = DAY_IN_SECONDS;

	/**
	 * Contatore attuale.
	 *
	 * @return int
	 */
	public static function version(): int {
		return (int) get_option( self::VERSION_OPTION, 0 );
	}

	/**
	 * I fatti sono cambiati: tutti i report in cache diventano vecchi.
	 *
	 * @return void
	 */
	public static function bump(): void {
		update_option( self::VERSION_OPTION, self::version() + 1, false );
	}

	/**
	 * Cancella subito i report in cache di un form: un testo che veniva da una risposta cancellata non deve restare nel
	 * database fino alla scadenza (SA-1). Con una cache a oggetti esterna i transient non si possono elencare: lì scadono
	 * entro `TTL`.
	 *
	 * @param int $form_id Id del form.
	 * @return void
	 */
	public static function purge( int $form_id ): void {
		global $wpdb;

		if ( wp_using_ext_object_cache() ) {
			return;
		}

		$prefix = '_transient_';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- elenco dei transient propri: nessuna API di WordPress li cerca per prefisso.
		$names = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $prefix . 'lfqsm_r_' . $form_id . '_' ) . '%' ) );

		foreach ( $names as $name ) {
			delete_transient( substr( (string) $name, strlen( $prefix ) ) );
		}
	}

	/**
	 * Chiave del transient.
	 *
	 * @param int                  $form_id Id del form.
	 * @param array<string, mixed> $args    Parametri del report.
	 * @return string
	 */
	public static function key( int $form_id, array $args ): string {
		return 'lfqsm_r_' . $form_id . '_' . md5( self::version() . '|' . wp_json_encode( $args ) );
	}

	/**
	 * Report in cache, o calcolato e salvato.
	 *
	 * @param int                  $form_id Id del form.
	 * @param array<string, mixed> $args    Parametri del report.
	 * @param callable             $build   Calcolo del report.
	 * @return array<string, mixed>
	 */
	public static function remember( int $form_id, array $args, callable $build ): array {
		$key    = self::key( $form_id, $args );
		$cached = get_transient( $key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$report = $build();
		set_transient( $key, $report, self::TTL );

		return $report;
	}
}
