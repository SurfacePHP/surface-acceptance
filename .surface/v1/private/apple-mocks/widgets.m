#include "framework-tests.h"
static void test(void) {
    expectedBundle = @"SurfaceWidgets.framework";
    expectedClass = @"SurfaceWidgetsHandler";
    NSDictionary *item = @{@"title":@"🌐 Today", @"body":@"5000 шагов"};
    missing(@"update", item, @"missing_framework", @"invalid_framework");
    resolved(@"update", item, @YES);
    resolved(@"update", (@{@"title":@"Title", @"body":@""}), @YES);
    rejected(@"update", item, @YES, @"widget_unavailable", @"widget_unavailable");
    for (id bad in @[@NO, @1, @"true", NSNull.null])
        rejected(@"update", item, bad, nil, @"widget_unavailable");
    lifecycle(@"update", item, @YES, 30, @"widget_timeout", @"widget_unavailable");
    invalidInput(@"pin", @{}, @"widget_unavailable");
    invalidInput(@"unknown", @{}, @"unknown_operation");
    for (id bad in @[@1, @"  ", NSNull.null, [@"é" stringByPaddingToLength:61 withString:@"é" startingAtIndex:0]])
        invalidInput(@"update", (@{@"title":bad, @"body":@""}), @"invalid_request");
    invalidInput(@"update", @{@"title":@"good"}, @"invalid_request");
    invalidInput(@"update", (@{@"title":@"t", @"body":[@"" stringByPaddingToLength:1025
          withString:@"x" startingAtIndex:0]}), @"invalid_request");
    resolved(@"update", item, @YES);
}
