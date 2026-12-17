<?php
/**
 * Dizionario e storia delle opzioni di un form.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Form;

use LogicooForm\Form\FormRepository;
use LogicooFormQuizSurveyMetrics\Database\Schema;
use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tabella `lfqsm_options` (docs/ARCHITECTURE.md §4.3, M2a): una riga per versione di ogni opzione, con le date di
 * validità in UTC. Si aggiorna dopo il salvataggio del form da parte del core (`save_post_logicoo_form_form`,
 * priorità 20 dopo la 10 del core) e, nella M2b, prima di indicizzare una risposta (form importati, metriche accese
 * dopo l'ultimo salvataggio). `sync()` è idempotente: un secondo passaggio senza cambi non scrive nulla. Le righe
 * "Other" (`other_hash`, scritte da `Indexing\EntryIndexer`) non sono opzioni e restano fuori dal confronto.
 */
final class OptionDictionary {

	/**
	 * Aggancio al salvataggio del form.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'save_post_logicoo_form_form', array( self::class, 'on_save' ), 20, 1 );
	}

	/**
	 * Dopo il salvataggio del core: solo per i form con le metriche accese, mai per revisioni e salvataggi automatici.
	 *
	 * @param int $post_id Id del form.
	 * @return void
	 */
	public static function on_save( $post_id ): void {
		$post_id = (int) $post_id;

		if ( $post_id <= 0 || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! MetricsFeature::is_active( $post_id ) ) {
			return;
		}

		self::sync( $post_id );
	}

	/**
	 * Porta il dizionario allo stato attuale del form, in una transazione.
	 *
	 * @param int $form_id Id del form.
	 * @return bool Falso se una scrittura è fallita (nulla resta a metà).
	 */
	public static function sync( int $form_id ): bool {
		global $wpdb;

		$table   = Schema::table( Schema::OPTIONS );
		$options = OptionPlan::options_of( ( new FormRepository() )->fields_by_id( $form_id ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabella propria (nome da costante), letture sempre fresche.
		$current = $wpdb->get_results( $wpdb->prepare( "SELECT id, field_id, option_id, label FROM %i WHERE form_id = %d AND other_hash = '' AND valid_to IS NULL ORDER BY id", $table, $form_id ), ARRAY_A );

		$plan = OptionPlan::plan( is_array( $current ) ? $current : array(), $options );

		if ( array() === $plan['close'] && array() === $plan['insert'] ) {
			return true;
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		$ok  = true;

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transazione sulla tabella propria.

		foreach ( $plan['close'] as $row ) {
			$data = array( 'valid_to' => $now );
			if ( $row['removed'] ) {
				$data['removed_at'] = $now;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabella propria.
			$ok = $ok && false !== $wpdb->update( $table, $data, array( 'id' => $row['id'] ), array_fill( 0, count( $data ), '%s' ), array( '%d' ) );
		}

		foreach ( $plan['insert'] as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- tabella propria.
			$ok = $ok && false !== $wpdb->insert(
				$table,
				array(
					'form_id'    => $form_id,
					'field_id'   => $row['field_id'],
					'option_id'  => $row['option_id'],
					'label'      => $row['label'],
					'label_hash' => md5( $row['label'] ),
					'valid_from' => $now,
				),
				array( '%d', '%s', '%s', '%s', '%s', '%s' )
			);
		}

		if ( $ok ) {
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fine della transazione.
		} else {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- annulla le scritture parziali.
		}

		return $ok;
	}
}
