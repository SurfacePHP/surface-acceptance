static VNDocumentCameraViewController *camera(void) {
    VNDocumentCameraViewController *controller = (id)testWindow.presentedViewController;
    CHECK([controller isKindOfClass:VNDocumentCameraViewController.class]);
    CHECK(controller.delegate && controller.modalPresentationStyle == UIModalPresentationFullScreen);
    return controller;
}

static void checkScan(NSArray *pages, BOOL ocr, NSArray *texts, NSString *error) {
    unsigned before = recognitionCalls;
    Reply *reply = call(@"scan", @{@"pages":@2, @"ocr":@(ocr)});
    VNDocumentCameraViewController *controller = camera();
    VNDocumentCameraScan *scan = [VNDocumentCameraScan new];
    scan.pages = pages;
    [controller.delegate documentCameraViewController:controller didFinishWithScan:scan];
    CHECK(controller.dismissals == 1 && !testWindow.presentedViewController);
    if (pages.count && pages.count <= 2) CHECK(!reply.count);
    drain();
    CHECK(!active);
    NSFileManager *manager = NSFileManager.defaultManager;
    if (error) {
        reject(reply, error);
        CHECK(!reply.value);
    } else {
        NSArray *rows = reply.value;
        CHECK(reply.count == 1 && !reply.error && rows.count == pages.count);
        CHECK(recognitionCalls == before + (ocr ? pages.count : 0));
        NSString *folder = nil;
        for (NSUInteger i = 0; i < MIN(rows.count, pages.count); ++i) {
            NSURL *file = [NSURL URLWithString:rows[i][@"uri"]];
            CHECK(file.isFileURL && [file.lastPathComponent isEqual:[NSString stringWithFormat:@"%lu.jpg", (unsigned long)i]]);
            CHECK([[NSData dataWithContentsOfURL:file] isEqual:pages[i]]);
            CHECK([rows[i][@"text"] isEqual:texts[i]]);
            NSString *parent = file.path.stringByDeletingLastPathComponent;
            if (!folder) folder = parent;
            CHECK([folder isEqual:parent]);
        }
        if ([folder.stringByDeletingLastPathComponent isEqual:scanRoot])
            CHECK([manager removeItemAtPath:folder error:NULL]);
    }
    CHECK([[manager contentsOfDirectoryAtPath:scanRoot error:NULL] isEqual:@[]]);
}

