import android.app.Activity;
import android.content.*;
import android.os.Handler;
import com.google.android.gms.location.*;
import com.google.android.gms.tasks.Task;
import com.google.mlkit.vision.documentscanner.*;
import com.google.mlkit.vision.documentscanner.GmsDocumentScanningResult.Page;
import com.google.mlkit.vision.text.*;
import dev.surfacephp.plugins.documentscanner.DocumentScanner;
import dev.surfacephp.plugins.geofencing.Geofencing;
import java.util.*;
import org.json.*;

public final class Places extends CallbackChecks {
    static final String A = "content://scanner/a";
    static final String B = "content://scanner/b";

    static Reply start(DocumentScanner scan, int pages, boolean ocr) throws Exception {
        Reply pending = call(scan, "scan", "pages", pages, "ocr", ocr);
        pending.pending();
        assert GmsDocumentScannerOptions.limit == pages;
        host.code = -1;
        GmsDocumentScanning.start.resolve(new IntentSender());
        assert host.code > 0;
        return pending;
    }
    static void pages(DocumentScanner scan, String... items) {
        GmsDocumentScanningResult.pages = new ArrayList<>();
        for (String item : items) GmsDocumentScanningResult.pages.add(new Page(item));
        scan.onActivityResult(host.code, Activity.RESULT_OK, new Intent());
    }
    static Reply add(Geofencing plugin) throws Exception {
        return call(plugin, "add", "id", "zone", "latitude", 52.52, "longitude", 13.405, "radius", 150);
    }
    static Reply remove(Geofencing plugin) throws Exception {
        return call(plugin, "remove", "id", "zone");
    }
    static void event(int kind, String name) {
        GeofencingEvent.kind = kind;
        GeofencingEvent.fences = Collections.singletonList(new Geofence.Builder().setRequestId(name).build());
        new Geofencing.Receiver().onReceive(host, new Intent());
    }
    public static void main(String[] args) {
        scenario("scanner rejects excess pages, no pages and unsupported URI", () -> {
            DocumentScanner plugin = new DocumentScanner();
            Reply over = start(plugin, 1, false);
            pages(plugin, A, B);
            over.error("scan_failed");
            Reply empty = start(plugin, 1, false);
            pages(plugin);
            empty.error("scan_failed");
            for (String url : new String[]{"file:///tmp/unexpected.jpg", "https://provider.invalid/a", "content:///nohost"}) {
                Reply invalid = start(plugin, 1, false);
                pages(plugin, url);
                invalid.error("page_failed");
            }
        });
        scenario("scan cancellation, stale result, non-OCR and OCR success", () -> {
            DocumentScanner plugin = new DocumentScanner();
            Reply cancel = start(plugin, 1, false);
            int old = host.code;
            call(plugin, "scan", "pages", 1, "ocr", false).error("busy");
            plugin.onActivityResult(old, 0, null);
            assert cancel.value() == JSONObject.NULL;
            Reply jpeg = start(plugin, 2, false);
            plugin.onActivityResult(old, 0, null);
            jpeg.pending();
            pages(plugin, A, B);
            JSONArray files = (JSONArray)jpeg.value();
            assert files.length() == 2 && files.getJSONObject(0).getString("uri").equals(A);
            assert files.getJSONObject(1).getString("text").isEmpty();
            Reply ocr = start(plugin, 2, true);
            pages(plugin, A, B);
            TextRecognizer.next().resolve(new Text("SURFACE"));
            ocr.pending();
            TextRecognizer.next().resolve(new Text("Ω"));
            JSONArray rows = (JSONArray)ocr.value();
            assert rows.length() == 2 && rows.getJSONObject(0).getString("text").equals("SURFACE");
            assert rows.getJSONObject(1).getString("text").equals("Ω");
            assert TextRecognizer.count == 0;
        });
        scenario("scanner non-coercing argument checks and provider failure", () -> {
            DocumentScanner plugin = new DocumentScanner();
            call(plugin, "scan", "pages", "1", "ocr", true).error("invalid_scan");
            call(plugin, "scan", "pages", 1, "ocr", 1).error("invalid_scan");
            Reply pending = call(plugin, "scan", "pages", 1, "ocr", false);
            GmsDocumentScanning.start.reject();
            pending.error("scanner_unavailable");
            host.fail = true;
            try {
                Reply failure = call(plugin, "scan", "pages", 1, "ocr", true);
                GmsDocumentScanning.start.resolve(new IntentSender());
                failure.error("scanner_unavailable");
            } finally { host.fail = false; }
        });
        scenario("scanner launch deadline with late callback after retry", () -> {
            DocumentScanner plugin = new DocumentScanner();
            Reply pending = call(plugin, "scan", "pages", 1, "ocr", true);
            Task<IntentSender> old = GmsDocumentScanning.start;
            Handler.fire(30000);
            pending.error("scanner_timeout");
            Reply retry = call(plugin, "scan", "pages", 1, "ocr", false);
            host.code = -1;
            old.resolve(new IntentSender());
            assert host.code == -1;
            GmsDocumentScanning.start.resolve(new IntentSender());
            Handler.fire(240000);
            retry.error("scanner_timeout");
            assert host.code > 0 && host.finished == host.code;
        });
        scenario("OCR failure, size, timeout, late reply and teardown", () -> {
            DocumentScanner plugin = new DocumentScanner();
            Reply error = start(plugin, 1, true);
            pages(plugin, A);
            TextRecognizer.next().reject();
            error.error("ocr_failed");
            Reply large = start(plugin, 1, true);
            pages(plugin, A);
            TextRecognizer.next().resolve(new Text(new String(new char[65537])));
            large.error("ocr_failed");
            Reply expired = start(plugin, 1, true);
            pages(plugin, A);
            Task<Text> late = TextRecognizer.next();
            Handler.fire(240000);
            expired.error("scanner_timeout");
            assert TextRecognizer.count == 0;
            Reply retry = start(plugin, 1, true);
            pages(plugin, A);
            Task<Text> stopped = TextRecognizer.next();
            late.resolve(new Text("OLD"));
            retry.pending();
            close(plugin);
            retry.error("cancelled");
            assert TextRecognizer.count == 0;
            stopped.resolve(new Text("late"));
            call(plugin, "scan", "pages", 1, "ocr", true).error("cancelled");
        });
        scenario("pending scan intent invalidated on teardown", () -> {
            DocumentScanner plugin = new DocumentScanner();
            Reply pending = call(plugin, "scan", "pages", 1, "ocr", true);
            close(plugin);
            pending.error("cancelled");
            host.code = -1;
            GmsDocumentScanning.start.resolve(new IntentSender());
            assert host.code == -1;
        });
        scenario("location permissions, registration, persistence, drain and removal", () -> {
            Geofencing plugin = new Geofencing();
            add(plugin).error("background_location_required");
            host.granted.add("android.permission.ACCESS_FINE_LOCATION");
            add(plugin).error("background_location_required");
            host.granted.add("android.permission.ACCESS_BACKGROUND_LOCATION");
            Reply registered = add(plugin);
            GeofencingClient.result.resolve(null);
            assert registered.value().equals(true);
            assert "zone".equals(GeofencingClient.id);
            close(plugin);
            event(1, "zone"); event(2, "zone");
            GeofencingEvent.error = true; event(1, "zone"); GeofencingEvent.error = false;
            event(4, "zone"); event(1, "invalid!");
            plugin = new Geofencing();
            JSONArray queued = (JSONArray)call(plugin, "drain").value();
            assert queued.length() == 2 : queued.length();
            assert queued.getJSONObject(0).getString("event").equals("enter");
            assert queued.getJSONObject(1).getString("event").equals("exit");
            assert queued.getJSONObject(0).length() == 3 && queued.getJSONObject(1).getLong("time") > 0;
            assert ((JSONArray)call(plugin, "drain").value()).length() == 0;
            for (int i = 0; i < 103; i++) event(1 + (i % 2), "zone");
            queued = (JSONArray)call(plugin, "drain").value();
            assert queued.length() == 100 && queued.getJSONObject(0).getString("event").equals("exit");
            for (int i = 0; i < 2; ++i) {
                Reply removed = remove(plugin);
                GeofencingClient.result.resolve(null);
                assert removed.value().equals(true);
            }
        });
        scenario("fence deadline, busy, cleanup and provider failure", () -> {
            Geofencing plugin = new Geofencing();
            Reply pending = add(plugin);
            Task<Void> original = GeofencingClient.result;
            remove(plugin).error("busy");
            int count = GeofencingClient.removed;
            Handler.fire(30000);
            pending.error("monitoring_timeout");
            original.resolve(null);
            assert GeofencingClient.removed > count;
            Reply retry = add(plugin);
            GeofencingClient.result.reject();
            retry.error("fence_failed");
            Reply cleanup = remove(plugin);
            GeofencingClient.result.reject();
            cleanup.error("fence_failed");
            GeofencingClient.fail = true;
            try { add(plugin).error("monitoring_unavailable"); }
            finally { GeofencingClient.fail = false; }
        });
        scenario("late fence completion cannot cancel a newer registration", () -> {
            Geofencing plugin = new Geofencing();
            Reply stopped = add(plugin);
            Task<Void> first = GeofencingClient.result;
            close(plugin);
            stopped.error("cancelled");
            add(plugin).error("cancelled");
            plugin = new Geofencing();
            Reply next = add(plugin);
            GeofencingClient.result.resolve(null);
            assert next.value().equals(true);
            int count = GeofencingClient.removed;
            first.resolve(null);
            assert GeofencingClient.removed == count;
        });
        scenario("invalid native coordinates and radius", () -> {
            Geofencing plugin = new Geofencing();
            call(plugin, "add", "id", "zone", "latitude", 120, "longitude", 0, "radius", 150).error("invalid_fence");
            call(plugin, "add", "id", "zone", "latitude", 52.52, "longitude", 13.405, "radius", 150.0).error("invalid_fence");
            call(plugin, "remove", "id", 100).error("invalid_fence");
            call(plugin, "unknown", "id", "zone").error("invalid_fence");
        });
        summary();
    }
}
