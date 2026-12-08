package eu.trisservice.academy;

import android.content.Intent;
import android.os.Bundle;
import android.view.WindowManager;
import com.getcapacitor.BridgeActivity;

public class MainActivity extends BridgeActivity {
    @Override protected void onCreate(Bundle state) {
        getWindow().addFlags(WindowManager.LayoutParams.FLAG_SECURE);
        if (getIntent() != null && TrisPreviewLoginPlugin.isCallback(getIntent().getData())) {
            setIntent(new Intent(this, MainActivity.class));
        }
        registerPlugin(TrisPreviewLoginPlugin.class);
        registerPlugin(TrisReleaseDownloadPlugin.class);
        super.onCreate(state);
    }

    @Override protected void onNewIntent(Intent intent) {
        if (intent != null && TrisPreviewLoginPlugin.isCallback(intent.getData())) {
            super.onNewIntent(new Intent(intent).setData(null));
            TrisPreviewLoginPlugin.acceptCallback(intent.getData());
            setIntent(new Intent(this, MainActivity.class));
            return;
        }
        super.onNewIntent(intent);
    }
    @Override public void onResume() {
        super.onResume();
        getWindow().addFlags(WindowManager.LayoutParams.FLAG_SECURE);
    }
}
