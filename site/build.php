<?php
// php site/build.php <capture-dir> <out-dir>
// Builds the Pages report from the CI fixture captures of the same run: one
// <capture-dir>/fixture-<leg>/ directory per matrix leg. Refuses to build
// without real captures so the page never shows invented output.

[ , $capture, $out ] = $argv + array( null, null, null );
if ( ! $capture || ! $out ) {
	fwrite( STDERR, "usage: php site/build.php <capture-dir> <out-dir>\n" );
	exit( 2 );
}

$fail = static function ( string $msg ): void {
	fwrite( STDERR, "site/build.php: $msg\n" );
	exit( 1 );
};

$dirs = glob( rtrim( $capture, '/' ) . '/fixture-*', GLOB_ONLYDIR ) ?: array();
sort( $dirs );
if ( ! $dirs ) {
	$fail( "no fixture-* capture directories under $capture" );
}

// Each leg must carry the three report formats, the exit code, the assertions
// and the before/after checksums. A missing file is a broken run, not a gap to paper over.
$required = array( 'doctor.json', 'doctor.txt', 'doctor.md', 'exit-code.txt', 'assertions.txt', 'versions.txt', 'checksum-before.txt', 'checksum-after.txt' );
$legs     = array();
foreach ( $dirs as $dir ) {
	$id = substr( basename( $dir ), strlen( 'fixture-' ) );
	foreach ( $required as $file ) {
		if ( ! is_file( "$dir/$file" ) ) {
			$fail( "missing $dir/$file" );
		}
	}
	$report = json_decode( (string) file_get_contents( "$dir/doctor.json" ), true, 512, JSON_THROW_ON_ERROR );
	if ( 'wp-hosting-doctor' !== ( $report['tool'] ?? null ) || ! is_array( $report['findings'] ?? null ) ) {
		$fail( "$dir/doctor.json is not a wp-hosting-doctor report" );
	}
	$assertions = array_values( array_filter( array_map( 'trim', file( "$dir/assertions.txt" ) ?: array() ) ) );
	$passed     = count( preg_grep( '/^PASS /', $assertions ) );
	$failed     = count( preg_grep( '/^FAIL /', $assertions ) );
	if ( 0 === $passed || $failed > 0 ) {
		$fail( "$dir/assertions.txt has $passed passing and $failed failing assertions" );
	}
	$before = trim( (string) file_get_contents( "$dir/checksum-before.txt" ) );
	$after  = trim( (string) file_get_contents( "$dir/checksum-after.txt" ) );
	if ( '' === $before || $before !== $after ) {
		$fail( "$dir: database checksums differ before and after the doctor run" );
	}
	$tables = count( preg_grep( '/^\S+\.\S+\t/', explode( "\n", $before ) ) );

	$versions = array_map( 'trim', file( "$dir/versions.txt" ) ?: array() );
	$plugins  = array();
	foreach ( array_slice( $versions, 2 ) as $line ) {
		$cols = str_getcsv( $line, ',', '"', '' );
		if ( 3 === count( $cols ) ) {
			$plugins[] = array( 'name' => $cols[0], 'version' => $cols[1], 'status' => $cols[2] );
		}
	}

	$env   = $report['environment'] ?? array();
	$php   = preg_replace( '/^(\d+\.\d+).*/', '$1', (string) ( $env['php_cli'] ?? '' ) );
	$db    = (string) ( $env['database'] ?? '' );
	$dbTag = stripos( $db, 'mariadb' ) !== false ? 'MariaDB ' . preg_replace( '/^(\d+\.\d+).*/', '$1', $db ) : 'MySQL ' . preg_replace( '/^(\d+\.\d+).*/', '$1', $db );
	$label = sprintf( 'PHP %s · WP %s · %s', $php, $env['wordpress'] ?? '?', $dbTag );
	if ( str_contains( $id, 'redis' ) ) {
		$label .= ' · Redis';
	}

	$web = null;
	if ( is_file( "$dir/doctor-web.json" ) ) {
		$webReport = json_decode( (string) file_get_contents( "$dir/doctor-web.json" ), true );
		foreach ( $webReport['findings'] ?? array() as $f ) {
			if ( 'opcache' === ( $f['id'] ?? '' ) ) {
				$web = $f;
			}
		}
	}

	$legs[] = array(
		'id'           => $id,
		'label'        => $label,
		'short'        => 'PHP ' . $php,
		'exit_process' => (int) trim( (string) file_get_contents( "$dir/exit-code.txt" ) ),
		'assertions'   => $assertions,
		'passed'       => $passed,
		'tables'       => $tables,
		'plugins'      => $plugins,
		'web_opcache'  => $web,
		'report'       => $report,
	);

	@mkdir( "$out/captures/$id", 0755, true );
	foreach ( array( 'doctor.json', 'doctor.txt', 'doctor.md', 'assertions.txt', 'versions.txt', 'doctor-web.json' ) as $file ) {
		if ( is_file( "$dir/$file" ) ) {
			copy( "$dir/$file", "$out/captures/$id/$file" );
		}
	}
}

$sha    = getenv( 'COMMIT_SHA' ) ?: 'local';
$runUrl = getenv( 'RUN_URL' ) ?: '';
$repo   = getenv( 'REPO_URL' ) ?: 'https://github.com/iammehedi1/wp-hosting-doctor';

$data = array(
	'commit'  => $sha,
	'run_url' => $runUrl,
	'repo'    => $repo,
	'legs'    => $legs,
);

