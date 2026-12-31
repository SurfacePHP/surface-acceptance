package dev.surfacephp.plugins.firebase;

import android.app.Activity;
import android.os.Bundle;
import com.google.firebase.messaging.FirebaseMessaging;
import com.google.firebase.messaging.RemoteMessage;
import dev.surfacephp.app.SurfacePlugin;
import io.sentry.Sentry;
import io.sentry.SentryLevel;
import io.sentry.SentryOptions;
import java.util.function.Consumer;
import org.json.*;

/** Offline instrumented build only. Never collect, log or export a provider payload. */
public final class TestCloud implements SurfacePlugin {
    private volatile String observed;

    private boolean check(Activity host, String op, JSONObject args) {
        switch (op) {
            case "defaults":
                return !Sentry.isEnabled() && !FirebaseMessaging.getInstance().isAutoInitEnabled();
            case "observe":
                if (!Sentry.isEnabled()) return false;
                SentryOptions options = Sentry.getCurrentScopes().getOptions();
                if (options.isSendDefaultPii() || options.isEnableAutoSessionTracking()
                        || options.getBeforeSend() != null) return false;
                observed = null;
                options.setBeforeSend((event, hint) -> {
                    if (event.getEventId() != null && event.getLevel() == SentryLevel.ERROR && event.getMessage() != null
                            && event.getMessage().getFormatted() != null
                            && event.getMessage().getFormatted().matches("PHP RuntimeException at app\\.php:[0-9]+")) {
                        observed = event.getEventId().toString();
                    }
                    return event;
                });
                return true;
            case "observed":
                return observed != null && observed.equals(args.opt("id"));
            case "queue":
            case "ignored":
                // Simulate FCM passing an on-device RemoteMessage after consent.
                if ("queue".equals(op)) Messages.enable(host, true);
                Bundle payload = new Bundle();
                payload.putString("google.message_id", "test-notification");
                payload.putLong("google.sent_time", 1700000000000L);
                payload.putString("example", "Fixture Ω");
                Messages.received(host, new RemoteMessage(payload));
                return true;
            default: return false;
        }
    }

    @Override public void call(Activity host, String op, JSONObject args, Consumer<JSONObject> done) {
        try {
            done.accept(new JSONObject().put("ok", true).put("value", check(host, op, args)));
        } catch (JSONException impossible) { throw new AssertionError(impossible); }
    }
}
