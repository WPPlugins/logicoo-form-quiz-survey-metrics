<?php
/**
 * Autoloader PSR-4 dell'addon.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Autoloader PSR-4 del namespace dell'addon (src/), senza dipendere da Composer a runtime.
 */
final class Autoloader {

	private const PREFIX = 'LogicooFormQuizSurveyMetrics\\';

	/**
	 * @return void
	 */
	public static function register(): void {
		spl_autoload_register( array( self::class, 'autoload' ) );
	}

	/**
	 * @param string $class_name Nome completo della classe richiesta.
	 * @return void
	 */
	public static function autoload( string $class_name ): void {
		if ( 0 !== strpos( $class_name, self::PREFIX ) ) {
			return;
		}

		$relative_path = str_replace( '\\', DIRECTORY_SEPARATOR, substr( $class_name, strlen( self::PREFIX ) ) );
		$file          = LFQSM_DIR . 'src' . DIRECTORY_SEPARATOR . $relative_path . '.php';

		if ( is_readable( $file ) ) {
			require $file;
		}
	}
}
