import android.Manifest;
import android.os.Handler;
import com.google.android.gms.tasks.Task;
import com.google.firebase.messaging.*;
import dev.surfacephp.plugins.firebase.Firebase;
import dev.surfacephp.plugins.firebase.Messages;
import dev.surfacephp.plugins.crashreporting.CrashReporting;
import io.sentry.Sentry;
import io.sentry.android.core.SentryAndroid;
import org.json.JSONObject;

public final class Cloud extends CallbackChecks {
    static final String GRANT = Manifest.permission.POST_NOTIFICATIONS;
    static final String DSN = "https://public@127.0.0.1:8443/10";
    static Reply enable(CrashReporting reporting) throws Exception {
        return call(reporting, "enable", "dsn", DSN);
    }
    static Reply capture(CrashReporting reporting) throws Exception {
        return call(reporting, "capture", "file", "/test/private/app.php", "type", "RuntimeException", "line", 20);
    }
    static Object next(Firebase messaging) throws Exception { return call(messaging, "nextEvent").value(); }
    static void permission(Firebase f, int code, int grant) {
        f.onRequestPermissionsResult(code, new String[]{GRANT}, new int[]{grant});
    }
    public static void main(String[] args) {
        scenario("Opt-in only; no third-party SDK takeover", () -> {
            CrashReporting reporting = new CrashReporting();
            Sentry.enabled = true;
            try {
                capture(reporting).error("reporting_unavailable");
                enable(reporting).error("reporting_unavailable");
                assert call(reporting, "disable").value().equals(true);
                close(reporting);
                assert Sentry.enabled;
            } finally { Sentry.enabled = false; }
        });
        scenario("Reject invalid DSNs and refused startup", () -> {
            CrashReporting reporting = new CrashReporting();
            for (String dsn : new String[]{"http://public@example.invalid/10", "https://public@example.invalid:65536/10",
                    "https://public@-wrong.example/10", "https://public@a..b/10", "https://public@a./10"}) {
                call(reporting, "enable", "dsn", dsn).error("reporting_unavailable");
            }
            SentryAndroid.refuse = true;
            try { enable(reporting).error("reporting_unavailable"); }
            finally { SentryAndroid.refuse = false; Sentry.enabled = false; }
        });
        scenario("Redaction, event ID, refusal to change destination, retry, teardown", () -> {
            CrashReporting reporting = new CrashReporting();
            int init = SentryAndroid.starts;
            capture(reporting).error("reporting_unavailable");
            assert enable(reporting).value().equals(true);
            assert enable(reporting).value().equals(true);
            assert SentryAndroid.starts == init + 1 && SentryAndroid.dsn.equals(DSN);
            call(reporting, "enable", "dsn", "https://public@other.invalid/2").error("reporting_unavailable");
            assert capture(reporting).value().equals("1234567890abcdef1234567890abcdef");
            assert Sentry.message.equals("PHP RuntimeException at app.php:20");
            int calls = Sentry.calls;
            call(reporting, "capture", "type", "Bad\nType", "file", "app.php", "line", 14)
                    .error("reporting_unavailable");
            call(reporting, "capture", "type", "Test", "file", "app.php", "line", "14").error("reporting_unavailable");
            assert Sentry.calls == calls;
            Sentry.empty = true;
            try { capture(reporting).error("reporting_unavailable"); }
            finally { Sentry.empty = false; }
            assert call(reporting, "disable").value().equals(true);
            assert call(reporting, "disable").value().equals(true);
            capture(reporting).error("reporting_unavailable");
            assert enable(reporting).value().equals(true);
            close(reporting);
            assert !Sentry.enabled;
            enable(reporting).error("cancelled");
        });
        scenario("Notification permission denial, unavailable presenter and retry", () -> {
            Firebase f = new Firebase();
            Reply denied = call(f, "requestPermission");
            denied.pending();
            call(f, "requestPermission").error("busy");
            permission(f, host.code + 1, 0);
            denied.pending();
            permission(f, host.code, -1);
            assert denied.value().equals(false);
            host.fail = true;
            try { call(f, "requestPermission").error("permission_request_failed"); }
            finally { host.fail = false; }
            Reply granted = call(f, "requestPermission");
            permission(f, host.code, 0);
            assert granted.value().equals(true);
            host.granted.add(GRANT);
            assert call(f, "requestPermission").value().equals(true);
            host.granted.clear();
        });
        scenario("Token opt-in, ordered private queue, restart, limit and failed deletion", () -> {
            Firebase f = new Firebase();
            Messages source = new Messages();
            source.onNewToken("ignored");
            assert next(f) == JSONObject.NULL;
            Reply registration = call(f, "register");
            call(f, "unregister").error("busy");
            FirebaseMessaging.registration.resolve("fixture-token");
            assert registration.value().equals("fixture-token") && FirebaseMessaging.enabled;
            source.onNewToken("never-in-events");
            source.onDeletedMessages();
            source.onMessageReceived(new RemoteMessage("one"));
            close(f);
            f = new Firebase();
            JSONObject token = (JSONObject)next(f);
            assert token.length() == 1 && token.getString("type").equals("tokenChanged");
            assert ((JSONObject)next(f)).getString("type").equals("messagesDeleted");
            JSONObject message = (JSONObject)next(f);
            assert message.getString("id").equals("one") && message.getString("title").equals("Example");
            assert message.getJSONObject("data").getString("sample").equals("test")
                && message.getString("body").equals("One item") && message.getLong("sentAt") == 1700000000000L;
            assert next(f) == JSONObject.NULL;
            for (int i = 0; i < 36; ++i) source.onMessageReceived(new RemoteMessage("msg" + i));
            for (int i = 4; i < 36; ++i) assert ((JSONObject)next(f)).getString("id").equals("msg" + i);
            source.onDeletedMessages();
            Reply removal = call(f, "unregister");
            assert next(f) == JSONObject.NULL && !FirebaseMessaging.enabled;
            FirebaseMessaging.deletion.reject();
            removal.error("unregistration_failed");
            source.onNewToken("ignored");
            assert next(f) == JSONObject.NULL;
            removal = call(f, "unregister");
            FirebaseMessaging.deletion.resolve(null);
            assert removal.value().equals(true);
        });
        scenario("Registration failure, malformed token, failed opt-in and missing service", () -> {
            Firebase f = new Firebase();
            FirebaseMessaging.fail = true;
            try { call(f, "register").error("firebase_unavailable"); }
            finally { FirebaseMessaging.fail = false; }
            Reply failed = call(f, "register");
            FirebaseMessaging.registration.reject();
            failed.error("registration_failed");
            for (String token : new String[]{null, "", "bad token"}) {
                Reply invalid = call(f, "register");
                FirebaseMessaging.registration.resolve(token);
                invalid.error("registration_failed");
            }
            FirebaseMessaging.failChange = true;
            try {
                failed = call(f, "register");
                FirebaseMessaging.registration.resolve("synthetic");
                failed.error("registration_failed");
                assert !FirebaseMessaging.enabled;
                new Messages().onDeletedMessages();
                assert next(f) == JSONObject.NULL;
            } finally { FirebaseMessaging.failChange = false; }
        });
        scenario("FCM deadline, late register result, logout, retry and teardown", () -> {
            Firebase f = new Firebase();
            Reply pending = call(f, "register");
            Task<String> delayed = FirebaseMessaging.registration;
            Handler.fire(60000);
            pending.error("registration_timeout");
            Reply pendingDelete = call(f, "unregister");
            delayed.resolve("stale");
            assert !FirebaseMessaging.enabled;
            pendingDelete.pending();
            Task<Void> deleting = FirebaseMessaging.deletion;
            Handler.fire(60000);
            pendingDelete.error("unregistration_timeout");
            Reply fresh = call(f, "register");
            deleting.resolve(null);
            fresh.pending();
            close(f);
            fresh.error("cancelled");
            FirebaseMessaging.registration.resolve("late");
            assert !FirebaseMessaging.enabled;
            call(f, "register").error("cancelled");
        });
        scenario("Permission timeout, late grant, incorrect callback and destruction", () -> {
            Firebase f = new Firebase();
            Reply expired = call(f, "requestPermission");
            int code = host.code;
            Handler.fire(120000);
            expired.error("permission_timeout");
            Reply next = call(f, "requestPermission");
            permission(f, code, 0);
            next.pending();
            f.onRequestPermissionsResult(host.code, new String[]{"wrong"}, new int[]{0});
            assert next.value().equals(false);
            Reply stopped = call(f, "requestPermission");
            close(f);
            stopped.error("cancelled");
            permission(f, host.code, 0);
        });
        summary();
    }
}