static void test(void) {
    NSFileManager *manager = NSFileManager.defaultManager;
    scanRoot = [manager.currentDirectoryPath stringByAppendingPathComponent:NSUUID.UUID.UUIDString];
    CHECK([manager createDirectoryAtPath:scanRoot withIntermediateDirectories:NO attributes:nil error:NULL]);
    NSDictionary *args = @{@"pages":@5, @"ocr":@NO};
    reject(call(@"unknown", args), @"invalid_scan");
    for (id limit in @[@0, @6, @"1", NSNull.null])
        reject(call(@"scan", @{@"pages":limit, @"ocr":@NO}), @"invalid_scan");
    reject(call(@"scan", @{@"pages":@1}), @"invalid_scan");
    scannerSupported = YES;
    purposes = @{@"NSCameraUsageDescription":@"Scan"};
    reject(call(@"scan", args), @"scanner_unavailable");
    testWindow = [UIViewController new];
    testWindow.view = [UIView new];
    UIWindow * __attribute__((objc_precise_lifetime)) window = [UIWindow new];
    testWindow.view.window = window;
    scannerSupported = NO;
    reject(call(@"scan", args), @"scanner_unavailable");
    scannerSupported = YES;
    purposes = @{};
    reject(call(@"scan", args), @"scanner_unavailable");
    purposes = @{@"NSCameraUsageDescription":@"Scan"};

    Reply *cancelled = call(@"scan", args);
    VNDocumentCameraViewController *first = camera();
    id<VNDocumentCameraViewControllerDelegate> old = first.delegate;
    delayDismissal = YES;
    [old documentCameraViewControllerDidCancel:first];
    CHECK(!cancelled.count && first.dismissed && first.dismissals == 1);
    reject(call(@"scan", args), @"busy");
    delayDismissal = NO;
    if (first.dismissed) first.dismissed();
    first.dismissed = nil;
    expect(cancelled, NSNull.null);
    Reply *retry = call(@"scan", args);
    VNDocumentCameraViewController *next = camera();
    [old documentCameraViewController:first didFailWithError:problem(1)];
    CHECK(!retry.count && cancelled.count == 1 && first.dismissals == 1 && !first.delegate);
    [next.delegate documentCameraViewController:next didFailWithError:problem(2)];
    reject(retry, @"scan_failed");
    CHECK(!active && next.dismissals == 1);

    NSData *a = [@"page A" dataUsingEncoding:NSUTF8StringEncoding];
    NSData *b = [@"page B" dataUsingEncoding:NSUTF8StringEncoding];
    checkScan(@[], NO, nil, @"invalid_page_count");
    checkScan(@[a,b,a], NO, nil, @"invalid_page_count");
    checkScan(@[a,NSData.data], NO, nil, @"page_failed");
    observations = @{a:@[@"One", NSNull.null, @"Two"]};
    checkScan(@[a,b], YES, nil, @"page_failed");
    NSString *limit = [@"" stringByPaddingToLength:65536 withString:@"x" startingAtIndex:0];
    observations = @{a:@[limit, @"y"]};
    checkScan(@[a], YES, nil, @"page_failed");
    observations = @{a:@[@"One", NSNull.null, @"Two"], b:@[limit]};
    checkScan(@[a,b], YES, @[@"One\nTwo", limit], nil);
    checkScan(@[b], NO, @[@""], nil);
    for (NSDictionary *invalid in @[@{@"pages":@1.5, @"ocr":@NO}, @{@"pages":@YES, @"ocr":@NO},
                                    @{@"pages":@1, @"ocr":@2}]) {
        Reply *bad = call(@"scan", invalid);
        reject(bad, @"invalid_scan");
        VNDocumentCameraViewController *orphan = (id)testWindow.presentedViewController;
        [orphan.delegate documentCameraViewControllerDidCancel:orphan];
    }
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(call(@"scan", args), @"scanner_unavailable");
    VNDocumentCameraViewController *orphan = (id)testWindow.presentedViewController;
    [orphan.delegate documentCameraViewControllerDidCancel:orphan];
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
    drain();
    Reply *interrupted = call(@"scan", args);
    VNDocumentCameraViewController *scanner = camera();
    id<VNDocumentCameraViewControllerDelegate> callback = scanner.delegate;
    VNDocumentCameraScan *scan = [VNDocumentCameraScan new];
    scan.pages = @[a, b];
    flush();
    [callback documentCameraViewController:scanner didFinishWithScan:scan];
    [callback documentCameraViewController:scanner didFinishWithScan:scan];
    CHECK(scanner.dismissals == 1);
    fire(0); // Finish writing; leave the main-queue delivery pending.
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    expect(interrupted, NSNull.null);
    drain();
    CHECK(!active && interrupted.count == 1 && !scanner.delegate);
    CHECK([[manager contentsOfDirectoryAtPath:scanRoot error:NULL] isEqual:@[]]);
    Reply *expired = call(@"scan", args);
    scanner = camera();
    callback = scanner.delegate;
    drain();
    reject(expired, @"scanner_timeout");
    CHECK(!active && !scanner.delegate && !testWindow.presentedViewController);
    [callback documentCameraViewControllerDidCancel:scanner];
    Reply *closed = call(@"scan", args);
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
    reject(closed, @"host_closed");
    CHECK(!active && !testWindow.presentedViewController);
    refusePresentation = YES;
    Reply *refused = call(@"scan", args);
    flush();
    reject(refused, @"scanner_unavailable");
    refusePresentation = NO;
    throwPresentation = YES;
    @try { reject(call(@"scan", args), @"scanner_unavailable"); }
    @catch (NSException *e) { CHECK(NO); }
    throwPresentation = NO;
    drain();
    CHECK(!active && !testWindow.presentedViewController);
    CHECK([[manager contentsOfDirectoryAtPath:scanRoot error:NULL] isEqual:@[]]);
    CHECK([manager removeItemAtPath:scanRoot error:NULL]);
}
