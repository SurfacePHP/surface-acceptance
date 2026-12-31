<?php
declare(strict_types=1);

require 'upstream/scripts/cli.php';
require '.surface/v1/private/mobile-services.php';
$package = "  Package [dev.surfacephp.cloud] (abc123):\n";
$user = "    User 0: installed=true\n      runtime permissions:\n";
$denied = 'android.permission.POST_NOTIFICATIONS: granted=false, flags=[ USER_SET]';
$allowed = 'android.permission.POST_NOTIFICATIONS: granted=true, flags=[ USER_SET|USER_SENSITIVE_WHEN_GRANTED]';
foreach ([$denied, $allowed] as $i => $line) {
    $dump = "Packages:\n$package$user        $line\n";
    foreach ([$dump, "Domain verification status:\n    User 0:\n$dump\nOther:\n    User 0:\n",
        str_replace("\n", "\r\n", $dump)] as $valid) {
        ensure(cloudPermissionLine($valid, (bool) $i) === $line, 'Missing permission');
    }
    foreach ([$dump . "  $line\n", $dump . $package, $dump . $user, $dump . $dump, "Packages:\n$package$user",
        str_replace('cloud', 'other', $dump), str_replace('User 0', 'User 10', $dump),
        str_replace('granted=', 'granted=x', $dump), str_replace($line, $i ? $denied : $allowed, $dump)] as $bad) {
        try {
            cloudPermissionLine($bad, (bool) $i);
        } catch (RuntimeException) {
            continue;
        }
        throw new LogicException('Accepted invalid permission dump');
    }
}
echo "PASS 6 permission dumps, rejected 18 mutations\n";
