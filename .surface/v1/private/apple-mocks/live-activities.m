#include "framework-tests.h"
static void test(void) {
    expectedBundle = @"SurfaceLiveActivities.framework";
    expectedClass = @"SurfaceLiveActivitiesHandler";
    NSDictionary *item = @{@"id":@"", @"title":@"Delivery", @"progress":@0.25};
    NSString *key = @"x-34_7";
    missing(@"start", item, @"missing_framework", @"invalid_framework");
    resolved(@"start", item, key);
    rejected(@"start", item, nil, @"disabled", @"disabled");
    for (id bad in @[@YES, @"", @"bad/id", NSNull.null])
        rejected(@"start", item, bad, nil, @"invalid_activity");
    lifecycle(@"start", item, key, 30, @"activity_timeout", @"activity_unavailable");
    for (NSString *op in @[@"update", @"end"]) {
        NSDictionary *update = @{@"id":key, @"title":@"Finished", @"progress":@1};
        resolved(op, update, key);
        rejected(op, update, @"different", nil, @"invalid_activity");
        rejected(op, update, nil, @"not_found", @"not_found");
        invalidInput(op, item, @"invalid_request");
        invalidInput(@"start", update, @"invalid_request");
    }
    for (id progress in @[@NO, @(-0.1), @1.1, NSNull.null, @"1", @(NAN), @(INFINITY)])
        invalidInput(@"start", (@{@"id":@"", @"title":@"T", @"progress":progress}), @"invalid_request");
    invalidInput(@"start", (@{@"id":@"", @"title":@" ", @"progress":@1}), @"invalid_request");
    invalidInput(@"stop", item, @"unknown_operation");
    resolved(@"start", item, key);
}
