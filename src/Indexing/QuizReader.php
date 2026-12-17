<?php
/**
 * Dati del quiz di una risposta.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Indexing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Quizzes & Scoring → fatti del quiz (`docs/ARCHITECTURE.md` §5.5, M6a). Due fonti, entrambe API documentate di
 * quell'addon: la descrizione del quiz del form (filtro `lfquiz_definition`, QZ-125: scala principale e della
 * correzione) e le righe di `EntryMeta` della risposta (QZ-124: `score:{s}`, `percent:{s}`, `outcome:{s}`,
 * `profile:{s}`, `status`, `attempt`, `qdata` v1). Tutto ciò che arriva da lì si tratta come dato da ripulire.
 * Logica pura tranne `definition()`.
 */
final class QuizReader {

	/**
	 * Slug con cui Quizzes & Scoring scrive in `EntryMeta`.
	 */
	public const ADDON = 'logicoo-form-quizzes-scoring';

	/**
	 * Filtro della descrizione del quiz (Quizzes & Scoring ≥ 1.1.0).
	 */
	public const FILTER = 'lfquiz_definition';

	/**
	 * Filtro dei testi delle domande della banca (Quizzes & Scoring ≥ 1.1.0, M6c).
	 */
	public const BANK_FILTER = 'lfquiz_bank_question_texts';

	/**
	 * Versione di `qdata` letta.
	 */
	public const QDATA_VERSION = 1;

	/**
	 * Esiti di una domanda.
	 */
	public const RESULTS = array( 'correct', 'partial', 'wrong', 'unscored' );

	/**
	 * Descrizione di un form senza quiz.
	 */
	public const EMPTY_DEFINITION = array(
		'main_scale'       => '',
		'correction_scale' => '',
		'scales'           => array(),
		'outcomes'         => array(),
	);

	/**
	 * Id di scale, esiti e profili: quelli di Quizzes & Scoring sono brevi e senza spazi.
	 */
	private const ID_PATTERN = '/^[A-Za-z0-9_\-]{1,64}$/';

	/**
	 * Id di un campo del core.
	 */
	private const FIELD_PATTERN = '/^[A-Za-z0-9_\-]{1,80}$/';

