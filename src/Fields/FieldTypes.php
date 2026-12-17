<?php
/**
 * Registrazione dei tipi di campo dell'addon e dei loro file (M7a).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Fields;

use LogicooForm\Form\FormRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sempre attiva con l'addon avviato, anche con le metriche spente (`ARCHITECTURE.md` §3: un form con un campo NPS deve
 * continuare a funzionare). Registra il tipo, accoda lo stile del frontend solo nelle pagine con un form che lo
 * contiene (QM-T-03) e, nel builder, le righe delle proprietà e l'icona.
 */
final class FieldTypes {

	/** Handle dello script del builder del core che espone `registerTypeRows()` (contratto del core §1.1). */
	private const CORE_FIELDS_HANDLE = 'logicoo-form-builder-fields';

	/** Shortcode dei form del core, scritto qui perché la sua costante non è fra le API pubbliche del contratto. */
	private const CORE_SHORTCODE = 'logicoo_form';

	/** Handle dello stile del frontend. */
	public const STYLE_HANDLE = 'lfqsm-fields';

	/** Handle dello script e dello stile del builder. */
	public const BUILDER_HANDLE = 'lfqsm-builder-fields';

	/** @var bool Stile del frontend già accodato. */
	private static $enqueued = false;

	/**
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'logicoo_form_field_types', array( self::class, 'register_field_types' ) );
		LikertResolver::register();
		LikertTranslations::register();
		// Dopo il core (priorità 10): lo stile dei campi segue quello del form.
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_early' ), 20 );
		add_action( 'logicoo_form_form_rendered', array( self::class, 'on_form_rendered' ), 10, 2 );

		if ( is_admin() ) {
			// Dopo il core, che accoda i suoi script a priorità 10.
			add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_builder' ), 20 );
		}
	}

	/**
	 * @param mixed $types Tipi già registrati, `chiave => FieldTypeInterface`.
	 * @return mixed
	 */
	public static function register_field_types( $types ) {
		if ( ! is_array( $types ) ) {
			return $types;
		}

		$types[ NpsField::TYPE ]       = new NpsField();
		$types[ LikertField::TYPE ]    = new LikertField();
		$types[ LikertRowField::TYPE ] = new LikertRowField();

		return $types;
	}

	/**
	 * Azione `wp_enqueue_scripts`: stile nel `<head>` se il contenuto della pagina ha lo shortcode di un form con un
	 * campo NPS o Likert, così la scala non compare per un attimo senza stile (M9e1). Stessa ricerca del core
	 * (`is_singular()` e testo del contenuto); gli altri casi (widget, page builder) restano a `on_form_rendered()`.
	 *
	 * @return void
	 */
	public static function enqueue_early(): void {
		$post = is_singular() ? get_post() : null;

		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$repository = new FormRepository();

		foreach ( self::form_ids( (string) $post->post_content ) as $form_id ) {
			if ( self::needs_style( $repository->get_structure( $form_id )->active_pages() ) ) {
				self::enqueue_style();
				return;
			}
		}
	}

	/**
	 * Azione `logicoo_form_form_rendered`: stile del campo solo se il form ne contiene uno (nessun effetto se è già
	 * accodato da `enqueue_early()`).
	 *
	 * @param mixed $form_id Id del form.
	 * @param mixed $pages   Pagine del form con i loro campi.
	 * @return void
	 */
	public static function on_form_rendered( $form_id, $pages ): void {
		unset( $form_id );

		if ( is_array( $pages ) && self::needs_style( $pages ) ) {
			self::enqueue_style();
		}
	}

	/**
	 * Id dei form negli shortcode di un contenuto, senza ripetizioni.
	 *
	 * @param string $content Contenuto della pagina.
	 * @return array<int, int>
	 */
	public static function form_ids( string $content ): array {
		if ( ! preg_match_all( '/\[' . self::CORE_SHORTCODE . '\s(?:[^\]]*\s)?id\s*=\s*["\']?(\d+)/', $content, $matches ) ) {
			return array();
		}

		return array_values( array_unique( array_map( 'intval', $matches[1] ) ) );
	}

	/**
	 * Un campo NPS o Likert nelle pagine: la Likert com'è salvata (`LikertField`) o già risolta (`LikertRowField`).
	 *
	 * @param array<int|string, mixed> $pages Pagine del form.
	 * @return bool
	 */
	public static function needs_style( array $pages ): bool {
		return self::contains( $pages, NpsField::TYPE ) || self::contains( $pages, LikertField::TYPE ) || self::contains( $pages, LikertRowField::TYPE );
	}

