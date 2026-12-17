<?php
/**
 * Punto di ingresso dell'addon.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics;

use LogicooFormQuizSurveyMetrics\Admin\BuilderPanel;
use LogicooFormQuizSurveyMetrics\Admin\EntryDetail;
use LogicooFormQuizSurveyMetrics\Admin\ReportCsv;
use LogicooFormQuizSurveyMetrics\Admin\SettingsPage;
use LogicooFormQuizSurveyMetrics\Database\Schema;
use LogicooFormQuizSurveyMetrics\Diagnostics\SiteHealth;
use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;
use LogicooFormQuizSurveyMetrics\Fields\FieldTypes;
use LogicooFormQuizSurveyMetrics\Form\OptionDictionary;
use LogicooFormQuizSurveyMetrics\Form\QuestionCards;
use LogicooFormQuizSurveyMetrics\Indexing\EntryIndexer;
use LogicooFormQuizSurveyMetrics\Jobs\Handlers;
use LogicooFormQuizSurveyMetrics\Jobs\Rebuild;
use LogicooFormQuizSurveyMetrics\Jobs\Verify;
use LogicooFormQuizSurveyMetrics\Privacy\PrivacyPolicy;
use LogicooFormQuizSurveyMetrics\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Punto di ingresso: registra gli hook dell'addon. Usare solo l'API pubblica del core
 * (docs/ecosystem/CONTRATTO-ADDON.md §1.1 del core).
 */
final class Plugin {

	/** @var self|null */
	private static $instance = null;

	/**
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * @return void
	 */
	public function boot(): void {
		// Traduzioni: dai language pack di translate.wordpress.org, nessun load_plugin_textdomain() (CONTRATTO-ADDON.md §2.7).

		// Salute del sito sempre, anche ad addon fermo: dice perché è fermo.
		SiteHealth::register();

		// Testo proposto per l'informativa sulla privacy (QM-122).
		PrivacyPolicy::register();

		// Tipi di campo (NPS, M7a): sempre, anche con le metriche spente o le tabelle mancanti, perché i form che li
		// contengono devono continuare a funzionare (ARCHITECTURE.md §3).
		FieldTypes::register();

		// Tabelle del sito corrente: create o aggiornate al primo avvio dopo un'installazione o un aggiornamento, anche
		// senza riattivazione e in ogni sito di una rete (QM-T-08). Se il database le rifiuta, l'addon resta fermo:
		// un avviso lo spiega e nulla usa tabelle che mancano (QM-075).
		if ( ! Schema::maybe_install() ) {
			add_action( 'admin_notices', array( Schema::class, 'render_notice' ) );
			return;
		}

		// Interruttore per form, solo con le metriche accese nel sito (QM-T-01).
		MetricsFeature::register_hooks();

		// Dizionario delle opzioni dopo ogni salvataggio di un form con le metriche accese (M2a).
		OptionDictionary::register_hooks();

		// Schede delle domande (titolo, tipo), che restano dopo la rimozione di un campo (QM-094).
		QuestionCards::register_hooks();

		// Fatti di ogni risposta salvata, creata o modificata in un form con le metriche accese (M2b).
		EntryIndexer::register_hooks();

		// Coda del core: nuovi tentativi di scrittura e passi della ricostruzione; avvii della ricostruzione (M3a).
		Handlers::register_hooks();
		Rebuild::register_hooks();

		// Controllo giornaliero dei conteggi e ripresa delle ricostruzioni ferme (M3b, QM-T-05).
		Verify::register_hooks();

		if ( is_admin() ) {
			// Pagina "Metrics" con le impostazioni del sito: sempre, per poter accendere le metriche.
			SettingsPage::register();

			// Riquadro della modifica del form (regola di lead, M5a): solo con le metriche accese (QM-T-01).
			if ( Settings::enabled() ) {
				BuilderPanel::register();
				// CSV della vista del report (M9c, QM-015).
				ReportCsv::register();
				// Sezione "Metrics" nel dettaglio della risposta (M9d, QM-104).
				EntryDetail::register();
			}
		}
	}
}
