static NSString *mediaHome, *mediaTemp;
#define NSHomeDirectory() mediaHome
#define NSTemporaryDirectory() mediaTemp
#define AVAssetExportPreset1280x720 @"720"
#define AVAssetExportPreset1920x1080 @"1080"
#define AVFileTypeMPEG4 @"mp4"
enum { AVAssetExportSessionStatusWaiting = 1, AVAssetExportSessionStatusExporting,
       AVAssetExportSessionStatusCompleted, AVAssetExportSessionStatusFailed };
@interface AVURLAsset : NSObject
@end
@implementation AVURLAsset
+ (instancetype)URLAssetWithURL:(NSURL *)url options:(NSDictionary *)options {
    CHECK(url.isFileURL && [url.path hasPrefix:mediaHome]);
    return [self new];
}
@end
@interface AVAssetExportSession : NSObject
@property(nonatomic, strong) NSURL *outputURL;
@property(nonatomic, copy) NSString *outputFileType, *preset;
@property(nonatomic) BOOL shouldOptimizeForNetworkUse;
@property(nonatomic) NSInteger status;
@property(nonatomic) unsigned cancellations;
@property(nonatomic, copy) void (^ready)(void);
@property(nonatomic, copy) NSArray *supportedFileTypes;
@end
static AVAssetExportSession *exporter;
static BOOL unsupported, throwExport;
@implementation AVAssetExportSession
- (instancetype)initWithAsset:(AVURLAsset *)asset presetName:(NSString *)preset {
    if ((self = [super init])) {
        self.preset = preset;
        self.supportedFileTypes = unsupported ? @[] : @[AVFileTypeMPEG4];
    }
    return self;
}
- (void)exportAsynchronouslyWithCompletionHandler:(void (^)(void))completion {
    CHECK(self.shouldOptimizeForNetworkUse && [self.outputFileType isEqual:AVFileTypeMPEG4]);
    CHECK([self.outputURL.path.stringByDeletingLastPathComponent isEqual:mediaTemp]);
    exporter = self;
    self.status = AVAssetExportSessionStatusWaiting;
    self.ready = completion;
    if (throwExport) [NSException raise:@"Encoder" format:@"Error"];
}
- (void)cancelExport { ++self.cancellations; }
@end
