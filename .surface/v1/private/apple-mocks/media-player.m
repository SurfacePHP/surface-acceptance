static void playbackStatus(BOOL playing, long long milliseconds, BOOL failed) {
    expect(call(@"status", @{}), @{@"playing": @(playing), @"milliseconds": @(milliseconds),
                                   @"failed": @(failed)});
}

// Loading finishes independently of the synchronous play reply.
static void failLater(AVPlayerItem *item) {
    scheduleTask(NSEC_PER_SEC, mainQueue, ^{
        item.status = AVPlayerItemStatusFailed;
    });
}

static void test(void) {
    AVAudioSession *session = AVAudioSession.sharedInstance;
    NSDictionary *audio = @{@"url": @"https://media.invalid/song", @"video": @NO};
    NSDictionary *video = @{@"url": @"https://media.invalid/movie", @"video": @YES};
    NSDictionary *next = @{@"url": @"https://media.invalid/next", @"video": @YES};
    expect(call(@"status", @{}), NSNull.null);
    expect(call(@"stop", @{}), @YES);
    CHECK(!session.deactivations);
    for (NSString *op in @[@"pause", @"resume", @"seek"])
        reject(call(op, @{}), @"playback_unavailable");

    NSString *longURL = [@"https://media.invalid/" stringByPaddingToLength:4097
        withString:@"a" startingAtIndex:0];
    for (id url in @[NSNull.null, @"http://media.invalid/", @"https:///missing", @"https://media.invalid/\\bad",
                     @"https://media.invalid/space here", @"https://media.invalid/\nnewline",
                     @"https://user:password@media.invalid/", longURL])
        reject(call(@"play", @{@"url": url, @"video": @NO}), @"invalid_media");
    reject(call(@"play", @{@"url": audio[@"url"], @"video": @"no"}), @"invalid_media");
    reject(call(@"play", @{@"url": audio[@"url"], @"video": @2}), @"invalid_media");
    reject(call(@"play", @{@"url": @"https://media.invalid:0/v", @"video": @NO}), @"invalid_media");
    if (player) { call(@"stop", @{}); session.deactivations = session.activations = session.categories = 0; }
    reject(call(@"play", video), @"no_presenter");
    testWindow = [UIViewController new];
    testWindow.view = [UIView new];
    reject(call(@"play", video), @"no_presenter");
    CHECK(!session.categories && !player);

    session.denyCategory = YES;
    reject(call(@"play", audio), @"audio_session_unavailable");
    CHECK(session.categories == 1 && !session.activations);
    session.denyCategory = NO;
    session.denyActivation = YES;
    reject(call(@"play", audio), @"audio_session_unavailable");
    CHECK(session.activations == 1 && !session.active && !player);
    session.denyActivation = NO;
    expect(call(@"play", audio), @YES);
    AVPlayer *original = player;
    CHECK(session.active && !screen && [player.currentItem.url.absoluteString isEqual:audio[@"url"]]);
    playbackStatus(YES, 0, NO);
    expect(call(@"pause", @{}), @YES);
    expect(call(@"seek", @{@"milliseconds": @12345}), @YES);
    reject(call(@"seek", @{@"milliseconds": @(-1)}), @"invalid_operation");
    reject(call(@"seek", @{@"milliseconds": @"5"}), @"invalid_operation");
    reject(call(@"seek", @{@"milliseconds": @YES}), @"invalid_operation");
    reject(call(@"seek", @{@"milliseconds": @1.5}), @"invalid_operation");
    reject(call(@"unknown", @{}), @"invalid_operation");
    playbackStatus(NO, 12345, NO);
    expect(call(@"resume", @{}), @YES);
    playbackStatus(YES, 12345, NO);
    player.currentTime = NAN;
    playbackStatus(YES, 0, NO);
    player.currentTime = -1;
    playbackStatus(YES, 0, NO);
    player.currentTime = 1e22;
    playbackStatus(YES, 0, NO);
    player.currentTime = 1.2348;
    failLater(player.currentItem);
    fire(1);
    playbackStatus(YES, 1235, YES);

    UIWindow * __attribute__((objc_precise_lifetime)) window = [UIWindow new];
    testWindow.view.window = window;
    refusePresentation = YES;
    AVPlayerItem *previous = player.currentItem;
    reject(call(@"play", video), @"no_presenter");
    CHECK(session.active && !screen && player == original && player.currentItem == previous);
    playbackStatus(YES, 1235, YES);
    refusePresentation = NO;
    Reply *first = call(@"play", video);
    expect(first, @YES);
    AVPlayerViewController *controller = screen;
    CHECK(controller && controller == testWindow.presentedViewController);
    CHECK(controller.player == original && controller.allowsPictureInPicturePlayback &&
          controller.canStartPictureInPictureAutomaticallyFromInline);
    AVPlayerItem *old = original.currentItem;
    CHECK([old.url.absoluteString isEqual:video[@"url"]]);
    failLater(old);
    expect(call(@"play", next), @YES);
    CHECK(screen == controller && !controller.dismissals && player == original);
    CHECK([player.currentItem.url.absoluteString isEqual:next[@"url"]]);
    fire(1);
    CHECK(old.status == AVPlayerItemStatusFailed && first.count == 1);
    playbackStatus(YES, 0, NO);

    expect(call(@"play", audio), @YES);
    CHECK(controller.dismissals == 1 && !controller.player && !testWindow.presentedViewController);
    CHECK(!screen && session.active && !session.deactivations);
    expect(call(@"play", video), @YES);
    [screen dismissViewControllerAnimated:YES completion:nil];
    CHECK(!testWindow.presentedViewController);
    AVPlayerViewController *closed = screen;
    expect(call(@"play", next), @YES);
    CHECK(!closed.player && closed.dismissals == 1);
    AVPlayerViewController *reopened = (id)testWindow.presentedViewController;
    CHECK(reopened && reopened.player == original);
    AVPlayerItem *last = original.currentItem;
    failLater(last);
    unsigned pauses = original.pauses;
    Reply *stopped = call(@"stop", @{});
    expect(stopped, @YES);
    CHECK(original.pauses == pauses + 1 && !original.currentItem && !player);
    CHECK(reopened.dismissals == 1 && !reopened.player && !screen && !testWindow.presentedViewController);
    expect(call(@"stop", @{}), @YES);
    CHECK(!session.active && session.deactivations == 1);
    expect(call(@"status", @{}), NSNull.null);
    expect(call(@"play", audio), @YES);
    fire(1);
    CHECK(last.status == AVPlayerItemStatusFailed && stopped.count == 1);
    CHECK(player != original && session.active);
    playbackStatus(YES, 0, NO);
    expect(call(@"stop", @{}), @YES);
    CHECK(!session.active && session.deactivations == 2);
    CHECK(!controller.player);
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(call(@"play", video), @"no_presenter");
    if (player) call(@"stop", @{});
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
    for (int i = 0; i < 2; ++i) {
        refusePresentation = !i;
        throwPresentation = i;
        @try { reject(call(@"play", video), @"no_presenter"); }
        @catch (NSException *e) { CHECK(NO); }
        CHECK(!player && !screen && !session.active);
        if (player) call(@"stop", @{});
    }
    refusePresentation = throwPresentation = NO;
    expect(call(@"play", video), @YES);
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    CHECK(player && session.active); // Background audio and PiP.
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
    CHECK(!player && !screen && !session.active && !testWindow.presentedViewController);
    expect(call(@"status", @{}), NSNull.null);
}
