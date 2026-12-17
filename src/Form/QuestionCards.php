<?php
/**
 * Schede delle domande di un form: titolo, gruppo e storia dei tipi, anche dopo la rimozione del campo.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Form;

use LogicooForm\Form\FormRepository;
use LogicooFormQuizSurveyMetrics\Feature\MetricsFeature;
use LogicooFormQuizSurveyMetrics\Indexing\QuestionCatalog;
use LogicooFormQuizSurveyMetrics\Reports\Cache;
use LogicooFormQuizSurveyMetrics\Reports\SurveyReport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * QM-094 (docs/ARCHITECTURE.md §5.12): una scheda per domanda analizzabile nell'option `lfqsm_questions_{form}`, così
 * una domanda tolta dal form resta riconoscibile nel report (titolo, tipo, scala) e un cambio di tipo si può segnalare.
 * Solo configurazione del form, nessun dato personale.
 *
 * Scheda: `label`, `group` (titolo del gruppo ripetibile), `type`, `likert` (`{ question, statement }` o null),
 * `removed_at` ('' finché il campo c'è) e `types` (storia `[ { type, kind, scale, min, from } ]`, date UTC; `from` ''
 * per il primo tipo conosciuto, che vale dall'inizio).
 *
 * Aggiornamento: dopo il salvataggio del core (priorità 20) e all'avvio di una ricostruzione; prima del salvataggio del
 * core (priorità 9) solo le schede che mancano, dalla struttura ancora salvata, così il primo salvataggio dopo
 * l'aggiornamento non perde i campi che toglie.
 */
final class QuestionCards {

	/**
	 * Prefisso dell'option (seguito dall'id del form).
	 */
	public const OPTION = 'lfqsm_questions_';

	/**
	 * Agganci al salvataggio del form.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'save_post_logicoo_form_form', array( self::class, 'before_core_save' ), 9, 1 );
		add_action( 'save_post_logicoo_form_form', array( self::class, 'on_save' ), 20, 1 );
	}

	/**
	 * Prima del salvataggio del core: schede mancanti dalla struttura ancora salvata.
	 *
	 * @param int $post_id Id del form.
	 * @return void
	 */
	public static function before_core_save( $post_id ): void {
		$post_id = (int) $post_id;

		if ( self::applies( $post_id ) ) {
			self::sync( $post_id, true );
		}
	}

	/**
	 * Dopo il salvataggio del core.
	 *
	 * @param int $post_id Id del form.
	 * @return void
	 */
	public static function on_save( $post_id ): void {
		$post_id = (int) $post_id;

		if ( self::applies( $post_id ) ) {
			self::sync( $post_id );
		}
	}

	/**
	 * Schede di un form.
	 *
	 * @param int $form_id Id del form.
	 * @return array<string, array<string, mixed>>
	 */
	public static function get( int $form_id ): array {
		$cards = get_option( self::OPTION . $form_id, array() );

		return is_array( $cards ) ? $cards : array();
	}

	/**
	 * Porta le schede allo stato attuale del form; scrive solo se qualcosa cambia.
	 *
	 * @param int  $form_id   Id del form.
	 * @param bool $only_new  Solo le schede mancanti (prima del salvataggio del core).
	 * @return array<string, array<string, mixed>> Schede.
	 */
	public static function sync( int $form_id, bool $only_new = false ): array {
		$before = self::get( $form_id );
		$meta   = SurveyReport::question_list( ( new FormRepository() )->fields_by_id( $form_id ), array() )['questions'];
		$cards  = self::merge( $before, $meta, gmdate( 'Y-m-d H:i:s' ), $only_new );

		// Titoli e tipi entrano nei report in cache: una scheda cambiata li rende vecchi.
		if ( $cards !== $before ) {
			update_option( self::OPTION . $form_id, $cards, false );
			Cache::bump();
		}

		return $cards;
	}

	/**
	 * Toglie le schede di un form (form eliminato).
	 *
	 * @param int $form_id Id del form.
	 * @return void
	 */
	public static function forget( int $form_id ): void {
		delete_option( self::OPTION . $form_id );
	}

