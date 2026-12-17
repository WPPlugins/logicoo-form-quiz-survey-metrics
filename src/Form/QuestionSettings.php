<?php
/**
 * Impostazioni per domanda del report: nascosta, contata per riga (QM-017, D6, M9a).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Form;

use LogicooForm\Form\AddonConfig;
use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Configurazione della funzione del form (QC-022, accanto alla regola di lead): `questions` = mappa
 * `field_id → { exclude?: true, rows?: true }`. Una Likert si nasconde con l'id della domanda (tutte le affermazioni).
 *
 * - **Nascosta** (`exclude`): fuori dalla pagina del report e dal CSV, ma le sue righe restano indicizzate, quindi
 *   mostrarla di nuovo rimette le cifre subito, senza ricostruzione. Vale anche per una domanda rimossa dal form.
 * - **Count every row** (`rows`): un figlio a scelta di un gruppo ripetibile conta le righe invece delle risposte
 *   (D6); il report lo dice nel titolo. Su un altro campo non ha effetto.
 *
 * Nessuna delle due cambia i fatti: la ricostruzione non serve e la cache del report cambia chiave da sola.
 */
final class QuestionSettings {

	/** Voci al massimo. */
	public const MAX = 500;

	/** Id di un campo come nei fatti (`lfqsm_answers.field_id`). */
	private const ID_PATTERN = '/^[A-Za-z0-9_-]{1,100}$/';

	/**
	 * Impostazioni ripulite: solo id validi con almeno un'impostazione accesa, in ordine di id (impronta stabile).
	 *
	 * @param mixed $raw Dati grezzi dal builder o da un'importazione.
	 * @return array<string, array{exclude?: true, rows?: true}>
	 */
	public static function sanitize( $raw ): array {
		$clean = array();

		foreach ( is_array( $raw ) ? $raw : array() as $id => $item ) {
			if ( ! is_string( $id ) || 1 !== preg_match( self::ID_PATTERN, $id ) || ! is_array( $item ) ) {
				continue;
			}

			$entry = array();

			foreach ( array( 'exclude', 'rows' ) as $key ) {
				if ( true === ( $item[ $key ] ?? null ) || 1 === ( $item[ $key ] ?? null ) || '1' === ( $item[ $key ] ?? null ) ) {
					$entry[ $key ] = true;
				}
			}

			if ( array() !== $entry ) {
				$clean[ $id ] = $entry;
			}

			if ( count( $clean ) >= self::MAX ) {
				break;
			}
		}

		ksort( $clean, SORT_STRING );

		return $clean;
	}

	/**
	 * Impostazioni salvate del form.
	 *
	 * @param int $form_id Id del form.
	 * @return array<string, array{exclude?: true, rows?: true}>
	 */
	public static function of( int $form_id ): array {
		$config = AddonConfig::get( $form_id, MetricsFeature::ID );

		return self::sanitize( is_array( $config['data'] ?? null ) ? ( $config['data']['questions'] ?? array() ) : array() );
	}

	/**
	 * Id con l'impostazione accesa.
	 *
	 * @param array<string, array<string, true>> $settings Impostazioni (`sanitize()`).
	 * @param string                             $key      `exclude` o `rows`.
	 * @return string[]
	 */
	public static function ids( array $settings, string $key ): array {
		$ids = array();

		foreach ( $settings as $id => $item ) {
			if ( ! empty( $item[ $key ] ) ) {
				$ids[] = (string) $id;
			}
		}

		return $ids;
	}

	/**
	 * Una domanda del report è nascosta: il suo id, o quello della sua Likert, è fra i nascosti.
	 *
	 * @param array<string, mixed> $question Domanda (`SurveyReport::question_list()`).
	 * @param string[]             $hidden   Id nascosti.
	 * @return bool
	 */
	public static function is_hidden( array $question, array $hidden ): bool {
		if ( in_array( (string) ( $question['id'] ?? '' ), $hidden, true ) ) {
			return true;
		}

		$likert = $question['likert'] ?? null;

		return is_array( $likert ) && '' !== (string) ( $likert['parent'] ?? '' ) && in_array( (string) $likert['parent'], $hidden, true );
	}
}
