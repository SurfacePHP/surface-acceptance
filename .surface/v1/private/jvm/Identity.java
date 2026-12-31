import android.os.CancellationSignal;
import android.os.Handler;
import androidx.credentials.*;
import androidx.credentials.exceptions.*;
import com.google.android.libraries.identity.googleid.GetSignInWithGoogleOption;
import dev.surfacephp.plugins.passkeys.Passkeys;
import dev.surfacephp.plugins.socialauth.SocialAuth;
import org.json.*;

public final class Identity extends CallbackChecks {
    static final String DOMAIN = "login.example.invalid";
    static final String NONCE = "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA";
    static final String CLIENT = "123-fixture.apps.googleusercontent.com";
    static final String ID = "Y3JlZGVudGlhbA";
    static final String OTHER = "b3RoZXI";
    static Reply google(SocialAuth plugin) throws Exception {
        return call(plugin, "google", "clientId", CLIENT, "nonce", NONCE);
    }
    static Reply auth(Passkeys plugin, String... ids) throws Exception {
        JSONArray allowed = new JSONArray();
        for (String id : ids) allowed.put(new JSONObject().put("type", "public-key").put("id", id));
        return call(plugin, "authenticate", "rpId", DOMAIN, "challenge", NONCE, "allowCredentials", allowed,
                "userVerification", "required");
    }
    static Reply enroll(Passkeys plugin) throws Exception {
        return call(plugin, "register", "rp", new JSONObject().put("id", DOMAIN).put("name", "Fixture"),
                "challenge", NONCE, "user", new JSONObject().put("id", "AQ").put("name", "user").put("displayName", "Test"),
                "pubKeyCredParams", new JSONArray().put(new JSONObject().put("type", "public-key").put("alg", -7)),
                "attestation", "none", "authenticatorSelection", new JSONObject().put("residentKey", "required")
                    .put("requireResidentKey", true).put("userVerification", "required"));
    }
    // Only test the shape and request binding. Server verification is separate.
    static JSONObject credential(String id, boolean registration) throws Exception {
        JSONObject response = new JSONObject().put("clientDataJSON", "e30");
        if (registration) response.put("attestationObject", "AQI");
        else response.put("signature", "AQI").put("authenticatorData", "AwQ");
        return new JSONObject().put("type", "public-key").put("id", id).put("rawId", id).put("response", response);
    }
    static void reply(Credential value) {
        CredentialManager.get.onResult(new GetCredentialResponse(value));
    }
    public static void main(String[] args) {
        scenario("Google sign-in, correct nonce, busy, no credential and retry", () -> {
            SocialAuth instance = new SocialAuth();
            call(instance, "apple", "nonce", NONCE).error("unsupported_provider");
            call(instance, "google", "clientId", CLIENT, "nonce", "bad").error("invalid_request");
            Reply initial = google(instance);
            GetSignInWithGoogleOption option = (GetSignInWithGoogleOption)CredentialManager.request;
            assert CLIENT.equals(option.client) && NONCE.equals(option.nonce);
            google(instance).error("busy");
            CredentialManager.get.onError(new NoCredentialException());
            initial.error("no_credential");
            Reply retry = google(instance);
            reply(new Credential("test-google", "synthetic.token.fixture"));
            JSONObject value = (JSONObject)retry.value();
            assert "google".equals(value.getString("provider")) && "synthetic.token.fixture".equals(value.getString("idToken"));
            assert value.length() == 2;
        });
        scenario("Cancelled, wrong provider, malformed and missing tokens", () -> {
            SocialAuth instance = new SocialAuth();
            Reply cancelled = google(instance);
            CredentialManager.get.onError(new GetCredentialCancellationException());
            cancelled.error("cancelled");
            for (Credential bad : new Credential[]{new Credential("other", "irrelevant"),
                    new Credential("test-google", 42), new Credential("test-google", ""),
                    new Credential("test-google", " \n"), null}) {
                Reply invalid = google(instance);
                reply(bad);
                invalid.error("invalid_credential");
            }
        });
        scenario("Social timeout, late failure and teardown", () -> {
            SocialAuth instance = new SocialAuth();
            Reply expired = google(instance);
            CredentialManagerCallback<GetCredentialResponse, GetCredentialException> late = CredentialManager.get;
            CancellationSignal old = CredentialManager.signal;
            Handler.fire(240000);
            expired.error("timeout");
            assert old.isCanceled();
            Reply pending = google(instance);
            late.onError(new NoCredentialException());
            pending.pending();
            close(instance);
            pending.error("cancelled");
            assert CredentialManager.signal.isCanceled();
            reply(new Credential("test-google", "late"));
            google(instance).error("cancelled");
        });
        scenario("Unavailable service and retry", () -> {
            CredentialManager.fail = true;
            try {
                google(new SocialAuth()).error("sign_in_failed");
                auth(new Passkeys()).error("credential_manager_unavailable");
            } finally { CredentialManager.fail = false; }
        });
        scenario("Passkey enrollment, fixed and discoverable IDs, cancellation", () -> {
            Passkeys instance = new Passkeys();
            Reply initial = enroll(instance);
            initial.pending();
            auth(instance).error("busy");
            assert new JSONObject(((CreatePublicKeyCredentialRequest)CredentialManager.request).json)
                    .getJSONObject("rp").getString("id").equals(DOMAIN);
            CredentialManager.create.onResult(new CreatePublicKeyCredentialResponse(credential(ID, true).toString()));
            assert ((JSONObject)initial.value()).getString("rawId").equals(ID);
            for (String[] allowed : new String[][]{{}, {OTHER, ID}}) {
                Reply request = auth(instance, allowed);
                reply(new PublicKeyCredential(credential(ID, false).toString()));
                assert ((JSONObject)request.value()).getString("id").equals(ID);
            }
            Reply aborted = enroll(instance);
            CredentialManager.create.onError(new CreateCredentialCancellationException());
            aborted.error("cancelled");
            Reply missing = auth(instance);
            CredentialManager.get.onError(new NoCredentialException());
            missing.error("no_credential");
            Reply denied = auth(instance);
            CredentialManager.get.onError(new GetCredentialCancellationException());
            denied.error("cancelled");
        });
        scenario("Malformed passkey requests rejected before dispatch", () -> {
            Passkeys instance = new Passkeys();
            call(instance, "authenticate", "challenge", "bad").error("invalid_request");
            call(instance, "register", "challenge", NONCE).error("invalid_request");
            auth(instance, "not a credential").error("invalid_request");
            call(instance, "authenticate", "challenge", NONCE, "allowCredentials", new JSONArray(),
                "userVerification", "required", "rpId", "https://wrong.invalid").error("invalid_request");
        });
        scenario("Reject wrong ID, wrong response, inconsistent and empty passkeys", () -> {
            Passkeys instance = new Passkeys();
            for (JSONObject bad : new JSONObject[]{credential(OTHER, false), credential(ID, false).put("rawId", OTHER),
                    credential(ID, true), credential(ID, false).put("response", new JSONObject()), new JSONObject()}) {
                Reply invalid = auth(instance, ID);
                reply(new PublicKeyCredential(bad.toString()));
                invalid.error("invalid_credential");
            }
            Reply malformed = enroll(instance);
            CredentialManager.create.onResult(new CreatePublicKeyCredentialResponse(credential(ID, false).toString()));
            malformed.error("invalid_credential");
        });
        scenario("Timeout, late result after retry, response after destruction", () -> {
            Passkeys instance = new Passkeys();
            Reply expired = auth(instance);
            CredentialManagerCallback<GetCredentialResponse, GetCredentialException> late = CredentialManager.get;
            CancellationSignal signal = CredentialManager.signal;
            Handler.fire(240000);
            expired.error("timeout");
            assert signal.isCanceled();
            Reply retry = enroll(instance);
            late.onError(new NoCredentialException());
            retry.pending();
            close(instance);
            retry.error("cancelled");
            assert CredentialManager.signal.isCanceled();
            CredentialManager.create.onError(new CreateCredentialException());
            auth(instance).error("cancelled");
        });
        summary();
    }
}