	/**
	 * Schede nuove dalle domande attuali. Logica pura.
	 *
	 * @param array<string, array<string, mixed>> $cards    Schede salvate.
	 * @param array<int, array<string, mixed>>    $meta     Domande attuali (`SurveyReport::question_list()`).
	 * @param string                              $now      Data UTC `Y-m-d H:i:s`.
	 * @param bool                                $only_new Solo le schede mancanti, nessuna rimozione.
	 * @return array<string, array<string, mixed>>
	 */
	public static function merge( array $cards, array $meta, string $now, bool $only_new = false ): array {
		$present = array();

		foreach ( $meta as $question ) {
			$id = (string) ( $question['id'] ?? '' );

			if ( '' === $id ) {
				continue;
			}

			$present[ $id ] = true;
			$old            = isset( $cards[ $id ] ) && is_array( $cards[ $id ] ) ? $cards[ $id ] : null;

			if ( null !== $old && $only_new ) {
				continue;
			}

			$type   = array(
				'type'  => (string) ( $question['type'] ?? '' ),
				'kind'  => (string) ( $question['kind'] ?? 'choice' ),
				'scale' => (int) ( $question['scale'] ?? 0 ),
				'min'   => (int) ( $question['min'] ?? 1 ),
			);
			$types  = null === $old ? array() : self::types( $old );
			$latest = end( $types );

			if ( false === $latest || array( $latest['type'], $latest['kind'], $latest['scale'], $latest['min'] ) !== array_values( $type ) ) {
				$types[] = $type + array( 'from' => array() === $types ? '' : $now );
			}

			$likert = is_array( $question['likert'] ?? null )
				? array(
					'question'  => (string) ( $question['likert']['question'] ?? '' ),
					'statement' => (string) ( $question['likert']['statement'] ?? '' ),
				)
				: null;

			$cards[ $id ] = array(
				'label'      => (string) ( $question['label'] ?? '' ),
				'group'      => (string) ( $question['group_label'] ?? '' ),
				'type'       => $type['type'],
				'likert'     => $likert,
				'removed_at' => '',
				'types'      => $types,
			);
		}

		if ( $only_new ) {
			return $cards;
		}

		foreach ( $cards as $id => $card ) {
			if ( ! isset( $present[ (string) $id ] ) && is_array( $card ) && '' === (string) ( $card['removed_at'] ?? '' ) ) {
				$cards[ $id ]['removed_at'] = $now;
			}
		}

		return $cards;
	}

	/**
	 * Storia dei tipi di una scheda, ripulita.
	 *
	 * @param array<string, mixed> $card Scheda.
	 * @return array<int, array{type: string, kind: string, scale: int, min: int, from: string}>
	 */
	public static function types( array $card ): array {
		$types = array();

		foreach ( (array) ( $card['types'] ?? array() ) as $entry ) {
			if ( is_array( $entry ) ) {
				$types[] = array(
					'type'  => (string) ( $entry['type'] ?? '' ),
					'kind'  => 'number' === ( $entry['kind'] ?? '' ) ? 'number' : 'choice',
					'scale' => (int) ( $entry['scale'] ?? 0 ),
					'min'   => (int) ( $entry['min'] ?? 1 ),
					'from'  => (string) ( $entry['from'] ?? '' ),
				);
			}
		}

		return $types;
	}

	/**
	 * Ultimo cambio di tipo di una scheda: tipo di prima, data e se è cambiata la natura (scelta ↔ numero). Un cambio
	 * della sola scala (Stelle a 5 o 10) non è un cambio di tipo.
	 *
	 * @param array<string, mixed> $card Scheda.
	 * @return array{from_type: string, since: string, kind_changed: bool}|null
	 */
	public static function last_change( array $card ): ?array {
		$types = self::types( $card );

		for ( $i = count( $types ) - 1; $i > 0; $i-- ) {
			if ( $types[ $i ]['type'] !== $types[ $i - 1 ]['type'] ) {
				return array(
					'from_type'    => $types[ $i - 1 ]['type'],
					'since'        => $types[ $i ]['from'],
					'kind_changed' => $types[ $i ]['kind'] !== $types[ $i - 1 ]['kind'],
				);
			}
		}

		return null;
	}

