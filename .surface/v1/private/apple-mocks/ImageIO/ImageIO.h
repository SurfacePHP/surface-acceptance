#ifdef GNUSTEP
typedef const void *CFURLRef;
#define CFSTR(s) ((__bridge CFTypeRef)@s)
#endif
#include_next <ImageIO/ImageIO.h>
#define CGImageDestinationRef void *
#define kCGImageDestinationLossyCompressionQuality ((__bridge CFTypeRef)@"quality")
static NSURL *destination;
static char encoder;
static int writers;
static BOOL noWriter;
#undef CFRelease
static inline void releaseMockImageIO(const void *p) {
    if (p == &encoder) { CHECK(writers > 0); --writers; }
    else releaseMockSource(p);
}
#define CFRelease(p) releaseMockImageIO(p)
static CGImageSourceRef CGImageSourceCreateWithURL(CFURLRef raw, const void *options) {
    NSURL *url = (__bridge NSURL *)raw;
    CHECK([url.path hasPrefix:mediaHome]);
    return CGImageSourceCreateWithData((__bridge CFDataRef)[NSData dataWithContentsOfURL:url], options);
}
static CGImageDestinationRef CGImageDestinationCreateWithURL(CFURLRef raw, CFTypeRef type, size_t count, const void *opts) {
    if (noWriter) return NULL;
    destination = (__bridge NSURL *)raw;
    CHECK(currentQueue != mainQueue && count == 1 && [(__bridge NSString *)type isEqual:@"public.jpeg"]);
    CHECK([destination.path.stringByDeletingLastPathComponent isEqual:mediaTemp]);
    ++writers;
    return &encoder;
}
static void CGImageDestinationAddImage(void *writer, void *image, CFDictionaryRef options) {
    CHECK(writer == &encoder && image == &thumbnail);
    CHECK([[(__bridge NSDictionary *)options objectForKey:@"quality"] doubleValue] == 0.82);
}
static BOOL CGImageDestinationFinalize(void *writer) {
    CHECK(currentQueue != mainQueue && writer == &encoder);
    if (throwEncoding) [NSException raise:@"Encoder" format:@"Error"];
    return [[@"JPEG" dataUsingEncoding:NSUTF8StringEncoding] writeToURL:destination atomically:YES] && !failEncoding;
}
