static void test(void) {
    regions = [NSMutableSet set];
    NSNotificationCenter *center = NSNotificationCenter.defaultCenter;
    [center postNotificationName:UIApplicationDidFinishLaunchingNotification object:nil];
    CHECK(!latest);
    [center postNotificationName:UIApplicationDidFinishLaunchingNotification object:nil
                        userInfo:@{UIApplicationLaunchOptionsLocationKey:@YES}];
    SurfaceFences *delegate = (id)latest.delegate;
    CHECK(delegate && delegate.manager == latest);

    NSDictionary *args = @{@"id":@"Gate_1-A", @"latitude":@51.5, @"longitude":@(-0.1), @"radius":@100};
    reject(call(@"unknown", args), @"invalid_fence");
    for (id key in @[@"", @"a.b", @"x\n", @1, [@"" stringByPaddingToLength:65 withString:@"x" startingAtIndex:0]])
        reject(call(@"remove", @{@"id":key}), @"invalid_fence");
    for (NSDictionary *patch in @[@{@"latitude":@91}, @{@"longitude":@(-181)}, @{@"radius":@"100"},
                                  @{@"radius":@99}, @{@"radius":@5001}, @{@"radius":@(NAN)}]) {
        NSMutableDictionary *bad = [args mutableCopy];
        [bad addEntriesFromDictionary:patch];
        reject(call(@"add", bad), @"invalid_fence");
    }
    monitoringAvailable = NO;
    reject(call(@"add", args), @"monitoring_unavailable");
    monitoringAvailable = YES;
    reject(call(@"add", args), @"background_location_required");
    CHECK(latest.prompts == 1);
    latest.authorizationStatus = kCLAuthorizationStatusAuthorizedWhenInUse;
    reject(call(@"add", args), @"background_location_required");
    CHECK(latest.prompts == 2);
    latest.authorizationStatus = kCLAuthorizationStatusDenied;
    reject(call(@"add", args), @"background_location_required");
    CHECK(latest.prompts == 2);
    locationStatus = latest.authorizationStatus = kCLAuthorizationStatusAuthorizedAlways;
    accuracy = CLAccuracyAuthorizationReducedAccuracy;
    reject(call(@"add", args), @"precise_location_required");
    CHECK(!started && !tasks.count);
    accuracy = CLAccuracyAuthorizationFullAccuracy;

    CLRegion *foreign = [CLRegion new];
    foreign.identifier = @"another.Gate_1-A";
    [regions addObject:foreign];
    Reply *pending = call(@"add", args);
    CLCircularRegion *gate = started;
    CHECK([gate.identifier isEqual:@"dev.surfacephp.fence.Gate_1-A"]);
    CHECK(gate.center.latitude == 51.5 && gate.center.longitude == -0.1 && gate.radius == 100);
    reject(call(@"add", args), @"busy");
    reject(call(@"remove", args), @"busy");
    [delegate locationManager:latest didStartMonitoringForRegion:foreign];
    [delegate locationManager:latest monitoringDidFailForRegion:foreign withError:problem(1)];
    CHECK(!pending.count);
    [regions addObject:gate];
    [delegate locationManager:latest didStartMonitoringForRegion:gate];
    [delegate locationManager:latest didStartMonitoringForRegion:gate];
    [delegate locationManager:latest monitoringDidFailForRegion:gate withError:problem(2)];
    expect(pending, @YES);
    CHECK(!delegate.pending && !delegate.completion);

    [delegate locationManager:latest didEnterRegion:foreign];
    [delegate locationManager:latest didEnterRegion:gate];
    [delegate locationManager:latest didExitRegion:gate];
    Reply *events = call(@"drain", @{});
    NSArray *rows = events.value;
    CHECK(events.count == 1 && !events.error && rows.count == 2 && !savedEvents);
    if (rows.count == 2) {
        CHECK([rows[0][@"event"] isEqual:@"enter"] && [rows[1][@"event"] isEqual:@"exit"]);
        for (NSDictionary *row in rows) {
            CHECK([row[@"id"] isEqual:@"Gate_1-A"]);
            CHECK(fabs([row[@"time"] doubleValue] - NSDate.date.timeIntervalSince1970 * 1000) < 10000);
        }
    }
    expect(call(@"drain", @{}), @[]);
    [delegate locationManager:latest didEnterRegion:gate];
    for (int i = 0; i < 100; ++i) [delegate locationManager:latest didExitRegion:gate];
    CHECK(savedEvents.count == 100 && [savedEvents.firstObject[@"event"] isEqual:@"exit"]);
    NSArray *retainedEvents = [savedEvents copy];
    expect(call(@"drain", @{}), retainedEvents);
    expect(call(@"remove", args), @YES);
    expect(call(@"remove", args), @YES);
    CHECK(stopped == gate && monitoringStops == 1 && [regions isEqual:[NSSet setWithObject:foreign]]);

    Reply *timeout = call(@"add", args);
    CLCircularRegion *expired = started;
    CLLocationManager *expiredManager = latest;
    fire(30); // The first successful registration's timer must ignore the retry.
    CHECK(!timeout.count && monitoringStops == 1);
    fire(30);
    reject(timeout, @"monitoring_timeout");
    CHECK(stopped == expired && monitoringStops == 2 && !delegate.pending && !delegate.completion);
    Reply *sameID = call(@"add", args);
    [delegate locationManager:expiredManager didStartMonitoringForRegion:expired];
    [delegate locationManager:expiredManager monitoringDidFailForRegion:nil withError:problem(3)];
    CHECK(!sameID.count);
    [delegate locationManager:latest monitoringDidFailForRegion:started withError:problem(4)];
    reject(sameID, @"monitoring_failed");
    NSMutableDictionary *other = [args mutableCopy];
    other[@"id"] = @"other";
    Reply *retry = call(@"add", other);
    [delegate locationManager:latest didStartMonitoringForRegion:expired];
    [delegate locationManager:latest monitoringDidFailForRegion:expired withError:problem(3)];
    CHECK(!retry.count && timeout.count == 1);
    [delegate locationManager:latest monitoringDidFailForRegion:started withError:problem(4)];
    reject(retry, @"monitoring_failed");
    Reply *global = call(@"add", args);
    [delegate locationManager:latest monitoringDidFailForRegion:nil withError:problem(5)];
    reject(global, @"monitoring_failed");
    drain();
    CHECK(monitoringStops == 2 && !delegate.pending && !delegate.completion);
    NSMutableDictionary *bad = [args mutableCopy];
    bad[@"latitude"] = @YES;
    reject(call(@"add", bad), @"invalid_fence");
    drain();
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(call(@"add", args), @"foreground_required");
    drain();
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
    throwStart = YES;
    @try { reject(call(@"add", args), @"monitoring_failed"); }
    @catch (NSException *e) { CHECK(NO); }
    throwStart = NO;
    drain();
    Reply *closed = call(@"add", args);
    CLLocationManager *abandoned = latest;
    CLCircularRegion *last = started;
    [center postNotificationName:UIApplicationWillTerminateNotification object:nil];
    reject(closed, @"host_closed");
    CHECK(stopped == last && !abandoned.delegate && !delegate.pending && !delegate.completion);
    [delegate locationManager:abandoned didStartMonitoringForRegion:last];
    [delegate locationManager:abandoned didEnterRegion:last];
    CHECK(!savedEvents && closed.count == 1);
}
