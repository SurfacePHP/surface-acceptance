<?php

declare(strict_types=1);

// The combined source archive has the SDK at its root. A live checkout has
// separate public worktrees and must never fall back to the developer SDK.
$generation = match (getenv('V1_RC')) {
    false, '3' => '3',
    '4' => '4',
    '5' => '5',
    '6', 'integration' => '6',
    '7' => '7',
    'stable' => 'stable',
    default => throw new RuntimeException('Choose V1_RC=3, 4, 5, 6, 7 or integration'),
};
$work = dirname(__DIR__, 2) . '/work';
$checkout = getenv('V1_RC') === 'integration' ? "$work/integration"
    : "$work/" . ($generation === '3' ? 'rc3-packaging' : "rc$generation");
if (!is_dir("$work/rc3-packaging") && !is_dir("$work/rc4") && !is_dir("$work/rc5")
    && !is_dir("$work/rc6") && !is_dir("$work/rc7") && !is_dir("$work/integration")) {
    $checkout = dirname(__DIR__, 4);
}
require_once "$checkout/scripts/rc-archive.php";
ensure(readJson(ROOT . '/scripts/component-versions.json')->sdk === ($generation === 'stable' ? '1.0.0' : "1.0.0-rc.$generation"), 'Wrong Lab SDK generation');

// An integration binary shares the compatibility number with the original
// candidate. Bind it to its own private rehearsal before invoking the CLI.
function labBuildIdentity(string $cli, string $catalog): ?string
{
    $marker = dirname($cli) . '/integration-commit';
    $manifest = dirname($catalog) . '/versions.json';
    $pins = is_file($manifest) ? readJson($manifest) : null;
    if (getenv('V1_RC') !== 'integration') {
        ensure(!file_exists($marker) && !is_link($marker) && ($pins->channel ?? null) !== 'integration',
            'Unexpected integration inputs');
        if (in_array(getenv('V1_RC'), ['7', 'stable'], true)) {
            $stable = getenv('V1_RC') === 'stable';
            ensure(($pins->channel ?? null) === ($stable ? 'stable' : 'prerelease') && ($pins->distributable ?? null) === false
                && $pins->sdk === ($stable ? '1.0.0' : '1.0.0-rc.7') && $pins->catalogSha256 === hash_file('sha256', "$catalog/catalog.json"),
                'Different candidate rehearsal');
            $sha = $pins->source->revision;
            ensure(trim(output(['git', '--no-replace-objects', 'rev-parse', 'HEAD', 'HEAD^{tree}'], ROOT))
                === "$sha\n{$pins->source->tree}", 'Different Lab checkout');
            return $sha;
        }
        return null;
    }
    ensure(is_file($marker) && !is_link($marker) && filesize($marker) === 41
        && preg_match('/^([a-f0-9]{40})\n$/D', file_get_contents($marker), $match), 'Missing integration identity');
    $sha = $match[1];
    ensure(($pins->channel ?? null) === 'integration' && ($pins->distributable ?? null) === false
        && ($pins->source->revision ?? null) === $sha && preg_match('/^[a-f0-9]{40}$/D', $pins->source->tree ?? '')
        && $pins->sdk === readJson(ROOT . '/scripts/component-versions.json')->sdk
        && $pins->catalogSha256 === hash_file('sha256', "$catalog/catalog.json"), 'Different private rehearsal');
    if (file_exists(ROOT . '/.git')) {
        ensure(trim(output(['git', '--no-replace-objects', 'rev-parse', 'HEAD', 'HEAD^{tree}'], ROOT))
            === "$sha\n{$pins->source->tree}", 'Different Lab checkout');
    }
    return $sha;
}
