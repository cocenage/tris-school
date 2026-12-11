package eu.trisservice.academy.dev;

import android.net.Uri;
import android.content.Intent;
import android.content.pm.ShortcutInfo;
import android.content.pm.ShortcutManager;
import android.graphics.drawable.Icon;
import android.os.Build;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;
import com.getcapacitor.JSObject;
import eu.trisservice.academy.widgets.WidgetDestination;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import eu.trisservice.academy.widgets.WidgetRuntime;
import eu.trisservice.academy.widgets.ShortcutArtwork;
import eu.trisservice.academy.widgets.LiveControlNotification;

@CapacitorPlugin(name = "TrisWidgets")
public class TrisWidgetPlugin extends Plugin {
    private static final String SHORTCUT_ACTION = "eu.trisservice.academy.dev.OPEN_SHORTCUT";
    private static final String SHORTCUT_ROOT = "/mobile/quick-action/";
    private static final List<String> SHORTCUT_IDS = Arrays.asList("control","coaching","supervisor","admin","search");
    private String pendingDestination;
    private String pendingShortcut;

    private boolean trustedPage() {
        String current = getBridge().getWebView().getUrl();
        Uri uri = current == null ? Uri.EMPTY : Uri.parse(current);
        return "http".equals(uri.getScheme()) && "127.0.0.1".equals(uri.getHost())
            && uri.getPort() == 8765 && uri.getUserInfo() == null;
    }

    private static String shortcutId(Intent intent) {
        if (intent == null || !SHORTCUT_ACTION.equals(intent.getAction())) return null;
        Uri uri = intent.getData();
        if (uri == null || !"tris-shortcut".equals(uri.getScheme()) || !"open".equals(uri.getHost())
            || uri.getPathSegments().size() != 1) return null;
        String id = uri.getLastPathSegment();
        return SHORTCUT_IDS.contains(id) ? id : null;
    }

    private ShortcutInfo shortcut(String id) {
        String label;
        int icon;
        switch (id) {
            case "control": label = "Провести контроль"; icon = android.R.drawable.ic_menu_agenda; break;
            case "coaching": label = "Провести коучинг"; icon = android.R.drawable.ic_menu_edit; break;
            case "supervisor": label = "Панель супервайзера"; icon = android.R.drawable.ic_menu_manage; break;
            case "admin": label = "Админ-панель"; icon = android.R.drawable.ic_menu_preferences; break;
            default: label = "Поиск"; icon = android.R.drawable.ic_menu_search;
        }
        Intent intent = new Intent(getContext(), MainActivity.class).setAction(SHORTCUT_ACTION)
            .setData(Uri.parse("tris-shortcut://open/" + id))
            .addFlags(Intent.FLAG_ACTIVITY_CLEAR_TOP | Intent.FLAG_ACTIVITY_SINGLE_TOP);
        Icon artwork = ShortcutArtwork.icon(getContext(), id);
        return new ShortcutInfo.Builder(getContext(), id).setShortLabel(label).setLongLabel(label)
            .setIcon(artwork != null ? artwork : Icon.createWithResource(getContext(), icon)).setIntent(intent).build();
    }

    @PluginMethod public void syncShortcuts(PluginCall call) {
        getActivity().runOnUiThread(() -> {
            if (!trustedPage()) { call.reject("Untrusted shortcut source"); return; }
            if (Build.VERSION.SDK_INT < 25) { call.resolve(); return; }
            String role = call.getString("role", "");
            List<String> ids = "supervisor".equals(role) ? Arrays.asList("control","coaching","supervisor","search")
                : "admin".equals(role) ? Arrays.asList("admin","search")
                : "cleaner".equals(role) ? Arrays.asList("search") : new ArrayList<>();
            try {
                ShortcutManager manager = getContext().getSystemService(ShortcutManager.class);
                if (manager == null) { call.resolve(); return; }
                int max = manager.getMaxShortcutCountPerActivity();
                List<ShortcutInfo> entries = new ArrayList<>();
                List<String> active = new ArrayList<>();
                for (String id : ids) {
                    if (entries.size() >= max) break;
                    active.add(id);
                    entries.add(shortcut(id));
                }
                List<String> inactive = new ArrayList<>(SHORTCUT_IDS);
                inactive.removeAll(active);
                if (!inactive.isEmpty()) manager.disableShortcuts(inactive);
                if (!active.isEmpty()) manager.enableShortcuts(active);
                if (entries.isEmpty()) manager.removeAllDynamicShortcuts();
                else if (!manager.setDynamicShortcuts(entries)) { call.reject("Shortcut update rate limited"); return; }
                call.resolve();
            } catch (Exception ex) { call.reject("Could not update shortcuts"); }
        });
    }