	/**
	 * Quizzes & Scoring offre la descrizione (versione 1.1.0 o successiva, attivo).
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return false !== has_filter( self::FILTER );
	}

	/**
	 * Descrizione del quiz di un form, `null` se il form non ha un quiz o Quizzes & Scoring non la offre.
	 *
	 * @param int $form_id Id del form.
	 * @return array{main_scale: string, correction_scale: string, scales: list<array<string, mixed>>, outcomes: list<array<string, string>>}|null
	 */
	public static function definition( int $form_id ): ?array {
		if ( $form_id <= 0 || ! self::available() ) {
			return null;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- filtro di Quizzes & Scoring (`lfquiz_definition`), non nostro.
		return self::clean_definition( apply_filters( self::FILTER, null, $form_id ) );
	}

	/**
	 * Testi attuali delle domande della banca (filtro `lfquiz_bank_question_texts` di Quizzes & Scoring ≥ 1.1.0): i
	 * fatti hanno solo `bank_id` e il report mostra il testo di oggi, come per le etichette delle opzioni. Una domanda
	 * cancellata non c'è.
	 *
	 * @param int[] $ids Id delle domande.
	 * @return array<int, string>
	 */
	public static function bank_texts( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( array() === $ids || false === has_filter( self::BANK_FILTER ) ) {
			return array();
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- filtro di Quizzes & Scoring (`lfquiz_bank_question_texts`), non nostro.
		return self::clean_bank_texts( apply_filters( self::BANK_FILTER, array(), $ids ), $ids );
	}

	/**
	 * Quizzes & Scoring offre i testi delle domande della banca (≥ 1.1.0, attivo).
	 *
	 * @return bool
	 */
	public static function bank_texts_available(): bool {
		return false !== has_filter( self::BANK_FILTER );
	}

	/**
	 * Testi ripuliti: solo gli id chiesti, testo semplice su una riga, al massimo 500 caratteri.
	 *
	 * @param mixed $raw Valore del filtro.
	 * @param int[] $ids Id chiesti.
	 * @return array<int, string>
	 */
	public static function clean_bank_texts( $raw, array $ids ): array {
		$texts = array();

		foreach ( is_array( $raw ) ? $raw : array() as $id => $text ) {
			if ( ! is_int( $id ) || ! in_array( $id, $ids, true ) || ! is_string( $text ) ) {
				continue;
			}

			$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
			if ( '' !== $text ) {
				$texts[ $id ] = mb_substr( $text, 0, 500 );
			}
		}

		return $texts;
	}

	/**
	 * Descrizione ripulita (formato `v: 1` di QZ-125); `null` se non è riconoscibile.
	 *
	 * @param mixed $raw Valore del filtro.
	 * @return array{main_scale: string, correction_scale: string, scales: list<array<string, mixed>>, outcomes: list<array<string, string>>}|null
	 */
	public static function clean_definition( $raw ): ?array {
		if ( ! is_array( $raw ) || 1 !== ( $raw['v'] ?? null ) || ! is_array( $raw['scales'] ?? null ) ) {
			return null;
		}

		$scales = array();

		foreach ( $raw['scales'] as $scale ) {
			if ( ! is_array( $scale ) || ! self::is_id( $scale['id'] ?? null ) ) {
				continue;
			}

			// La fascia "dal minimo" ha `from` nullo (una sola, per prima); le altre una soglia numerica.
			$bands = array();
			$start = null;
			foreach ( is_array( $scale['bands'] ?? null ) ? $scale['bands'] : array() as $band ) {
				if ( ! is_array( $band ) ) {
					continue;
				}

				$item = array(
					'from'       => null,
					'outcome_id' => self::is_id( $band['outcome_id'] ?? null ) ? $band['outcome_id'] : '',
				);

				if ( array_key_exists( 'from', $band ) && null === $band['from'] ) {
					$start = $start ?? $item;
				} elseif ( is_numeric( $band['from'] ?? null ) && is_finite( (float) $band['from'] ) ) {
					$item['from'] = (float) $band['from'];
					$bands[]      = $item;
				}
			}

			$profiles = array();
			foreach ( is_array( $scale['profiles'] ?? null ) ? $scale['profiles'] : array() as $profile ) {
				if ( is_array( $profile ) && self::is_id( $profile['id'] ?? null ) ) {
					$profiles[] = array(
						'id'         => $profile['id'],
						'name'       => self::text( $profile['name'] ?? '', $profile['id'] ),
						'outcome_id' => self::is_id( $profile['outcome_id'] ?? null ) ? $profile['outcome_id'] : '',
					);
				}
			}

			usort(
				$bands,
				static function ( array $a, array $b ): int {
					return $a['from'] <=> $b['from'];
				}
			);

			if ( null !== $start ) {
				array_unshift( $bands, $start );
			}

			$scales[] = array(
				'id'           => $scale['id'],
				'name'         => self::text( $scale['name'] ?? '', $scale['id'] ),
				'type'         => 'profiles' === ( $scale['type'] ?? '' ) ? 'profiles' : 'points',
				'unit'         => 'percent' === ( $scale['unit'] ?? '' ) ? 'percent' : 'points',
				'correct_mode' => true === ( $scale['correct_mode'] ?? null ),
				'bands'        => $bands,
				'profiles'     => $profiles,
			);
		}

		$outcomes = array();
		foreach ( is_array( $raw['outcomes'] ?? null ) ? $raw['outcomes'] : array() as $outcome ) {
			if ( is_array( $outcome ) && self::is_id( $outcome['id'] ?? null ) ) {
				$status     = $outcome['status'] ?? '';
				$outcomes[] = array(
					'id'     => $outcome['id'],
					'label'  => self::text( $outcome['label'] ?? '', $outcome['id'] ),
					'status' => in_array( $status, array( 'passed', 'failed' ), true ) ? $status : '',
				);
			}
		}

		$ids        = array_column( $scales, 'id' );
		$main       = $raw['main_scale'] ?? '';
		$correction = $raw['correction_scale'] ?? '';

		return array(
			'main_scale'       => in_array( $main, $ids, true ) ? $main : ( $ids[0] ?? '' ),
			'correction_scale' => in_array( $correction, $ids, true ) ? $correction : '',
			'scales'           => $scales,
			'outcomes'         => $outcomes,
		);
	}

	/**
	 * Impronta di ciò che decide come si scrivono i fatti del quiz (scala principale e della correzione): se cambia,
	 * il salvataggio del form ricostruisce. Vuota senza quiz.
	 *
	 * @param array<string, mixed>|null $definition Descrizione ripulita.
	 * @return string
	 */
	public static function hash( ?array $definition ): string {
		if ( null === $definition ) {
			return '';
		}

		return md5( $definition['main_scale'] . '|' . $definition['correction_scale'] );
	}

	/**
	 * Fatti del quiz di una risposta.
	 *
	 * `qdata_state`: `none` (nessun dato del quiz: risposta di prima del quiz o del suo addon), `ok`, `missing`
	 * (risultati senza dati per domanda), `truncated` (le ultime domande sono cadute oltre i 64 KB, QM-054),
	 * `unknown_version`.
	 *
	 * @param array<string, mixed> $meta       Righe di `EntryMeta::get_all( $entry_id, self::ADDON )`.
	 * @param array<string, mixed> $definition Descrizione ripulita.
	 * @return array{entry: array<string, mixed>, scores: list<array<string, mixed>>, outcomes: list<array<string, string>>, items: list<array<string, mixed>>}
	 */
	public static function facts( array $meta, array $definition ): array {
		$facts = array(
			'entry'    => array(
				'quiz_score'   => null,
				'quiz_percent' => null,
				'quiz_outcome' => '',
				'quiz_passed'  => null,
				'attempt'      => 0,
				'qdata_state'  => 'none',
			),
			'scores'   => array(),
			'outcomes' => array(),
			'items'    => array(),
		);

		if ( array() === $meta ) {
			return $facts;
		}

		$main       = (string) $definition['main_scale'];
		$correction = (string) $definition['correction_scale'];

		// Scale del quiz attuale, poi quelle che la risposta ha e il quiz non ha più (tolte o rinominate dopo l'invio): ciò
		// che è stato registrato all'invio resta nei fatti, il report decide come mostrarlo.
		$scales = array_column( $definition['scales'], 'id' );
		foreach ( array_keys( $meta ) as $key ) {
			$parts = explode( ':', (string) $key, 2 );
			if ( 2 === count( $parts ) && in_array( $parts[0], array( 'score', 'percent', 'outcome', 'profile' ), true ) && self::is_id( $parts[1] ) && ! in_array( $parts[1], $scales, true ) ) {
				$scales[] = $parts[1];
			}
		}

		foreach ( $scales as $id ) {
			$points  = self::number( self::first( $meta, 'score:' . $id ) );
			$percent = self::percent( self::first( $meta, 'percent:' . $id ) );

			if ( null !== $points || null !== $percent ) {
				$facts['scores'][] = array(
					'scale'   => $id,
					'points'  => $points,
					'percent' => $percent,
				);
			}

			foreach ( array( 'outcome', 'profile' ) as $kind ) {
				$seen = array();
				foreach ( self::all( $meta, $kind . ':' . $id ) as $value ) {
					if ( self::is_id( $value ) && ! isset( $seen[ $value ] ) ) {
						$seen[ $value ]      = true;
						$facts['outcomes'][] = array(
							'scale'    => $id,
							'kind'     => $kind,
							'value_id' => $value,
						);
					}
				}
			}

			if ( $id === $main ) {
				$facts['entry']['quiz_score']   = $points;
				$facts['entry']['quiz_percent'] = $percent;
				$outcomes                       = array_values( array_filter( self::all( $meta, 'outcome:' . $id ), array( self::class, 'is_id' ) ) );
				$facts['entry']['quiz_outcome'] = $outcomes[0] ?? '';
			}
		}

		$status                        = self::first( $meta, 'status' );
		$facts['entry']['quiz_passed'] = 'passed' === $status ? 1 : ( 'failed' === $status ? 0 : null );
		$attempt                       = self::first( $meta, 'attempt' );
		$facts['entry']['attempt']     = null !== $attempt && ctype_digit( $attempt ) ? min( 4294967295, (int) $attempt ) : 0;

		$total = '' !== $correction ? self::number( self::first( $meta, 'score:' . $correction ) ) : null;
		$qdata = self::first( $meta, 'qdata' );

		if ( null === $qdata ) {
			$facts['entry']['qdata_state'] = 'missing';
			return $facts;
		}

		$data = json_decode( $qdata, true );

		if ( ! is_array( $data ) || self::QDATA_VERSION !== ( $data['v'] ?? null ) || ! is_array( $data['questions'] ?? null ) ) {
			$facts['entry']['qdata_state'] = 'unknown_version';
			return $facts;
		}

		$facts['entry']['qdata_state'] = true === ( $data['truncated'] ?? null ) ? 'truncated' : 'ok';
		$seen                          = array();

		foreach ( $data['questions'] as $question ) {
			if ( ! is_array( $question ) || ! is_string( $question['id'] ?? null ) || 1 !== preg_match( self::FIELD_PATTERN, $question['id'] ) ) {
				continue;
			}

			$row = is_int( $question['row'] ?? null ) && $question['row'] > 0 && is_string( $question['group'] ?? null ) ? min( 65535, $question['row'] ) : 0;
			$key = $question['id'] . '#' . $row;

			// Una domanda una volta per riga: un documento malformato non conta due volte.
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$shown   = true === ( $question['shown'] ?? null );
			$result  = in_array( $question['result'] ?? '', self::RESULTS, true ) ? $question['result'] : 'unscored';
			$points  = is_array( $question['points'] ?? null ) && '' !== $correction ? self::number( $question['points'][ $correction ] ?? null ) : null;
			$answers = array();

			foreach ( $shown && is_array( $question['answer'] ?? null ) ? $question['answer'] : array() as $value ) {
				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$answers[] = (string) $value;
				}
			}

			$facts['items'][] = array(
				'question_id' => $question['id'],
				'row_no'      => $row,
				'bank_id'     => is_int( $question['bank_id'] ?? null ) && $question['bank_id'] > 0 ? $question['bank_id'] : 0,
				'shown'       => $shown ? 1 : 0,
				// Una domanda non mostrata non ha esito, qualunque cosa dica il documento.
				'result'      => $shown ? $result : 'unscored',
				'points'      => $shown ? $points : null,
				'total'       => $total,
				// Scelta singola: la sua opzione va nei fatti (distrattori, QM-051); più scelte si leggono dalle risposte.
				'answer'      => 1 === count( $answers ) ? $answers[0] : null,
			);
		}

		return $facts;
	}

	/**
	 * @param mixed $value Valore.
	 * @return bool
	 */
	public static function is_id( $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::ID_PATTERN, $value );
	}

