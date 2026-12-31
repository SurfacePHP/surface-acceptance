static SKPaymentTransaction *transaction(NSInteger state, NSString *identifier, NSString *token) {
    SKPaymentTransaction *tx = [SKPaymentTransaction new];
    tx.transactionState = state;
    tx.payment = [SKPayment new];
    tx.payment.productIdentifier = identifier;
    tx.payment.quantity = 1;
    tx.transactionIdentifier = token;
    return tx;
}

static void productResponse(SKProduct *product) {
    SKProductsResponse *response = [SKProductsResponse new];
    response.products = product ? @[product] : @[];
    [lookup.delegate productsRequest:lookup didReceiveResponse:response];
    flush();
}

static void foreground(BOOL active) {
#ifdef SURFACE_TEST_MACOS
    NSApp.isActive = active;
#else
    UIApplication.sharedApplication.applicationState = active ? UIApplicationStateActive : UIApplicationStateBackground;
#endif
}

static void test(void) {
#ifdef SURFACE_TEST_MACOS
    NSApp = [NSApplication new];
    NSApp.isActive = YES;
#endif
    SKPaymentQueue *queue = SKPaymentQueue.defaultQueue;
    NSDictionary *args = @{@"id":@"pro", @"type":@"inapp"};
    NSDictionary *sub = @{@"id":@"pro", @"type":@"subs"};
    NSError *cancel = [NSError errorWithDomain:SKErrorDomain code:SKErrorPaymentCancelled userInfo:nil];
    SKProduct *item = [SKProduct new];
    item.productIdentifier = @"pro";
    item.localizedTitle = @"Product";
    item.price = [NSDecimalNumber decimalNumberWithString:@"1.5"];
    item.priceLocale = [NSLocale localeWithLocaleIdentifier:@"en_US"];
    expect(call(@"reconcile", @{}), @[]);
    CHECK(queue.observer && observers == 1);
    reject(call(@"other", args), @"unknown_operation");
    for (id invalid in @[@"", @NO, NSNull.null, @"two words", @"token\n"]) {
        reject(call(@"finish", @{@"token":invalid}), @"invalid_token");
    }
    for (NSDictionary *invalid in @[@{}, @{@"id":@"a b", @"type":@"subs"},
                                  @{@"id":@"pro", @"type":@"invalid"}, @{@"id":@1}]) {
        Reply *bad = call(@"product", invalid);
        if (lookup.delegate) productResponse(nil);
        reject(bad, @"invalid_product");
    }
    reject(call(@"buy", @{@"id":@"pro", @"type":@"subs", @"offerToken":@"a"}), @"unsupported_offer");
    enabled = NO;
    reject(call(@"buy", args), @"payments_disabled");
    enabled = YES;
    Reply *missing = call(@"product", args);
    reject(call(@"buy", args), @"busy");
    productResponse(nil);
    reject(missing, @"product_unavailable");
    Reply *failed = call(@"product", args);
    [lookup.delegate request:lookup didFailWithError:problem(1)];
    flush();
    reject(failed, @"lookup_failed");
    drain();
    Reply *expired = call(@"product", sub);
    SKProductsRequest *former = lookup;
    id<SKProductsRequestDelegate> provider = former.delegate;
    fire(270);
    reject(expired, @"timeout");
    CHECK(!former.delegate && former.cancels == 1);
    Reply *quote = call(@"product", sub);
    [provider request:former didFailWithError:problem(1)];
    flush();
    CHECK(!quote.count && expired.count == 1);
    item.subscriptionPeriod = [SKProductSubscriptionPeriod new];
    item.subscriptionPeriod.unit = 2;
    item.subscriptionPeriod.numberOfUnits = 3;
    productResponse(item);
    collect(quote);
    NSDictionary *offer = [quote.value[@"offers"] firstObject];
    CHECK(!quote.error && [offer[@"currency"] isEqual:@"USD"] && [offer[@"price"] length] &&
          [offer[@"period"] isEqual:@"P3M"] && [quote.value[@"id"] isEqual:@"pro"]);
    CHECK(!lookup.delegate);
    Reply *wrong = call(@"buy", args);
    productResponse(item);
    reject(wrong, @"product_unavailable");
    CHECK(!payments);
    drain();
    item.subscriptionPeriod = nil;
    Reply *interrupted = call(@"buy", args);
    foreground(NO);
    productResponse(item);
    reject(interrupted, @"foreground_required");
    foreground(YES);
    Reply *restricted = call(@"buy", args);
    enabled = NO;
    productResponse(item);
    reject(restricted, @"payments_disabled");
    enabled = YES;
    CHECK(!payments);
    drain();
    Reply *buy = call(@"buy", args);
    productResponse(item);
    CHECK(!buy.count && payments == 1 && [submitted.productIdentifier isEqual:@"pro"]);
    SKPaymentTransaction *other = transaction(SKPaymentTransactionStatePurchased, @"other", @"x");
    SKPaymentTransaction *paid = transaction(SKPaymentTransactionStatePurchased, @"pro", @"t1");
    queue.transactions = @[other, paid];
    [queue.observer paymentQueue:queue updatedTransactions:@[other]];
    flush();
    CHECK(!buy.count && !finished.count);
    [queue.observer paymentQueue:queue updatedTransactions:@[paid, paid]];
    flush();
    NSDictionary *purchase = @{@"store":@"apple", @"state":@"purchased", @"products":@[@"pro"],
                               @"quantity":@1, @"token":@"t1"};
    expect(buy, purchase);
    reject(call(@"buy", args), @"reconcile_first");
    CHECK(!finished.count);
    queue.transactions = @[paid];
    expect(call(@"reconcile", @{}), @[purchase]);
    reject(call(@"finish", @{@"token":@"x"}), @"transaction_unavailable");
    CHECK(!finished.count);
    throwFinish = YES;
    @try { reject(call(@"finish", @{@"token":@"t1"}), @"finish_failed"); }
    @catch (NSException *exception) { CHECK(NO); }
    throwFinish = NO;
    expect(call(@"finish", @{@"token":@"t1"}), @YES);
    CHECK([finished isEqual:@[paid]]);
    reject(call(@"finish", @{@"token":@"t1"}), @"transaction_unavailable");
    for (NSError *error in @[cancel, problem(SKErrorPaymentCancelled)]) {
        Reply *attempt = call(@"buy", args);
        productResponse(item);
        SKPaymentTransaction *failure = transaction(SKPaymentTransactionStateFailed, @"pro", nil);
        failure.error = error;
        queue.transactions = @[failure];
        [queue.observer paymentQueue:queue updatedTransactions:@[failure]];
        flush();
        reject(attempt, error == cancel ? @"cancelled" : @"payment_failed");
        CHECK(finished.lastObject == failure);
    }
    Reply *deferred = call(@"buy", args);
    productResponse(item);
    SKPaymentTransaction *pending = transaction(SKPaymentTransactionStateDeferred, @"pro", nil);
    queue.transactions = @[pending];
    [queue.observer paymentQueue:queue updatedTransactions:@[pending]];
    flush();
    expect(deferred, @{@"store":@"apple", @"products":@[@"pro"], @"quantity":@1, @"state":@"pending"});
    CHECK(finished.count == 3);
    pending.transactionState = SKPaymentTransactionStatePurchased;
    reject(call(@"reconcile", @{}), @"invalid_transaction");
    pending.transactionIdentifier = @"t2";
    pending.payment.quantity = 0;
    reject(call(@"reconcile", @{}), @"invalid_transaction");
    reject(call(@"finish", @{@"token":@"t2"}), @"invalid_transaction");
    CHECK(finished.count == 3);
    queue.transactions = @[];
    Reply *cancelled = call(@"restore", @{});
    [queue.observer paymentQueue:queue restoreCompletedTransactionsFailedWithError:cancel];
    flush();
    reject(cancelled, @"cancelled");
    drain();
    Reply *old = call(@"restore", @{});
    drain();
    reject(old, @"timeout");
    // StoreKit 1 has no per-restore request ID. A previous untagged
    // completion must never decide the outcome of a newer restore.
    Reply *overlap = call(@"restore", @{});
    [queue.observer paymentQueueRestoreCompletedTransactionsFinished:queue];
    flush();
    reject(overlap, @"reconcile_first");
    Reply *restore = call(@"restore", @{});
    SKPaymentTransaction *restored = transaction(SKPaymentTransactionStateRestored, @"pro", @"t3");
    restored.originalTransaction = paid;
    queue.transactions = @[restored];
    [queue.observer paymentQueueRestoreCompletedTransactionsFinished:queue];
    flush();
    expect(restore, @[@{@"store":@"apple", @"state":@"restored", @"products":@[@"pro"],
                       @"quantity":@1, @"token":@"t3", @"originalTransactionId":@"t1"}]);
    CHECK(finished.count == 3 && restores == 3);
    queue.transactions = @[];
    drain();
    Reply *unconfirmed = call(@"buy", args);
    productResponse(item);
    unsigned sent = payments;
    fire(270);
    reject(unconfirmed, @"timeout");
    reject(call(@"buy", args), @"reconcile_first");
    expect(call(@"reconcile", @{}), @[]);
    CHECK(payments == sent && finished.count == 3);
    SKPaymentTransaction *latePaid = transaction(SKPaymentTransactionStatePurchased, @"pro", @"t4");
    queue.transactions = @[latePaid];
    [queue.observer paymentQueue:queue updatedTransactions:@[latePaid, latePaid]];
    flush();
    CHECK(unconfirmed.count == 1 && finished.count == 3);
    expect(call(@"reconcile", @{}), @[@{@"store":@"apple", @"state":@"purchased",
        @"products":@[@"pro"], @"quantity":@1, @"token":@"t4"}]);
    reject(call(@"buy", args), @"reconcile_first");
    expect(call(@"finish", @{@"token":@"t4"}), @YES);
    CHECK(finished.count == 4 && finished.lastObject == latePaid);
    Reply *again = call(@"buy", args);
    productResponse(item);
    [queue.observer paymentQueue:queue updatedTransactions:@[latePaid]];
    flush();
    CHECK(!again.count && payments == sent + 1);
    SKPaymentTransaction *stopped = transaction(SKPaymentTransactionStateFailed, @"pro", nil);
    stopped.error = cancel;
    queue.transactions = @[stopped];
    [queue.observer paymentQueue:queue updatedTransactions:@[stopped, stopped]];
    flush();
    reject(again, @"cancelled");
    CHECK(finished.count == 5 && finished.lastObject == stopped);
    drain();
    foreground(NO);
    for (NSString *op in @[@"buy", @"restore"]) {
        Reply *bg = call(op, args);
        drain();
        reject(bg, @"foreground_required");
    }
    foreground(YES);
    throwLookup = YES;
    @try { reject(call(@"product", args), @"lookup_failed"); }
    @catch (NSException *exception) { CHECK(NO); }
    throwLookup = NO;
    drain();
    throwPayment = YES;
    @try {
        Reply *broken = call(@"buy", args);
        productResponse(item);
        reject(broken, @"payment_failed");
    } @catch (NSException *exception) { CHECK(NO); }
    throwPayment = NO;
    drain();
    throwRestore = YES;
    @try { reject(call(@"restore", @{}), @"restore_failed"); }
    @catch (NSException *exception) { CHECK(NO); }
    throwRestore = NO;
    drain();
    Reply *shut = call(@"buy", args);
    former = lookup;
    provider = former.delegate;
    SKProductsResponse *late = [SKProductsResponse new];
    late.products = @[item];
    [provider productsRequest:former didReceiveResponse:late];
    unsigned before = payments;
#ifdef SURFACE_TEST_MACOS
#ifdef SURFACE_TEST_SHUTDOWN
    surface_plugin_shutdown();
#endif
#else
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
#endif
    drain();
    reject(shut, @"host_closed");
    CHECK(!queue.observer && removals == 1 && !former.delegate && former.cancels == 1 && payments == before);
}
