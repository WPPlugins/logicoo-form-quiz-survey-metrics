<?php
/**
 * Pagina "Metrics" del menu di Logicoo Form: form con le metriche accese e impostazioni del sito.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Admin;

use LogicooForm\Entries\EntryReader;
use LogicooForm\Support\Capabilities;
use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;
use LogicooFormQuizSurveyMetrics\Form\FormState;
use LogicooFormQuizSurveyMetrics\Form\FormStatus;
use LogicooFormQuizSurveyMetrics\Form\LeadRule;
use LogicooFormQuizSurveyMetrics\Jobs\Rebuild;
use LogicooFormQuizSurveyMetrics\Jobs\Verify;
use LogicooFormQuizSurveyMetrics\Reports\Period;
use LogicooFormQuizSurveyMetrics\Reports\Repository;
use LogicooFormQuizSurveyMetrics\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Voce "Metrics" sotto Logicoo Form (`logicoo_form_admin_menu`, con la capability del core). Con le metriche accese,
 * l'elenco dei form con la funzione accesa: risposte, stato dei fatti (ricostruzione e avanzamento, ultimo controllo dei
 * conteggi, QM-T-05), il collegamento al report e il pulsante "Rebuild metrics" (M3b); poi le impostazioni del sito
 * (D13, QM-142). Con `form` nell'indirizzo la stessa pagina mostra il report del form (`ReportPage`, M4b). Vedere i
 * report chiede `lfqsm_view_capability` (D12, di default la capability del core); impostazioni e ricostruzione sempre
 * la capability di gestione del core. Azioni con `admin-post.php` e nonce (QM-120); tutto funziona senza JavaScript.
 */
final class SettingsPage {

	public const SLUG = 'lfqsm-metrics';

	private const ACTION = 'lfqsm_save_settings';

	private const NONCE = 'lfqsm_settings';

	private const REBUILD_ACTION = 'lfqsm_rebuild';

	private const REBUILD_NONCE = 'lfqsm_rebuild';

	/**
	 * Nome del campo del nonce di "Rebuild metrics": diverso da `_wpnonce` del modulo delle impostazioni, così la pagina
	 * non ha due elementi con lo stesso id.
	 */
	private const REBUILD_NONCE_FIELD = 'lfqsm_rebuild_nonce';

	/**
	 * Suffisso della pagina restituito da `add_submenu_page()` (per caricare lo stile solo qui).
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * @return void
	 */
	public static function register(): void {
		add_action( 'logicoo_form_admin_menu', array( self::class, 'add_page' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'save' ) );
		add_action( 'admin_post_' . self::REBUILD_ACTION, array( self::class, 'rebuild' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'lfqsm_report_url', array( self::class, 'report_url' ), 10, 3 );
	}

	/**
	 * Filtro pubblico `lfqsm_report_url( $url, $form_id, $tab )` (M6c, QZ-122): indirizzo del report di un form per gli
	 * altri addon (Quizzes & Scoring ci rimanda dal suo riepilogo). '' se le metriche sono spente, il form non usa la
	 * funzione o l'utente non può vedere i report. `$tab`: `quiz`, `survey` o '' (scheda predefinita).
	 *
	 * @param mixed $url     Valore di un'altra fonte (lasciato se non è vuoto).
	 * @param mixed $form_id Id del form.
	 * @param mixed $tab     Scheda.
	 * @return mixed
	 */
	public static function report_url( $url, $form_id = 0, $tab = '' ) {
		$form_id = (int) $form_id;

		if ( ( is_string( $url ) && '' !== $url ) || $form_id <= 0 || ! Settings::get()['enabled'] || ! MetricsFeature::is_active( $form_id ) || ! current_user_can( self::view_capability() ) ) {
			return $url;
		}

		$query = array( 'form' => (string) $form_id );
		if ( in_array( $tab, array( 'quiz', 'survey' ), true ) ) {
			$query['tab'] = $tab;
		}

		return self::url( $query );
	}

	/**
	 * Capability per vedere i report (D12): di default quella di gestione del core.
	 *
	 * @param string $manage Capability di gestione del core, se chi chiama la conosce già.
	 * @return string
	 */
	public static function view_capability( string $manage = '' ): string {
		$manage     = '' !== $manage ? $manage : Capabilities::required();
		$capability = apply_filters( 'lfqsm_view_capability', $manage );

		return is_string( $capability ) && '' !== $capability ? $capability : $manage;
	}

	/**
	 * Stile (e, nel report, lo script facoltativo) solo in questa pagina: tabelle in regioni scorrevoli sugli schermi
	 * stretti, grafici, foglio di stampa.
	 *
	 * @param string $hook_suffix Pagina di wp-admin.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( '' === self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}

		$version = defined( 'LFQSM_VERSION' ) ? LFQSM_VERSION : null;
		$base    = plugins_url( '', dirname( __DIR__, 2 ) . '/logicoo-form-quiz-survey-metrics.php' );

		wp_enqueue_style( 'lfqsm-admin', $base . '/assets/css/admin.css', array(), $version );

		if ( self::request()['form'] > 0 ) {
			wp_enqueue_script( 'lfqsm-report', $base . '/assets/js/report.js', array(), $version, true );
		}
	}

	/**
	 * Parametri della vista, ripuliti nella stessa istruzione che li legge (lettura senza nonce, nessuna azione).
	 *
	 * @return array<string, mixed>
	 */
	private static function request(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- vista in sola lettura con parametri GET (docs/ARCHITECTURE.md §6).
		return ReportRequest::parse( map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ) );
	}

