<?php
/**
 * Controllo della dipendenza dal core.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Controllo della dipendenza dal core: presenza e versione minima.
 * Se il controllo fallisce l'addon non si avvia e mostra un avviso in admin;
 * mai un errore fatale, mai una disattivazione silenziosa.
 */
final class DependencyGuard {

	/**
	 * Versione del core attiva, o null se il core non è caricato.
	 *
	 * @return string|null
	 */
	public static function core_version(): ?string {
		if ( ! class_exists( '\LogicooForm\Plugin' ) || ! defined( 'LOGICOO_FORM_VERSION' ) ) {
			return null;
		}

		return (string) LOGICOO_FORM_VERSION;
	}

	/**
	 * Logica pura, testabile senza WordPress.
	 *
	 * @param string|null $core_version Versione del core attiva.
	 * @param string      $min_version  Versione minima richiesta.
	 * @return bool
	 */
	public static function is_compatible( ?string $core_version, string $min_version ): bool {
		return null !== $core_version && version_compare( $core_version, $min_version, '>=' );
	}

	/**
	 * @return bool `false` se l'addon non deve avviarsi (l'avviso in admin è già agganciato).
	 */
	public static function check(): bool {
		if ( self::is_compatible( self::core_version(), LFQSM_MIN_CORE_VERSION ) ) {
			return true;
		}

		add_action( 'admin_notices', array( self::class, 'render_notice' ) );

		// Core presente ma troppo vecchio: un form con un campo NPS non si invia senza la risposta (contratto §2.8).
		if ( null !== self::core_version() && interface_exists( '\LogicooForm\Fields\FieldTypeInterface' ) ) {
			\LogicooFormQuizSurveyMetrics\Fields\UnavailableNpsField::register();
		}

		return false;
	}

	/**
	 * Schermate in cui un avviso di addon fermo serve: Bacheca, Plugin e quelle di Logicoo Form. Mai in tutta
	 * l'amministrazione (linea guida 11 di WordPress.org). Logica pura, testabile senza WordPress.
	 *
	 * @param string $screen_id Id della schermata.
	 * @param string $post_type Tipo di contenuto della schermata.
	 * @return bool
	 */
	public static function is_notice_screen( string $screen_id, string $post_type ): bool {
		return in_array( $screen_id, array( 'dashboard', 'plugins' ), true ) || 'logicoo_form_form' === $post_type;
	}

	/**
	 * @return bool L'utente può attivare i plugin e la schermata corrente è una di `is_notice_screen()`.
	 */
	public static function can_show_notice(): bool {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return false;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return null !== $screen && self::is_notice_screen( (string) $screen->id, (string) $screen->post_type );
	}

	/**
	 * Avviso di core mancante o troppo vecchio.
	 *
	 * @return void
	 */
	public static function render_notice(): void {
		if ( ! self::can_show_notice() ) {
			return;
		}

		$core_version = self::core_version();

		if ( null === $core_version ) {
			$message = __( 'Logicoo Form Quiz & Survey Metrics requires the Logicoo Form plugin to be installed and active.', 'logicoo-form-quiz-survey-metrics' );
		} else {
			$message = sprintf(
				/* translators: 1: required Logicoo Form version, 2: installed Logicoo Form version. */
				__( 'Logicoo Form Quiz & Survey Metrics requires Logicoo Form %1$s or later (installed: %2$s). Please update Logicoo Form.', 'logicoo-form-quiz-survey-metrics' ),
				LFQSM_MIN_CORE_VERSION,
				$core_version
			);
		}

		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
	}
}