	/**
	 * Accoda lo stile del frontend, una volta per richiesta.
	 *
	 * @return void
	 */
	private static function enqueue_style(): void {
		if ( self::$enqueued ) {
			return;
		}

		$path = 'assets/css/fields.css';
		wp_enqueue_style( self::STYLE_HANDLE, LFQSM_URL . $path, array(), self::version( $path ) );
		self::$enqueued = true;
	}

	/**
	 * Un campo del tipo in una struttura annidata (pagine, campi, figli dei gruppi).
	 *
	 * @param array<int|string, mixed> $items Pagine o campi.
	 * @param string                   $type  Tipo cercato.
	 * @return bool
	 */
	public static function contains( array $items, string $type ): bool {
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			if ( ( $item['type'] ?? '' ) === $type ) {
				return true;
			}

			foreach ( array( 'fields', 'sub' ) as $key ) {
				if ( isset( $item[ $key ] ) && is_array( $item[ $key ] ) && self::contains( $item[ $key ], $type ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Builder: righe delle proprietà del campo NPS (`LFB.Fields.registerTypeRows()`) e icona del tipo.
	 *
	 * @return void
	 */
	public static function enqueue_builder(): void {
		if ( ! wp_script_is( self::CORE_FIELDS_HANDLE, 'enqueued' ) ) {
			return;
		}

		$script = 'assets/js/builder-fields.js';
		$style  = 'assets/css/builder-fields.css';

		wp_enqueue_script( self::BUILDER_HANDLE, LFQSM_URL . $script, array( self::CORE_FIELDS_HANDLE ), self::version( $script ), true );
		wp_localize_script(
			self::BUILDER_HANDLE,
			'LogicooFormMetricsFieldsData',
			array(
				'types' => array(
					NpsField::TYPE    => self::nps_rows(),
					LikertField::TYPE => self::likert_rows(),
				),
			)
		);
		wp_enqueue_style( self::BUILDER_HANDLE, LFQSM_URL . $style, array(), self::version( $style ) );
	}

	/**
	 * Righe del pannello del campo NPS, con le etichette già tradotte.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function nps_rows(): array {
		return array(
			array(
				'key'   => NpsField::LOW,
				'type'  => 'text',
				'label' => __( 'Text under 0 (leave empty to hide)', 'logicoo-form-quiz-survey-metrics' ),
			),
			array(
				'key'   => NpsField::HIGH,
				'type'  => 'text',
				'label' => __( 'Text under 10 (leave empty to hide)', 'logicoo-form-quiz-survey-metrics' ),
			),
		);
	}

	/**
	 * Righe del pannello della Likert: affermazioni e gradi della scala come elenchi di voci del core (riga
	 * `item-list`, core 1.12.0), con gli stessi limiti di `LikertField::item_lists()`.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function likert_rows(): array {
		return array(
			array(
				'key'       => LikertValue::STATEMENTS,
				'type'      => 'item-list',
				'label'     => __( 'Statements', 'logicoo-form-quiz-survey-metrics' ),
				'min'       => 1,
				'max'       => LikertValue::MAX_STATEMENTS,
				'maxLength' => LikertValue::MAX_STATEMENT,
				'addLabel'  => __( 'Add statement', 'logicoo-form-quiz-survey-metrics' ),
				'itemLabel' => __( 'Statement', 'logicoo-form-quiz-survey-metrics' ),
			),
			array(
				'key'       => LikertValue::SCALE,
				'type'      => 'item-list',
				'label'     => __( 'Scale, from lowest to highest', 'logicoo-form-quiz-survey-metrics' ),
				'min'       => LikertValue::MIN_SCALE,
				'max'       => LikertValue::MAX_SCALE,
				'maxLength' => LikertValue::MAX_LEVEL,
				'addLabel'  => __( 'Add choice', 'logicoo-form-quiz-survey-metrics' ),
				'itemLabel' => __( 'Choice', 'logicoo-form-quiz-survey-metrics' ),
			),
		);
	}

	/**
	 * Versione di un file per la cache del browser: la data del file, o la versione dell'addon.
	 *
	 * @param string $path Percorso relativo alla cartella dell'addon.
	 * @return string
	 */
	private static function version( string $path ): string {
		$file = LFQSM_DIR . $path;
		$time = is_readable( $file ) ? filemtime( $file ) : false;

		return false !== $time ? LFQSM_VERSION . '.' . $time : LFQSM_VERSION;
	}
}
