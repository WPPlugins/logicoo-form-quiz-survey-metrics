<?php
/**
 * Stato delle metriche di un form.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option `lfqsm_form_{id}` (docs/ARCHITECTURE.md §4.5), non caricata in automatico:
 *
 * - `generation`: generazione corrente dei fatti (A5): le righe scritte da ora in poi la portano; la ricostruzione
 *   alza la generazione all'avvio e alla fine toglie le righe delle generazioni precedenti;
 * - `enabled_at`: data UTC della prima indicizzazione o del primo dizionario (D13);
 * - `live`: le metriche del form sono accese e i fatti seguono le risposte; spento quando il form si salva con la
 *   funzione spenta, così una nuova accensione ricostruisce le risposte arrivate nel frattempo (M3);
 * - `rebuild`: avanzamento della ricostruzione (`Jobs\Rebuild`);
 * - `verify`: ultimo controllo dei conteggi (`Jobs\Verify`: `at`, `core`, `facts`).
 *
 * Tolta dalla disinstallazione e dall'eliminazione del form.
 */
final class FormState {

	/**
	 * Nome dell'option di un form.
	 *
	 * @param int $form_id Id del form.
	 * @return string
	 */
	public static function option( int $form_id ): string {
		return 'lfqsm_form_' . $form_id;
	}

	/**
	 * Stato del form, con i valori predefiniti.
	 *
	 * @param int  $form_id Id del form.
	 * @param bool $fresh   Letto dal database, non dalla cache delle option della richiesta: un passo della ricostruzione
	 *                      dura secondi e un'altra richiesta può aver cambiato lo stato nel frattempo.
	 * @return array{generation: int, enabled_at: string, live: bool, rebuild: array<string, mixed>, verify: array<string, mixed>, lead_hash: string, quiz_hash: string, kinds_hash: string}
	 */
	public static function get( int $form_id, bool $fresh = false ): array {
		if ( $fresh ) {
			wp_cache_delete( self::option( $form_id ), 'options' );
		}

		$raw = get_option( self::option( $form_id ), array() );
		$raw = is_array( $raw ) ? $raw : array();

		return array(
			'generation' => max( 0, (int) ( $raw['generation'] ?? 0 ) ),
			'enabled_at' => self::date_or_empty( $raw['enabled_at'] ?? null ),
			'live'       => ! empty( $raw['live'] ),
			'rebuild'    => is_array( $raw['rebuild'] ?? null ) ? $raw['rebuild'] : array(),
			'verify'     => is_array( $raw['verify'] ?? null ) ? $raw['verify'] : array(),
			'lead_hash'  => is_string( $raw['lead_hash'] ?? null ) ? $raw['lead_hash'] : '',
			// Impronta del quiz con cui la generazione corrente scrive i fatti (`QuizReader::hash()`, M6a).
			'quiz_hash'  => is_string( $raw['quiz_hash'] ?? null ) ? $raw['quiz_hash'] : '',
			// Impronta dei cambi di natura delle domande con cui la generazione corrente scrive i fatti (QM-094b).
			'kinds_hash' => is_string( $raw['kinds_hash'] ?? null ) ? $raw['kinds_hash'] : '',
		);
	}

	/**
	 * Cambia alcune chiavi dello stato e lascia le altre, partendo dallo stato nel database. Chi scrive con una copia
	 * superata non fa danni: la generazione non scende mai, e l'avanzamento di una ricostruzione più vecchia di quella
	 * registrata si ignora.
	 *
	 * @param int                  $form_id Id del form.
	 * @param array<string, mixed> $changes Chiavi nuove.
	 * @return void
	 */
	public static function set( int $form_id, array $changes ): void {
		$state   = self::get( $form_id, true );
		$changes = array_intersect_key( $changes, array_flip( array( 'generation', 'enabled_at', 'live', 'rebuild', 'verify', 'lead_hash', 'quiz_hash', 'kinds_hash' ) ) );

		if ( isset( $changes['generation'] ) ) {
			$changes['generation'] = max( $state['generation'], (int) $changes['generation'] );
		}

		if ( isset( $changes['rebuild'] ) && (int) ( $changes['rebuild']['gen'] ?? 0 ) < (int) ( $state['rebuild']['gen'] ?? 0 ) ) {
			unset( $changes['rebuild'] );
		}

		update_option( self::option( $form_id ), array_merge( $state, $changes ), false );
	}

	/**
	 * Registra la data di inizio delle metriche la prima volta; poi non la cambia.
	 *
	 * @param int $form_id Id del form.
	 * @return void
	 */
	public static function mark_enabled( int $form_id ): void {
		if ( '' === self::get( $form_id )['enabled_at'] ) {
			self::set( $form_id, array( 'enabled_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		}
	}

	/**
	 * Data UTC valida o stringa vuota.
	 *
	 * @param mixed $value Valore salvato.
	 * @return string
	 */
	public static function date_or_empty( $value ): string {
		return is_string( $value ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ? $value : '';
	}
}
