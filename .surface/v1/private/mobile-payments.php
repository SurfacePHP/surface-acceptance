<?php

declare(strict_types=1);

function payments(): void
{
    global $report;
    ensure(isolated(), 'Payment probes require an offline emulator');
    $report['mode'] = 'Offline SDK, invented SKU, payment intent and tokens. No account or checkout confirmation.';
    $unavailable = ['billing_unavailable', 'disconnected', 'billing_error_-2', 'billing_error_-1',
        'billing_error_2', 'billing_error_3', 'billing_error_6', 'billing_error_12'];
    launch();
    step('Invalid');
    foreach (['Product', 'Plan', 'Buy', 'Restore', 'Reconcile', 'Ack', 'Consume'] as $action) {
        $allowed = match ($action) {
            'Product', 'Plan', 'Buy' => ['product_unavailable', 'billing_error_4'],
            'Restore', 'Reconcile' => ['empty'],
            'Ack', 'Consume' => ['billing_error_8'],
        };
        serviceResult($action, [...$unavailable, ...$allowed]);
    }
    foreach (['Card', 'Wallet', 'Card'] as $i => $action) {
        if ($i === 1) {
            pressKey('HOME');
            deviceShell('am', 'start', '-W', '-n', ACTIVITY);
            step('Invalid');
        }
        if ($i === 2) launch();
        serviceResult($action, ['payment_failed', 'cancelled'], true, 60);
        until(static function () use ($action, $i): bool {
            $activities = deviceShell('dumpsys', 'activity', 'activities', PACKAGE);
            // Retain only the Activity class names, never an Intent or payload.
            preg_match_all('/(?:Hist\s+#\d+:|topResumedActivity=).*?dev\.surfacephp\.payments\/([\w.$]+)/',
                $activities, $classes);
            writeJson(ARTIFACTS . "/tasks-$action-$i.json", $classes[1]);
            return in_array('dev.surfacephp.app.SurfaceActivity', $classes[1], true)
                && count(array_unique($classes[1])) === 1 && str_contains(focus(), 'SurfaceActivity');
        }, 'Stripe activities finished', 12);
    }
    serviceResult('Product', [...$unavailable, 'product_unavailable', 'billing_error_4']);
    step('Invalid');
}
