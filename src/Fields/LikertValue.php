<?php
/**
 * Valori e testi della Likert a matrice, senza classi del core (provati dai test unitari).
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Funzioni pure usate da `LikertField`, `LikertRowField` e `LikertResolver` (`ARCHITECTURE.md` A2, M8).
 *
 * Nel builder la Likert è un campo solo (`lfqsm_likert`) con due elenchi di voci del core (riga `item-list`, core
 * 1.12.0): le affermazioni e i gradi della scala, ognuno `{ id, label }` con un `id` stabile assegnato dal core al
 * salvataggio. Nella pagina e in tutto ciò che legge la struttura risolta diventa un campo per affermazione
 * (`lfqsm_likert_row`, id `{id}_{id dell'affermazione}`): spostare, correggere o togliere un'affermazione non sposta le
 * risposte già raccolte sotto un'altra. Il radio inviato porta l'id del grado; il valore salvato di ogni riga è il
 * testo del grado, come la Radio del core (ML-005: un solo valore, nella lingua del sito), così Risposte, CSV, email e
 * PDF lo mostrano senza aiuto. Le letture accettano anche le forme di prima (testo di più righe, elenco di stringhe):
 * una voce senza id usa la sua posizione (`{id}_s{n}`, grado `n`) finché il form non si risalva.
 */
final class LikertValue {

	/** Tipo del campo del builder. */
	public const TYPE = 'lfqsm_likert';

	/** Tipo di ogni affermazione nella struttura risolta. */
	public const ROW_TYPE = 'lfqsm_likert_row';

	/** Proprietà delle affermazioni (elenco di voci). */
	public const STATEMENTS = 'likert_statements';

	/** Proprietà dei gradi della scala (elenco di voci, dal più basso). */
	public const SCALE = 'likert_scale';

	/** Proprietà di una riga risolta: testo dell'affermazione. */
	public const ROW_STATEMENT = 'likert_statement';

	/** Proprietà di una riga risolta: id stabile dell'affermazione ('' se il form non è stato risalvato). */
	public const ROW_KEY = 'likert_key';

	/** Proprietà di una riga risolta: id del campo del builder. */
	public const ROW_PARENT = 'likert_parent';

	/** Proprietà di una riga risolta: posizione dell'affermazione, da 1. */
	public const ROW_INDEX = 'likert_index';

	/** Proprietà di una riga risolta: testo della domanda. */
	public const ROW_QUESTION = 'likert_question';

	/** Proprietà di una riga risolta: descrizione della domanda (solo sulla prima). */
	public const ROW_QUESTION_DESC = 'likert_question_description';

	/** Affermazioni al massimo. */
	public const MAX_STATEMENTS = 30;

	/** Gradi della scala: almeno e al massimo. */
	public const MIN_SCALE = 2;
	public const MAX_SCALE = 11;

	/** Lunghezze massime di un'affermazione e di un grado. */
	public const MAX_STATEMENT = 300;
	public const MAX_LEVEL     = 100;

	/** Separatore dell'id di una riga: `{id}_{chiave}` (id del core di 64 caratteri più 9 al massimo). */
	public const ROW_SEPARATOR = '_';

	/** Suffisso dell'id di una riga senza chiave: `{id}_s{n}`. */
	public const ROW_SUFFIX = '_s';

	/** Forma di un id di voce del core (`ItemLists::ID_PATTERN`). */
	private const ID_PATTERN = '/^[a-z0-9]{8}$/';

	/**
	 * Affermazioni: voci non vuote, ripulite, al massimo `MAX_STATEMENTS`.
	 *
	 * @param mixed $value Elenco di voci, elenco di stringhe o testo di più righe.
	 * @return array<int, array{id: string, label: string}>
	 */
	public static function statements( $value ): array {
		return self::items( $value, self::MAX_STATEMENTS, self::MAX_STATEMENT );
	}

	/**
	 * Gradi della scala, dal più basso: voci non vuote con testi diversi fra loro (un doppione renderebbe ambiguo il
	 * valore salvato), al massimo `MAX_SCALE`. Meno di `MIN_SCALE` gradi = elenco vuoto (scala non valida).
	 *
	 * @param mixed $value Elenco di voci, elenco di stringhe o testo di più righe.
	 * @return array<int, array{id: string, label: string}>
	 */
	public static function scale( $value ): array {
		$levels = array();
		$labels = array();

		foreach ( self::items( $value, PHP_INT_MAX, self::MAX_LEVEL ) as $level ) {
			if ( ! in_array( $level['label'], $labels, true ) ) {
				$levels[] = $level;
				$labels[] = $level['label'];
			}

			if ( count( $levels ) >= self::MAX_SCALE ) {
				break;
			}
		}

		return count( $levels ) >= self::MIN_SCALE ? $levels : array();
	}

