// Inert stand-in for an embedded Swift framework. Never load application
// bundles or contact an external service in this suite.
static BOOL installed, broken, providerThrows;
static unsigned forwarded, stopped;
static NSString *receivedOp, *expectedBundle, *expectedClass;
static NSDictionary *receivedArgs;
static SurfaceCompletion answer;
static NSInteger eventKind;
static id eventPayload;
static unsigned events;

@interface FixtureService : NSObject
@end
@implementation FixtureService
+ (void)call:(NSString *)op args:(NSDictionary *)args done:(SurfaceCompletion)done {
    CHECK(currentQueue == mainQueue && op.length && args && done);
    if (providerThrows) [NSException raise:@"Provider" format:@"Private framework details"];
    ++forwarded;
    receivedOp = [op copy];
    receivedArgs = [args copy];
    answer = [done copy];
}
+ (void)event:(NSInteger)kind value:(id)value {
    CHECK(currentQueue == mainQueue);
    ++events;
    eventKind = kind;
    eventPayload = value;
}
+ (void)performOperation:(NSString *)op arguments:(NSDictionary *)args completion:(SurfaceCompletion)done {
    [self call:op args:args done:done];
}
+ (void)stopPending { ++stopped; }
#ifndef SURFACE_TEST_MACOS
+ (void)presentFrom:(UIViewController *)host arguments:(NSDictionary *)args completion:(SurfaceCompletion)done {
    CHECK(host && host == testWindow);
    [self call:@"present" args:args done:done];
}
#endif
@end

@interface TestBundle (Services)
@property(nonatomic, readonly) NSURL *privateFrameworksURL;
+ (instancetype)bundleWithURL:(NSURL *)url;
- (BOOL)load;
- (Class)classNamed:(NSString *)name;
@end
@implementation TestBundle (Services)
- (NSURL *)privateFrameworksURL { return [NSURL fileURLWithPath:@"/Frameworks" isDirectory:YES]; }
+ (instancetype)bundleWithURL:(NSURL *)url {
    CHECK([url.lastPathComponent isEqual:expectedBundle]);
    return [self new];
}
- (BOOL)load { return installed; }
- (Class)classNamed:(NSString *)name {
    CHECK([name isEqual:expectedClass]);
    return broken ? NSObject.class : FixtureService.class;
}
@end
