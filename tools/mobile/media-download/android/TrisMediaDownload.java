package eu.trisservice.academy.dev;

import android.app.DownloadManager;
import android.content.Context;
import android.net.Uri;
import android.os.Build;
import android.os.Environment;
import android.webkit.CookieManager;
import android.webkit.URLUtil;
import android.webkit.WebView;
import android.widget.Toast;
import java.util.Locale;

final class TrisMediaDownload {
    private TrisMediaDownload() {}

    static void install(WebView web) {
        web.setDownloadListener((url, agent, disposition, mime, size) -> {
            Context context = web.getContext();
            try {
                Uri target = Uri.parse(url);
                Uri page = Uri.parse(web.getUrl() == null ? "" : web.getUrl());
                // Never send the Academy session to an external site or a blob URL.
                if (!sameOrigin(page, target) || !"1".equals(target.getQueryParameter("download"))
                        || disposition == null || !disposition.toLowerCase(Locale.ROOT).startsWith("attachment")) {
                    Toast.makeText(context, "Не удалось скачать файл", Toast.LENGTH_SHORT).show();
                    return;
                }
                String name = URLUtil.guessFileName(url, disposition, mime).replace('\\', '_').replace('/', '_').replaceAll("\\p{Cntrl}", "_");
                if (name.isEmpty() || name.equals(".") || name.equals("..")) name = "attachment";
                // A unique destination also avoids errors after downloading the same file twice.
                int dot = name.lastIndexOf('.');
                String suffix = "-" + System.currentTimeMillis();
                String destination = dot > 0 ? name.substring(0, dot) + suffix + name.substring(dot) : name + suffix;
                DownloadManager.Request request = new DownloadManager.Request(target);
                String cookie = CookieManager.getInstance().getCookie(url);
                if (cookie != null && !cookie.isEmpty()) request.addRequestHeader("Cookie", cookie);
                if (agent != null && !agent.isEmpty()) request.addRequestHeader("User-Agent", agent);
                if (mime != null && !mime.isEmpty()) request.setMimeType(mime);
                request.setTitle(name).setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                    request.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, destination);
                } else {
                    request.setDestinationInExternalFilesDir(context, Environment.DIRECTORY_DOWNLOADS, destination);
                }
                DownloadManager manager = (DownloadManager) context.getSystemService(Context.DOWNLOAD_SERVICE);
                if (manager == null) throw new IllegalStateException("Download service unavailable");
                manager.enqueue(request);
                Toast.makeText(context, "Скачивание началось", Toast.LENGTH_SHORT).show();
            } catch (RuntimeException error) {
                Toast.makeText(context, "Не удалось скачать файл", Toast.LENGTH_LONG).show();
            }
        });
    }

    private static boolean sameOrigin(Uri page, Uri target) {
        String scheme = target.getScheme();
        if (!("https".equals(scheme) || "http".equals(scheme)) || !scheme.equals(page.getScheme())
                || target.getHost() == null || !target.getHost().equalsIgnoreCase(page.getHost())
                || target.getUserInfo() != null) return false;
        if ("http".equals(scheme) && !"127.0.0.1".equals(target.getHost())) return false;
        return port(page) == port(target);
    }

    private static int port(Uri value) {
        return value.getPort() >= 0 ? value.getPort() : "https".equals(value.getScheme()) ? 443 : 80;
    }
}