	/**
	 * Testi dei gradi, in ordine.
	 *
	 * @param array<int, array{id: string, label: string}> $scale Gradi della scala.
	 * @return array<int, string>
	 */
	public static function labels( array $scale ): array {
		return array_map(
			static function ( array $level ): string {
				return $level['label'];
			},
			$scale
		);
	}

	/**
	 * Testo da mostrare di una voce: la traduzione data dal core nella copia tradotta (`display_label`), altrimenti il
	 * testo originale. Valori inviati e salvati restano sempre quelli originali.
	 *
	 * @param array{id: string, label: string, display_label?: string} $item Voce.
	 * @return string
	 */
	public static function shown( array $item ): string {
		return $item['display_label'] ?? $item['label'];
	}

	/**
	 * Valore del radio del grado `n` (da 1): l'id del grado, o `n` se il grado non ne ha ancora uno.
	 *
	 * @param array<int, array{id: string, label: string}> $scale Gradi della scala.
	 * @param int                                          $point Grado, da 1.
	 * @return string
	 */
	public static function choice_value( array $scale, int $point ): string {
		$id = $scale[ $point - 1 ]['id'] ?? '';

		return '' !== $id ? $id : (string) $point;
	}

	/**
	 * Grado (1…N) di un valore: testo di un grado (valore salvato), id di un grado (valore inviato) oppure, per una scala
	 * senza id, un intero da 1 a N. Altrimenti null.
	 *
	 * @param mixed                                        $value Valore.
	 * @param array<int, array{id: string, label: string}> $scale Gradi della scala.
	 * @return int|null
	 */
	public static function point( $value, array $scale ): ?int {
		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$text = self::text( $value );

		if ( '' === $text ) {
			return null;
		}

		foreach ( $scale as $index => $level ) {
			if ( $text === $level['label'] ) {
				return (int) $index + 1;
			}
		}

		foreach ( $scale as $index => $level ) {
			if ( '' !== $level['id'] && $text === $level['id'] ) {
				return (int) $index + 1;
			}
		}

		if ( 1 === preg_match( '/^\d{1,2}$/', $text ) && (int) $text >= 1 && (int) $text <= count( $scale ) && '' === $scale[ (int) $text - 1 ]['id'] ) {
			return (int) $text;
		}

		return null;
	}

	/**
	 * Id della riga di un'affermazione: `{id}_{chiave}`, o `{id}_s{n}` se l'affermazione non ha ancora una chiave.
	 *
	 * @param string $parent_id Id del campo del builder.
	 * @param string $key       Id dell'affermazione ('' se manca).
	 * @param int    $index     Posizione dell'affermazione, da 1.
	 * @return string
	 */
	public static function row_id( string $parent_id, string $key, int $index ): string {
		return '' !== $key ? $parent_id . self::ROW_SEPARATOR . $key : $parent_id . self::ROW_SUFFIX . $index;
	}

	/**
	 * Testo semplice da una proprietà: scalare, senza tag, spazi uniti.
	 *
	 * @param mixed $value Valore della proprietà.
	 * @return string
	 */
	public static function text( $value ): string {
		return NpsValue::text( $value );
	}

	/**
	 * Voci di un elenco nelle tre forme accettate dal core (IL-006), ripulite e accorciate; id vuoto se manca o non è
	 * valido (le letture non generano id, IL-007).
	 *
	 * @param mixed $value  Elenco di voci, elenco di stringhe o testo di più righe.
	 * @param int   $max    Voci al massimo.
	 * @param int   $length Lunghezza massima di una voce.
	 * @return array<int, array{id: string, label: string, display_label?: string}>
	 */
	private static function items( $value, int $max, int $length ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/\r\n|\r|\n/', $value );
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		$items = array();

		foreach ( $value as $item ) {
			$id = '';

			if ( is_array( $item ) ) {
				$label = $item['label'] ?? '';
				$id    = isset( $item['id'] ) && is_string( $item['id'] ) && 1 === preg_match( self::ID_PATTERN, $item['id'] ) ? $item['id'] : '';
			} else {
				$label = $item;
			}

			$label = mb_substr( self::text( $label ), 0, $length );

			if ( '' !== $label ) {
				$entry = array(
					'id'    => $id,
					'label' => $label,
				);

				// Testo mostrato della copia tradotta del core (1.13.0, traccia FT): mai salvato, solo da stampare.
				$shown = is_array( $item ) && is_string( $item['display_label'] ?? null ) ? mb_substr( self::text( $item['display_label'] ), 0, $length ) : '';

				if ( '' !== $shown && $shown !== $label ) {
					$entry['display_label'] = $shown;
				}

				$items[] = $entry;
			}

			if ( count( $items ) >= $max ) {
				break;
			}
		}

		return $items;
	}
}
