import android.content.Intent;
import android.os.Handler;
import com.android.billingclient.api.*;
import com.stripe.android.PaymentConfiguration;
import com.stripe.android.paymentsheet.*;
import dev.surfacephp.plugins.purchases.Purchases;
import dev.surfacephp.plugins.stripe.CheckoutActivity;
import dev.surfacephp.plugins.stripe.Stripe;
import java.util.*;
import java.util.function.Consumer;
import org.json.*;

/** Synthetic products and callback values. No provider connection or credentials. */
public final class Payments extends CallbackChecks {
    static final BillingResult OK = new BillingResult(0);
    static final String KEY = "pk_test_fixture", INTENT = "pi_example_secret_fixture";
    static final int PURCHASED = Purchase.PurchaseState.PURCHASED;
    static final int PENDING = Purchase.PurchaseState.PENDING;

    static Reply present(Stripe instance, boolean wallet) throws Exception {
        return wallet ? call(instance, "present", "publishableKey", KEY, "clientSecret", INTENT, "merchant", "Shop", "country", "US")
            : call(instance, "present", "publishableKey", KEY, "clientSecret", INTENT, "merchant", "Shop");
    }
    static CheckoutActivity open(boolean restore) {
        Intent intent = host.started;
        assert intent.target == CheckoutActivity.class && intent.extras.size() == 1;
        UUID.fromString(intent.getStringExtra("session"));
        CheckoutActivity screen = new CheckoutActivity();
        screen.open(intent, restore);
        return screen;
    }
    static Reply product(Purchases instance, boolean sub) throws Exception {
        return call(instance, "product", "id", "pro", "type", sub ? "subs" : "inapp");
    }
    static Reply buy(Purchases instance) throws Exception {
        return call(instance, "buy", "id", "pro", "type", "subs", "offerToken", "monthly-offer");
    }
    static BillingClient connected() {
        BillingClient b = BillingClient.latest;
        assert !b.closed;
        b.setup.onBillingSetupFinished(OK);
        return b;
    }
    static BillingClient details(String type) {
        BillingClient b = connected();
        assert "pro".equals(b.product.id) && type.equals(b.product.type);
        b.details.accept(OK, new QueryProductDetailsResult(new ProductDetails("pro", type)));
        return b;
    }
    static void settled(BillingClient b) {
        assert b.closed && BillingClient.open == 0 : "Billing connection retained";
    }
    static void stripe() {
        scenario("Stripe success, one secret-free Intent, wallet, cancel, failure and restart", () -> {
            Stripe stripe = new Stripe();
            Reply started = present(stripe, true);
            present(stripe, false).error("busy");
            CheckoutActivity sheet = open(false);
            assert PaymentConfiguration.key.equals(KEY) && PaymentSheet.wallet;
            PaymentSheet.current.accept(new PaymentSheetResult.Completed());
            assert started.value().equals("completed") && sheet.isFinishing();
            sheet.destroy();
            for (boolean cancel : new boolean[]{true, false}) {
                Reply res = present(stripe, false);
                sheet = open(false);
                assert !PaymentSheet.wallet;
                PaymentSheet.current.accept(cancel ? new PaymentSheetResult.Canceled() : new PaymentSheetResult.Failed());
                res.error(cancel ? "cancelled" : "payment_failed");
                sheet.destroy();
            }
        });
        scenario("Stripe unavailable activity and presentation failure", () -> {
            Stripe stripe = new Stripe();
            host.fail = true;
            try { present(stripe, false).error("presentation_failed"); }
            finally { host.fail = false; }
            PaymentSheet.fail = true;
            try {
                Reply failed = present(stripe, false);
                CheckoutActivity screen = open(false);
                failed.error("presentation_failed");
                assert screen.isFinishing();
                screen.destroy();
            } finally { PaymentSheet.fail = false; }
            CheckoutActivity absent = new CheckoutActivity();
            absent.open(new Intent(), true);
            assert absent.isFinishing();
        });
        scenario("Stripe rotation, stale result ignored and restored callback", () -> {
            Stripe stripe = new Stripe();
            Reply started = present(stripe, true);
            CheckoutActivity first = open(false);
            int launches = PaymentSheet.launches;
            Consumer<PaymentSheetResult> old = PaymentSheet.current;
            first.destroy();
            started.pending();
            CheckoutActivity second = open(true);
            assert PaymentSheet.launches == launches;
            old.accept(new PaymentSheetResult.Completed());
            started.pending();
            PaymentSheet.current.accept(new PaymentSheetResult.Canceled());
            started.error("cancelled");
            second.destroy();
        });
        scenario("Stripe deadline closes presenter and ignores late replies", () -> {
            Stripe stripe = new Stripe();
            Reply expired = present(stripe, false);
            CheckoutActivity sheet = open(false);
            Consumer<PaymentSheetResult> old = PaymentSheet.current;
            Handler.fire(270000);
            expired.error("status_unknown");
            assert sheet.isFinishing();
            sheet.destroy();
            Reply again = present(stripe, true);
            sheet = open(false);
            old.accept(new PaymentSheetResult.Completed());
            again.pending();
            sheet.finish();
            sheet.destroy();
            again.error("status_unknown");
        });
        scenario("Stripe malformed native inputs rejected before presentation", () -> {
            Stripe stripe = new Stripe();
            for (Object merchant : new Object[]{"", 17, "bad\nname", String.join("", Collections.nCopies(201, "a"))}) {
                call(stripe, "present", "publishableKey", KEY, "clientSecret", INTENT, "merchant", merchant).error("invalid_request");
            }
            call(stripe, "present", "publishableKey", KEY, "clientSecret", INTENT, "merchant", "Shop", "country", "usa")
                .error("invalid_request");
            call(stripe, "unknown").error("unknown_operation");
            host.finishing = true;
            try { present(stripe, true).error("presentation_failed"); } finally { host.finishing = false; }
        });
        scenario("Stripe host ownership, teardown and late result", () -> {
            Stripe stripe = new Stripe();
            Reply abandoned = present(stripe, false);
            CheckoutActivity sheet = open(false);
            close(new Stripe());
            abandoned.pending();
            close(stripe);
            abandoned.error("status_unknown");
            assert sheet.isFinishing();
            PaymentSheet.current.accept(new PaymentSheetResult.Completed());
            sheet.destroy();
            present(stripe, true).error("cancelled");
            assert open(true).isFinishing();
        });
    }
    static void billing() {
        scenario("Billing one-time and monthly pricing; pending and purchased, no auto-finish", () -> {
            Purchases instance = new Purchases();
            for (boolean sub : new boolean[]{false, true}) {
                Reply response = product(instance, sub);
                product(instance, sub).error("busy");
                BillingClient b = details(sub ? "subs" : "inapp");
                JSONObject item = (JSONObject)response.value();
                assert "pro".equals(item.getString("id")) && "Fixture".equals(item.getString("title"));
                JSONObject offer = item.getJSONArray("offers").getJSONObject(0);
                if (sub) {
                    assert "monthly-offer".equals(offer.getString("offerToken"));
                    JSONObject phase = offer.getJSONArray("phases").getJSONObject(0);
                    assert "$2.00".equals(phase.getString("price")) && "P1M".equals(phase.getString("period"));
                } else assert "$1.00".equals(offer.getString("price")) && "USD".equals(offer.getString("currency"));
                settled(b);
            }
            for (int state : new int[]{PENDING, PURCHASED, 0}) {
                Reply response = buy(instance);
                BillingClient b = details("subs");
                assert b.flow.token.equals("monthly-offer");
                b.listener.onPurchasesUpdated(OK, Arrays.asList(new Purchase("other", PURCHASED), new Purchase("pro", state)));
                JSONObject txn = (JSONObject)response.value();
                assert "google".equals(txn.getString("store")) && !txn.getBoolean("acknowledged");
                assert "token-pro".equals(txn.getString("token")) && txn.getInt("quantity") == 1;
                assert txn.getString("state").equals(state == PENDING ? "pending" : state == PURCHASED ? "purchased" : "unknown");
                assert b.ack == null && b.consume == null;
                settled(b);
            }
            Reply once = call(instance, "buy", "id", "pro", "type", "inapp");
            BillingClient b = details("inapp");
            assert b.flow.token == null;
            b.listener.onPurchasesUpdated(new BillingResult(1), null);
            once.error("cancelled");
            settled(b);
        });
        scenario("Billing explicit ownership reconciliation, restore, acknowledge, consume", () -> {
            Purchases instance = new Purchases();
            for (String op : new String[]{"restore", "reconcile"}) {
                Reply response = call(instance, op);
                BillingClient b = connected();
                assert "inapp".equals(b.type);
                b.owned.accept(OK, Collections.singletonList(new Purchase("coins", PURCHASED)));
                response.pending();
                assert "subs".equals(b.type);
                b.owned.accept(OK, Collections.singletonList(new Purchase("pro", PENDING)));
                JSONArray owned = (JSONArray)response.value();
                assert owned.length() == 2 && "coins".equals(owned.getJSONObject(0).getJSONArray("products").get(0));
                assert "pending".equals(owned.getJSONObject(1).get("state"));
                settled(b);
            }
            for (boolean consume : new boolean[]{false, true}) {
                Reply response = call(instance, "finish", "token", "test-token", "consumable", consume);
                BillingClient b = connected();
                assert "test-token".equals(b.token);
                if (consume) b.consume.accept(OK, b.token); else b.ack.accept(OK);
                assert response.value().equals(true);
                settled(b);
            }
        });
        scenario("Billing immediate launch rejection, expired offer, foreign product, setup failure and retry", () -> {
            Purchases instance = new Purchases();
            Reply expired = call(instance, "buy", "id", "pro", "type", "subs", "offerToken", "wrong");
            settled(details("subs"));
            expired.error("offer_required_or_expired");
            Reply wrong = product(instance, false);
            BillingClient b = connected();
            b.details.accept(OK, new QueryProductDetailsResult(new ProductDetails("other", "inapp")));
            wrong.error("product_unavailable");
            settled(b);
            Reply owned = buy(instance);
            BillingClient.latest.response = 7;
            settled(details("subs"));
            owned.error("already_owned");
            BillingClient.fail = true;
            try { product(instance, false).error("billing_unavailable"); }
            finally { BillingClient.fail = false; }
            Reply unavailable = product(instance, true);
            BillingClient.latest.setup.onBillingSetupFinished(new BillingResult(3));
            unavailable.error("billing_error_3");
            settled(BillingClient.latest);
        });
        scenario("Billing missing purchase, unrelated transaction, bad token, zero quantity", () -> {
            Purchases instance = new Purchases();
            Purchase bad = new Purchase("pro", PURCHASED);
            bad.token = "";
            Purchase zero = new Purchase("pro", PURCHASED);
            zero.quantity = 0;
            for (Purchase item : new Purchase[]{null, new Purchase("else", PURCHASED), bad, zero}) {
                Reply response = buy(instance);
                BillingClient b = details("subs");
                b.listener.onPurchasesUpdated(OK, item == null ? null : Collections.singletonList(item));
                response.error(item == null || "token-else".equals(item.token) ? "reconcile_first" : "invalid_transaction");
                settled(b);
            }
        });
        scenario("Billing rejects cross-type product, ignores repeated launch and repeated restore page", () -> {
            Purchases instance = new Purchases();
            Reply wrong = product(instance, true);
            BillingClient b = connected();
            b.details.accept(OK, new QueryProductDetailsResult(new ProductDetails("pro", "inapp")));
            wrong.error("product_unavailable");
            settled(b);
            Reply once = buy(instance);
            b = details("subs");
            int launches = BillingClient.launches;
            b.details.accept(OK, new QueryProductDetailsResult(new ProductDetails("pro", "subs")));
            assert BillingClient.launches == launches;
            b.listener.onPurchasesUpdated(OK, Collections.emptyList());
            once.error("reconcile_first");
            settled(b);
            Reply restore = call(instance, "restore");
            b = connected();
            java.util.function.BiConsumer<BillingResult, List<Purchase>> first = b.owned;
            first.accept(OK, Collections.singletonList(new Purchase("one", PURCHASED)));
            first.accept(OK, Collections.singletonList(new Purchase("two", PURCHASED)));
            b.owned.accept(OK, Collections.emptyList());
            assert ((JSONArray)restore.value()).length() == 1;
            settled(b);
        });
        scenario("Billing response token mismatch, malformed results and provider exceptions", () -> {
            Purchases instance = new Purchases();
            Reply finish = call(instance, "finish", "token", "test-token", "consumable", true);
            BillingClient b = connected();
            b.consume.accept(OK, "other");
            finish.error("invalid_transaction");
            settled(b);
            Reply restore = call(instance, "restore");
            b = connected();
            b.owned.accept(OK, null);
            restore.error("invalid_transaction");
            settled(b);
            Reply missing = product(instance, false);
            b = connected();
            b.details.accept(OK, null);
            missing.error("invalid_product");
            settled(b);
            Reply throwing = product(instance, false);
            BillingClient.latest.throwOnQuery = true;
            BillingClient.latest.throwOnClose = true;
            settled(connected());
            throwing.error("billing_unavailable");
        });
        scenario("Billing disconnect, deadline, late callbacks after retry and host destruction", () -> {
            Purchases instance = new Purchases();
            Reply lost = product(instance, true);
            BillingClient b = connected();
            b.setup.onBillingServiceDisconnected();
            lost.error("disconnected");
            settled(b);
            Reply expired = buy(instance);
            b = details("subs");
            Handler.fire(270000);
            expired.error("timeout");
            settled(b);
            Reply fresh = buy(instance);
            b.listener.onPurchasesUpdated(OK, Collections.singletonList(new Purchase("pro", PURCHASED)));
            fresh.pending();
            b = connected();
            close(instance);
            fresh.error("cancelled");
            settled(b);
            b.details.accept(OK, new QueryProductDetailsResult(new ProductDetails("pro", "subs")));
            b.setup.onBillingServiceDisconnected();
            buy(instance).error("cancelled");
        });
        scenario("Billing native validation precedes connection", () -> {
            Purchases instance = new Purchases();
            BillingClient previous = BillingClient.latest;
            call(instance, "unknown").error("unknown_operation");
            for (Object bad : new Object[]{"", "bad id", 12, "bad\n"}) {
                call(instance, "product", "id", bad, "type", "inapp").error("invalid_product");
                call(instance, "buy", "id", "pro", "type", "subs", "offerToken", bad).error("invalid_token");
                call(instance, "finish", "token", bad, "consumable", false).error("invalid_token");
            }
            call(instance, "finish", "token", "test", "consumable", "false").error("invalid_token");
            assert previous == BillingClient.latest && BillingClient.open == 0;
        });
    }
    public static void main(String[] args) {
        stripe();
        billing();
        summary();
    }
}
