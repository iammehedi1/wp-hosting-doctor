<?php
// php site/build.php <capture-dir> <out-dir>
// Renders the annotated sample run from the CI fixture capture of the same commit.
// Refuses to build without a real capture so Pages never shows invented output.

[ , $capture, $out ] = $argv + array( null, null, null );
if ( ! $capture || ! $out ) {
	fwrite( STDERR, "usage: php site/build.php <capture-dir> <out-dir>\n" );
	exit( 2 );
}

$read = static function ( string $name, bool $required = true ) use ( $capture ): string {
	$path = "$capture/$name";
	if ( ! is_file( $path ) ) {
		if ( $required ) {
			fwrite( STDERR, "missing capture file: $path\n" );
			exit( 1 );
		}
		return '';
	}
	return (string) file_get_contents( $path );
};

$json       = $read( 'doctor.json' );
$text       = $read( 'doctor.txt' );
$before     = trim( $read( 'checksum-before.txt' ) );
$after      = trim( $read( 'checksum-after.txt' ) );
$unchanged  = 'unchanged' === trim( $read( 'fixture-unchanged.txt' ) ) && $before === $after;
$assertions = trim( $read( 'assertions.txt', false ) );
$wpVersion  = trim( $read( 'wordpress-version.txt', false ) );
$report     = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );

$sha    = getenv( 'COMMIT_SHA' ) ?: 'local';
$runUrl = getenv( 'RUN_URL' ) ?: '';
$repo   = getenv( 'REPO_URL' ) ?: 'https://github.com/iammehedi1/wp-hosting-doctor';

