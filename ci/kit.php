<?php
declare(strict_types=1);

require 'scripts/rc-kit.php';
$base = 'SurfacePHP-plugins-integration-' . getenv('SDK_SHA') . '-linux-x64';
$entries = iterator_to_array(filesIn($argv[1]));
$rate = new RcStream();
$hashes = rcKitHashes($entries, $rate);
ensure(count($entries) === 46 && $hashes['catalog/catalog.json'] === getenv('CATALOG')
    && file_get_contents($entries['INTEGRATION-ONLY.txt']) === 'Test build ' . getenv('SDK_SHA') . ". Do not distribute or use for updates.\n",
    'Incomplete supplemental kit');
$entries['SHA256SUMS'] = new RcKitText(rcKitSums($hashes));
$work = getenv('RUNNER_TEMP');
rcKitStage("$work/kit.zip", $base, $entries, $rate);
$result = rcVerifyKit("$work/kit.zip", $base, $hashes, $rate);
checkSourceZip("$work/kit.zip");
rcUnpack("$work/kit.zip", "$work/replay", null, $rate);
$copy = iterator_to_array(filesIn("$work/replay/$base"));
ensure(count($copy) === 47 && is_executable($copy['with-catalog.sh']), 'Unusable supplemental kit');
rcKitStage("$work/rebuilt.zip", $base, $copy, $rate);
ensure($rate->digest("$work/rebuilt.zip") === $result['sha256'], 'Different supplemental replay');
writeJson("$argv[2]/report.json", $result);
echo "PASS 47 kit files, identical offline replay\n";
