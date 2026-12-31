#import <CoreLocation/CoreLocation.h>
#define UIApplicationDidFinishLaunchingNotification @"DidFinishLaunching"
#define UIApplicationLaunchOptionsLocationKey @"Location"

static CLLocationCoordinate2D CLLocationCoordinate2DMake(double lat, double lon) {
    return (CLLocationCoordinate2D){lat, lon};
}
static BOOL CLLocationCoordinate2DIsValid(CLLocationCoordinate2D point) {
    return fabs(point.latitude) <= 90 && fabs(point.longitude) <= 180;
}

@interface CLRegion : NSObject
@property(nonatomic, copy) NSString *identifier;
@end
@implementation CLRegion
@end
@interface CLCircularRegion : CLRegion
@property(nonatomic) CLLocationCoordinate2D center;
@property(nonatomic) double radius;
@end
@implementation CLCircularRegion
- (instancetype)initWithCenter:(CLLocationCoordinate2D)center radius:(double)radius identifier:(NSString *)identifier {
    if ((self = [super init])) {
        self.center = center;
        self.radius = radius;
        self.identifier = identifier;
    }
    return self;
}
@end

enum { CLAccuracyAuthorizationFullAccuracy, CLAccuracyAuthorizationReducedAccuracy };
static BOOL monitoringAvailable = YES;
static NSInteger accuracy;
static NSMutableSet<CLRegion *> *regions;
static CLCircularRegion *started;
static CLRegion *stopped;
static unsigned monitoringStops;
static BOOL throwStart;
@interface CLLocationManager (Monitoring)
@property(nonatomic, readonly) double maximumRegionMonitoringDistance;
@property(nonatomic, readonly) NSInteger accuracyAuthorization;
@property(nonatomic, readonly) NSSet *monitoredRegions;
@end
@implementation CLLocationManager (Monitoring)
+ (BOOL)isMonitoringAvailableForClass:(Class)type {
    CHECK(type == CLCircularRegion.class);
    return monitoringAvailable;
}
- (double)maximumRegionMonitoringDistance { return 5000; }
- (NSInteger)accuracyAuthorization { return accuracy; }
- (void)requestAlwaysAuthorization { ++self.prompts; }
- (NSSet *)monitoredRegions { return [regions copy]; }
- (void)startMonitoringForRegion:(CLCircularRegion *)region {
    if (throwStart) [NSException raise:@"Provider" format:@"Cannot start"];
    started = region;
}
- (void)stopMonitoringForRegion:(CLRegion *)region {
    ++monitoringStops;
    ++self.stops;
    stopped = region;
    [regions removeObject:region];
}
@end

// Never touch the host's saved events.
static NSArray *savedEvents;
@interface FenceDefaults : NSObject
@end
@implementation FenceDefaults
+ (instancetype)standardUserDefaults { return [self new]; }
- (NSArray *)arrayForKey:(NSString *)key {
    CHECK([key isEqual:@"dev.surfacephp.fence.events"]);
    return savedEvents;
}
- (void)setObject:(NSArray *)events forKey:(NSString *)key {
    CHECK([key isEqual:@"dev.surfacephp.fence.events"]);
    savedEvents = [events copy];
}
- (void)removeObjectForKey:(NSString *)key {
    CHECK([key isEqual:@"dev.surfacephp.fence.events"]);
    savedEvents = nil;
}
@end
#define NSUserDefaults FenceDefaults
