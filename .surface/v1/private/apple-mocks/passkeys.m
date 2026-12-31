#include "auth-lifecycle.h"
static void test(void) {
    NSString *domain = @"example.invalid";
    NSString *challenge = @"MDEyMzQ1Njc4OWFiY2RlZg";
    NSDictionary *reg = @{@"rp":@{@"id":domain, @"name":@"Fixture"}, @"challenge":challenge,
                          @"user":@{@"id":@"-_8", @"name":@"user", @"displayName":@"Example Ω"}};
    NSDictionary *get = @{@"rpId":domain, @"challenge":challenge, @"allowCredentials":@[@{@"type":@"public-key", @"id":@"AQI"}]};
    reject(call(@"missing", get), @"unknown_operation");
    reject(call(@"register", reg), @"no_presenter");
    reject(call(@"authenticate", @{}), @"invalid_request");
    makeWindow();
    NSData *data = [NSData dataWithBytes:"\x01\x02" length:2];
    Reply *registered = call(@"register", reg);
    CHECK([authChallenge isEqual:[@"0123456789abcdef" dataUsingEncoding:NSUTF8StringEncoding]]);
    CHECK([authUser isEqual:[NSData dataWithBytes:"\xfb\xff" length:2]] && [authName isEqual:@"user"]);
    CHECK([authDomain isEqual:domain] && [controller.request.displayName isEqual:@"Example Ω"]);
    CHECK([controller.request.userVerificationPreference isEqual:@"required"]);
    ASAuthorizationPlatformPublicKeyCredentialRegistration *created =
        [ASAuthorizationPlatformPublicKeyCredentialRegistration new];
    created.credentialID = created.rawClientDataJSON = created.rawAttestationObject = data;
    deliver(created);
    expect(registered, @{@"id":@"AQI", @"rawId":@"AQI", @"type":@"public-key", @"clientExtensionResults":@{},
                         @"response":@{@"clientDataJSON":@"AQI", @"attestationObject":@"AQI"}});
    Reply *login = call(@"authenticate", get);
    CHECK([controller.request.userVerificationPreference isEqual:@"required"]);
    CHECK(controller.request.allowedCredentials.count == 1 &&
          [[controller.request.allowedCredentials.firstObject credentialID] isEqual:data]);
    ASAuthorizationPlatformPublicKeyCredentialAssertion *assertion = [ASAuthorizationPlatformPublicKeyCredentialAssertion new];
    assertion.credentialID = assertion.rawClientDataJSON = assertion.signature = assertion.rawAuthenticatorData = data;
    deliver(assertion);
    expect(login, @{@"id":@"AQI", @"rawId":@"AQI", @"type":@"public-key", @"clientExtensionResults":@{},
                    @"response":@{@"clientDataJSON":@"AQI", @"authenticatorData":@"AQI",
                                   @"signature":@"AQI", @"userHandle":NSNull.null}});
    for (NSString *field in @[@"credentialID", @"rawClientDataJSON", @"signature", @"rawAuthenticatorData"]) {
        Reply *bad = call(@"authenticate", get);
        [assertion setValue:NSData.data forKey:field];
        deliver(assertion);
        reject(bad, @"invalid_credential");
        [assertion setValue:data forKey:field];
    }
    Reply *wrongKind = call(@"register", reg);
    deliver(assertion);
    reject(wrongKind, @"invalid_credential");
    Reply *unlisted = call(@"authenticate", get);
    assertion.credentialID = [NSData dataWithBytes:"\x03" length:1];
    deliver(assertion);
    reject(unlisted, @"invalid_credential");
    assertion.credentialID = data;
    NSMutableDictionary *discoverable = [get mutableCopy];
    discoverable[@"allowCredentials"] = @[];
    Reply *discover = call(@"authenticate", discoverable);
    assertion.userID = data;
    CHECK(!controller.request.allowedCredentials.count);
    deliver(assertion);
    collect(discover);
    CHECK(!discover.error && [discover.value[@"response"][@"userHandle"] isEqual:@"AQI"]);
    NSMutableDictionary *blank = [reg mutableCopy];
    blank[@"rp"] = @{@"id":domain, @"name":@" "};
    reject(call(@"register", blank), @"invalid_request");
    for (NSDictionary *patch in @[@{@"challenge":@"AA"}, @{@"challenge":[challenge stringByAppendingString:@"=="]},
                                  @{@"rpId":@"BAD.invalid"}, @{@"rpId":@"127.0.0.1"}, @{@"rpId":@"a..test"},
                                  @{@"allowCredentials":@[@{@"id":@"AQI",@"type":@"other"}]}]) {
        NSMutableDictionary *bad = [get mutableCopy];
        [bad addEntriesFromDictionary:patch];
        Reply *refused = call(@"authenticate", bad);
        if (controller.delegate) deliver(assertion);
        reject(refused, @"invalid_request");
    }
    checkLifecycle(@"authenticate", get, @"authentication_failed");
}
