<?php
/**
 * Plugin Name:       Logicoo Form Quiz & Survey Metrics
 * Plugin URI:        https://logicoo.dev/wordpress-solutions/logicoo-form-addons/
 * Description:       Survey results, quiz analytics and lead conversion for Logicoo Form: charts, per-question stats and exports, computed on your own server.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  logicoo-form
 * Author:            Logicoo.dev
 * Author URI:        https://logicoo.dev/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       logicoo-form-quiz-survey-metrics
 * Domain Path:       /languages
 *
 * @package LogicooFormQuizSurveyMetrics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LFQSM_VERSION', '1.0.0' );
define( 'LFQSM_MIN_CORE_VERSION', '1.13.0' );
define( 'LFQSM_FILE', __FILE__ );
define( 'LFQSM_DIR', plugin_dir_path( __FILE__ ) );
define( 'LFQSM_URL', plugin_dir_url( __FILE__ ) );

// Dipendenze vendorizzate e prefissate con Strauss, se l'addon ne ha (autoloader separato).
if ( is_readable( LFQSM_DIR . 'vendor-prefixed/autoload.php' ) ) {
	require_once LFQSM_DIR . 'vendor-prefixed/autoload.php';
}

require_once LFQSM_DIR . 'src/Support/Autoloader.php';
\LogicooFormQuizSurveyMetrics\Support\Autoloader::register();

// Dopo il core (che si avvia a priorità 10): qui LOGICOO_FORM_VERSION è già definita.
add_action( 'plugins_loaded', 'lfqsm_boot', 20 );
register_activation_hook( __FILE__, 'lfqsm_activate' );
register_deactivation_hook( __FILE__, 'lfqsm_deactivate' );

/**
 * All'attivazione le tabelle del sito corrente si creano subito, se il core è compatibile; negli altri casi (core
 * assente o vecchio, altri siti di una rete) le crea il primo avvio (`Plugin::boot()`).
 */
function lfqsm_activate(): void {
	if ( \LogicooFormQuizSurveyMetrics\Support\DependencyGuard::is_compatible( \LogicooFormQuizSurveyMetrics\Support\DependencyGuard::core_version(), LFQSM_MIN_CORE_VERSION ) ) {
		\LogicooFormQuizSurveyMetrics\Database\Schema::maybe_install( true );
	}
}

/**
 * Alla disattivazione si toglie l'evento giornaliero del controllo (lo ripianifica il primo `admin_init` dopo una
 * nuova attivazione).
 */
function lfqsm_deactivate(): void {
	wp_clear_scheduled_hook( 'lfqsm_daily' );
}

/**
 * Avvia l'addon solo se il core è presente e abbastanza recente
 * (docs/ecosystem/CONTRATTO-ADDON.md §2 del core).
 */
function lfqsm_boot(): void {
	if ( ! \LogicooFormQuizSurveyMetrics\Support\DependencyGuard::check() ) {
		return;
	}

	\LogicooFormQuizSurveyMetrics\Plugin::instance()->boot();
}
