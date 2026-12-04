package eu.trisservice.academy.dev;

import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

// Capability marker; no library contents are exposed to JavaScript.
@CapacitorPlugin(name = "TrisMediaPicker")
public class TrisMediaPickerPlugin extends Plugin {
    @PluginMethod
    public void available(PluginCall call) { call.resolve(); }
}