	/**
	 * @param string $parent_slug Menu di Logicoo Form.
	 * @param string $capability  Capability di gestione del core.
	 * @return void
	 */
	public static function add_page( $parent_slug, $capability ): void {
		$hook = add_submenu_page(
			(string) $parent_slug,
			__( 'Quiz & Survey Metrics', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Metrics', 'logicoo-form-quiz-survey-metrics' ),
			self::view_capability( (string) $capability ),
			self::SLUG,
			array( self::class, 'render' )
		);

		self::$hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Indirizzo della pagina.
	 *
	 * @param array<string, string> $args Parametri in più.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( self::view_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'logicoo-form-quiz-survey-metrics' ), 403 );
		}

		$settings = Settings::get();
		$manage   = current_user_can( Capabilities::required() );
		$request  = self::request();

		if ( $settings['enabled'] && $request['form'] > 0 ) {
			ReportPage::render( $request, $manage );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo l'avviso dopo il salvataggio, nessuna azione.
		$saved = isset( $_GET['lfqsm-saved'] ) && '1' === sanitize_key( wp_unslash( $_GET['lfqsm-saved'] ) );

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Quiz & Survey Metrics', 'logicoo-form-quiz-survey-metrics' ) . '</h1>';

		if ( $saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'logicoo-form-quiz-survey-metrics' ) . '</p></div>';
		}

		self::rebuild_notice();

