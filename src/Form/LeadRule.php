<?php
/**
 * Regola di lead di un form.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Form;

use LogicooForm\Conditions\EntryConditions;
use LogicooForm\Form\AddonConfig;
use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Regola di lead (D9, QM-030): condizioni del core sulla risposta salvata, nella forma delle notifiche (`{ logic,
 * conditions: [ { target, type, val } ] }`), salvate con il form nella configurazione della funzione (QC-022) e valutate
 * con `EntryConditions::matches()` (QC-025). Nessuna condizione = nessuna regola: il form non ha cifre di lead (non
 * "zero lead"). La configurazione si ripulisce qui senza il form (la `sanitize` del core non lo passa): bersagli con la
 * forma di un id di campo o di un risultato `addon:{slug}:{chiave}`, operatori del core (uno sconosciuto varrebbe
 * "qualunque valore" e renderebbe lead ogni risposta: contratto §1.1), testi corti, al massimo `MAX` condizioni.
 */
final class LeadRule {

	/**
	 * Versione del documento di configurazione della funzione.
	 */
	public const VERSION = 1;

	/**
	 * Condizioni al massimo (come `EntryConditions::matches()`).
	 */
	public const MAX = 50;

	/**
	 * Operatori del core (`EntryConditions::OPERATORS` della 1.6.0), se la classe non c'è (test unitari).
	 */
	private const OPERATORS = array( 'any', 'specific', 'not', 'greater', 'gte', 'less' );

	/**
	 * `sanitize` della configurazione della funzione (`logicoo_form_features`, QC-022): regola di lead e impostazioni
	 * per domanda (`QuestionSettings`, M9a).
	 *
	 * @param mixed $raw Dati grezzi dal builder o da un'importazione.
	 * @return array{lead: array{logic: string, conditions: array<int, array{target: string, type: string, val: string}>}, questions: array<string, array<string, true>>}
	 */
	public static function sanitize_config( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();

		return array(
			'lead'      => self::sanitize( $raw['lead'] ?? array() ),
			'questions' => QuestionSettings::sanitize( $raw['questions'] ?? array() ),
		);
	}

	/**
	 * Regola ripulita.
	 *
	 * @param mixed $raw Regola grezza.
	 * @return array{logic: string, conditions: array<int, array{target: string, type: string, val: string}>}
	 */
	public static function sanitize( $raw ): array {
		$raw        = is_array( $raw ) ? $raw : array();
		$conditions = array();
		$list       = is_array( $raw['conditions'] ?? null ) ? array_values( array_filter( $raw['conditions'], 'is_array' ) ) : array();

		foreach ( array_slice( $list, 0, self::MAX ) as $item ) {
			$target = is_string( $item['target'] ?? null ) ? $item['target'] : '';
			$type   = is_string( $item['type'] ?? null ) ? $item['type'] : '';
			$val    = is_scalar( $item['val'] ?? null ) ? (string) $item['val'] : '';

			if ( self::valid_target( $target ) && in_array( $type, self::operators(), true ) ) {
				$conditions[] = array(
					'target' => $target,
					'type'   => $type,
					'val'    => function_exists( 'mb_substr' ) ? mb_substr( self::text( $val ), 0, 255 ) : substr( self::text( $val ), 0, 255 ),
				);
			}
		}

		return array(
			'logic'      => 'or' === ( $raw['logic'] ?? '' ) ? 'or' : 'and',
			'conditions' => $conditions,
		);
	}

	/**
	 * Regola del form, `null` se non ha condizioni.
	 *
	 * @param int $form_id Id del form.
	 * @return array{logic: string, conditions: array<int, array{target: string, type: string, val: string}>}|null
	 */
	public static function of( int $form_id ): ?array {
		$config = AddonConfig::get( $form_id, MetricsFeature::ID );
		$rule   = self::sanitize( is_array( $config['data'] ?? null ) ? ( $config['data']['lead'] ?? array() ) : array() );

		return array() === $rule['conditions'] ? null : $rule;
	}

	/**
	 * Impronta della regola: cambia solo se cambia ciò che decide chi è lead ('' = nessuna regola).
	 *
	 * @param array<string, mixed>|null $rule Regola.
	 * @return string
	 */
	public static function hash( ?array $rule ): string {
		if ( null === $rule ) {
			return '';
		}

		$clean = self::sanitize( $rule );

		return md5( (string) ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $clean ) : json_encode( $clean ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- solo senza WordPress (test unitari).
	}

	/**
	 * Risposta lead? Falso senza regola. Filtro `lfqsm_is_lead` per gli sviluppatori (altre fonti, D9).
	 *
	 * @param int                       $form_id    Id del form.
	 * @param array<string, mixed>      $entry_data Dati salvati (con `_results`).
	 * @param array<string, mixed>|null $rule       Regola (`of()`).
	 * @return bool
	 */
	public static function matches( int $form_id, array $entry_data, ?array $rule ): bool {
		$is = null !== $rule && EntryConditions::matches( $form_id, $entry_data, (string) $rule['logic'], (array) $rule['conditions'] );

		/**
		 * Decide se una risposta salvata è un lead.
		 *
		 * @param bool                      $is         Esito della regola del form (falso senza regola).
		 * @param int                       $form_id    Id del form.
		 * @param array<string, mixed>      $entry_data Dati salvati della risposta.
		 * @param array<string, mixed>|null $rule       Regola del form.
		 */
		return (bool) apply_filters( 'lfqsm_is_lead', $is, $form_id, $entry_data, $rule );
	}

	/**
	 * Bersaglio con la forma di un id di campo o di un risultato di un addon.
	 *
	 * @param string $target Bersaglio.
	 * @return bool
	 */
	private static function valid_target( string $target ): bool {
		return 1 === preg_match( '/^[a-zA-Z0-9_\-]{1,64}$/', $target ) || 1 === preg_match( '/^addon:[a-z0-9-]{1,64}:[a-z0-9_]{1,32}$/', $target );
	}

	/**
	 * @return string[]
	 */
	private static function operators(): array {
		return class_exists( EntryConditions::class ) ? EntryConditions::OPERATORS : self::OPERATORS;
	}

	/**
	 * Testo su una riga, senza tag.
	 *
	 * @param string $text Testo.
	 * @return string
	 */
	private static function text( string $text ): string {
		return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $text ) : trim( (string) preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- solo senza WordPress (test unitari).
	}
}
