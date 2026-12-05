package eu.trisservice.academy.dev;

import android.net.Uri;
import android.content.Intent;
import com.getcapacitor.JSObject;
import eu.trisservice.academy.widgets.WidgetDestination;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import eu.trisservice.academy.widgets.WidgetRuntime;

@CapacitorPlugin(name = "TrisWidgets")
public class TrisWidgetPlugin extends Plugin {
    private String pendingDestination;

    @Override public void load() {
        capture(getActivity().getIntent());
    }

    @Override protected synchronized void handleOnNewIntent(Intent intent) {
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
        if (pendingDestination != null) result.put("path", pendingDestination);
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
        call.resolve();
    }
}
