#import "framework.h"
static BOOL optedIn;
@interface Preferences : NSObject
@end
@implementation Preferences
+ (instancetype)standardUserDefaults { return [self new]; }
- (BOOL)boolForKey:(NSString *)key {
    CHECK([key isEqual:@"dev.surfacephp.fcm"]);
    return optedIn;
}
@end
#define NSUserDefaults Preferences
#ifdef SURFACE_TEST_MACOS
@interface NSApplication : NSObject
@property(nonatomic, strong) id<NSObject> delegate;
@end
@implementation NSApplication
@end
@interface NshAppDelegate : NSObject
@end
@implementation NshAppDelegate
@end
static NSApplication *NSApp;
#endif
