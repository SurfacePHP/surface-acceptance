#include "framework-tests.h"
static void test(void) {
    expectedBundle = @"SurfaceReporting.framework";
    expectedClass = @"SurfaceReportingBridge";
    NSDictionary *dsn = @{@"dsn":@"https://abc123@reports.example.org/1"};
    NSDictionary *event = @{@"type":@"Exception", @"file":@"demo.php", @"line":@10};
    missing(@"enable", dsn, @"missing_framework", @"missing_framework");
    resolved(@"enable", dsn, @YES);
    NSString *eid = @"0123456789abcdef0123456789abcdef";
    resolved(@"capture", event, eid);
    for (id bad in @[@YES, @"", @"not-an-id", @"00000000000000000000000000000000", NSNull.null])
        rejected(@"capture", event, bad, nil, @"reporting_unavailable");
    rejected(@"capture", event, eid, @"reporting_unavailable", @"reporting_unavailable");
    lifecycle(@"capture", event, eid, 30, @"reporting_timeout", @"reporting_unavailable");
    invalidInput(@"capture", (@{@"type":@"Ex", @"line":@YES, @"file":@"app.php"}), @"invalid_request");
    invalidInput(@"capture", (@{@"type":@"Ex", @"line":@1, @"file":@"/app.php"}), @"invalid_request");
    invalidInput(@"capture", (@{@"type":@"Ex", @"line":@1, @"file":@"code", @"message":@"private"}), @"invalid_request");
    invalidInput(@"unknown", @{}, @"unknown_operation");
    resolved(@"disable", @{}, @YES);
}
