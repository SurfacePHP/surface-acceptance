static void exported(AVAssetExportSession *job, NSInteger status, NSString *data) {
    job.status = status;
    if (data) CHECK([[data dataUsingEncoding:NSUTF8StringEncoding] writeToURL:job.outputURL atomically:YES]);
    CHECK(job.ready != nil);
    if (job.ready) job.ready();
    flush();
}
static void noOutput(void) {
    CHECK(!frames && !writers && !sources);
    CHECK([[NSFileManager.defaultManager contentsOfDirectoryAtPath:mediaTemp error:NULL] isEqual:@[]]);
}
static void test(void) {
    NSFileManager *files = NSFileManager.defaultManager;
    mediaHome = [files.currentDirectoryPath stringByAppendingPathComponent:NSUUID.UUID.UUIDString];
    mediaTemp = [mediaHome stringByAppendingPathComponent:@"tmp"];
    CHECK([files createDirectoryAtPath:mediaTemp withIntermediateDirectories:YES attributes:nil error:NULL]);
    NSString *file = [mediaHome stringByAppendingPathComponent:@"file Ω"];
    NSData *data = [@"input" dataUsingEncoding:NSUTF8StringEncoding];
    CHECK([data writeToFile:file atomically:YES]);
    NSString *outside = [mediaHome stringByAppendingString:@"-outside"];
    CHECK([data writeToFile:outside atomically:YES]);
    NSString *link = [mediaHome stringByAppendingPathComponent:@"link"];
    CHECK([files createSymbolicLinkAtPath:link withDestinationPath:outside error:NULL]);
    NSDictionary *photo = @{@"path":file, @"maxEdge":@640, @"quality":@82};
    NSDictionary *video = @{@"path":file, @"resolution":@720};
    NSString *empty = [mediaHome stringByAppendingPathComponent:@"empty"];
    CHECK([NSData.data writeToFile:empty atomically:YES]);
    for (id path in @[mediaTemp, link, outside, empty, @"relative", NSNull.null, [file stringByAppendingString:@"\0bad"]]) {
        reject(call(@"photo", @{@"path":path, @"maxEdge":@640, @"quality":@82}), @"invalid_input");
        reject(call(@"video", @{@"path":path, @"resolution":@720}), @"invalid_input");
    }
    for (id resolution in @[@YES, @0, @719, @720.5, @"720", NSNull.null])
        reject(call(@"video", @{@"path":file, @"resolution":resolution}), @"invalid_input");
    reject(call(@"other", photo), @"invalid_input");
    for (NSDictionary *patch in @[@{@"maxEdge":@63}, @{@"quality":@101}, @{@"quality":@YES},
                                  @{@"maxEdge":@640.5}, @{@"quality":@"82"}]) {
        NSMutableDictionary *bad = [photo mutableCopy];
        [bad addEntriesFromDictionary:patch];
        Reply *result = call(@"photo", bad);
        drain();
        reject(result, @"invalid_input");
        if (result.value) [files removeItemAtPath:result.value[@"path"] error:NULL];
    }
    for (int i = 0; i < 5; ++i) {
        noSource = i == 0;
        noImage = i == 1;
        noWriter = i == 2;
        failEncoding = i == 3;
        throwEncoding = i == 4;
        Reply *failure = call(@"photo", photo);
        @try { drain(); } @catch (NSException *e) { CHECK(NO); }
        reject(failure, @"conversion_failed");
        noOutput();
    }
    throwEncoding = NO;
    Reply *image = call(@"photo", photo);
    reject(call(@"video", video), @"busy");
    drain();
    CHECK(image.count == 1 && [image.value[@"mime"] isEqual:@"image/jpeg"] && [image.value[@"bytes"] isEqual:@4]);
    CHECK([files removeItemAtPath:image.value[@"path"] error:NULL]);
    noOutput();
    unsupported = YES;
    Reply *denied = call(@"video", video);
    drain();
    reject(denied, @"conversion_failed");
    unsupported = NO;
    for (int i = 0; i < 2; ++i) {
        Reply *bad = call(@"video", video);
        flush();
        exported(exporter, i ? AVAssetExportSessionStatusCompleted : AVAssetExportSessionStatusFailed, i ? @"" : @"partial");
        reject(bad, @"conversion_failed");
        drain();
        noOutput();
    }
    Reply *waiting = call(@"video", video);
    flush();
    CHECK([exporter.preset isEqual:@"720"]);
    AVAssetExportSession *first = exporter;
    CHECK([data writeToURL:first.outputURL atomically:YES]);
    drain();
    reject(waiting, @"timeout");
    CHECK(first.cancellations == 1);
    noOutput();
    Reply *current = call(@"video", @{@"path":file, @"resolution":@1080});
    flush();
    CHECK(exporter != first && [exporter.preset isEqual:@"1080"]);
    exported(first, AVAssetExportSessionStatusCompleted, @"late");
    CHECK(!current.count && waiting.count == 1);
    noOutput();
    reject(call(@"photo", photo), @"busy");
    exported(exporter, AVAssetExportSessionStatusCompleted, @"movie");
    CHECK(current.count == 1 && [current.value[@"mime"] isEqual:@"video/mp4"] && [current.value[@"bytes"] isEqual:@5]);
    exported(exporter, AVAssetExportSessionStatusFailed, nil);
    CHECK(current.count == 1 && [files fileExistsAtPath:current.value[@"path"]]);
    CHECK([files removeItemAtPath:current.value[@"path"] error:NULL]);
    drain();
    noOutput();
    throwExport = YES;
    Reply *broken = call(@"video", video);
    @try { drain(); } @catch (NSException *e) { CHECK(NO); }
    reject(broken, @"conversion_failed");
    throwExport = NO;
    Reply *closed = call(@"video", video);
    flush();
    exporter.status = AVAssetExportSessionStatusExporting;
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
    reject(closed, @"host_closed");
    CHECK(exporter.cancellations == 1);
    exported(exporter, AVAssetExportSessionStatusCompleted, @"late");
    drain();
    noOutput();
    CHECK([[NSData dataWithContentsOfFile:file] isEqual:data]);
    CHECK([files removeItemAtPath:outside error:NULL]);
    CHECK([files removeItemAtPath:mediaHome error:NULL]);
}
