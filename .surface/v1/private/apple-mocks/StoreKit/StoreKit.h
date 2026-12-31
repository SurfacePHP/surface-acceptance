// In-memory fixture. No StoreKit framework, receipts or account prompts.
#ifdef GNUSTEP
// GNUstep exposes the currency through the dictionary API only.
@interface NSLocale (SurfaceTestStoreCurrency)
@property(nonatomic, readonly) NSString *currencyCode;
@end
@implementation NSLocale (SurfaceTestStoreCurrency)
- (NSString *)currencyCode { return [self objectForKey:NSLocaleCurrencyCode]; }
@end
#endif
#define SKErrorDomain @"Store fixture"
enum { SKErrorPaymentCancelled = 2 };
enum {
    SKPaymentTransactionStatePurchasing, SKPaymentTransactionStatePurchased,
    SKPaymentTransactionStateFailed, SKPaymentTransactionStateRestored, SKPaymentTransactionStateDeferred
};
@class SKProductsRequest, SKProductsResponse, SKRequest, SKPaymentQueue, SKPaymentTransaction;
@protocol SKProductsRequestDelegate
- (void)request:(SKRequest *)request didFailWithError:(NSError *)error;
- (void)productsRequest:(SKProductsRequest *)request didReceiveResponse:(SKProductsResponse *)response;
@end
@protocol SKPaymentTransactionObserver
- (void)paymentQueue:(SKPaymentQueue *)queue updatedTransactions:(NSArray *)items;
- (void)paymentQueueRestoreCompletedTransactionsFinished:(SKPaymentQueue *)queue;
- (void)paymentQueue:(SKPaymentQueue *)queue restoreCompletedTransactionsFailedWithError:(NSError *)error;
@end
@interface SKProductSubscriptionPeriod : NSObject
@property(nonatomic) NSUInteger unit, numberOfUnits;
@end
@implementation SKProductSubscriptionPeriod
@end
@interface SKProduct : NSObject
@property(nonatomic, copy) NSString *productIdentifier, *localizedTitle, *localizedDescription;
@property(nonatomic, strong) NSLocale *priceLocale;
@property(nonatomic, strong) NSDecimalNumber *price;
@property(nonatomic, strong) SKProductSubscriptionPeriod *subscriptionPeriod;
@end
@implementation SKProduct
@end
@interface SKProductsResponse : NSObject
@property(nonatomic, copy) NSArray *products;
@end
@implementation SKProductsResponse
@end
static BOOL throwLookup, throwPayment, throwRestore, throwFinish, enabled = YES;
static SKProductsRequest *lookup;
@interface SKRequest : NSObject
@property(nonatomic, weak) id<SKProductsRequestDelegate> delegate;
@property(nonatomic) unsigned cancels;
@end
@implementation SKRequest
- (void)cancel { ++self.cancels; [self.delegate request:self didFailWithError:problem(42)]; }
@end
@interface SKProductsRequest : SKRequest
@property(nonatomic, copy) NSSet *identifiers;
@end
@implementation SKProductsRequest
- (instancetype)initWithProductIdentifiers:(NSSet *)identifiers {
    CHECK(identifiers.count == 1);
    if ((self = [super init])) self.identifiers = identifiers;
    return self;
}
- (void)start {
    CHECK(currentQueue == mainQueue && self.delegate);
    lookup = self;
    if (throwLookup) [NSException raise:@"Store" format:@"Lookup unavailable"];
}
@end
@interface SKPayment : NSObject
@property(nonatomic, copy) NSString *productIdentifier;
@property(nonatomic) NSInteger quantity;
@end
@implementation SKPayment
+ (instancetype)paymentWithProduct:(SKProduct *)product {
    SKPayment *payment = [self new];
    payment.productIdentifier = product.productIdentifier;
    payment.quantity = 1;
    return payment;
}
@end
@interface SKPaymentTransaction : NSObject
@property(nonatomic, strong) SKPayment *payment;
@property(nonatomic) NSInteger transactionState;
@property(nonatomic, copy) NSString *transactionIdentifier;
@property(nonatomic, strong) SKPaymentTransaction *originalTransaction;
@property(nonatomic, strong) NSError *error;
@end
@implementation SKPaymentTransaction
@end
static unsigned observers, removals, restores, payments;
static NSMutableArray *finished;
static SKPayment *submitted;
@interface SKPaymentQueue : NSObject
@property(nonatomic, strong) id<SKPaymentTransactionObserver> observer;
@property(nonatomic, copy) NSArray *transactions;
@end
@implementation SKPaymentQueue
+ (instancetype)defaultQueue {
    static SKPaymentQueue *queue;
    if (!queue) { queue = [self new]; finished = [NSMutableArray array]; }
    return queue;
}
+ (BOOL)canMakePayments { return enabled; }
- (void)addTransactionObserver:(id)observer {
    CHECK(!self.observer && currentQueue == mainQueue);
    self.observer = observer;
    ++observers;
}
- (void)removeTransactionObserver:(id)observer {
    CHECK(self.observer == observer && currentQueue == mainQueue);
    self.observer = nil;
    ++removals;
}
- (void)addPayment:(SKPayment *)payment {
    CHECK(self.observer && currentQueue == mainQueue);
    if (throwPayment) [NSException raise:@"Store" format:@"Offline"];
    ++payments;
    submitted = payment;
}
- (void)finishTransaction:(SKPaymentTransaction *)tx {
    CHECK(self.observer && currentQueue == mainQueue);
    if (throwFinish) [NSException raise:@"Store" format:@"Cannot finish"];
    [finished addObject:tx];
    NSMutableArray *rows = [self.transactions mutableCopy];
    [rows removeObjectIdenticalTo:tx];
    self.transactions = rows;
}
- (void)restoreCompletedTransactions {
    CHECK(self.observer && currentQueue == mainQueue);
    if (throwRestore) [NSException raise:@"Store" format:@"Store busy"];
    ++restores;
}
@end
