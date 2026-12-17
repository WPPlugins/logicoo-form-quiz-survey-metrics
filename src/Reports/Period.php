<?php
/**
 * Periodo del report.
 *
 * @package LogicooFormQuizSurveyMetrics
 */

namespace LogicooFormQuizSurveyMetrics\Reports;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Periodo di un report (docs/ARCHITECTURE.md §5.1, QM-014): giorni interi nel fuso del sito, oggi compreso, convertiti
 * in limiti UTC `[start, end)`. Logica pura: fuso e "adesso" arrivano da fuori.
 */
final class Period {

	/**
	 * Periodi predefiniti e i loro giorni (`all` e `custom` a parte).
	 */
	public const PRESETS = array(
		'7d'  => 7,
		'30d' => 30,
		'90d' => 90,
		'12m' => 365,
	);

	/**
	 * Periodo di partenza.
	 */
	public const DEFAULT_KEY = 'all';

	/**
	 * Chiave (`7d`, `30d`, `90d`, `12m`, `all`, `custom`).
	 *
	 * @var string
	 */
	public $key;

	/**
	 * Primo giorno locale (`Y-m-d`), vuoto per `all`.
	 *
	 * @var string
	 */
	public $from;

	/**
	 * Ultimo giorno locale compreso (`Y-m-d`), vuoto per `all`.
	 *
	 * @var string
	 */
	public $to;

	/**
	 * Inizio UTC compreso (`Y-m-d H:i:s`), vuoto per `all`.
	 *
	 * @var string
	 */
	public $start;

	/**
	 * Fine UTC esclusa (`Y-m-d H:i:s`), vuota per `all`.
	 *
	 * @var string
	 */
	public $end;

	/**
	 * Costruttore.
	 *
	 * @param string $key   Chiave.
	 * @param string $from  Primo giorno locale.
	 * @param string $to    Ultimo giorno locale.
	 * @param string $start Inizio UTC.
	 * @param string $end   Fine UTC.
	 */
	private function __construct( string $key, string $from, string $to, string $start, string $end ) {
		$this->key   = $key;
		$this->from  = $from;
		$this->to    = $to;
		$this->start = $start;
		$this->end   = $end;
	}

	/**
	 * Periodo da parametri già ripuliti (`period`, `from`, `to`); un valore non valido torna al default.
	 *
	 * @param string             $key  Chiave richiesta.
	 * @param string             $from Primo giorno (`custom`).
	 * @param string             $to   Ultimo giorno (`custom`).
	 * @param \DateTimeZone      $zone Fuso del sito.
	 * @param \DateTimeImmutable $now  Adesso.
	 * @return self
	 */
	public static function from_request( string $key, string $from, string $to, \DateTimeZone $zone, \DateTimeImmutable $now ): self {
		$today = $now->setTimezone( $zone )->format( 'Y-m-d' );

		if ( isset( self::PRESETS[ $key ] ) ) {
			$first = self::day( $today, $zone )->modify( '-' . ( self::PRESETS[ $key ] - 1 ) . ' days' )->format( 'Y-m-d' );

			return self::between( $key, $first, $today, $zone );
		}

		if ( 'custom' === $key && self::valid_day( $from ) && self::valid_day( $to ) ) {
			if ( $from > $to ) {
				list( $from, $to ) = array( $to, $from );
			}

			return self::between( 'custom', $from, $to, $zone );
		}

		return new self( 'all', '', '', '', '' );
	}

	/**
	 * Periodo precedente della stessa durata in giorni, subito prima; `null` per `all`.
	 *
	 * @param \DateTimeZone $zone Fuso del sito.
	 * @return self|null
	 */
	public function previous( \DateTimeZone $zone ): ?self {
		if ( '' === $this->from ) {
			return null;
		}

		$days  = $this->days();
		$first = self::day( $this->from, $zone )->modify( '-' . $days . ' days' )->format( 'Y-m-d' );
		$last  = self::day( $this->from, $zone )->modify( '-1 day' )->format( 'Y-m-d' );

		return self::between( $this->key, $first, $last, $zone );
	}

	/**
	 * Giorni del periodo (0 per `all`).
	 *
	 * @return int
	 */
	public function days(): int {
		if ( '' === $this->from ) {
			return 0;
		}

		return (int) ( new \DateTimeImmutable( $this->from, new \DateTimeZone( 'UTC' ) ) )->diff( new \DateTimeImmutable( $this->to, new \DateTimeZone( 'UTC' ) ) )->days + 1;
	}

	/**
	 * Tutto il tempo?
	 *
	 * @return bool
	 */
	public function is_all(): bool {
		return '' === $this->start;
	}

	/**
	 * Forma per la cache e per l'interfaccia.
	 *
	 * @return array{key: string, from: string, to: string, start: string, end: string}
	 */
	public function to_array(): array {
		return array(
			'key'   => $this->key,
			'from'  => $this->from,
			'to'    => $this->to,
			'start' => $this->start,
			'end'   => $this->end,
		);
	}

	/**
	 * Giorno `Y-m-d` valido?
	 *
	 * @param string $day Valore.
	 * @return bool
	 */
	public static function valid_day( string $day ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) && (int) $m[1] >= 1970;
	}

	/**
	 * Periodo fra due giorni locali compresi.
	 *
	 * @param string        $key   Chiave.
	 * @param string        $first Primo giorno.
	 * @param string        $last  Ultimo giorno.
	 * @param \DateTimeZone $zone  Fuso del sito.
	 * @return self
	 */
	private static function between( string $key, string $first, string $last, \DateTimeZone $zone ): self {
		$utc   = new \DateTimeZone( 'UTC' );
		$start = self::day( $first, $zone )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		$end   = self::day( $last, $zone )->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );

		return new self( $key, $first, $last, $start, $end );
	}

	/**
	 * Mezzanotte locale di un giorno.
	 *
	 * @param string        $day  Giorno `Y-m-d`.
	 * @param \DateTimeZone $zone Fuso.
	 * @return \DateTimeImmutable
	 */
	private static function day( string $day, \DateTimeZone $zone ): \DateTimeImmutable {
		return new \DateTimeImmutable( $day . ' 00:00:00', $zone );
	}
}
