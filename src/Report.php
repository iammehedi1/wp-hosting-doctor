<?php
namespace HostingDoctor;

final class Report {
	/** Bump major on breaking JSON changes, minor on added fields. */
	public const SCHEMA_VERSION = '1.0.0';
	public const TOOL_VERSION   = '0.1.0';

	/** Worst first. overall_status is "ok" only when every check is ok. */
	private const RANK = array( Finding::FAIL => 3, Finding::WARN => 2, Finding::UNAVAILABLE => 1, Finding::OK => 0 );

	/**
	 * @param list<Finding> $findings
	 * @return array<string,mixed>
	 */
	public static function build( array $findings, string $generatedAt ): array {
		$counts  = array( Finding::OK => 0, Finding::WARN => 0, Finding::FAIL => 0, Finding::UNAVAILABLE => 0 );
		$overall = Finding::OK;
		foreach ( $findings as $f ) {
			++$counts[ $f->status ];
			if ( self::RANK[ $f->status ] > self::RANK[ $overall ] ) {
				$overall = $f->status;
			}
		}

		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'tool'           => 'wp-hosting-doctor',
			'tool_version'   => self::TOOL_VERSION,
			'generated_at'   => $generatedAt,
			'read_only'      => true,
			'overall_status' => $overall,
			'counts'         => $counts,
			'findings'       => array_map( static fn( Finding $f ) => $f->toArray(), $findings ),
		);
	}

	public static function toJson( array $report ): string {
		return json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n";
	}

	public static function toText( array $report ): string {
		$out   = array();
		$out[] = sprintf( 'WP Hosting Doctor %s  (read-only, schema %s)', $report['tool_version'], $report['schema_version'] );
		$out[] = sprintf( 'Overall: %s   ok %d / warn %d / fail %d / unavailable %d',
			strtoupper( $report['overall_status'] ), $report['counts']['ok'], $report['counts']['warn'], $report['counts']['fail'], $report['counts']['unavailable'] );

		foreach ( $report['findings'] as $f ) {
			$out[] = '';
			$out[] = sprintf( '[%s] %s', strtoupper( $f['status'] ), $f['title'] );
			$out[] = '  ' . $f['summary'];
			$out[] = '  Evidence:';
			foreach ( $f['evidence'] as $key => $value ) {
				$out[] = sprintf( '    %s: %s', $key, self::scalar( $value ) );
			}
			$out[] = '  Thresholds: ' . implode( '; ', array_map( static fn( $k, $v ) => "$k $v", array_keys( $f['thresholds'] ), $f['thresholds'] ) );
			$out[] = '  Next check: ' . $f['next_check'];
		}
		return implode( "\n", $out ) . "\n";
	}

	private static function scalar( mixed $value ): string {
		if ( null === $value ) {
			return 'unavailable';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_array( $value ) ) {
			if ( array() === $value ) {
				return 'none';
			}
			return implode( ', ', array_map( static function ( $item ) {
				if ( ! is_array( $item ) ) {
					return (string) $item;
				}
				if ( isset( $item['option_name'] ) ) {
					return $item['option_name'] . ' (' . Bytes::human( $item['bytes'] ) . ')';
				}
				if ( isset( $item['hook'] ) ) {
					return $item['hook'] . ' (' . Bytes::duration( $item['late_seconds'] ) . ' late)';
				}
				return json_encode( $item );
			}, $value ) );
		}
		return (string) $value;
	}
}
