#include "framework-tests.h"
static void test(void) {
    expectedBundle = @"SurfaceFirebase.framework";
    expectedClass = @"SurfaceFirebaseBridge";
    missing(@"register", @{}, @"missing_framework", @"missing_framework");
#ifdef SURFACE_TEST_MACOS
    NSApp = [NSApplication new];
    NSApp.delegate = [NSObject new];
    reject(call(@"register", @{}), @"delegate_unavailable");
    NSApp.delegate = [NshAppDelegate new];
#endif
    resolved(@"requestPermission", @{}, @NO);
    resolved(@"requestPermission", @{}, @YES);
    rejected(@"requestPermission", @{}, @1, nil, @"permission_request_failed");
    resolved(@"register", @{}, @"synthetic");
    rejected(@"register", @{}, @"", nil, @"registration_failed");
    rejected(@"register", @{}, @YES, nil, @"registration_failed");
    rejected(@"register", @{}, @"value", @"missing_config", @"missing_config");
    resolved(@"unregister", @{}, @YES);
    rejected(@"unregister", @{}, @NO, nil, @"unregistration_failed");
    resolved(@"nextEvent", @{}, NSNull.null);
    resolved(@"nextEvent", @{}, @{@"type":@"tokenChanged"});
    rejected(@"nextEvent", @{}, @"bad", nil, @"invalid_event");
    lifecycle(@"register", @{}, @"token", 60, @"registration_timeout", @"firebase_unavailable");
    lifecycle(@"unregister", @{}, @YES, 60, @"unregistration_timeout", @"firebase_unavailable");
    lifecycle(@"requestPermission", @{}, @NO, 120, @"permission_timeout", @"firebase_unavailable");
    invalidInput(@"unknown", @{}, @"unknown_operation");
    NSDictionary *message = @{@"gcm.message_id":@"fixture"};
    NSData *token = [@"synthetic" dataUsingEncoding:NSUTF8StringEncoding];
#ifdef SURFACE_TEST_MACOS
    registered(nil, NULL, NSApp, token);
    CHECK(eventKind == 1 && [eventPayload isEqual:token]);
    failed(nil, NULL, NSApp, nil);
    CHECK(eventKind == 2 && !eventPayload);
    received(nil, NULL, NSApp, message);
    CHECK(events == 2);
    optedIn = YES;
    received(nil, NULL, NSApp, message);
#else
    surface_firebase_event(1, token.bytes, token.length);
    CHECK(eventKind == 1 && [eventPayload isEqual:token]);
    surface_firebase_event(2, NULL, 0);
    CHECK(eventKind == 2 && !eventPayload);
    surface_firebase_event(3, (__bridge void *)message, 0);
    CHECK(events == 2);
    optedIn = YES;
    surface_firebase_event(3, (__bridge void *)message, 0);
#endif
    CHECK(events == 3 && eventKind == 3 && [eventPayload isEqual:message]);
#ifndef SURFACE_TEST_MACOS
    surface_firebase_event(9, NULL, 0);
    surface_firebase_event(3, NULL, 0);
    surface_firebase_event(1, NULL, 0);
    CHECK(events == 3);
#endif
}
