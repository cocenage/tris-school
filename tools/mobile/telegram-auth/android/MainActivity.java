// TRIS DEV NATIVE TELEGRAM BRIDGE — generated from tools/mobile/telegram-auth/android.
package eu.trisservice.academy.dev;

import android.content.Intent;
import android.os.Bundle;
import com.getcapacitor.BridgeActivity;

public class MainActivity extends BridgeActivity {
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        getWindow().addFlags(android.view.WindowManager.LayoutParams.FLAG_SECURE);
        registerPlugin(TrisTelegramLoginPlugin.class);
        registerPlugin(TrisReleaseDownloadPlugin.class);
        super.onCreate(savedInstanceState);
        enforceSecureWindow();
    }

    @Override
    protected void onNewIntent(Intent intent) {
        if (intent != null && TrisTelegramLoginPlugin.isCallback(intent.getData())) {
            // Do not propagate the authorization code to other bridge plugins.
            super.onNewIntent(new Intent(intent).setData(null));
            TrisTelegramLoginPlugin.acceptCallback(intent.getData());
            setIntent(new Intent(this, MainActivity.class));
            return;
        }
        super.onNewIntent(intent);
    }

    // TRIS DEV SECURE LIFECYCLE
    private void enforceSecureWindow() {
        getWindow().addFlags(android.view.WindowManager.LayoutParams.FLAG_SECURE);
        boolean secure = (getWindow().getAttributes().flags
                & android.view.WindowManager.LayoutParams.FLAG_SECURE) != 0;
        android.util.Log.i("TrisSecure", "FLAG_SECURE=" + secure);
    }

    @Override
    public void onResume() {
        super.onResume();
        enforceSecureWindow();
    }

    @Override
    public void onWindowFocusChanged(boolean hasFocus) {
        super.onWindowFocusChanged(hasFocus);
        if (hasFocus) enforceSecureWindow();
    }
}