    @PluginMethod public void getAtmosphere(PluginCall call) {
        // WebView access must run on its UI thread, including read-only calls.
        getActivity().runOnUiThread(() -> {
            try {
                if (!trustedPage()) { call.reject("Untrusted widget source"); return; }
                JSObject result = new JSObject();
                result.put("enabled", WidgetRuntime.atmosphereEnabled(getContext()));
                call.resolve(result);
            } catch (Exception ex) { call.reject("Could not read widget appearance"); }
        });
    }

    @PluginMethod public void setAtmosphere(PluginCall call) {
        getActivity().runOnUiThread(() -> {
            if (!trustedPage()) { call.reject("Untrusted widget source"); return; }
            boolean enabled = Boolean.TRUE.equals(call.getBoolean("enabled",false));
            WidgetRuntime.setAtmosphereEnabled(getContext(),enabled);
            JSObject result = new JSObject();
            result.put("enabled", WidgetRuntime.atmosphereEnabled(getContext()));
            call.resolve(result);
        });
    }

    @PluginMethod public void updateLiveControl(PluginCall call) {
        getActivity().runOnUiThread(() -> {
            try {
                if (!trustedPage()) { call.reject("Untrusted notification source"); return; }
                String url = getBridge().getWebView().getUrl();
                String path = Uri.parse(url).getPath();
                if (path == null || !path.equals("/checks/control/focus-v2")) {
                    call.reject("Not the active control"); return;
                }
                LiveControlNotification.update(getContext(), call.getString("batch",""),
                    call.getInt("pending",0),call.getInt("failed",0),call.getInt("percent",0),
                    Boolean.TRUE.equals(call.getBoolean("online",false)));
                call.resolve();
            } catch (Exception ex) { call.reject("Notification unavailable"); }
        });
    }

    @PluginMethod public void clearLiveControl(PluginCall call) {
        getActivity().runOnUiThread(() -> {
            try {
                if (!trustedPage()) { call.reject("Untrusted notification source"); return; }
                LiveControlNotification.clear(getContext());
                call.resolve();
            } catch (Exception ex) { call.reject("Notification unavailable"); }
        });
    }

    @Override public void load() {
        Intent intent = getActivity().getIntent();
        pendingShortcut = shortcutId(intent);
        if (pendingShortcut == null) capture(intent);
        else { intent.setData(null); intent.setAction(Intent.ACTION_MAIN); }
    }

    @Override protected synchronized void handleOnNewIntent(Intent intent) {
        String shortcut = shortcutId(intent);
        if (shortcut != null) {
            pendingShortcut = null;
            pendingDestination = null;
            intent.setData(null);
            intent.setAction(Intent.ACTION_MAIN);
            getActivity().runOnUiThread(() -> getBridge().getWebView().loadUrl("http://127.0.0.1:8765" + SHORTCUT_ROOT + shortcut));
            return;
        }
        capture(intent);
        if (pendingDestination != null) notifyListeners("widgetDestination", new JSObject());
    }

    private synchronized void capture(Intent intent) {
        if (intent == null || !WidgetDestination.ACTION.equals(intent.getAction())) return;
        Uri uri = intent.getData();
        if (uri == null || !"tris-widget".equals(uri.getScheme()) || !"open".equals(uri.getHost())) return;
        pendingDestination = WidgetDestination.allowed(uri.getQueryParameter("path"));
        intent.setData(null);
        intent.setAction(Intent.ACTION_MAIN);
    }

    @PluginMethod public synchronized void consumeDestination(PluginCall call) {
        JSObject result = new JSObject();
        if (pendingShortcut != null) result.put("shortcut", pendingShortcut);
        else if (pendingDestination != null) result.put("path", pendingDestination);
        pendingShortcut = null;
        pendingDestination = null;
        call.resolve(result);
    }

    @PluginMethod
    public void publish(PluginCall call) {
        getActivity().runOnUiThread(() -> {
            String current = getBridge().getWebView().getUrl();
            Uri uri = current == null ? Uri.EMPTY : Uri.parse(current);
            boolean trusted = "http".equals(uri.getScheme())
                && "127.0.0.1".equals(uri.getHost()) && uri.getPort() == 8765
                && uri.getUserInfo() == null;
            String payload = call.getString("snapshot");
            long startedAt;
            try {
                startedAt = Long.parseLong(call.getString("startedAt", ""));
            } catch (NumberFormatException ignored) {
                call.reject("Invalid widget publication");
                return;
            }
            if (!trusted || payload == null || !WidgetRuntime.publish(getContext(), payload, call.getString("csrf"), startedAt)) {
                WidgetRuntime.clear(getContext());
                call.reject("Widget projection rejected");
                return;
            }
            call.resolve();
        });
    }

    @PluginMethod
    public synchronized void clear(PluginCall call) {
        pendingDestination = null;
        WidgetRuntime.clear(getContext());
        LiveControlNotification.clear(getContext());
        call.resolve();
    }
}
