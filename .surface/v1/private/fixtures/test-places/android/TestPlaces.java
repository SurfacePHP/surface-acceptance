package dev.surfacephp.fixture;

import android.app.Activity;
import android.content.Intent;
import android.graphics.*;
import android.location.Location;
import android.net.Uri;
import android.os.Handler;
import android.os.Looper;
import android.os.SystemClock;
import android.util.Log;
import com.google.android.gms.location.FusedLocationProviderClient;
import com.google.android.gms.location.LocationServices;
import com.google.mlkit.vision.common.InputImage;
import com.google.mlkit.vision.documentscanner.GmsDocumentScanningResult;
import com.google.mlkit.vision.text.TextRecognition;
import com.google.mlkit.vision.text.TextRecognizer;
import com.google.mlkit.vision.text.latin.TextRecognizerOptions;
import dev.surfacephp.app.SurfacePlugin;
import dev.surfacephp.plugins.documentscanner.DocumentScanner;
import java.io.File;
import java.io.FileOutputStream;
import java.util.Arrays;
import java.util.List;
import java.util.function.Consumer;
import org.json.*;

/** Isolated emulator only. This helper never sends an intent to a fence receiver. */
public final class TestPlaces implements SurfacePlugin {
    final Handler main = new Handler(Looper.getMainLooper());
    FusedLocationProviderClient client;
    final DocumentScanner replay = new DocumentScanner();
    File page1, page2;
    boolean replaying;
    int samples;
    boolean closed;

    static JSONObject result(boolean ok) {
        try { return new JSONObject().put("ok", true).put("value", ok); }
        catch (JSONException impossible) { throw new AssertionError(impossible); }
    }

    static Location fix(boolean inside) {
        Location point = new Location("gps");
        point.setLatitude(inside ? 52.52 : 52.50);
        point.setLongitude(inside ? 13.405 : 13.390);
        point.setTime(System.currentTimeMillis());
        point.setElapsedRealtimeNanos(SystemClock.elapsedRealtimeNanos());
        point.setAccuracy(3);
        point.setSpeed(1f);
        return point;
    }

    void move() {
        if (closed || client == null) return;
        boolean inside = samples >= 4 && samples < 14;
        client.setMockLocation(fix(inside)).addOnCompleteListener(sent -> {
            if (closed) return;
            if (!sent.isSuccessful()) { Log.e("TestMotion", "Mock location unavailable"); return; }
            if (++samples == 24) Log.i("TestMotion", "Route completed");
            else main.postDelayed(this::move, 1600);
        });
    }

    static Bitmap bitmap(String text) {
        Bitmap page = Bitmap.createBitmap(1000, 360, Bitmap.Config.ARGB_8888);
        Canvas canvas = new Canvas(page);
        canvas.drawColor(Color.WHITE);
        Paint paint = new Paint(Paint.ANTI_ALIAS_FLAG);
        paint.setTextSize(126);
        paint.setColor(Color.BLACK);
        canvas.drawText(text, 140, 230, paint);
        return page;
    }

    static File jpeg(Activity host, String text) throws Exception {
        File file = File.createTempFile("test-scan-", ".jpg", host.getCacheDir());
        Bitmap image = bitmap(text);
        try (FileOutputStream out = new FileOutputStream(file)) {
            if (!image.compress(Bitmap.CompressFormat.JPEG, 95, out)) throw new IllegalStateException();
        } finally { image.recycle(); }
        return file;
    }

    // Supply only the optional module's result as a double. Android file
    // loading, ML Kit recognition and the complete scanner plugin are real.
    static final class TestPage extends GmsDocumentScanningResult.Page {
        final Uri uri;
        TestPage(File f) { uri = Uri.fromFile(f); }
        @Override public Uri getImageUri() { return uri; }
        @Override public String zza() { return null; }
        @Override public int describeContents() { return 0; }
        @Override public void writeToParcel(android.os.Parcel out, int flags) { throw new AssertionError(); }
    }

    @Override public void onActivityResult(int code, int status, Intent data) {
        if (!replaying || (code & 0xff00) != 0x6d00) return;
        replaying = false;
        GmsDocumentScanningResult result = new GmsDocumentScanningResult() {
            @Override public List<Page> getPages() { return Arrays.asList(new TestPage(page1), new TestPage(page2)); }
            @Override public Pdf getPdf() { return null; }
            @Override public int describeContents() { return 0; }
            @Override public void writeToParcel(android.os.Parcel out, int flags) { throw new AssertionError(); }
        };
        replay.onActivityResult(code, Activity.RESULT_OK, new Intent().putExtra("extra_scanning_result", result));
    }

    void clear() {
        if (page1 != null) page1.delete();
        if (page2 != null) page2.delete();
        page1 = page2 = null;
    }

    @Override public void call(Activity host, String op, JSONObject args, Consumer<JSONObject> done) {
        switch (op) {
            case "begin":
                client = LocationServices.getFusedLocationProviderClient(host.getApplicationContext());
                client.setMockMode(true).addOnCompleteListener(task -> {
                    if (!task.isSuccessful() || closed) { done.accept(result(false)); return; }
                    client.setMockLocation(fix(false)).addOnCompleteListener(location -> {
                        if (!location.isSuccessful() || closed) { done.accept(result(false)); return; }
                        client.getLastLocation().addOnCompleteListener(last -> {
                            Location point = last.isSuccessful() ? last.getResult() : null;
                            done.accept(result(point != null && point.isMock() && Math.abs(point.getLatitude() - 52.50) < 0.0001));
                        });
                    });
                });
                return;
            case "route":
                samples = 0;
                main.postDelayed(this::move, 2500);
                done.accept(result(client != null));
                return;
            case "end":
                if (client == null) { done.accept(result(false)); return; }
                client.setMockMode(false).addOnCompleteListener(t -> done.accept(result(t.isSuccessful() && samples == 24)));
                client = null;
                return;
            case "recognize":
                // Exercise the actual bundled on-device Latin recognizer separately
                // from the optional scanner UI module delivered by Play Services.
                Bitmap page = bitmap("SURFACE");
                TextRecognizer reader = TextRecognition.getClient(TextRecognizerOptions.DEFAULT_OPTIONS);
                reader.process(InputImage.fromBitmap(page, 0)).addOnCompleteListener(t -> {
                    reader.close();
                    page.recycle();
                    done.accept(result(t.isSuccessful() && "SURFACE".equals(t.getResult().getText().trim())));
                });
                return;
            case "fixture":
                try {
                    clear();
                    page1 = jpeg(host, "SURFACE");
                    page2 = jpeg(host, "SECOND");
                    replaying = true;
                    replay.call(host, "scan", args, value -> {
                        replaying = false;
                        done.accept(value);
                    });
                } catch (Exception e) {
                    replaying = false;
                    clear();
                    done.accept(result(false));
                }
                return;
            case "clear":
                clear();
                done.accept(result(true));
                return;
            default: done.accept(result(false));
        }
    }

    @Override public void onHostDestroyed() {
        closed = true;
        replay.onHostDestroyed();
        clear();
        main.removeCallbacksAndMessages(null);
        if (client != null) client.setMockMode(false);
    }
}