	/**
	 * Testo breve senza tag (nome di scala, esito, profilo), al massimo 200 caratteri.
	 *
	 * @param mixed  $value    Valore.
	 * @param string $fallback Se vuoto.
	 * @return string
	 */
	private static function text( $value, string $fallback ): string {
		$text = is_string( $value ) ? trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) ) : '';

		return '' !== $text ? mb_substr( $text, 0, 200 ) : $fallback;
	}

	/**
	 * @param array<string, mixed> $meta Righe.
	 * @param string               $key  Chiave.
	 * @return string|null Primo valore.
	 */
	private static function first( array $meta, string $key ): ?string {
		$values = self::all( $meta, $key );

		return $values[0] ?? null;
	}

	/**
	 * @param array<string, mixed> $meta Righe.
	 * @param string               $key  Chiave.
	 * @return list<string>
	 */
	private static function all( array $meta, string $key ): array {
		$values = is_array( $meta[ $key ] ?? null ) ? $meta[ $key ] : array();

		return array_values( array_filter( $values, 'is_string' ) );
	}

	/**
	 * Percentuale entro i limiti di `DECIMAL(7,4)`, `null` altrimenti.
	 *
	 * @param mixed $value Valore.
	 * @return float|null
	 */
	private static function percent( $value ): ?float {
		$number = self::number( $value );

		return null !== $number && abs( $number ) < 1000 ? $number : null;
	}

	/**
	 * Numero finito entro i limiti di `DECIMAL(14,4)`, `null` altrimenti.
	 *
	 * @param mixed $value Valore.
	 * @return float|null
	 */
	private static function number( $value ): ?float {
		if ( ! is_numeric( $value ) ) {
			return null;
		}

		$number = (float) $value;

		return is_finite( $number ) && abs( $number ) < 1e10 ? round( $number, 4 ) : null;
	}
}
