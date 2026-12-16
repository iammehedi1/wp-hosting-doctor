<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Bytes;
use HostingDoctor\Finding;

/**
 * Storage engines, collations, fragmentation and the largest tables, from information_schema.
 */
final class TableHealthCheck {
	/** Core tables (unprefixed). A non-InnoDB core table is a fail; a plugin table is a warn. */
	public const CORE = array( 'posts', 'postmeta', 'options', 'users', 'usermeta', 'comments', 'commentmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'links' );

	public const FRAG_MIN_BYTES = 104857600; // 100 MiB free inside one table
	public const FRAG_MIN_RATIO = 0.25;
	private const LISTED        = 8;

	/**
	 * @param list<array{name:string,engine:string|null,rows:int,data:int,index:int,free:int,collation:string|null,owner?:string}>|null $tables
	 *        Every BASE TABLE in the current schema.
	 * @param string $prefix $wpdb->base_prefix
	 */
	public static function evaluate( ?array $tables, string $prefix ): Finding {
		$thresholds = array(
			'fail' => 'a core WordPress table not on InnoDB',
			'warn' => 'any other WordPress table not on InnoDB; a collation other than utf8mb4; more than one collation; >= 100 MiB and >= 25% free space inside a table',
		);
		if ( null === $tables ) {
			return new Finding( 'table_health', 'Table engines and sizes', Finding::UNAVAILABLE, 'Could not read information_schema.TABLES for this database.', array( 'tables' => null ), $thresholds,
				'Check that the DB user can read information_schema (it normally can), e.g. `wp db query "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()"`.' );
		}

		$wp      = array();
		$foreign = 0;
		foreach ( $tables as $t ) {
			if ( 0 === strpos( $t['name'], $prefix ) ) {
				$wp[] = $t;
			} else {
				++$foreign;
			}
		}

		$status     = Finding::OK;
		$notes      = array();
		$legacy     = array();
		$collations = array();
		$frag       = array();
		$totalData  = 0;
		$totalIndex = 0;
		// With innodb_file_per_table=OFF every table reports the shared tablespace's free space; ignore it then.
		$frees      = array_unique( array_column( $wp, 'free' ) );
		$sharedFree = count( $wp ) > 3 && 1 === count( $frees ) && reset( $frees ) > 0;

		foreach ( $wp as $t ) {
			$totalData  += $t['data'];
			$totalIndex += $t['index'];
			$short       = substr( $t['name'], strlen( $prefix ) );
			// Multisite: wp_2_posts is a core table too.
			$bare        = (string) preg_replace( '/^\d+_/', '', $short );
			if ( null !== $t['engine'] && 'innodb' !== strtolower( $t['engine'] ) ) {
				$isCore   = in_array( $bare, self::CORE, true );
				$legacy[] = array( 'table' => $t['name'], 'engine' => $t['engine'], 'core' => $isCore );
				$status   = $isCore ? Finding::FAIL : Finding::worse( $status, Finding::WARN );
			}
			if ( null !== $t['collation'] ) {
				$collations[ $t['collation'] ] = ( $collations[ $t['collation'] ] ?? 0 ) + 1;
			}
			$size = $t['data'] + $t['index'];
			if ( ! $sharedFree && $t['free'] >= self::FRAG_MIN_BYTES && $size > 0 && $t['free'] / ( $size + $t['free'] ) >= self::FRAG_MIN_RATIO ) {
				$frag[] = array( 'table' => $t['name'], 'free' => Bytes::human( $t['free'] ), 'size' => Bytes::human( $size ) );
				$status = Finding::worse( $status, Finding::WARN );
			}
		}

		arsort( $collations );
		$nonUtf8mb4 = array_filter( array_keys( $collations ), static function ( $c ) {
			return 0 !== strpos( (string) $c, 'utf8mb4' );
		} );
		if ( $nonUtf8mb4 ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( 'Tables use %s: 4-byte characters (emoji, some CJK) cannot be stored there.', implode( ', ', $nonUtf8mb4 ) );
		}
		if ( count( $collations ) > 1 ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( '%d different collations: JOINs across them can fail with "Illegal mix of collations" or skip indexes.', count( $collations ) );
		}
		if ( $legacy ) {
			$notes[] = sprintf( '%d table(s) not on InnoDB. MyISAM locks the whole table on every write and has no crash recovery; one slow UPDATE blocks every read of that table.', count( $legacy ) );
		}
		if ( $frag ) {
			$notes[] = sprintf( '%d table(s) carry large free space (deleted rows not returned to the filesystem).', count( $frag ) );
		}
		if ( $foreign > 0 ) {
			$notes[] = sprintf( '%d table(s) in this schema do not use the "%s" prefix (another install or app shares the database).', $foreign, $prefix );
		}

		usort( $wp, static function ( $a, $b ) {
			return ( $b['data'] + $b['index'] ) <=> ( $a['data'] + $a['index'] );
		} );
		$largest = array();
		foreach ( array_slice( $wp, 0, self::LISTED ) as $t ) {
			$largest[] = array(
				'table'  => $t['name'],
				'owner'  => $t['owner'] ?? 'unknown',
				'engine' => $t['engine'],
				'rows'   => $t['rows'],
				'data'   => Bytes::human( $t['data'] ),
				'index'  => Bytes::human( $t['index'] ),
			);
		}

		$evidence = array(
			'wordpress_tables'   => count( $wp ),
			'other_tables'       => $foreign,
			'total_data'         => Bytes::human( $totalData ),
			'total_index'        => Bytes::human( $totalIndex ),
			'total_bytes'        => $totalData + $totalIndex,
			'non_innodb'         => $legacy,
			'collations'         => array_map( static function ( $c, $n ) {
				return array( 'collation' => $c, 'tables' => $n );
			}, array_keys( $collations ), array_values( $collations ) ),
			'fragmented'         => $frag,
			'shared_tablespace'  => $sharedFree,
			'largest_tables'     => $largest,
			'notes'              => $notes,
		);

		$summary = sprintf( '%d WordPress tables, %s data + %s index.', count( $wp ), Bytes::human( $totalData ), Bytes::human( $totalIndex ) );
		if ( $largest ) {
			$summary .= sprintf( ' Largest: %s (%s, %s).', $largest[0]['table'], $largest[0]['data'], $largest[0]['owner'] );
		}
		$summary .= $notes ? ' ' . implode( ' ', $notes ) : '';

		$next = Finding::OK === $status
			? 'No action needed. Row counts for InnoDB are estimates; use `wp db size --tables --human-readable` for a second view.'
			: 'Convert legacy tables during a quiet window after a backup: `ALTER TABLE <name> ENGINE=InnoDB;` (rebuilds the table, so it locks and needs free disk equal to its size). Convert collations with `ALTER TABLE <name> CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;` after checking index lengths. Reclaim free space with `OPTIMIZE TABLE` only when disk matters.';

		return new Finding( 'table_health', 'Table engines and sizes', $status, $summary, $evidence, $thresholds, $next, Finding::IMPACT_MEDIUM );
	}
}