$h = static fn( $v ): string => htmlspecialchars( (string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );

// Inline code in summaries and next checks is written with backticks.
$prose = static fn( string $s ): string => preg_replace( '/`([^`]+)`/', '<code>$1</code>', $h( $s ) );

$value = static function ( $v ) use ( $h ): string {
	if ( null === $v ) {
		return '<span class="na">unavailable</span>';
	}
	if ( is_bool( $v ) ) {
		return $v ? 'true' : 'false';
	}
	if ( is_int( $v ) ) {
		return number_format( $v );
	}
	if ( is_array( $v ) ) {
		if ( array() === $v ) {
			return '<span class="na">none</span>';
		}
		if ( array_is_list( $v ) && is_array( $v[0] ) ) {
			$cols = array_keys( $v[0] );
			$rows = '';
			foreach ( $v as $row ) {
				$rows .= '<tr>' . implode( '', array_map( static fn( $c ) => '<td>' . $h( is_int( $row[ $c ] ) ? number_format( $row[ $c ] ) : $row[ $c ] ) . '</td>', $cols ) ) . '</tr>';
			}
			return '<table class="sub"><thead><tr>' . implode( '', array_map( static fn( $c ) => '<th scope="col">' . $h( $c ) . '</th>', $cols ) ) . "</tr></thead><tbody>$rows</tbody></table>";
		}
		return implode( '<br>', array_map( $h, $v ) );
	}
	return $h( $v );
};

// What each check reads, and what the seeded fixture did to it. Static copy, keyed by finding id.
$notes = array(
	'autoload_size' => array(
		'reads' => 'One SELECT of COUNT and SUM(LENGTH(option_value)) over autoloaded rows, and the names of the five largest. The values are never selected.',
		'fixture' => 'The fixture seeded four autoloaded options of about 1 MB each (<code>hd_fixture_bloat_1</code> to <code>_4</code>) and one large option with autoload off. The four push the total past the 3 MiB fail line; the non-autoloaded one is correctly left out.',
	),
	'object_cache' => array(
		'reads' => 'wp_using_ext_object_cache(), whether wp-content/object-cache.php exists, and the class name of the cache object. It does not write a test key.',
		'fixture' => 'The CI fixture has no Redis or Memcached, so this is a warn. On a busy site that means every request rebuilds the options cache from the database, which is why autoload size matters more.',
	),
	'cron_overdue' => array(
		'reads' => 'The cron option through _get_cron_array(). Only hook names and timestamps are kept; event arguments are dropped before evaluation.',
		'fixture' => 'The fixture sets DISABLE_WP_CRON with no system cron and seeds three overdue events (30 minutes, 2 hours, and an hourly event started 3 days ago) plus one future event that is correctly ignored. The next check follows the DISABLE_WP_CRON flag.',
	),
	'memory_limits' => array(
		'reads' => 'ini_get(\'memory_limit\') after WordPress has booted, plus the WP_MEMORY_LIMIT and WP_MAX_MEMORY_LIMIT constants. No other wp-config values are read.',
		'fixture' => 'The fixture defines 256M and 512M and the CLI runs with memory_limit 256M, so this check passes. It is the control in this sample: not every finding is a problem.',
	),
);

$statusWord = array( 'ok' => 'OK', 'warn' => 'Warn', 'fail' => 'Fail', 'unavailable' => 'Unavailable' );

$findings = '';
foreach ( $report['findings'] as $f ) {
	$id       = $f['id'];
	$evidence = '';
	foreach ( $f['evidence'] as $k => $v ) {
		$evidence .= '<div class="row"><dt>' . $h( $k ) . '</dt><dd>' . $value( $v ) . '</dd></div>';
	}
	$thresholds = '';
	foreach ( $f['thresholds'] as $k => $v ) {
		$thresholds .= '<li><span class="tk">' . $h( $k ) . '</span> ' . $h( $v ) . '</li>';
	}
	$n         = $notes[ $id ] ?? array( 'reads' => '', 'fixture' => '' );
	$findings .= <<<HTML
<article class="finding" id="{$h( $id )}" aria-labelledby="{$h( $id )}-title">
  <div class="finding-main">
    <header class="finding-head">
      <span class="status status-{$h( $f['status'] )}">{$statusWord[ $f['status'] ]}</span>
      <h3 id="{$h( $id )}-title">{$h( $f['title'] )} <code class="fid">{$h( $id )}</code></h3>
    </header>
    <p class="summary">{$prose( $f['summary'] )}</p>
    <h4>Observed evidence</h4>
    <dl class="evidence">$evidence</dl>
    <h4>Thresholds</h4>
    <ul class="thresholds">$thresholds</ul>
    <h4>Next check</h4>
    <p class="next">{$prose( $f['next_check'] )}</p>
  </div>
  <aside class="note" aria-label="Annotation for {$h( $f['title'] )}">
    <p><strong>What it reads.</strong> {$h( $n['reads'] )}</p>
    <p><strong>In this run.</strong> {$n['fixture']}</p>
  </aside>
</article>

HTML;
}

$counts   = $report['counts'];
$shortSha = $h( substr( $sha, 0, 7 ) );
$runLink  = $runUrl ? '<a href="' . $h( $runUrl ) . '">CI run</a>' : 'local build';
$verdict  = $unchanged
	? '<p class="verdict verdict-ok">Fixture unchanged: checksums of every table and every option row match before and after the run.</p>'
	: '<p class="verdict verdict-fail">Checksum mismatch: the fixture changed during the run.</p>';
$assertBlock = '' === $assertions ? '' : '<details><summary>Fixture assertions (' . substr_count( $assertions, 'PASS ' ) . ' passed)</summary><pre class="code" tabindex="0"><code>' . $h( $assertions ) . '</code></pre></details>';

$html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>wp hosting doctor: annotated sample run</title>
<meta name="description" content="Annotated output of wp hosting doctor, a read-only WP-CLI command, captured from a disposable WordPress fixture in GitHub Actions.">
<link rel="preload" href="fonts/ibm-plex-sans-latin.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="style.css">
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
<header class="masthead">
  <div class="wrap">
    <p class="product"><a href="{$h( $repo )}">wp-hosting-doctor</a></p>
    <nav aria-label="Page sections">
      <a href="#findings">Findings</a>
      <a href="#raw">Raw output</a>
      <a href="#unchanged">Read-only proof</a>
      <a href="#install">Install</a>
      <a href="#statuses">Statuses</a>
    </nav>
  </div>
</header>
<main id="main" class="wrap">
  <h1>An annotated run of <code>wp hosting doctor</code></h1>
  <p class="lede">A read-only WP-CLI command that checks autoloaded option size, the persistent object cache, overdue cron events and PHP memory limits. Every finding shows what was observed, a status, and the next thing to check by hand.</p>

  <div class="provenance">
    <p><strong>Synthetic fixture.</strong> This output was captured in GitHub Actions from a disposable WordPress {$h( $wpVersion )} site with deliberately seeded bloat, then thrown away. Option and hook names starting with <code>hd_fixture_</code> are synthetic.</p>
    <dl class="meta">
      <div><dt>Commit</dt><dd><a href="{$h( $repo )}/commit/{$h( $sha )}"><code>{$shortSha}</code></a></dd></div>
      <div><dt>Source</dt><dd>{$runLink}</dd></div>
      <div><dt>Generated</dt><dd><code>{$h( $report['generated_at'] )}</code></dd></div>
      <div><dt>Schema</dt><dd><code>{$h( $report['schema_version'] )}</code></dd></div>
    </dl>
  </div>

  <section aria-labelledby="overall-title" class="overall">
    <h2 id="overall-title">Overall: <span class="status status-{$h( $report['overall_status'] )}">{$statusWord[ $report['overall_status'] ]}</span></h2>
    <p class="counts"><span>{$counts['fail']} fail</span><span>{$counts['warn']} warn</span><span>{$counts['ok']} ok</span><span>{$counts['unavailable']} unavailable</span></p>
    <p>The overall status is the worst finding. It is only OK when every check is OK, so missing evidence never reads as a clean bill of health.</p>
  </section>

  <section id="findings" aria-labelledby="findings-title">
    <h2 id="findings-title">Findings</h2>
    <p>Each card is one entry of <code>findings[]</code> in the JSON output, rendered as is. The notes beside it explain what the check reads and what the fixture seeded.</p>
$findings
  </section>

  <section id="raw" aria-labelledby="raw-title">
    <h2 id="raw-title">Raw output</h2>
    <p>The same run, unedited. Download the <a href="sample/doctor.txt">text output</a> or the <a href="sample/doctor.json">JSON output</a>.</p>
    <h3>Text: <code>wp hosting doctor</code></h3>
    <pre class="code soft" tabindex="0" aria-label="Text output"><code>{$h( $text )}</code></pre>
    <details>
      <summary>JSON: <code>wp hosting doctor --format=json</code></summary>
      <pre class="code" tabindex="0" aria-label="JSON output"><code>{$h( $json )}</code></pre>
    </details>
  </section>

  <section id="unchanged" aria-labelledby="unchanged-title">
    <h2 id="unchanged-title">Read-only proof</h2>
    <p>CI fingerprints the database with <code>CHECKSUM TABLE</code> on every table and a hash of every option row, runs the doctor twice (text and JSON), and fingerprints again. A control step first proves a plain WordPress boot does not change the fingerprint either.</p>
    $verdict
    <pre class="code soft" tabindex="0" aria-label="Checksums after the run"><code>{$h( $after )}</code></pre>
    $assertBlock
  </section>

  <section id="install" aria-labelledby="install-title">
    <h2 id="install-title">Install</h2>
    <p>Needs WP-CLI 2.x and PHP 8.1 or newer. For this release, run it only against a disposable local or CI WordPress.</p>
    <h3>From GitHub</h3>
    <pre class="code" tabindex="0"><code>wp package install https://github.com/iammehedi1/wp-hosting-doctor.git</code></pre>
    <h3>From a local checkout</h3>
    <pre class="code" tabindex="0"><code>git clone https://github.com/iammehedi1/wp-hosting-doctor.git
wp package install ./wp-hosting-doctor</code></pre>
    <h3>Run</h3>
    <pre class="code" tabindex="0"><code>wp hosting doctor
wp hosting doctor --format=json</code></pre>
    <p>Remove it with <code>wp package uninstall iammehedi1/wp-hosting-doctor</code>.</p>
  </section>

  <section id="statuses" aria-labelledby="statuses-title">
    <h2 id="statuses-title">Statuses and thresholds</h2>
    <dl class="legend">
      <div><dt><span class="status status-ok">OK</span></dt><dd>Evidence was read and is inside the heuristic threshold.</dd></div>
      <div><dt><span class="status status-warn">Warn</span></dt><dd>Worth a look. Often fine on small or low-traffic sites.</dd></div>
      <div><dt><span class="status status-fail">Fail</span></dt><dd>Past the line where hosting problems usually show up.</dd></div>
      <div><dt><span class="status status-unavailable">Unavailable</span></dt><dd>The evidence could not be read. This is not a pass; fix access and run again.</dd></div>
    </dl>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Thresholds">
    <table class="thresh">
      <thead><tr><th scope="col">Check</th><th scope="col">Warn</th><th scope="col">Fail</th></tr></thead>
      <tbody>
        <tr><th scope="row">Autoloaded options</th><td>&ge; 800 KiB total</td><td>&ge; 3 MiB total</td></tr>
        <tr><th scope="row">Object cache</th><td>No persistent cache, or drop-in present but unused</td><td>Never</td></tr>
        <tr><th scope="row">Overdue cron</th><td>Any event &ge; 15 min late</td><td>Oldest event &ge; 1 hour late</td></tr>
        <tr><th scope="row">PHP memory</th><td>&lt; 128 MiB, or WP constants inconsistent</td><td>&lt; 64 MiB</td></tr>
      </tbody>
    </table>
    </div>
    <p>These are heuristics, not limits. 800 KiB matches the WordPress Site Health default for autoloaded options. The memory values come from the CLI process; web requests can run with a different PHP-FPM pool.</p>
  </section>
</main>
<footer class="wrap foot">
  <p><a href="{$h( $repo )}">Source on GitHub</a> <a href="{$h( $repo )}/blob/main/docs/release-notes.md">Release notes</a> <a href="{$h( $repo )}/blob/main/LICENSE">MIT license</a></p>
  <p>Typeset in IBM Plex, under the SIL Open Font License.</p>
</footer>
</body>
</html>

HTML;

@mkdir( "$out/sample", 0777, true );
@mkdir( "$out/fonts", 0777, true );
file_put_contents( "$out/index.html", $html );
copy( __DIR__ . '/style.css', "$out/style.css" );
foreach ( glob( __DIR__ . '/fonts/*.woff2' ) as $font ) {
	copy( $font, "$out/fonts/" . basename( $font ) );
}
file_put_contents( "$out/sample/doctor.json", $json );
file_put_contents( "$out/sample/doctor.txt", $text );
echo "built $out/index.html from " . count( $report['findings'] ) . " findings\n";
