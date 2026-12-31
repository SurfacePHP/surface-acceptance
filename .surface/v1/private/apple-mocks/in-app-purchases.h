#ifdef SURFACE_TEST_MACOS
@interface NSApplication : NSObject
@property(nonatomic) BOOL isActive;
@end
@implementation NSApplication
@end
static NSApplication *NSApp;
#endif
