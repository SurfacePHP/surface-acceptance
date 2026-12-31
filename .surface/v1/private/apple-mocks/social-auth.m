#include "auth-lifecycle.h"
static void test(void) {
    NSDictionary *args = @{@"nonce":@"abcdefghijklmnopqrstuvwxyz_123456"};
    reject(call(@"google", args), @"unsupported_provider");
    for (id value in @[@"", @"a\nb", NSNull.null, @YES, @"abc+defghijklmnopqrstuvwxyz"])
        reject(call(@"apple", @{@"nonce":value}), @"invalid_request");
    reject(call(@"apple", args), @"no_presenter");
    makeWindow();
    Reply *ok = call(@"apple", args);
    CHECK([controller.request.nonce isEqual:args[@"nonce"]]);
    ASAuthorizationAppleIDCredential *credential = [ASAuthorizationAppleIDCredential new];
    credential.identityToken = [@"header.synthetic.signature" dataUsingEncoding:NSUTF8StringEncoding];
    deliver(credential);
    expect(ok, @{@"provider":@"apple", @"idToken":@"header.synthetic.signature"});
    for (id token in @[NSData.data, [NSData dataWithBytes:"\xff" length:1], [@"one.two" dataUsingEncoding:NSUTF8StringEncoding],
                       [@" \n" dataUsingEncoding:NSUTF8StringEncoding]]) {
        Reply *bad = call(@"apple", args);
        credential.identityToken = token;
        deliver(credential);
        reject(bad, @"invalid_credential");
    }
    Reply *badType = call(@"apple", args);
    deliver(@{});
    reject(badType, @"invalid_credential");
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(call(@"apple", args), @"no_presenter");
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
    checkLifecycle(@"apple", args, @"sign_in_failed");
}
