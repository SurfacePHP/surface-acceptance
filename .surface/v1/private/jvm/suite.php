<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/probe.php';
require_once ROOT . '/tests/jvm-fixtures.php';

// Providers are inert Java fixtures. Never initialize a real account or billing service.
const JVM_CASES = ['cloud' => [10, 8], 'identity' => [17, 8], 'payments' => [18, 14], 'places' => [13, 10]];

function providerCallbacks(string $name, string $jar, string $host, string $source, string $work): void
{
    [$extra, $count] = JVM_CASES[$name];
    $class = ucfirst($name);
    $common = __DIR__ . '/common.java.txt';
    $fixtures = __DIR__ . "/$name.java.txt";
    $checks = __DIR__ . "/$class.java";
    $files = [$host, __DIR__ . '/CallbackChecks.java', $checks];
    foreach (PROBE_GROUPS[$name] as $slug) {
        $plugin = glob("$source/$slug/android/*.java");
        ensure($plugin !== [], "Missing Java sources: $slug");
        array_push($files, ...$plugin);
    }
    javaInputs([__FILE__, dirname(__DIR__) . '/probe.php', ROOT . '/tests/jvm-fixtures.php',
        $jar, $common, $fixtures, ...$files]);
    $imports = <<<'JAVA'
        import java.util.*;
        import java.util.function.Consumer;
        import android.app.*;
        import android.content.*;
        import android.net.Uri;
        import android.os.*;
        import com.google.android.gms.tasks.Task;
        JAVA;
    if ($name === 'identity') {
        $imports .= "\nimport androidx.credentials.*;\nimport androidx.credentials.exceptions.*;";
    }
    $stubs = javaFixtures($common, $work, $imports);
    ensure(count($stubs) === 12, 'Missing common Java fixtures');
    array_push($stubs, ...javaFixtures($fixtures, $work, $imports));
    ensure(count(array_unique($stubs)) === 12 + $extra, 'Missing or overlapping provider fixtures');
    javaTest(['javac', '-J-Xms8m', '-J-Xmx56m', '-J-XX:TieredStopAtLevel=1', '-J-XX:ReservedCodeCacheSize=16m',
        '-J-XX:ActiveProcessorCount=1', '-J-XX:+UseSerialGC', '--release', '8',
        '-classpath', $jar, '-d', $work, ...$files, ...$stubs], 45, $work);
    [$code, $stdout, $stderr] = testProcess(['java', '-Xms8m', '-Xmx48m', '-XX:TieredStopAtLevel=1',
        '-XX:ReservedCodeCacheSize=16m', '-XX:ActiveProcessorCount=1', '-XX:+UseSerialGC',
        '-ea', '-cp', $work . PATH_SEPARATOR . $jar, $class], 20, $work, check: false);
    echo $stdout;
    fwrite(STDERR, $stderr);
    preg_match_all('/scenario\("([^"]+)"/', file_get_contents($checks), $expected);
    preg_match_all('/^PASS (.+)$/m', $stdout, $actual);
    ensure($code === 0 && count(array_unique($expected[1])) === $count && $expected[1] === $actual[1]
        && preg_match('/^([1-9]\d*) calls, \1 completions, 0 failed scenarios$/m', $stdout),
        "Incomplete $class assertions");
}

umask(0077);
ensure(getenv('V1_SCOPE') && $argc >= 3, 'Run under guard with suite name and JSON JAR');
$name = array_splice($argv, 1, 1)[0];
$args = options(['source', 'host'], ['download']);
ensure(isset($args[0]) && ($name === 'all' || isset(JVM_CASES[$name])),
    'Use all|cloud|identity|payments|places ANDROID_JSON_JAR [--source DIR] [--host FILE]');
$jar = $args[0];
$work = temporary(sys_get_temp_dir(), 'surface-provider-');
try {
    if (isset($args['download']) && !file_exists($jar)) {
        run([PHP_BINARY, ROOT . '/scripts/rc-android-deps.php', '--android-json', "$work/deps"]);
        $input = "$work/deps/android-json.jar";
        ensure(hash_file('sha256', $input) === ANDROID_JSON_PIN, 'Invalid dependency');
        $stream = fopen($jar, 'xb');
        ensure(fwrite($stream, file_get_contents($input)) === filesize($input) && fclose($stream), 'Incomplete JSON jar');
    }
    ensure(is_file($jar) && !is_link($jar) && hash_file('sha256', $jar) === ANDROID_JSON_PIN, 'Expected pinned JSON JAR');
    if (isset($args['download'])) {
        run(['bash', ROOT . '/tests/loopback-only.sh', PHP_BINARY, __FILE__, $name,
            ...array_values(array_diff(array_slice($argv, 1), ['--download']))]);
        return;
    }
    isolatedProbe();
    $host = realpath($args['host'] ?? ROOT . '/platform/android/SurfacePlugin.java');
    $source = realpath($args['source'] ?? dirname(__DIR__, 3) . '/dev-plugins');
    ensure($host && $source, 'Missing SurfacePlugin.java or plugin source directory');
    foreach ($name === 'all' ? array_keys(JVM_CASES) : [$name] as $group) {
        providerCallbacks($group, realpath($jar), $host, $source, "$work/$group");
    }
} finally {
    removeTree($work);
}
