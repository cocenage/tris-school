package eu.trisservice.academy.dev;

import android.app.DownloadManager;
import android.content.Context;
import android.database.Cursor;
import android.net.Uri;
import android.os.Environment;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

@CapacitorPlugin(name = "TrisReleaseDownload")
public class TrisReleaseDownloadPlugin extends Plugin {
    private long activeDownload = -1;

    private boolean stillActive(DownloadManager manager) {
        if (activeDownload < 0) return false;
        try (Cursor cursor = manager.query(new DownloadManager.Query().setFilterById(activeDownload))) {
            if (cursor != null && cursor.moveToFirst()) {
                int status = cursor.getInt(cursor.getColumnIndexOrThrow(DownloadManager.COLUMN_STATUS));
                return status == DownloadManager.STATUS_PENDING || status == DownloadManager.STATUS_RUNNING
                    || status == DownloadManager.STATUS_PAUSED;
            }
        }
        return false;
    }

    @PluginMethod
    public synchronized void start(PluginCall call) {
        String raw = call.getString("url");
        Uri uri = raw == null ? null : Uri.parse(raw);
        // Only the official public APK endpoint may be passed to Android.
        if (uri == null || !"https".equals(uri.getScheme())
                || !"academy.trisservice.eu".equals(uri.getHost())
                || !"/download/android".equals(uri.getEncodedPath())
                || (uri.getPort() != -1 && uri.getPort() != 443)
                || uri.getUserInfo() != null || uri.getQuery() != null || uri.getFragment() != null) {
            call.reject("Unsupported APK URL");
            return;
        }
        try {
            DownloadManager manager = (DownloadManager) getContext().getSystemService(Context.DOWNLOAD_SERVICE);
            if (manager == null) {
                call.reject("Android download service unavailable");
                return;
            }
            boolean existing = stillActive(manager);
            if (!existing) {
                DownloadManager.Request request = new DownloadManager.Request(uri)
                    .setTitle("TRIS Academy")
                    .setDescription("Обновление приложения")
                    .setMimeType("application/vnd.android.package-archive")
                    .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED)
                    .setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS,
                        "TRIS-Academy-" + System.currentTimeMillis() + ".apk");
                activeDownload = manager.enqueue(request);
            }
            JSObject result = new JSObject();
            result.put("downloadId", Long.toString(activeDownload));
            result.put("alreadyRunning", existing);
            call.resolve(result);
        } catch (Exception error) {
            call.reject("Could not start Android download", error);
        }
    }
}
