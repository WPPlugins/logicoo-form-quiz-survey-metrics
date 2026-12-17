<?php
/**
 * Sezione "Metrics" nel dettaglio di una risposta in Risposte (QM-104, M9d, `ARCHITECTURE.md` §5.14).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Admin;

use LogicooFormQuizSurveyMetrics\Database\Schema;
use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;
use LogicooFormQuizSurveyMetrics\Form\FormState;
use LogicooFormQuizSurveyMetrics\Form\LeadRule;
use LogicooFormQuizSurveyMetrics\Reports\SurveyReport;
use LogicooFormQuizSurveyMetrics\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filtro pubblico del core `logicoo_form_entry_detail_sections` (QC-010): con le metriche accese nel sito e nel form,
 * e solo per chi può vedere il report, una sezione "Metrics" con la riga "Lead" (solo se il form ha una regola di
 * lead) e la riga "Report" che porta al report del form (`url`, core ≥ 1.9.0). "Lead" è quello dei fatti, cioè ciò
 * che il report conta, non la regola rivalutata qui: se la regola è cambiata e i fatti non sono ancora ricalcolati,
 * la riga lo dice. Una query per blocco di risposte, non per riga (`indexed_lead()`).
 */
final class EntryDetail {

	/** Risposte lette insieme: quattro pagine dell'elenco con le 50 righe predefinite del core. */
	public const AHEAD = 200;

	/** @var array{from: int, to: int, rows: array<int, array{0: int, 1: bool}>} Intervallo di id già letto nella richiesta. */
	private static $window = array(
		'from' => 0,
		'to'   => -1,
		'rows' => array(),
	);

	/**
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'logicoo_form_entry_detail_sections', array( self::class, 'sections' ), 10, 3 );
	}

	/**
	 * @param mixed $sections Sezioni degli altri addon.
	 * @param mixed $form_id  Id del form.
	 * @param mixed $entry_id Id della risposta.
	 * @return mixed
	 */
	public static function sections( $sections, $form_id = 0, $entry_id = 0 ) {
		$form_id  = (int) $form_id;
		$entry_id = (int) $entry_id;

		if ( ! is_array( $sections ) || $form_id <= 0 || $entry_id <= 0 || ! Settings::enabled() || ! MetricsFeature::is_active( $form_id ) || ! current_user_can( SettingsPage::view_capability() ) ) {
			return $sections;
		}

		$rule  = LeadRule::of( $form_id );
		$state = null === $rule ? array() : SurveyReport::lead_state( array(), $rule, FormState::get( $form_id ) );

		$sections[] = array(
			'title' => __( 'Metrics', 'logicoo-form-quiz-survey-metrics' ),
			'rows'  => self::rows( null === $rule ? null : self::indexed_lead( $entry_id, $form_id ), null !== $rule, $state, SettingsPage::url( array( 'form' => (string) $form_id ) ) ),
		);

		return $sections;
	}

	/**
	 * Righe della sezione (logica pura).
	 *
	 * @param bool|null            $is_lead  Lead nei fatti; null se la risposta non è (ancora) nei fatti.
	 * @param bool                 $has_rule Il form ha una regola di lead.
	 * @param array<string, mixed> $state    `SurveyReport::lead_state()` (`stale`, `recalculating`).
	 * @param string               $url      Indirizzo del report del form.
	 * @return list<array{label: string, value: string, url?: string}>
	 */
	public static function rows( ?bool $is_lead, bool $has_rule, array $state, string $url ): array {
		$rows = array();

		if ( $has_rule ) {
			if ( null === $is_lead ) {
				$value = __( 'Not recorded in the metrics yet', 'logicoo-form-quiz-survey-metrics' );
			} else {
				$value = $is_lead ? __( 'Yes', 'logicoo-form-quiz-survey-metrics' ) : __( 'No', 'logicoo-form-quiz-survey-metrics' );

				if ( ! empty( $state['recalculating'] ) ) {
					/* translators: %s: "Yes" or "No". */
					$value = sprintf( __( '%s (being recalculated with the new lead rule)', 'logicoo-form-quiz-survey-metrics' ), $value );
				} elseif ( ! empty( $state['stale'] ) ) {
					/* translators: %s: "Yes" or "No". */
					$value = sprintf( __( '%s (counted with a previous lead rule)', 'logicoo-form-quiz-survey-metrics' ), $value );
				}
			}

			$rows[] = array(
				'label' => __( 'Lead', 'logicoo-form-quiz-survey-metrics' ),
				'value' => $value,
			);
		}

		$rows[] = array(
			'label' => __( 'Report', 'logicoo-form-quiz-survey-metrics' ),
			'value' => __( 'Open the metrics report of this form', 'logicoo-form-quiz-survey-metrics' ),
			'url'   => $url,
		);

		return $rows;
	}

	/**
	 * Lead della risposta nei fatti. Il core prepara il dettaglio di ogni riga dell'elenco, dalla più recente, e non dice
	 * prima quali sono: la prima risposta cercata legge anche le `AHEAD` precedenti per chiave primaria, e le righe
	 * seguenti trovano il valore già letto (M9e2: prima era una query per riga).
	 *
	 * @param int $entry_id Id della risposta.
	 * @param int $form_id  Id del form.
	 * @return bool|null Null se la risposta non ha una riga nei fatti.
	 */
	public static function indexed_lead( int $entry_id, int $form_id ): ?bool {
		if ( $entry_id > self::$window['to'] || $entry_id < self::$window['from'] ) {
			self::read_ahead( $entry_id );
		}

		$row = self::$window['rows'][ $entry_id ] ?? null;

		return null === $row || $row[0] !== $form_id ? null : $row[1];
	}

	/**
	 * Legge dai fatti la risposta e quelle che la precedono, di qualunque form: un intervallo della chiave primaria, sempre
	 * al massimo `AHEAD` righe.
	 *
	 * @param int $entry_id Id più alto da leggere.
	 * @return void
	 */
	private static function read_ahead( int $entry_id ): void {
		global $wpdb;

		$table = Schema::table( Schema::ENTRIES );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabella propria (nome da costante), intervallo della chiave primaria, valore che cambia a ogni ricalcolo (in memoria solo per la richiesta).
		$found = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT entry_id, form_id, is_lead FROM %i WHERE entry_id <= %d ORDER BY entry_id DESC LIMIT %d', $table, $entry_id, self::AHEAD ), ARRAY_A );
		$rows  = array();

		foreach ( $found as $row ) {
			$rows[ (int) $row['entry_id'] ] = array( (int) $row['form_id'], 1 === (int) $row['is_lead'] );
		}

		self::$window = array(
			// Meno righe del limite: sotto non c'è altro, quindi ogni id più basso è coperto.
			'from' => count( $rows ) < self::AHEAD ? 0 : (int) min( array_keys( $rows ) ),
			'to'   => $entry_id,
			'rows' => $rows,
		);
	}
}
