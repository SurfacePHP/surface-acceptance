@interface UIImage : NSObject
@property(nonatomic, strong) NSData *bytes;
@end
@implementation UIImage
@end

static NSData *UIImageJPEGRepresentation(UIImage *image, CGFloat quality) {
    CHECK(currentQueue != mainQueue && quality == 0.9);
    return image.bytes;
}

@interface VNDocumentCameraScan : NSObject
@property(nonatomic, copy) NSArray<NSData *> *pages;
@property(nonatomic, readonly) NSUInteger pageCount;
@end
@implementation VNDocumentCameraScan
- (NSUInteger)pageCount { return self.pages.count; }
- (UIImage *)imageOfPageAtIndex:(NSUInteger)index {
    UIImage *image = [UIImage new];
    image.bytes = self.pages[index];
    return image;
}
@end

@class VNDocumentCameraViewController;
@protocol VNDocumentCameraViewControllerDelegate
- (void)documentCameraViewControllerDidCancel:(VNDocumentCameraViewController *)camera;
- (void)documentCameraViewController:(VNDocumentCameraViewController *)camera didFailWithError:(NSError *)error;
- (void)documentCameraViewController:(VNDocumentCameraViewController *)camera didFinishWithScan:(VNDocumentCameraScan *)scan;
@end

static BOOL scannerSupported;
@interface VNDocumentCameraViewController : UIViewController
@property(nonatomic, weak) id<VNDocumentCameraViewControllerDelegate> delegate;
@end
@implementation VNDocumentCameraViewController
+ (BOOL)isSupported { return scannerSupported; }
@end
