// Synthetic platform callbacks. No credentials or entitlement lookups.
#ifdef SURFACE_TEST_MACOS
@interface NSWindow : NSObject
@end
@implementation NSWindow
@end
@interface NSApplication : NSObject
@property(nonatomic, strong) NSWindow *keyWindow, *mainWindow;
@property(nonatomic) BOOL isActive;
@end
@implementation NSApplication
@end
static NSApplication *NSApp;
typedef NSWindow *ASPresentationAnchor;
#else
#import "UIKit/Views.h"
typedef UIWindow *ASPresentationAnchor;
#endif

#define ASAuthorizationErrorDomain @"TestAuthorization"
#define ASAuthorizationErrorCanceled 1001
#define ASAuthorizationPublicKeyCredentialUserVerificationPreferenceRequired @"required"
@interface ASAuthorizationRequest : NSObject
@property(nonatomic, copy) NSString *nonce, *displayName, *userVerificationPreference;
@property(nonatomic, copy) NSArray *allowedCredentials;
@end
@implementation ASAuthorizationRequest
@end
@interface ASAuthorizationAppleIDRequest : ASAuthorizationRequest
@end
@implementation ASAuthorizationAppleIDRequest
@end
@interface ASAuthorizationAppleIDProvider : NSObject
@end
@implementation ASAuthorizationAppleIDProvider
- (ASAuthorizationAppleIDRequest *)createRequest { return [ASAuthorizationAppleIDRequest new]; }
@end
@interface ASAuthorizationAppleIDCredential : NSObject
@property(nonatomic, strong) NSData *identityToken;
@end
@implementation ASAuthorizationAppleIDCredential
@end
@protocol ASPublicKeyCredential
@property(nonatomic, strong) NSData *credentialID, *rawClientDataJSON;
@end
@interface FixtureCredential : NSObject <ASPublicKeyCredential>
@property(nonatomic, strong) NSData *credentialID, *rawClientDataJSON;
@end
@implementation FixtureCredential
@end
@interface ASAuthorizationPlatformPublicKeyCredentialRegistration : FixtureCredential
@property(nonatomic, strong) NSData *rawAttestationObject;
@end
@implementation ASAuthorizationPlatformPublicKeyCredentialRegistration
@end
@interface ASAuthorizationPlatformPublicKeyCredentialAssertion : FixtureCredential
@property(nonatomic, strong) NSData *rawAuthenticatorData, *signature, *userID;
@end
@implementation ASAuthorizationPlatformPublicKeyCredentialAssertion
@end
@interface ASAuthorizationPlatformPublicKeyCredentialDescriptor : NSObject
@property(nonatomic, strong) NSData *credentialID;
@end
@implementation ASAuthorizationPlatformPublicKeyCredentialDescriptor
- (instancetype)initWithCredentialID:(NSData *)data {
    if ((self = [super init])) self.credentialID = data;
    return self;
}
@end
@interface ASAuthorizationPlatformPublicKeyCredentialRegistrationRequest : ASAuthorizationRequest
@end
@implementation ASAuthorizationPlatformPublicKeyCredentialRegistrationRequest
@end
@interface ASAuthorizationPlatformPublicKeyCredentialAssertionRequest : ASAuthorizationRequest
@end
@implementation ASAuthorizationPlatformPublicKeyCredentialAssertionRequest
@end
static NSData *authChallenge, *authUser;
static NSString *authDomain, *authName;
@interface ASAuthorizationPlatformPublicKeyCredentialProvider : NSObject
@end
@implementation ASAuthorizationPlatformPublicKeyCredentialProvider
- (instancetype)initWithRelyingPartyIdentifier:(NSString *)domain {
    if ((self = [super init])) authDomain = domain;
    return self;
}
- (ASAuthorizationPlatformPublicKeyCredentialRegistrationRequest *)createCredentialRegistrationRequestWithChallenge:
    (NSData *)challenge name:(NSString *)name userID:(NSData *)userID {
    authChallenge = challenge;
    authUser = userID;
    authName = name;
    return [ASAuthorizationPlatformPublicKeyCredentialRegistrationRequest new];
}
- (ASAuthorizationPlatformPublicKeyCredentialAssertionRequest *)createCredentialAssertionRequestWithChallenge:(NSData *)data {
    authChallenge = data;
    return [ASAuthorizationPlatformPublicKeyCredentialAssertionRequest new];
}
@end
@interface ASAuthorization : NSObject
@property(nonatomic, strong) id credential;
@end
@implementation ASAuthorization
@end
@class ASAuthorizationController;
@protocol ASAuthorizationControllerDelegate
- (void)authorizationController:(ASAuthorizationController *)controller didCompleteWithError:(NSError *)error;
- (void)authorizationController:(ASAuthorizationController *)controller didCompleteWithAuthorization:(ASAuthorization *)auth;
@end
@protocol ASAuthorizationControllerPresentationContextProviding
- (ASPresentationAnchor)presentationAnchorForAuthorizationController:(ASAuthorizationController *)controller;
@end
@interface ASAuthorizationController : NSObject
@property(nonatomic, weak) id<ASAuthorizationControllerDelegate> delegate;
@property(nonatomic, weak) id<ASAuthorizationControllerPresentationContextProviding> presentationContextProvider;
@property(nonatomic, strong) ASAuthorizationRequest *request;
@property(nonatomic) unsigned cancellations;
@end
static ASAuthorizationController *controller;
static ASPresentationAnchor authWindow;
static BOOL throwAuthorization;
static unsigned prompts;
@implementation ASAuthorizationController
- (instancetype)initWithAuthorizationRequests:(NSArray *)requests {
    CHECK(currentQueue == mainQueue && requests.count == 1);
    if ((self = [super init])) self.request = requests[0];
    return self;
}
- (void)performRequests {
    controller = self;
    CHECK(self.delegate && [self.presentationContextProvider presentationAnchorForAuthorizationController:self] == authWindow);
    ++prompts;
    if (throwAuthorization) [NSException raise:@"Fixture" format:@"Private failure"];
}
- (void)cancel {
    ++self.cancellations;
    [self.delegate authorizationController:self didCompleteWithError:problem(1)];
}
@end
static void makeWindow(void) {
#ifdef SURFACE_TEST_MACOS
    NSApp = [NSApplication new];
    NSApp.isActive = YES;
    authWindow = NSApp.mainWindow = [NSWindow new];
#else
    testWindow = [UIViewController new];
    testWindow.view = [UIView new];
    authWindow = [UIWindow new];
    testWindow.view.window = authWindow;
#endif
}
static void deliver(id credential) {
    ASAuthorization *auth = [ASAuthorization new];
    auth.credential = credential;
    [controller.delegate authorizationController:controller didCompleteWithAuthorization:auth];
    flush();
}
