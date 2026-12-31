#include "framework-tests.h"
static void test(void) {
    expectedBundle = @"SurfaceStripe.framework";
    expectedClass = @"SurfaceStripePresenter";
    NSDictionary *args = @{@"merchant":@"Example", @"publishableKey":@"pk_test_example",
                           @"clientSecret":@"pi_example_secret_Synthetic", @"country":@"DE",
                           @"appleMerchantId":@"merchant.example.org"};
    reject(call(@"present", args), @"no_presenter");
    testWindow = [UIViewController new];
    testWindow.view = [UIView new];
    UIWindow * __attribute__((objc_precise_lifetime)) window = [UIWindow new];
    testWindow.view.window = window;
    missing(@"present", args, @"missing_stripe_framework", @"invalid_stripe_framework");
    resolved(@"present", args, @"completed");
    for (NSString *error in @[@"cancelled", @"busy", @"payment_failed", @"status_unknown"])
        rejected(@"present", args, @"completed", error, error);
    for (id bad in @[@"paid", @"", @YES, NSNull.null])
        rejected(@"present", args, bad, nil, @"status_unknown");
    lifecycle(@"present", args, @"completed", 270, @"status_unknown", @"status_unknown");
    invalidInput(@"unknown", args, @"unknown_operation");
    for (NSString *field in args) {
        NSMutableDictionary *invalid = [args mutableCopy];
        invalid[field] = NSNull.null;
        invalidInput(@"present", invalid, @"invalid_request");
        invalid[field] = @" ";
        invalidInput(@"present", invalid, @"invalid_request");
    }
    Reply *pending = sendOperation(@"present", args);
    SurfaceCompletion first = answer;
    reject(call(@"present", args), @"busy");
    CHECK(answer == first);
    if (first) first(@"completed", nil);
    flush();
    expect(pending, @"completed");
}
