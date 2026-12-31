static NSString *const earlier = @"a0a0a0a0a0a0a0a0a0a0a0a0a0a0a0a0";
static NSString *const later = @"b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0";
static NSString *inboxPath;
static NSString *at(NSString *path, NSString *child) { return [path stringByAppendingPathComponent:child]; }
static NSString *entry(NSString *key) { return at(inboxPath, key); }
static void folder(NSString *path) {
    CHECK([NSFileManager.defaultManager createDirectoryAtPath:path withIntermediateDirectories:YES
                                                 attributes:nil error:NULL]);
}
static void save(NSString *path, NSString *text) {
    CHECK([text writeToFile:path atomically:YES encoding:NSUTF8StringEncoding error:NULL]);
}
static void metadata(NSString *key, id share) {
    NSData *json = [NSJSONSerialization dataWithJSONObject:share options:0 error:NULL];
    CHECK([json writeToFile:at(entry(key), @"share.json") atomically:YES]);
}
static Reply *ask(NSString *op, NSDictionary *args) {
    Reply *r = call(op, args);
    flush();
    return r;
}
static Reply *peek(void) { return ask(@"peek", @{}); }
static Reply *discard(id key) { return ask(@"remove", @{@"id":key}); }
static void empty(void) {
#ifdef SURFACE_TEST_MACOS
    expect(peek(), nil);
#else
    expect(peek(), NSNull.null);
#endif
}
static void damaged(NSString *kind) {
    Reply *r = peek();
    reject(r, kind);
    CHECK([r.error containsString:earlier]);
}
static void test(void) {
    reject(peek(), @"missing_app_group");
    purposes = @{@"SurfaceShareGroup":@"group.dev.surfacephp.test"};
    reject(peek(), @"missing_app_group");
    NSString *base = at(NSFileManager.defaultManager.currentDirectoryPath, @"Group Ω");
    folder(base);
    testContainer = [NSURL fileURLWithPath:base isDirectory:YES];
    inboxPath = at(base, @"SurfaceInbox");
    reject(ask(@"append", @{}), @"unknown_operation");
    for (id bad in @[@"", @"../outside", @1, NSNull.null, earlier.uppercaseString, [earlier substringFromIndex:1]])
        reject(discard(bad), @"invalid_id");
    empty();
    expect(discard(earlier), @YES);
    folder(at(inboxPath, [@"." stringByAppendingString:earlier]));
    empty();
    NSString *dir = entry(earlier);
    folder(dir);
    NSString *file = at(dir, @"0.bin"), *info = at(dir, @"share.json");
    NSDictionary *item = @{@"name":@"0.bin", @"bytes":@4, @"mime":@"text/plain"};
    NSString *text = @"Test 👋\nRésumé";
    NSDictionary *valid = @{@"text":text, @"files":@[item]};
    NSDictionary *result = @{@"text":text, @"id":earlier,
        @"files":@[@{@"path":file, @"bytes":@4, @"mime":@"text/plain"}]};
    save(file, @"file");
    metadata(earlier, valid);
    expect(peek(), result);
    expect(peek(), result);
    save(info, @"{broken");
    damaged(@"invalid_share");
    NSArray *wrong = @[@[], @{}, @{@"text":@42, @"files":@[]}, @{@"text":NSNull.null, @"files":@[]},
        @{@"text":[@"a" stringByPaddingToLength:65537 withString:@"b" startingAtIndex:0], @"files":@[]},
        @{@"text":text, @"files":@[item,item,item,item,item,item,item,item,item]}];
    for (id value in wrong) {
        metadata(earlier, value);
        damaged(@"invalid_share");
    }
    for (id bad in @[@NO, @4.5, @"4", @(-1), @3, NSNull.null]) {
        metadata(earlier, @{@"text":text, @"files":@[@{@"name":@"0.bin", @"bytes":bad}]});
        damaged(@"invalid_file");
    }
    for (id bad in @[@1, @{}, @{@"name":@"../outside", @"bytes":@4},
          @{@"name":@"0.bin", @"bytes":@4, @"mime":@44}, @{@"name":@"0.bin", @"bytes":@4, @"mime":@"a\nb"}]) {
        metadata(earlier, @{@"text":text, @"files":@[bad]});
        damaged(@"invalid_file");
    }
    metadata(earlier, valid);
    CHECK(!unlink(file.fileSystemRepresentation));
    damaged(@"invalid_file");
    NSString *other = at(base, @"other");
    save(other, @"file");
    CHECK(!symlink(other.fileSystemRepresentation, file.fileSystemRepresentation));
    damaged(@"invalid_file");
    CHECK(!unlink(file.fileSystemRepresentation));
    CHECK(!link(other.fileSystemRepresentation, file.fileSystemRepresentation));
    damaged(@"invalid_file");
    CHECK(!unlink(file.fileSystemRepresentation));
    CHECK(!mkfifo(file.fileSystemRepresentation, 0600));
    damaged(@"invalid_file");
    CHECK(!unlink(file.fileSystemRepresentation));
    save(file, @"file");
    CHECK(!truncate(file.fileSystemRepresentation, 33554432));
    save(at(dir, @"1.bin"), @"x");
    metadata(earlier, @{@"text":NSNull.null, @"files":@[@{@"name":@"0.bin", @"bytes":@33554432},
                                                           @{@"name":@"1.bin", @"bytes":@1}]});
    damaged(@"invalid_file");
    CHECK(!truncate(file.fileSystemRepresentation, 4));
    CHECK(!unlink(at(dir, @"1.bin").fileSystemRepresentation));
    metadata(earlier, valid);
    NSString *outsideInfo = at(base, @"metadata");
    CHECK(!rename(info.fileSystemRepresentation, outsideInfo.fileSystemRepresentation));
    CHECK(!symlink(outsideInfo.fileSystemRepresentation, info.fileSystemRepresentation));
    damaged(@"invalid_share");
    CHECK(!unlink(info.fileSystemRepresentation));
    metadata(earlier, valid);
    CHECK(!truncate(info.fileSystemRepresentation, 524289));
    damaged(@"invalid_share");
    metadata(earlier, valid);
    expect(peek(), result);
    folder(entry(later));
    metadata(later, @{@"files":@[], @"text":@"next"});
    expect(peek(), result);
    expect(discard(earlier), @YES);
    expect(discard(earlier), @YES);
    expect(peek(), (@{@"files":@[], @"text":@"next", @"id":later}));
    expect(discard(later), @YES);
    empty();
    CHECK(!symlink(base.fileSystemRepresentation, dir.fileSystemRepresentation));
    damaged(@"invalid_share");
    expect(discard(earlier), @YES);
    CHECK([NSFileManager.defaultManager fileExistsAtPath:other]);
    empty();
    NSString *moved = at(base, @"pending");
    CHECK(!rename(inboxPath.fileSystemRepresentation, moved.fileSystemRepresentation));
    CHECK(!symlink(moved.fileSystemRepresentation, inboxPath.fileSystemRepresentation));
    reject(peek(), @"inbox_unavailable");
    reject(discard(earlier), @"inbox_unavailable");
    CHECK(!unlink(inboxPath.fileSystemRepresentation));
    CHECK(!rename(moved.fileSystemRepresentation, inboxPath.fileSystemRepresentation));
    empty();
    drain();
    folder(dir);
    save(file, @"file");
    metadata(earlier, valid);
    for (int attempt = 0; attempt < 3; ++attempt) {
        NSString *op = attempt == 2 ? @"peek" : @"remove";
        NSDictionary *params = @{@"id":earlier};
#ifdef SURFACE_TEST_MACOS
        Reply *pending = [Reply new];
        ++calls;
        pending.token = invokeABI(op, params)[@"value"][@"request"];
        CHECK(pending.token.length);
        fire(0);
#else
        Reply *pending = call(op, params);
#endif
        if (attempt == 2) fire(0);
        if (attempt == 1) {
#ifdef SURFACE_TEST_MACOS
            surface_plugin_shutdown();
            surface_plugin_shutdown();
#else
            [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
#endif
            reject(pending, @"closed");
        } else {
            fire(30);
            reject(pending, @"inbox_timeout");
        }
        drain();
        CHECK(pending.count == 1);
        expect(peek(), result);
        drain();
    }
    expect(discard(earlier), @YES);
    empty();
}
