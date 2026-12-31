static NSString *const prefix = @"dev.surfacephp.fixture://open";
static void inject(NSString *url, BOOL valid) {
#ifdef SURFACE_TEST_MACOS
    expect(call(@"receive", @{@"url":url}), @(valid));
#else
    surface_deep_links_open(url.UTF8String);
#endif
}
static void next(NSString *url) {
#ifdef SURFACE_TEST_MACOS
    expect(call(@"next", @{}), url);
#else
    expect(call(@"next", @{}), url ?: NSNull.null);
#endif
}
static void test(void) {
#ifdef SURFACE_TEST_MACOS
    expect(call(@"scheme", @{}), @"dev.surfacephp.fixture");
    expect(call(@"receive", @{@"url":NSNull.null}), @NO);
#else
    CHECK(!strcmp(surface_deep_links_scheme(), "dev.surfacephp.fixture"));
    surface_deep_links_open(NULL);
#endif
    next(nil);
    reject(call(@"unknown", @{}), @"unknown");
    for (NSString *url in @[@"", @"other://open/page", @"dev.surfacephp.fixture://other",
        @"dev.surfacephp.fixture://open@other/inbox", @"dev.surfacephp.fixture://name@open/page",
        @"dev.surfacephp.fixture://open:443/", @"dev.surfacephp.fixture://open:/",
        @"dev.surfacephp.fixture://%6fpen/inbox", @"dev.surfacephp.fixture://open/a\\b",
        @"dev.surfacephp.fixture://open/a\nb", @"dev.surfacephp.fixture://open/a b",
        [[prefix stringByAppendingString:@"/"] stringByPaddingToLength:8193 withString:@"x" startingAtIndex:0]]) {
        inject(url, NO);
        next(nil);
    }
    for (NSString *url in @[prefix, @"DEV.SURFACEPHP.FIXTURE://open/one",
        @"dev.surfacephp.fixture://open/search?query=a%20b#anchor"]) {
        inject(url, YES);
        next(url);
        next(nil);
    }
    for (int i = 0; i < 20; ++i) inject([prefix stringByAppendingFormat:@"/%i", i], YES);
    for (int i = 4; i < 20; ++i) next([prefix stringByAppendingFormat:@"/%i", i]);
    next(nil);
    inject(prefix, YES);
    next(prefix);
    next(nil);
}
