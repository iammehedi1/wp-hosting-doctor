<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Finding;

/**
 * home and siteurl: scheme and host agreement, constants that mask the database, HTTPS state.
 */
final class SiteUrlCheck {
	/**
	 * @param array{
	 *   home_option: string|null,
	 *   siteurl_option: string|null,
	 *   WP_HOME: string|null,
	 *   WP_SITEURL: string|null,
	 *   FORCE_SSL_ADMIN: bool,
	 *   https_detection_errors: list<string>,
	 *   environment: string
	 * } $in
	 */
	public static function evaluate( array $in ): Finding {
		$thresholds = array(
			'fail' => 'home is https but siteurl is http, or home and siteurl are on different hosts',
			'warn' => 'siteurl https but home http; production site entirely on http; a wp-config constant differs from the stored option; a trailing slash; HTTPS detection errors',
		);
		$home    = $in['WP_HOME'] ?? $in['home_option'];
		$siteurl = $in['WP_SITEURL'] ?? $in['siteurl_option'];

		$evidence = array(
			'home'                   => $home,
			'siteurl'                => $siteurl,
			'home_from'              => null !== $in['WP_HOME'] ? 'WP_HOME constant' : 'database option',
			'siteurl_from'           => null !== $in['WP_SITEURL'] ? 'WP_SITEURL constant' : 'database option',
			'FORCE_SSL_ADMIN'        => $in['FORCE_SSL_ADMIN'],
			'https_detection_errors' => $in['https_detection_errors'],
			'notes'                  => array(),
		);

		if ( null === $home || null === $siteurl ) {
			return new Finding( 'site_urls', 'Site URLs and HTTPS', Finding::UNAVAILABLE, 'Could not read home or siteurl.', $evidence, $thresholds,
				'Run `wp option get home` and `wp option get siteurl`.', Finding::IMPACT_HIGH );
		}

		$h      = parse_url( $home );
		$s      = parse_url( $siteurl );
		$status = Finding::OK;
		$notes  = array();
		$hs     = strtolower( (string) ( $h['scheme'] ?? '' ) );
		$ss     = strtolower( (string) ( $s['scheme'] ?? '' ) );
		$hh     = strtolower( (string) ( $h['host'] ?? '' ) );
		$sh     = strtolower( (string) ( $s['host'] ?? '' ) );

		if ( 'https' === $hs && 'http' === $ss ) {
			$status  = Finding::FAIL;
			$notes[] = 'home is https but siteurl is http: wp-admin, login and core assets are linked over http, causing mixed content and redirect loops behind an HTTPS proxy.';
		} elseif ( 'http' === $hs && 'https' === $ss ) {
			$status  = Finding::WARN;
			$notes[] = 'siteurl is https but home is http: the front end is still linked over http.';
		} elseif ( 'http' === $hs && 'http' === $ss && 'production' === $in['environment'] ) {
			$status  = Finding::WARN;
			$notes[] = 'Both URLs use http. Browsers mark the site "Not secure" and login cookies travel in clear text.';
		}
		if ( '' !== $hh && '' !== $sh && $hh !== $sh ) {
			$status  = Finding::FAIL;
			$notes[] = sprintf( 'home host "%s" differs from siteurl host "%s" (www vs apex?): auth cookies are set for one host, so logins loop.', $hh, $sh );
		}
		foreach ( array( 'home' => array( $in['WP_HOME'], $in['home_option'] ), 'siteurl' => array( $in['WP_SITEURL'], $in['siteurl_option'] ) ) as $name => $pair ) {
			if ( null !== $pair[0] && null !== $pair[1] && rtrim( $pair[0], '/' ) !== rtrim( $pair[1], '/' ) ) {
				$status  = Finding::worse( $status, Finding::WARN );
				$notes[] = sprintf( 'The %s constant overrides a different stored %s option (%s). Removing the constant later would switch the site to the old URL.', 'home' === $name ? 'WP_HOME' : 'WP_SITEURL', $name, $pair[1] );
			}
		}
		foreach ( array( 'home' => $home, 'siteurl' => $siteurl ) as $name => $url ) {
			if ( '/' === substr( $url, -1 ) ) {
				$status  = Finding::worse( $status, Finding::WARN );
				$notes[] = sprintf( '%s ends with a slash; WordPress expects none and some links get a double slash.', $name );
			}
		}
		if ( $in['https_detection_errors'] ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( 'WordPress\'s own HTTPS check recorded: %s.', implode( ', ', $in['https_detection_errors'] ) );
		}
		$evidence['notes'] = $notes;

		$summary = sprintf( 'home %s, siteurl %s.', $home, $siteurl ) . ( $notes ? ' ' . implode( ' ', $notes ) : '' );
		$next    = Finding::OK === $status
			? 'No action needed.'
			: 'Make both URLs the same canonical https origin. Preview with `wp search-replace http://old https://new --dry-run --report-changed-only`, update home and siteurl (or the constants) together, and confirm the proxy passes X-Forwarded-Proto so is_ssl() is true.';

		return new Finding( 'site_urls', 'Site URLs and HTTPS', $status, $summary, $evidence, $thresholds, $next, Finding::IMPACT_HIGH );
	}
}
