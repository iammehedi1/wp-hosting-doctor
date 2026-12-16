<?php
namespace HostingDoctor;

/**
 * One check result. Evidence holds sizes, counts, names and flags only, never option values,
 * cron or action arguments, or log messages.
 */
final class Finding {
	public const OK          = 'ok';
	public const WARN        = 'warn';
	public const FAIL        = 'fail';
	public const UNAVAILABLE = 'unavailable';
	/** Not applicable on this site (for example Action Scheduler is not installed). Never affects the overall status. */
	public const SKIP = 'skip';

	public const IMPACT_HIGH   = 'high';
	public const IMPACT_MEDIUM = 'medium';
	public const IMPACT_LOW    = 'low';

	/** @var string */
	public $id;
	/** @var string */
	public $title;
	/** @var string */
	public $status;
	/** @var string */
	public $summary;
	/** @var array<string,mixed> */
	public $evidence;
	/** @var array<string,string> */
	public $thresholds;
	/** @var string */
	public $nextCheck;
	/** @var string What a fail would cost on a typical production site; feeds the severity matrix. */
	public $impact;

	/**
	 * @param array<string,mixed>  $evidence
	 * @param array<string,string> $thresholds
	 */
	public function __construct( string $id, string $title, string $status, string $summary, array $evidence, array $thresholds, string $nextCheck, string $impact = self::IMPACT_MEDIUM ) {
		$this->id         = $id;
		$this->title      = $title;
		$this->status     = $status;
		$this->summary    = $summary;
		$this->evidence   = $evidence;
		$this->thresholds = $thresholds;
		$this->nextCheck  = $nextCheck;
		$this->impact     = $impact;
	}

	/**
	 * Severity is derived, not chosen: status x impact. See README "Severity".
	 */
	public function severity(): string {
		$matrix = array(
			self::FAIL => array( self::IMPACT_HIGH => 'critical', self::IMPACT_MEDIUM => 'high', self::IMPACT_LOW => 'medium' ),
			self::WARN => array( self::IMPACT_HIGH => 'medium', self::IMPACT_MEDIUM => 'low', self::IMPACT_LOW => 'low' ),
		);
		if ( isset( $matrix[ $this->status ][ $this->impact ] ) ) {
			return $matrix[ $this->status ][ $this->impact ];
		}
		return self::UNAVAILABLE === $this->status ? 'unknown' : 'none';
	}

	/** @return array<string,mixed> */
	public function toArray( string $group = '' ): array {
		return array(
			'id'         => $this->id,
			'group'      => $group,
			'title'      => $this->title,
			'status'     => $this->status,
			'severity'   => $this->severity(),
			'impact'     => $this->impact,
			'summary'    => $this->summary,
			'evidence'   => $this->evidence,
			'thresholds' => $this->thresholds,
			'next_check' => $this->nextCheck,
		);
	}

	/**
	 * Worst status wins. Checks build their status from several rules with this.
	 */
	public static function worse( string $a, string $b ): string {
		$rank = array( self::SKIP => 0, self::OK => 1, self::UNAVAILABLE => 2, self::WARN => 3, self::FAIL => 4 );
		return $rank[ $b ] > $rank[ $a ] ? $b : $a;
	}
}
