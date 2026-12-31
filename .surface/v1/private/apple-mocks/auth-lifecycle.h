static void checkLifecycle(NSString *op, NSDictionary *args, NSString *failed) {
    unsigned count = prompts;
    drain();
    Reply *first = call(op, args);
    CHECK(prompts == count + 1);
    ASAuthorizationController *old = controller;
    id<ASAuthorizationControllerDelegate> delegate = old.delegate;
    reject(call(op, args), @"busy");
    [delegate authorizationController:old didCompleteWithError:
        [NSError errorWithDomain:ASAuthorizationErrorDomain code:ASAuthorizationErrorCanceled userInfo:nil]];
    flush();
    reject(first, @"cancelled");
    CHECK(!old.delegate && !old.presentationContextProvider);
    Reply *second = call(op, args);
    [delegate authorizationController:old didCompleteWithError:problem(2)];
    flush();
    CHECK(!second.count && controller != old);
    [controller.delegate authorizationController:controller didCompleteWithError:problem(ASAuthorizationErrorCanceled)];
    flush();
    reject(second, failed);
    drain();
    Reply *expired = call(op, args);
    old = controller;
    delegate = old.delegate;
    drain();
    reject(expired, @"timeout");
    CHECK(!old.delegate && !old.presentationContextProvider && old.cancellations == 1);
    [delegate authorizationController:old didCompleteWithError:problem(3)];
    flush();
    CHECK(expired.count == 1);
    throwAuthorization = YES;
    @try { reject(call(op, args), failed); }
    @catch (NSException *exception) { CHECK(NO); }
    throwAuthorization = NO;
    Reply *closed = call(op, args);
    old = controller;
    delegate = old.delegate;
#ifdef SURFACE_TEST_MACOS
#ifdef SURFACE_TEST_SHUTDOWN
    surface_plugin_shutdown();
#endif
#else
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
#endif
    flush();
    reject(closed, @"host_closed");
    CHECK(controller.cancellations == 1 && !controller.delegate);
    [delegate authorizationController:old didCompleteWithAuthorization:[ASAuthorization new]];
    drain();
    CHECK(closed.count == 1);
}
