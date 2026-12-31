enum { VNRequestTextRecognitionLevelAccurate = 1 };
@interface VNRecognizedText : NSObject
@property(nonatomic, copy) NSString *string;
@end
@implementation VNRecognizedText
@end

@interface VNRecognizedTextObservation : NSObject
@property(nonatomic, strong) VNRecognizedText *candidate;
@end
@implementation VNRecognizedTextObservation
- (NSArray *)topCandidates:(NSUInteger)count {
    CHECK(count == 1);
    return self.candidate ? @[self.candidate] : @[];
}
@end

@interface VNRecognizeTextRequest : NSObject
@property(nonatomic) NSInteger recognitionLevel;
@property(nonatomic, copy) NSArray *results;
@end
@implementation VNRecognizeTextRequest
@end

// Each input byte sequence maps to observations. Missing entry means OCR failed.
static NSDictionary<NSData *, NSArray *> *observations;
static unsigned recognitionCalls;
@interface VNImageRequestHandler : NSObject
@property(nonatomic, strong) NSData *input;
@end
@implementation VNImageRequestHandler
- (instancetype)initWithData:(NSData *)data options:(NSDictionary *)options {
    if ((self = [super init])) self.input = data;
    return self;
}
- (BOOL)performRequests:(NSArray *)requests error:(NSError **)error {
    ++recognitionCalls;
    VNRecognizeTextRequest *request = requests.firstObject;
    CHECK(requests.count == 1 && request.recognitionLevel == VNRequestTextRecognitionLevelAccurate);
    NSArray *lines = observations[self.input];
    if (!lines) return NO;
    NSMutableArray *results = [NSMutableArray array];
    for (id line in lines) {
        VNRecognizedTextObservation *item = [VNRecognizedTextObservation new];
        if (line != NSNull.null) {
            item.candidate = [VNRecognizedText new];
            item.candidate.string = line;
        }
        [results addObject:item];
    }
    request.results = results;
    return YES;
}
@end
