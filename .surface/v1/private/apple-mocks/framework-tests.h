static void missing(NSString *op, NSDictionary *args, NSString *absent, NSString *invalid) {
    unsigned before = forwarded;
    installed = NO;
    reject(call(op, args), absent);
    installed = YES;
    broken = YES;
    reject(call(op, args), invalid);
    broken = NO;
    CHECK(!answer && forwarded == before);
}

static Reply *sendOperation(NSString *op, NSDictionary *args) {
    unsigned before = forwarded;
    answer = nil;
    Reply *pending = call(op, args);
    CHECK(!pending.count && answer && forwarded == before + 1);
    CHECK([receivedOp isEqual:op] && [receivedArgs isEqual:args]);
    return pending;
}

static void resolved(NSString *op, NSDictionary *args, id value) {
    Reply *pending = sendOperation(op, args);
    SurfaceCompletion reply = answer;
    if (!reply) return;
    dispatch_async(dispatch_get_global_queue(0, 0), ^{
        reply(value, nil);
        reply(nil, @"duplicate");
    });
    flush();
#ifdef SURFACE_TEST_MACOS
    expect(pending, value == NSNull.null ? nil : value);
#else
    expect(pending, value);
#endif
    drain();
    CHECK(pending.count == 1);
}

static void rejected(NSString *op, NSDictionary *args, id value, NSString *providerError, NSString *reason) {
    Reply *pending = sendOperation(op, args);
    if (!answer) return;
    answer(value, providerError);
    answer(@YES, nil);
    flush();
    reject(pending, reason);
    CHECK(!pending.value);
    drain();
}

static void invalidInput(NSString *op, NSDictionary *args, NSString *reason) {
    unsigned before = forwarded;
    Reply *reply = call(op, args);
    flush();
    reject(reply, reason);
    CHECK(before == forwarded);
    drain();
}

static void lifecycle(NSString *op, NSDictionary *args, id successValue, unsigned seconds,
                      NSString *timeout, NSString *exception) {
    drain();
    for (int n = 0; n < 2; ++n) {
        Reply *pending = sendOperation(op, args);
        SurfaceCompletion old = answer;
        if (!old) return;
        if (n == 0) {
            fire(seconds);
            reject(pending, timeout);
        } else {
#ifdef SURFACE_TEST_MACOS
#ifdef SURFACE_TEST_SHUTDOWN
            dispatch_async(dispatch_get_global_queue(0, 0), ^{ surface_plugin_shutdown(); surface_plugin_shutdown(); });
#else
            CHECK(!"Missing shutdown handler");
#endif
#else
            [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
#endif
            flush();
            reject(pending, @"closed");
        }
        Reply *retry = sendOperation(op, args);
        old(successValue, nil);
        flush();
        CHECK(!retry.count && pending.count == 1);
        if (answer) answer(successValue, nil);
        flush();
        expect(retry, successValue);
        drain();
    }
    providerThrows = YES;
    @try {
        Reply *failure = call(op, args);
        flush();
        reject(failure, exception);
        CHECK(![failure.error containsString:@"Private"]);
    } @catch (NSException *e) {
        CHECK(!"Exception escaped the plugin");
    }
    providerThrows = NO;
    resolved(op, args, successValue);
}
