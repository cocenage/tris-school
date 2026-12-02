package eu.trisservice.academy.dev;

import android.net.Uri;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import eu.trisservice.academy.widgets.WidgetRuntime;

@CapacitorPlugin(name = "TrisWidgets")
public class TrisWidgetPlugin extends Plugin {
    @PluginMethod
    public void publish(PluginCall call) {
        getActivity().runOnUiThread(() -> {
            String current = getBridge().getWebView().getUrl();
            Uri uri = current == null ? Uri.EMPTY : Uri.parse(current);
            boolean trusted = "http".equals(uri.getScheme())
                && "127.0.0.1".equals(uri.getHost()) && uri.getPort() == 8765
                && uri.getUserInfo() == null;
            String payload = call.getString("snapshot");
            if (!trusted || payload == null || !WidgetRuntime.publish(getContext(), payload)) {
                WidgetRuntime.clear(getContext());
                call.reject("Widget projection rejected");
                return;
            }
            call.resolve();
        });
    }

    @PluginMethod
    public void clear(PluginCall call) {
        WidgetRuntime.clear(getContext());
        call.resolve();
    }
}
