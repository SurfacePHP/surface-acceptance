<?php

declare(strict_types=1);

use Surface\InAppPurchases\InAppPurchases as Shop;
use Surface\Native;
use Surface\NativePluginException;
use Surface\Stripe\Stripe;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

// Offline test APK only. No product, order, transaction or customer exists.
function payments(string $action): Generator
{
    $sku = 'surface.fixture.invalid';
    $key = 'pk_test_fixture';
    $intent = 'pi_example_secret_fixture';
    if ($action === 'Invalid') {
        foreach ([
            static fn() => Shop::product(''),
            static fn() => Shop::buy("bad\nsku"),
            static fn() => Shop::buy($sku, true, ' '),
            static fn() => Shop::finish(''),
            static fn() => Stripe::present('test', $intent, 'Shop'),
            static fn() => Stripe::present($key, $intent, '', 'US'),
            static fn() => Stripe::present($key, $intent, 'Shop', 'usa'),
        ] as $invalid) {
            try {
                $invalid();
                throw new LogicException('Invalid input accepted');
            } catch (InvalidArgumentException) {
            }
        }
        foreach ([
            ['in_app_purchases', 'product', ['id' => true, 'type' => 'subs'], 'invalid_product'],
            ['in_app_purchases', 'buy', ['id' => $sku, 'type' => 'subs', 'offerToken' => false], 'invalid_token'],
            ['in_app_purchases', 'finish', ['token' => 'fake', 'consumable' => 1], 'invalid_token'],
            ['stripe', 'present', ['publishableKey' => $key, 'clientSecret' => $intent, 'merchant' => 42], 'invalid_request'],
        ] as [$plugin, $operation, $args, $reason]) {
            yield from expectNativeError(static fn() => Native::request($plugin, $operation, $args), $reason);
        }
        return 'Invalid verified';
    }
    try {
        $result = yield match ($action) {
            'Product' => Shop::product($sku),
            'Plan' => Shop::product($sku, true),
            'Buy' => Shop::buy($sku, true, 'no-such-offer'),
            'Restore' => Shop::restore(),
            'Reconcile' => Shop::reconcile(),
            'Ack' => Shop::finish('no-such-purchase'),
            'Consume' => Shop::finish('no-such-purchase', true),
            'Card' => Stripe::present($key, $intent, 'Local Test'),
            'Wallet' => Stripe::present($key, $intent, 'Local Test', 'US'),
        };
        verifyResult(in_array($action, ['Restore', 'Reconcile'], true) && $result === [],
            'Unexpected offline store result');
        return "$action empty";
    } catch (NativePluginException $e) {
        verifyResult(preg_match('/^[a-z][a-z0-9_-]{0,39}$/D', $e->reason) === 1, 'Unexpected error format');
        return "$action $e->reason";
    }
}

probePanel('Offline store', ['Invalid', 'Product', 'Plan', 'Buy', 'Restore', 'Reconcile', 'Ack', 'Consume', 'Card', 'Wallet'],
    payments(...));