$h    = static fn( $v ): string => htmlspecialchars( (string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
$json = json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );

// Without JavaScript the page still shows each leg's terminal report.
$noscript = '';
foreach ( $legs as $leg ) {
	$noscript .= '<h2>' . $h( $leg['label'] ) . '</h2><pre class="raw">' . $h( file_get_contents( "$out/captures/{$leg['id']}/doctor.txt" ) ) . '</pre>';
}

$first   = $legs[0];
$version = $h( $first['report']['tool_version'] ?? '' );
$commit  = $h( substr( $sha, 0, 7 ) );

$html = <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>wp-hosting-doctor: sample report from CI</title>
<meta name="description" content="Read-only WP-CLI diagnosis of WordPress hosting problems. Real output from three seeded WordPress sites in CI, plus a local viewer for your own JSON report.">
<link rel="icon" href="favicon.svg" type="image/svg+xml">
<link rel="preload" href="fonts/barlow-400-latin.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="style.css">
</head>
<body>
<a class="skip" href="#report">Skip to the report</a>
<div class="sheet">
<header class="titleblock">
  <div class="tb-name">
    <h1>wp-hosting-doctor</h1>
    <p>A read-only <code>wp hosting doctor</code> command that finds hosting problems in WordPress: PHP end of life, OPcache, autoload bloat, cron and Action Scheduler backlogs, object cache, debug and URL mistakes. Each finding shows what it measured, the tolerance it was held to, and the next command to run.</p>
    <p class="tb-links"><a href="{$h( $repo )}">Source and install guide</a><a href="{$h( $repo )}/releases">Releases</a></p>
  </div>
  <dl class="tb-cells" id="tb">
    <div class="tb-cell tb-wide"><dt>Sheet</dt><dd id="tb-sheet">{$h( $first['label'] )}</dd></div>
    <div class="tb-cell"><dt>Overall</dt><dd id="tb-overall">…</dd></div>
    <div class="tb-cell"><dt>Data</dt><dd id="tb-data">Synthetic CI fixture</dd></div>
    <div class="tb-cell"><dt>Commit</dt><dd id="tb-commit"><a class="mono" href="{$h( $repo )}/commit/{$h( $sha )}">{$commit}</a></dd></div>
    <div class="tb-cell"><dt>CI run</dt><dd id="tb-run">…</dd></div>
    <div class="tb-cell"><dt>Generated</dt><dd id="tb-generated" class="mono">…</dd></div>
    <div class="tb-cell"><dt>Tool</dt><dd id="tb-tool" class="mono">{$version}</dd></div>
    <div class="tb-cell tb-wide"><dt>Read-only check</dt><dd id="tb-proof">…</dd></div>
  </dl>
</header>

<nav class="sheets" aria-label="Report source">
  <div role="tablist" id="sheet-tabs" aria-label="Report source"></div>
</nav>

<main id="report" tabindex="-1">
  <noscript><p class="note">The interactive report needs JavaScript. Here is the plain terminal output of each CI site.</p>{$noscript}</noscript>
  <div id="panel" role="tabpanel"></div>
</main>

<section class="howto" aria-labelledby="howto-h">
  <h2 id="howto-h">Run it on your own site</h2>
  <div class="howto-grid">
    <div>
      <p>Install the package once per server user, then run it from the WordPress root. It reads; it never writes to the database, files or cache backends.</p>
      <pre class="cmd"><code>wp package install https://github.com/iammehedi1/wp-hosting-doctor.git
wp hosting doctor
wp hosting doctor --format=json &gt; report.json</code></pre>
      <p>Exit codes follow the Nagios convention, so a monitor can alert on them: <code>0</code> ok, <code>1</code> warn, <code>2</code> fail, <code>3</code> unavailable, <code>4</code> usage error.</p>
    </div>
    <div>
      <h3>How this sample was made</h3>
      <ol class="steps">
        <li>CI installs WordPress on a throwaway database, then installs this package with <code>wp package install</code>.</li>
        <li>A seed script plants known problems: oversized autoloaded options, expired transients, a MyISAM table, overdue cron, failing and stuck Action Scheduler jobs, an http/https URL mismatch, debug display in production.</li>
        <li>The doctor runs in table, JSON and markdown. An assertion script checks that every planted problem was found and nothing private leaked.</li>
        <li>Every table is checksummed before and after the run. The page only builds if they match.</li>
      </ol>
    </div>
  </div>
</section>

<footer class="foot">
  <p>All data on this page comes from synthetic fixture sites on <code>example.test</code>. MIT licensed. <a href="{$h( $repo )}">github.com/iammehedi1/wp-hosting-doctor</a></p>
</footer>
</div>
<script type="application/json" id="hd-data">{$json}</script>
<script src="app.js" defer></script>
</body>
</html>
HTML;

@mkdir( "$out/fonts", 0755, true );
file_put_contents( "$out/index.html", $html );
foreach ( array( 'style.css', 'app.js', 'favicon.svg' ) as $file ) {
	copy( __DIR__ . "/$file", "$out/$file" );
}
foreach ( glob( __DIR__ . '/fonts/*' ) ?: array() as $font ) {
	copy( $font, "$out/fonts/" . basename( $font ) );
}
file_put_contents( "$out/.nojekyll", '' );
printf( "built %s with %d legs\n", "$out/index.html", count( $legs ) );