	/**
	 * Tipo valido a una data: l'ultimo della storia cominciato prima o in quel momento (`from` '' vale dall'inizio).
	 *
	 * @param array<string, mixed> $card    Scheda.
	 * @param string               $created Data UTC `Y-m-d H:i:s` della risposta.
	 * @return array{type: string, kind: string, scale: int, min: int, from: string}|null Null senza storia.
	 */
	public static function type_at( array $card, string $created ): ?array {
		$found = null;

		foreach ( self::types( $card ) as $entry ) {
			if ( null === $found || '' === $entry['from'] || strcmp( $entry['from'], $created ) <= 0 ) {
				$found = $entry;
			}
		}

		return $found;
	}

	/**
	 * Impronta dei cambi di natura (scelta ↔ numero) delle domande attuali, '' se non ce ne sono: un salvataggio che
	 * la cambia ricostruisce, perché le risposte di prima si leggono col tipo della loro data (QM-094b).
	 *
	 * @param array<string, array<string, mixed>> $cards Schede.
	 * @return string
	 */
	public static function kinds_hash( array $cards ): string {
		$changes = array();

		foreach ( $cards as $id => $card ) {
			if ( ! is_array( $card ) || '' !== (string) ( $card['removed_at'] ?? '' ) ) {
				continue;
			}

			$kinds = array();
			foreach ( self::types( $card ) as $entry ) {
				$last = end( $kinds );
				if ( false === $last || $last[0] !== $entry['kind'] ) {
					$kinds[] = array( $entry['kind'], $entry['from'] );
				}
			}

			if ( count( $kinds ) > 1 ) {
				$changes[ (string) $id ] = $kinds;
			}
		}

		if ( array() === $changes ) {
			return '';
		}

		ksort( $changes );

		return md5( (string) wp_json_encode( $changes ) );
	}

	/**
	 * Tipi con cui leggere una risposta (QM-094b): per una domanda attuale la cui natura alla data della risposta era
	 * un'altra, il tipo di allora, e il suo id fra quelli `earlier` (righe che non entrano nelle cifre). Logica pura.
	 *
	 * @param array<string, string>                $questions Domande fuori dai gruppi (`QuestionCatalog::questions()`).
	 * @param array<string, array<string, string>> $groups    Domande nei gruppi (`QuestionCatalog::group_questions()`).
	 * @param array<string, array<string, mixed>>  $cards     Schede.
	 * @param string                               $created   Data UTC della risposta.
	 * @return array{questions: array<string, string>, groups: array<string, array<string, string>>, earlier: array<string, bool>}
	 */
	public static function entry_types( array $questions, array $groups, array $cards, string $created ): array {
		$earlier = array();
		$pick    = static function ( string $id, string $type ) use ( $cards, $created, &$earlier ): string {
			$card = $cards[ $id ] ?? null;
			$then = is_array( $card ) ? self::type_at( $card, $created ) : null;
			$now  = in_array( $type, QuestionCatalog::NUMERIC_TYPES, true ) ? 'number' : 'choice';

			if ( null === $then || $then['kind'] === $now || '' === $then['type'] ) {
				return $type;
			}

			$earlier[ $id ] = true;

			return $then['type'];
		};

		foreach ( $questions as $id => $type ) {
			$questions[ $id ] = $pick( (string) $id, (string) $type );
		}

		foreach ( $groups as $group_id => $children ) {
			foreach ( $children as $id => $type ) {
				$groups[ $group_id ][ $id ] = $pick( (string) $id, (string) $type );
			}
		}

		return array(
			'questions' => $questions,
			'groups'    => $groups,
			'earlier'   => $earlier,
		);
	}

	/**
	 * Le schede si tengono solo per i form con le metriche accese, mai per revisioni e salvataggi automatici.
	 *
	 * @param int $post_id Id del form.
	 * @return bool
	 */
	private static function applies( int $post_id ): bool {
		return $post_id > 0 && ! wp_is_post_revision( $post_id ) && ! wp_is_post_autosave( $post_id ) && MetricsFeature::is_active( $post_id );
	}
}
