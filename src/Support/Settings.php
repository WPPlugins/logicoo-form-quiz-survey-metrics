<?php
/**
 * Impostazioni del sito.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option `lfqsm_settings` (per sito, senza autoload): interruttore generale delle metriche, **spento di default**
 * (D13, QM-T-01), e "conserva i dati alla disinstallazione" (QM-142). Stessa forma in lettura e in scrittura.
 */
final class Settings {

	public const OPTION = 'lfqsm_settings';

	/**
	 * @return array{enabled: bool, preserve_data_on_uninstall: bool}
	 */
	public static function defaults(): array {
		return array(
			'enabled'                    => false,
			'preserve_data_on_uninstall' => false,
		);
	}

	/**
	 * @return array{enabled: bool, preserve_data_on_uninstall: bool}
	 */
	public static function get(): array {
		return self::sanitize( get_option( self::OPTION, array() ) );
	}

	/**
	 * Metriche accese nel sito (interruttore generale).
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return self::get()['enabled'];
	}

	/**
	 * @param array<string, mixed> $values Valori nuovi (le chiavi assenti restano come sono).
	 * @return void
	 */
	public static function update( array $values ): void {
		update_option( self::OPTION, self::sanitize( array_merge( self::get(), $values ) ), false );
	}

	/**
	 * @param mixed $raw Valore grezzo dell'option o della richiesta.
	 * @return array{enabled: bool, preserve_data_on_uninstall: bool}
	 */
	public static function sanitize( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$out = self::defaults();

		foreach ( array_keys( $out ) as $key ) {
			if ( isset( $raw[ $key ] ) ) {
				$out[ $key ] = true === $raw[ $key ] || '1' === $raw[ $key ] || 1 === $raw[ $key ];
			}
		}

		return $out;
	}
}
