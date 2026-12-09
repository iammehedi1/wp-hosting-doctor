<?php
namespace HostingDoctor;

/**
 * One check result. Evidence holds sizes, counts, names and flags only, never option values.
 */
final class Finding {
	public const OK          = 'ok';
	public const WARN        = 'warn';
	public const FAIL        = 'fail';
	public const UNAVAILABLE = 'unavailable';

	/**
	 * @param array<string,mixed>  $evidence
	 * @param array<string,string> $thresholds
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $title,
		public readonly string $status,
		public readonly string $summary,
		public readonly array $evidence,
		public readonly array $thresholds,
		public readonly string $nextCheck,
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array {
		return array(
			'id'         => $this->id,
			'title'      => $this->title,
			'status'     => $this->status,
			'summary'    => $this->summary,
			'evidence'   => $this->evidence,
			'thresholds' => $this->thresholds,
			'next_check' => $this->nextCheck,
		);
	}
}
