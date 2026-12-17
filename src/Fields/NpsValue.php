<?php
/**
 * Valori e testi del campo NPS, senza classi del core (provati dai test unitari).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Funzioni pure usate da `NpsField` e, in M7b, dall'indicizzazione e dal report.
 */
final class NpsValue {

	/** Chiave del tipo di campo (uguale a `NpsField::TYPE`, qui per chi non deve caricare le classi del core). */
	public const TYPE = 'lfqsm_nps';

	/**
	 * Categorie del Net Promoter Score, dal voto più basso: detrattori 0–6, passivi 7–8, promotori 9–10.
	 *
	 * @var array<string, array{0: int, 1: int}>
	 */
	public const CATEGORIES = array(
		'detractors' => array( 0, 6 ),
		'passives'   => array( 7, 8 ),
		'promoters'  => array( 9, 10 ),
	);

	/** Proprietà del testo sotto lo 0 (uguale a `NpsField::LOW`). */
	public const LOW = 'nps_low_label';

	/** Proprietà del testo sotto il 10 (uguale a `NpsField::HIGH`). */
	public const HIGH = 'nps_high_label';

	/** Lunghezza massima dei testi degli estremi. */
	public const MAX_END_LABEL = 100;

	/**
	 * Voto letto da un valore qualunque: un intero, o una stringa di una-tre cifre (spazi ai lati ammessi); altrimenti
	 * null. 0 è un voto: nessun `empty()`. L'intervallo 0–10 lo controlla chi chiama.
	 *
	 * @param mixed $value Valore inviato o salvato.
	 * @return int|null
	 */
	public static function score( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}

		if ( ! is_string( $value ) || 1 !== preg_match( '/^\s*(\d{1,3})\s*$/', $value, $match ) ) {
			return null;
		}

		return (int) $match[1];
	}

	/**
	 * Testi degli estremi ripuliti e accorciati; vuoti se il gestore li ha tolti.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array{low: string, high: string}
	 */
	public static function end_labels( array $field ): array {
		return array(
			'low'  => mb_substr( self::text( $field[ self::LOW ] ?? '' ), 0, self::MAX_END_LABEL ),
			'high' => mb_substr( self::text( $field[ self::HIGH ] ?? '' ), 0, self::MAX_END_LABEL ),
		);
	}

	/**
	 * Testo semplice da una proprietà: scalare, senza tag, spazi uniti.
	 *
	 * @param mixed $value Valore della proprietà.
	 * @return string
	 */
	public static function text( $value ): string {
		return is_scalar( $value ) ? trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $value ) ) ) : '';
	}
}
