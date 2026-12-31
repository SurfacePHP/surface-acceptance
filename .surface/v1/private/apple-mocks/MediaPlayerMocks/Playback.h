typedef double CMTime;
static CMTime CMTimeMake(int64_t value, int32_t scale) {
    CHECK(scale == 1000);
    return (double)value / scale;
}
static double CMTimeGetSeconds(CMTime time) { return time; }

enum {
    AVPlayerItemStatusFailed = 2,
    AVPlayerTimeControlStatusPlaying = 2,
    AVAudioSessionSetActiveOptionNotifyOthersOnDeactivation = 1
};
#define AVAudioSessionCategoryPlayback @"playback"

@interface AVAudioSession : NSObject
@property(nonatomic) BOOL denyCategory, denyActivation, active;
@property(nonatomic) unsigned categories, activations, deactivations;
+ (instancetype)sharedInstance;
@end
@implementation AVAudioSession
+ (instancetype)sharedInstance {
    static AVAudioSession *session;
    if (!session) session = [self new];
    return session;
}
- (BOOL)setCategory:(NSString *)category error:(NSError **)error {
    CHECK([category isEqual:AVAudioSessionCategoryPlayback]);
    self.categories++;
    return !self.denyCategory;
}
- (BOOL)setActive:(BOOL)active error:(NSError **)error {
    CHECK(active);
    self.activations++;
    if (self.denyActivation) return NO;
    self.active = active;
    return YES;
}
- (BOOL)setActive:(BOOL)active withOptions:(NSUInteger)options error:(NSError **)error {
    CHECK(!active && options == AVAudioSessionSetActiveOptionNotifyOthersOnDeactivation);
    self.deactivations++;
    self.active = active;
    return YES;
}
@end

@interface AVPlayerItem : NSObject
@property(nonatomic, strong) NSURL *url;
@property(nonatomic) NSInteger status;
@end
@implementation AVPlayerItem
+ (instancetype)playerItemWithURL:(NSURL *)url {
    AVPlayerItem *item = [self new];
    item.url = url;
    return item;
}
@end

@interface AVPlayer : NSObject
@property(nonatomic, strong) AVPlayerItem *currentItem;
@property(nonatomic) CMTime currentTime;
@property(nonatomic) NSInteger timeControlStatus;
@property(nonatomic) unsigned pauses;
@end
@implementation AVPlayer
- (void)replaceCurrentItemWithPlayerItem:(AVPlayerItem *)item {
    self.currentItem = item;
    self.currentTime = 0;
}
- (void)play {
    CHECK(self.currentItem && AVAudioSession.sharedInstance.active);
    self.timeControlStatus = AVPlayerTimeControlStatusPlaying;
}
- (void)pause {
    self.pauses++;
    self.timeControlStatus = 0;
}
- (void)seekToTime:(CMTime)time { self.currentTime = time; }
@end

@interface AVPlayerViewController : UIViewController
@property(nonatomic, strong) AVPlayer *player;
@property(nonatomic) BOOL allowsPictureInPicturePlayback, canStartPictureInPictureAutomaticallyFromInline;
@end
@implementation AVPlayerViewController
@end
