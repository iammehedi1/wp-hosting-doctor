<?php
namespace HostingDoctor;

final class Report {
	/** Bump major on breaking JSON changes, minor on added fields. */
	public const SCHEMA_VERSION = '2.0.0';
	public const TOOL_VERSION   = '0.2.1';

	/** Nagios plugin convention, so the command drops into existing monitoring. */
	public const EXIT_CODES = array( Finding::OK => 0, Finding::WARN => 1, Finding::FAIL => 2, Finding::UNAVAILABLE => 3 );

	private const STATUS_RANK   = array( Finding::FAIL => 3, Finding::WARN => 2, Finding::UNAVAILABLE => 1, Finding::OK => 0, Finding::SKIP => 0 );
	private const SEVERITY_RANK = array( 'critical' => 5, 'high' => 4, 'medium' => 3, 'low' => 2, 'unknown' => 1, 'none' => 0 );

	/**
	 * @param list<Finding>        $findings
	 * @param array<string,string> $groups      check id => group
	 * @param array<string,mixed>  $environment
	 * @return array<string,mixed>
	 */
	public static function build( array $findings, string $generatedAt, array $groups = array(), array $environment = array() ): array {
		$counts  = array( Finding::OK => 0, Finding::WARN => 0, Finding::FAIL => 0, Finding::UNAVAILABLE => 0, Finding::SKIP => 0 );
		$overall = Finding::OK;
		foreach ( $findings as $f ) {
			++$counts[ $f->status ];
			if ( self::STATUS_RANK[ $f->status ] > self::STATUS_RANK[ $overall ] ) {
				$overall = $f->status;
			}
		}

		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'tool'           => 'wp-hosting-doctor',
			'tool_version'   => self::TOOL_VERSION,
			'generated_at'   => $generatedAt,
			'read_only'      => true,
			'environment'    => $environment,
			'overall_status' => $overall,
			'exit_code'      => self::EXIT_CODES[ $overall ],
			'counts'         => $counts,
			'findings'       => array_map( static function ( Finding $f ) use ( $groups ) {
				return $f->toArray( $groups[ $f->id ] ?? '' );
			}, $findings ),
		);
	}

	/** @param array<string,mixed> $report */
	public static function toJson( array $report ): string {
		return json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ) . "\n";
	}

	/**
	 * Findings worst first: severity, then status, then report order.
	 *
	 * @param array<string,mixed> $report
	 * @return list<array<string,mixed>>
	 */
	public static function ranked( array $report ): array {
		$rows = $report['findings'];
		$pos  = array_flip( array_column( $rows, 'id' ) );
		usort( $rows, static function ( $a, $b ) use ( $pos ) {
			return array( self::SEVERITY_RANK[ $b['severity'] ], self::STATUS_RANK[ $b['status'] ], $pos[ $a['id'] ] )
				<=> array( self::SEVERITY_RANK[ $a['severity'] ], self::STATUS_RANK[ $a['status'] ], $pos[ $b['id'] ] );
		} );
		return $rows;
	}

	/**
	 * Terminal output: one summary row per check, then evidence and next check for every finding
	 * that is not ok or skipped.
	 *
	 * @param array<string,mixed> $report
	 */
	public static function toTable( array $report, int $width = 100 ): string {
		$width = max( 60, $width );
		$c     = $report['counts'];
		$out   = array();
		$out[] = sprintf( 'WP Hosting Doctor %s (read-only, schema %s)', $report['tool_version'], $report['schema_version'] );
		$env   = array_filter( (array) ( $report['environment'] ?? array() ), static function ( $v ) {
			return null !== $v && '' !== $v && false !== $v;
		} );
		if ( $env ) {
			$out[] = implode( '  ', array_map( static function ( $k, $v ) {
				return $k . ' ' . ( true === $v ? 'yes' : $v );
			}, array_keys( $env ), $env ) );
		}
		$out[] = sprintf( 'Overall: %s (exit %d)   fail %d  warn %d  unavailable %d  ok %d  skipped %d',
			strtoupper( $report['overall_status'] ), $report['exit_code'], $c['fail'], $c['warn'], $c['unavailable'], $c['ok'], $c['skip'] );
		$out[] = '';

		$rows = self::ranked( $report );
		$idW  = max( 5, ...array_map( 'strlen', array_merge( array( '' ), array_column( $rows, 'id' ) ) ) );
		$head = sprintf( '%-8s  %-11s  %-' . $idW . 's  ', 'SEVERITY', 'STATUS', 'CHECK' );
		$sumW = max( 20, $width - strlen( $head ) );
		$out[] = $head . 'SUMMARY';
		foreach ( $rows as $f ) {
			$lines = explode( "\n", self::wrap( $f['summary'], $sumW, "\n" ) );
			$out[] = sprintf( '%-8s  %-11s  %-' . $idW . 's  %s', 'none' === $f['severity'] ? '-' : $f['severity'], $f['status'], $f['id'], array_shift( $lines ) );
			foreach ( $lines as $l ) {
				$out[] = str_repeat( ' ', strlen( $head ) ) . $l;
			}
		}

		foreach ( $rows as $f ) {
			if ( in_array( $f['status'], array( Finding::OK, Finding::SKIP ), true ) ) {
				continue;
			}
			$out[] = '';
			$out[] = sprintf( '[%s] %s (%s, %s)', strtoupper( $f['status'] ), $f['title'], $f['id'], $f['severity'] );
			foreach ( $f['evidence'] as $key => $value ) {
				if ( 'notes' === $key ) {
					continue;
				}
				foreach ( self::evidenceLines( (string) $key, $value, $width ) as $l ) {
					$out[] = $l;
				}
			}
			$thr = ! $f['thresholds'] ? 'none' : implode( '; ', array_map( static function ( $k, $v ) {
				return "$k $v";
			}, array_keys( $f['thresholds'] ), $f['thresholds'] ) );
			foreach ( array( 'thresholds: ' . $thr, 'next: ' . $f['next_check'] ) as $para ) {
				foreach ( explode( "\n", self::wrap( $para, $width - 8, "\n" ) ) as $i => $l ) {
					$out[] = ( 0 === $i ? '  ' : '        ' ) . $l;
				}
			}
		}
		return implode( "\n", $out ) . "\n";
	}

	/**
	 * @param mixed $value
	 * @return list<string>
	 */
	private static function evidenceLines( string $key, $value, int $width ): array {
		if ( is_array( $value ) && $value && self::isTable( $value ) ) {
			$cols  = array_map( 'strval', array_keys( $value[0] ) );
			$cells = array( $cols );
			foreach ( $value as $row ) {
				$cells[] = array_map( static function ( $c ) use ( $row ) {
					return self::scalar( $row[ $c ] ?? null );
				}, $cols );
			}
			$w = array();
			foreach ( $cols as $i => $unused ) {
				$w[ $i ] = min( 48, max( array_map( static function ( $r ) use ( $i ) {
					return self::charLen( $r[ $i ] );
				}, $cells ) ) );
			}
			$lines = array( '  ' . $key . ':' );
			foreach ( $cells as $r ) {
				$line = '    ';
				foreach ( $r as $i => $cell ) {
					$len = self::charLen( $cell );
					if ( $len > $w[ $i ] ) {
						$cell = self::truncate( $cell, max( 0, $w[ $i ] - 1 ) ) . '~';
						$len  = self::charLen( $cell );
					}
					$line .= $cell . str_repeat( ' ', max( 0, $w[ $i ] - $len + 2 ) );
				}
				$lines[] = rtrim( $line );
			}
			return $lines;
		}
		return explode( "\n", self::wrap( '  ' . $key . ': ' . self::scalar( $value ), $width - 6, "\n      " ) );
	}

	/** @return list<string>|null */
	private static function chars( string $s ): ?array {
		$chars = preg_split( '//u', $s, -1, PREG_SPLIT_NO_EMPTY );
		return false === $chars ? null : $chars;
	}

	private static function charLen( string $s ): int {
		$chars = self::chars( $s );
		return null === $chars ? strlen( $s ) : count( $chars );
	}

	private static function truncate( string $s, int $length ): string {
		$chars = self::chars( $s );
		if ( null === $chars ) {
			return substr( $s, 0, max( 0, $length ) );
		}
		return implode( '', array_slice( $chars, 0, max( 0, $length ) ) );
	}

	/**
	 * UTF-8 safe wordwrap substitute for cut=true, matching PHP's wordwrap behaviour but counting
	 * characters instead of bytes.
	 */
	private static function wrap( string $text, int $width, string $break = "\n" ): string {
		$width = max( 1, $width );
		$out   = array();
		foreach ( explode( "\n", $text ) as $paragraph ) {
			$chars = self::chars( $paragraph );
			if ( null === $chars ) {
				$out[] = wordwrap( $paragraph, $width, $break, true );
				continue;
			}
			$segments = array();
			$current  = array();
			foreach ( $chars as $ch ) {
				if ( count( $current ) + 1 > $width ) {
					if ( ' ' === $ch ) {
						$segments[] = implode( '', $current );
						$current    = array();
						continue;
					}
					$space = -1;
					for ( $j = count( $current ) - 1; $j >= 0; $j-- ) {
						if ( ' ' === $current[ $j ] ) {
							$space = $j;
							break;
						}
					}
					if ( $space >= 0 ) {
						$segments[] = implode( '', array_slice( $current, 0, $space ) );
						$current    = array_slice( $current, $space + 1 );
					} else {
						$segments[] = implode( '', $current );
						$current    = array();
					}
				}
				$current[] = $ch;
			}
			if ( array() !== $current || array() === $segments ) {
				$segments[] = implode( '', $current );
			}
			$out[] = implode( $break, $segments );
		}
		return implode( "\n", $out );
	}

	/** @param array<mixed> $v */
	private static function isTable( array $v ): bool {
		if ( array_keys( $v ) !== range( 0, count( $v ) - 1 ) ) {
			return false;
		}
		foreach ( $v as $row ) {
			if ( ! is_array( $row ) || array_keys( $row ) !== array_keys( $v[0] ) ) {
				return false;
			}
		}
		return true;
	}

	/** @param mixed $value */
	public static function scalar( $value ): string {
		if ( null === $value ) {
			return 'n/a';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_int( $value ) ) {
			return number_format( $value, 0, '.', '' );
		}
		if ( is_array( $value ) ) {
			if ( array() === $value ) {
				return 'none';
			}
			if ( array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
				return implode( ', ', array_map( array( self::class, 'scalar' ), $value ) );
			}
			return implode( ', ', array_map( static function ( $k, $v ) {
				return $k . '=' . self::scalar( $v );
			}, array_keys( $value ), $value ) );
		}
		return (string) $value;
	}

	/**
	 * Markdown for tickets and runbooks: summary table, then every finding with its evidence.
	 *
	 * @param array<string,mixed> $report
	 */
	public static function toMarkdown( array $report ): string {
		$md   = array();
		$md[] = '# WP Hosting Doctor report';
		$md[] = '';
		$md[] = sprintf( '**Overall: %s** (exit %d). Generated %s by wp-hosting-doctor %s, schema %s, read-only.', strtoupper( $report['overall_status'] ), $report['exit_code'], $report['generated_at'], $report['tool_version'], $report['schema_version'] );
		$env  = array_filter( (array) ( $report['environment'] ?? array() ), static function ( $v ) {
			return null !== $v;
		} );
		if ( $env ) {
			$md[] = '';
			$md[] = implode( ' · ', array_map( static function ( $k, $v ) {
				return $k . ' `' . self::scalar( $v ) . '`';
			}, array_keys( $env ), $env ) );
		}
		$md[] = '';
		$md[] = '| Severity | Status | Check | Summary |';
		$md[] = '|---|---|---|---|';
		$rows = self::ranked( $report );
		foreach ( $rows as $f ) {
			$md[] = sprintf( '| %s | %s | [`%s`](#%s) | %s |', $f['severity'], $f['status'], $f['id'], str_replace( '_', '-', $f['id'] ), self::cell( $f['summary'] ) );
		}
		foreach ( $rows as $f ) {
			if ( Finding::SKIP === $f['status'] ) {
				continue;
			}
			$md[] = '';
			$md[] = sprintf( '<a id="%s"></a>', str_replace( '_', '-', $f['id'] ) );
			$md[] = sprintf( '## %s (`%s`): %s', $f['title'], $f['id'], $f['status'] );
			$md[] = '';
			$md[] = $f['summary'];
			$md[] = '';
			$md[] = '| Evidence | Value |';
			$md[] = '|---|---|';
			foreach ( $f['evidence'] as $k => $v ) {
				if ( is_array( $v ) && $v && self::isTable( $v ) ) {
					$v = implode( '<br>', array_map( static function ( $row ) {
						return self::scalar( $row );
					}, $v ) );
				} else {
					$v = self::scalar( $v );
				}
				$md[] = sprintf( '| `%s` | %s |', $k, self::cell( $v ) );
			}
			$md[] = '';
			$md[] = '**Thresholds:** ' . self::cell( implode( '; ', array_map( static function ( $k, $v ) {
				return "$k $v";
			}, array_keys( $f['thresholds'] ), $f['thresholds'] ) ) );
			$md[] = '';
			$md[] = '**Next check:** ' . $f['next_check'];
		}
		return implode( "\n", $md ) . "\n";
	}

	private static function cell( string $s ): string {
		return str_replace( array( '|', "\n" ), array( '\\|', ' ' ), $s );
	}
}
