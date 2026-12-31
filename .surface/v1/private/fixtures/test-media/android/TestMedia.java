package dev.surfacephp.fixture;

import android.app.Activity;
import android.os.Handler;
import android.os.Looper;
import dev.surfacephp.app.SurfacePlugin;
import dev.surfacephp.plugins.media.MediaPipeline;
import dev.surfacephp.plugins.mediaplayer.MediaPlayer;
import java.io.File;
import java.util.ArrayList;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;

/** Calls the real plugin's lifecycle hook while the host still exists to inspect its resources. */
public final class TestMedia implements SurfacePlugin {
    private static JSONObject check(boolean ok) {
        try {
            return new JSONObject().put("ok", true).put("value", ok);
        } catch (JSONException impossible) { throw new AssertionError(impossible); }
    }

    @Override public void call(Activity host, String op, JSONObject args, Consumer<JSONObject> done) {
        ArrayList<JSONObject> responses = new ArrayList<>();
        SurfacePlugin plugin;
        if ("photo".equals(op) || "video".equals(op)) {
            plugin = new MediaPipeline();
        } else if ("play".equals(op)) {
            plugin = new MediaPlayer();
        } else {
            done.accept(check(false));
            return;
        }
        plugin.call(host, op, args, responses::add);
        plugin.onHostDestroyed();
        plugin.onHostDestroyed();
        new Handler(Looper.getMainLooper()).postDelayed(() -> {
            File[] pending = host.getCacheDir().listFiles((dir, name) -> name.startsWith("surface-media-"));
            boolean completed = responses.size() == 1 && !responses.get(0).optBoolean("ok")
                    && "cancelled".equals(responses.get(0).optString("error"));
            done.accept(check(completed && pending != null && pending.length == 0));
        }, 1200);
    }
}