		if ( ! $settings['enabled'] ) {
			echo '<p>' . esc_html__( 'Metrics are off: nothing is recorded and forms show no metrics option. Turn them on below, then enable "Quiz & survey metrics" in the Features settings of each form you want to analyze.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Metrics are on. Enable "Quiz & survey metrics" in the Features settings of each form you want to analyze; results will appear on this page.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
			self::render_forms( $manage );
		}

		if ( ! $manage ) {
			echo '</div>';
			return;
		}

		echo '<h2>' . esc_html__( 'Settings', 'logicoo-form-quiz-survey-metrics' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::NONCE );
		echo '<table class="form-table" role="presentation"><tbody>';

		self::checkbox_row(
			'lfqsm-enabled',
			'enabled',
			__( 'Metrics', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Turn on metrics for this site', 'logicoo-form-quiz-survey-metrics' ),
			__( 'When off, no data is recorded and nothing is added to forms, pages or the form builder. Turning metrics off keeps the data already collected and each form\'s settings.', 'logicoo-form-quiz-survey-metrics' ),
			$settings['enabled']
		);

		self::checkbox_row(
			'lfqsm-preserve',
			'preserve_data_on_uninstall',
			__( 'Data', 'logicoo-form-quiz-survey-metrics' ),
			__( 'Keep metrics data when the plugin is deleted', 'logicoo-form-quiz-survey-metrics' ),
			__( 'If unchecked, deleting the plugin removes its tables and settings. Form entries are never affected.', 'logicoo-form-quiz-survey-metrics' ),
			$settings['preserve_data_on_uninstall']
		);

		echo '</tbody></table>';
		submit_button( __( 'Save settings', 'logicoo-form-quiz-survey-metrics' ) );
		echo '</form></div>';
	}

	/**
	 * Riga con una casella, etichetta e descrizione collegata.
	 *
	 * @param string $id          Id HTML.
	 * @param string $name        Chiave dell'impostazione.
	 * @param string $heading     Titolo della riga.
	 * @param string $label       Etichetta della casella.
	 * @param string $description Testo d'aiuto.
	 * @param bool   $checked     Stato.
	 * @return void
	 */
	private static function checkbox_row( string $id, string $name, string $heading, string $label, string $description, bool $checked ): void {
		echo '<tr><th scope="row">' . esc_html( $heading ) . '</th><td>';
		echo '<input type="hidden" name="lfqsm[' . esc_attr( $name ) . ']" value="0">';
		echo '<label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="lfqsm[' . esc_attr( $name ) . ']" value="1" aria-describedby="' . esc_attr( $id ) . '-description"' . checked( $checked, true, false ) . '> ' . esc_html( $label ) . '</label>';
		echo '<p class="description" id="' . esc_attr( $id ) . '-description">' . esc_html( $description ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * Tabella dei form con la funzione accesa: un solo modulo con un pulsante per riga (stesso nonce).
	 *
	 * @param bool $manage L'utente può ricostruire.
	 * @return void
	 */
	private static function render_forms( bool $manage ): void {
		$forms = Verify::form_ids();

		echo '<h2>' . esc_html__( 'Forms', 'logicoo-form-quiz-survey-metrics' ) . '</h2>';

		if ( array() === $forms ) {
			echo '<p>' . esc_html__( 'No form uses metrics yet.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
			return;
		}

		echo '<p>' . esc_html__( 'Metrics are calculated from the saved entries. A daily check compares the two counts; "Rebuild metrics" recalculates a form from its entries in the background. Reload this page to update the progress.', 'logicoo-form-quiz-survey-metrics' ) . '</p>';
		if ( $manage ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::REBUILD_ACTION ) . '">';
			wp_nonce_field( self::REBUILD_NONCE, self::REBUILD_NONCE_FIELD, false );
		}
		echo '<div class="lfqsm-forms-region" role="region" tabindex="0" aria-label="' . esc_attr__( 'Forms with metrics', 'logicoo-form-quiz-survey-metrics' ) . '">';
		echo '<table class="widefat striped lfqsm-forms"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Form', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Results', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Entries', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Last entry counted', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Conversion (all time)', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Metrics data', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Last check', 'logicoo-form-quiz-survey-metrics' ) . '</th>';
		if ( $manage ) {
			echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'logicoo-form-quiz-survey-metrics' ) . '</span></th>';
		}
		echo '</tr></thead><tbody>';
		$all = Period::from_request( 'all', '', '', wp_timezone(), new \DateTimeImmutable( 'now', wp_timezone() ) );

		foreach ( $forms as $form_id ) {
			$title  = self::form_title( $form_id );
			$status = FormStatus::of( FormState::get( $form_id ) );
			$total  = (int) EntryReader::query( $form_id, array( 'per_page' => 1 ) )['total'];
			$cover  = ( new Repository( $all ) )->coverage( $form_id, '' );
			$last   = $cover['last'];

			echo '<tr><th scope="row">';
			$edit = get_edit_post_link( $form_id );
			if ( is_string( $edit ) && '' !== $edit ) {
				echo '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>';
			} else {
				echo esc_html( $title );
			}
			/* translators: %s: form title. */
			echo '</th><td><a href="' . esc_url( self::url( array( 'form' => (string) $form_id ) ) ) . '" aria-label="' . esc_attr( sprintf( __( 'View the results of %s', 'logicoo-form-quiz-survey-metrics' ), $title ) ) . '">' . esc_html__( 'View results', 'logicoo-form-quiz-survey-metrics' ) . '</a></td>';
			echo '<td>' . esc_html( number_format_i18n( $total ) ) . '</td>';
			echo '<td>' . esc_html( '' === $last ? '—' : self::local_date( $last ) ) . '</td><td>';
			self::render_conversion( null !== LeadRule::of( $form_id ), (int) $cover['leads'], (int) $cover['entries'] );
			echo '</td><td>';
			self::render_status( $status, $title );
			echo '</td><td>' . esc_html( '' === $status['checked_at'] ? __( 'Not yet', 'logicoo-form-quiz-survey-metrics' ) : self::local_date( $status['checked_at'] ) ) . '</td>';
			if ( $manage ) {
				/* translators: %s: form title. */
				echo '<td><button type="submit" class="button" name="form_id" value="' . esc_attr( (string) $form_id ) . '" aria-label="' . esc_attr( sprintf( __( 'Rebuild metrics for %s', 'logicoo-form-quiz-survey-metrics' ), $title ) ) . '">' . esc_html__( 'Rebuild metrics', 'logicoo-form-quiz-survey-metrics' ) . '</button></td>';
			}
			echo '</tr>';
		}

		echo '</tbody></table></div>' . ( $manage ? '</form>' : '' );
	}

	/**
	 * Cella dello stato.
	 *
	 * @param array<string, mixed> $status Stato (`FormStatus::of()`).
	 * @param string               $title  Titolo del form (nome accessibile della barra).
	 * @return void
	 */
	private static function render_status( array $status, string $title ): void {
		switch ( $status['code'] ) {
			case 'running':
				/* translators: %s: form title. */
				echo '<progress max="100" value="' . esc_attr( (string) $status['percent'] ) . '" aria-label="' . esc_attr( sprintf( __( 'Rebuild progress for %s', 'logicoo-form-quiz-survey-metrics' ), $title ) ) . '"></progress> ';
				echo esc_html(
					sprintf(
						/* translators: 1: percentage, 2: entries processed, 3: entries to process. */
						__( 'Rebuilding: %1$s%% (%2$s of %3$s entries)', 'logicoo-form-quiz-survey-metrics' ),
						number_format_i18n( (int) $status['percent'] ),
						number_format_i18n( (int) $status['done'] ),
						number_format_i18n( (int) $status['total'] )
					)
				);
				break;
			case 'mismatch':
				echo '<strong>' . esc_html__( 'Counts differ', 'logicoo-form-quiz-survey-metrics' ) . '</strong>: ';
				echo esc_html( self::mismatch_text( $status ) . ' ' . __( 'Rebuild the metrics of this form.', 'logicoo-form-quiz-survey-metrics' ) );
				break;
			case 'ok':
				echo esc_html__( 'Up to date', 'logicoo-form-quiz-survey-metrics' );
				break;
			case 'stopped':
				echo esc_html__( 'Rebuild interrupted. Use "Rebuild metrics" to start it again.', 'logicoo-form-quiz-survey-metrics' );
				break;
			default:
				echo esc_html__( 'Waiting to start', 'logicoo-form-quiz-survey-metrics' );
		}
	}

	/**
	 * Descrizione di uno scostamento: totali diversi, oppure totali uguali con mesi diversi (con i primi mesi).
	 *
	 * @param array<string, mixed> $status Stato (`FormStatus::of()`).
	 * @return string
	 */
	public static function mismatch_text( array $status ): string {
		$months = array();

		foreach ( array_slice( (array) $status['months'], 0, 3 ) as $month ) {
			$months[] = (string) wp_date( 'F Y', (int) strtotime( $month . '-15 12:00:00 UTC' ), new \DateTimeZone( 'UTC' ) );
		}

		$more = (int) $status['months_off'] - count( $months );
		$list = implode( ', ', $months );

		if ( $more > 0 ) {
			/* translators: 1: list of months, 2: number of other months. */
			$list = sprintf( _n( '%1$s and %2$s other month', '%1$s and %2$s other months', $more, 'logicoo-form-quiz-survey-metrics' ), $list, number_format_i18n( $more ) );
		}

		if ( (int) $status['core'] !== (int) $status['facts'] ) {
			$text = sprintf(
				/* translators: 1: number of entries, 2: number of entries in the metrics data. */
				__( '%1$s entries, %2$s in the metrics data.', 'logicoo-form-quiz-survey-metrics' ),
				number_format_i18n( (int) $status['core'] ),
				number_format_i18n( (int) $status['facts'] )
			);
		} else {
			$text = sprintf(
				/* translators: %s: number of entries. */
				__( 'The totals match (%s entries), but some months are counted differently.', 'logicoo-form-quiz-survey-metrics' ),
				number_format_i18n( (int) $status['core'] )
			);
		}

		/* translators: %s: list of months. */
		return '' === $list ? $text : $text . ' ' . sprintf( __( 'Months affected: %s.', 'logicoo-form-quiz-survey-metrics' ), $list );
	}

	/**
	 * Avviso dopo "Rebuild metrics".
	 *
	 * @return void
	 */
	private static function rebuild_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- solo l'avviso dopo l'azione, nessuna azione.
		$result  = isset( $_GET['lfqsm-rebuild'] ) ? sanitize_key( wp_unslash( $_GET['lfqsm-rebuild'] ) ) : '';
		$form_id = isset( $_GET['lfqsm-form'] ) ? absint( wp_unslash( $_GET['lfqsm-form'] ) ) : 0;
		// phpcs:enable

		if ( 'started' === $result && $form_id > 0 ) {
			/* translators: %s: form title. */
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( __( 'Rebuilding the metrics of "%s" in the background. Reports keep showing the current data until it ends.', 'logicoo-form-quiz-survey-metrics' ), self::form_title( $form_id ) ) ) . '</p></div>';
		} elseif ( 'failed' === $result ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'The rebuild could not start: metrics are off for this form, or the background task could not be saved. Try again in a few minutes.', 'logicoo-form-quiz-survey-metrics' ) . '</p></div>';
		}
	}

	/**
	 * Azione "Rebuild metrics" (`admin-post.php`).
	 *
	 * @return void
	 */
	public static function rebuild(): void {
		if ( ! current_user_can( Capabilities::required() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to rebuild metrics.', 'logicoo-form-quiz-survey-metrics' ), 403 );
		}

		check_admin_referer( self::REBUILD_NONCE, self::REBUILD_NONCE_FIELD );

		$form_id = isset( $_POST['form_id'] ) ? absint( wp_unslash( $_POST['form_id'] ) ) : 0;
		$started = $form_id > 0 && 'logicoo_form_form' === get_post_type( $form_id ) && MetricsFeature::is_active( $form_id ) && Rebuild::start( $form_id );

		wp_safe_redirect(
			self::url(
				array(
					'lfqsm-rebuild' => $started ? 'started' : 'failed',
					'lfqsm-form'    => $form_id,
				)
			)
		);
		exit;
	}

	/**
	 * Titolo del form, o un nome con l'id se non ne ha.
	 *
	 * @param int $form_id Id del form.
	 * @return string
	 */
	public static function form_title( int $form_id ): string {
		$title = 'logicoo_form_form' === get_post_type( $form_id ) ? get_the_title( $form_id ) : '';

		/* translators: %d: form ID. */
		return '' !== $title ? $title : sprintf( __( 'Form #%d', 'logicoo-form-quiz-survey-metrics' ), $form_id );
	}

	/**
	 * Conversione di tutto il periodo nell'elenco (M5b): lead su risposte contate, o una lineetta senza regola.
	 *
	 * @param bool $rule    Il form ha una regola di lead.
	 * @param int  $leads   Lead.
	 * @param int  $entries Risposte contate.
	 * @return void
	 */
	private static function render_conversion( bool $rule, int $leads, int $entries ): void {
		if ( ! $rule ) {
			echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'No lead rule', 'logicoo-form-quiz-survey-metrics' ) . '</span>';
			return;
		}

		if ( 0 === $entries ) {
			echo esc_html__( 'No entries yet', 'logicoo-form-quiz-survey-metrics' );
			return;
		}

		echo esc_html(
			sprintf(
				/* translators: 1: conversion rate, 2: number of leads, 3: number of entries. */
				__( '%1$s (%2$s of %3$s)', 'logicoo-form-quiz-survey-metrics' ),
				ReportView::percent( \LogicooFormQuizSurveyMetrics\Reports\Stats::percent( $leads, $entries ) ),
				number_format_i18n( $leads ),
				number_format_i18n( $entries )
			)
		);
	}

	/**
	 * Data UTC nel formato e nel fuso del sito.
	 *
	 * @param string $utc Data `Y-m-d H:i:s` UTC.
	 * @return string
	 */
	private static function local_date( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );

		return false === $time ? '' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * Salvataggio (`admin-post.php`): capability, nonce, valori ripuliti nella stessa istruzione che li legge.
	 *
	 * @return void
	 */
	public static function save(): void {
		if ( ! current_user_can( Capabilities::required() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'logicoo-form-quiz-survey-metrics' ), 403 );
		}

		check_admin_referer( self::NONCE );

		$raw = isset( $_POST['lfqsm'] ) && is_array( $_POST['lfqsm'] ) ? Settings::sanitize( map_deep( wp_unslash( $_POST['lfqsm'] ), 'sanitize_text_field' ) ) : Settings::defaults();

		Settings::update( $raw );

		wp_safe_redirect( self::url( array( 'lfqsm-saved' => '1' ) ) );
		exit;
	}
}
