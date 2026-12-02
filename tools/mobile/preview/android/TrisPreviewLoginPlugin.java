package eu.trisservice.academy;

import android.content.Intent;
import android.net.Uri;
import android.os.Handler;
import android.os.Looper;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

@CapacitorPlugin(name = "TrisPreviewLogin")
public class TrisPreviewLoginPlugin extends Plugin {
    private static final String HOST = "app188385556-login.tg.dev";
    private static final String REDIRECT = "https://" + HOST + "/tglogin";
    private static final Handler MAIN = new Handler(Looper.getMainLooper());
    private static TrisPreviewLoginPlugin active;
    private PluginCall pending;
    private String state;
    private final Runnable timeout = () -> reject("LOGIN_TIMEOUT");

    private static boolean https(Uri uri, String host, String path) {
        return uri != null && "https".equals(uri.getScheme()) && host.equals(uri.getHost())
            && (uri.getPort() == -1 || uri.getPort() == 443) && path.equals(uri.getPath())
            && uri.getUserInfo() == null && uri.getFragment() == null;
    }
    static boolean isCallback(Uri uri) { return https(uri, HOST, "/tglogin"); }
    private boolean loginPage() {
        String url = getBridge().getWebView().getUrl();
        return url != null && https(Uri.parse(url), "academy.trisservice.eu", "/mobile-preview/login");
    }
    @PluginMethod public void login(PluginCall call) {
        getActivity().runOnUiThread(() -> {
            String url = call.getString("url"), expected = call.getString("state");
            if (!loginPage() || url == null || expected == null || !expected.matches("[a-f0-9]{64}")) {
                call.reject("INVALID_LOGIN"); return;
            }
            Uri uri = Uri.parse(url);
            if (!https(uri, "oauth.telegram.org", "/auth")
                || !"8702192462".equals(uri.getQueryParameter("client_id"))
                || !REDIRECT.equals(uri.getQueryParameter("redirect_uri"))
                || !"code".equals(uri.getQueryParameter("response_type"))
                || !"S256".equals(uri.getQueryParameter("code_challenge_method"))
                || !expected.equals(uri.getQueryParameter("state"))) {
                call.reject("INVALID_PROVIDER_URL"); return;
            }
            if (active != null) { call.reject("LOGIN_ALREADY_RUNNING"); return; }
            active = this; pending = call; state = expected;
            MAIN.postDelayed(timeout, 300000);
            try {
                getActivity().startActivity(new Intent(Intent.ACTION_VIEW, uri));
            } catch (Exception ignored) { reject("BROWSER_UNAVAILABLE"); }
        });
    }
    static void acceptCallback(Uri uri) {
        if (!isCallback(uri)) return;
        MAIN.post(() -> {
            TrisPreviewLoginPlugin plugin = active;
            if (plugin == null || plugin.pending == null) return;
            if (!plugin.loginPage()) { plugin.reject("LOGIN_PAGE_CHANGED"); return; }
            if (uri.getQueryParameters("state").size() != 1
                || !plugin.state.equals(uri.getQueryParameter("state"))) return;
            String code = uri.getQueryParameter("code");
            if (uri.getQueryParameter("error") != null || uri.getQueryParameters("code").size() != 1
                || code == null || code.isEmpty() || code.length() > 4096) {
                plugin.reject("TELEGRAM_LOGIN_FAILED"); return;
            }
            PluginCall call = plugin.pending;
            JSObject result = new JSObject();
            result.put("state", plugin.state);
            result.put("code", code);
            plugin.clear();
            call.resolve(result);
        });
    }
    private void clear() {
        MAIN.removeCallbacks(timeout); pending = null; state = null;
        if (active == this) active = null;
    }
    private void reject(String reason) {
        PluginCall call = pending; clear();
        if (call != null) call.reject(reason);
    }
    @Override protected void handleOnDestroy() {
        if (active == this) reject("ACTIVITY_DESTROYED");
        super.handleOnDestroy();
    }
}
