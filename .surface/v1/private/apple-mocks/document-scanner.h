#import "UIKit/Views.h"

// Keep page files under the runner's per-suite working directory.
static NSString *scanRoot;
#define NSTemporaryDirectory() scanRoot
#ifdef GNUSTEP
#define NSDataWritingFileProtectionComplete 0
#endif
