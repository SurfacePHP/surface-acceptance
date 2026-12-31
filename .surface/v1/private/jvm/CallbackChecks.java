import android.app.Activity;
import android.os.Handler;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.*;

public abstract class CallbackChecks {
    static final Activity host = new Activity();
    static int started, completed, failed;
    interface Scenario { void run() throws Exception; }

    static void scenario(String name, Scenario action) {
        try {
            int pending = started - completed;
            action.run();
            assert pending == started - completed : "Unresolved operation";
            Handler.idle();
            System.out.println("PASS " + name);
        } catch (Throwable error) {
            ++failed;
            System.out.println("FAIL " + name);
            error.printStackTrace(System.out);
        }
    }
    static void summary() {
        System.out.printf("%d calls, %d completions, %d failed scenarios%n", started, completed, failed);
        if (failed != 0 || started != completed || started == 0) throw new AssertionError("Incomplete cases");
    }
    static final class Reply implements Consumer<JSONObject> {
        JSONObject result;
        @Override public void accept(JSONObject answer) {
            assert result == null && answer != null : "Repeated callback";
            result = answer;
            ++completed;
        }
        void pending() { assert result == null : "Expected deferred completion"; }
        void error(String expected) {
            assert result != null : "Missing error: " + expected;
            assert Boolean.FALSE.equals(result.opt("ok")) && !result.has("value")
                && expected.equals(result.opt("error")) : "Expected " + expected + ", got " + result.opt("error");
        }
        Object value() {
            assert result != null && Boolean.TRUE.equals(result.opt("ok"))
                && !result.has("error") && result.has("value") : "Missing result";
            return result.opt("value");
        }
    }
    static Reply call(SurfacePlugin plugin, String op, Object... args) throws JSONException {
        assert args.length % 2 == 0;
        JSONObject payload = new JSONObject();
        for (int i = 0; i < args.length; i += 2) payload.put((String)args[i], args[i+1]);
        Reply reply = new Reply();
        ++started;
        plugin.call(host, op, payload, reply);
        return reply;
    }
    static void close(SurfacePlugin plugin) {
        plugin.onHostDestroyed();
        plugin.onHostDestroyed();
    }
}
