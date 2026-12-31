#include <sys/stat.h>
#include <unistd.h>
#include <fcntl.h>

// Only the app group lookup is simulated. All files live in the runner's
// disposable working directory, including the out-of-inbox sentinel.
static NSURL *testContainer;
@interface GroupManager : NSFileManager
+ (instancetype)defaultManager;
- (NSURL *)containerURLForSecurityApplicationGroupIdentifier:(NSString *)group;
@end
@implementation GroupManager
+ (instancetype)defaultManager {
    static GroupManager *manager;
    if (!manager) manager = [self new];
    return manager;
}
- (NSURL *)containerURLForSecurityApplicationGroupIdentifier:(NSString *)group {
    return [group isEqual:@"group.dev.surfacephp.test"] ? testContainer : nil;
}
@end
#define NSFileManager GroupManager
