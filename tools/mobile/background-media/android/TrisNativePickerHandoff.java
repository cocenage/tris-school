package eu.trisservice.academy.dev;

import android.content.ContentResolver;
import android.content.Context;
import android.database.Cursor;
import android.net.Uri;
import android.provider.OpenableColumns;
import android.webkit.CookieManager;
import androidx.work.*;
import java.io.*;
import java.util.Locale;
import java.util.UUID;
import org.json.JSONObject;

/**
 * DEV only. The native chooser gives us its selected URIs, never arbitrary
 * paths/URIs supplied by JavaScript. Publish a job only after its complete
 * original is in private storage. A worker can reserve it without a WebView.
 */
public final class TrisNativePickerHandoff {
    private static String pendingToken;
    private static JSONObject pending;
    private static long expiresAt;
    private static final java.util.Set<String> activeTokens = new java.util.HashSet<>();

    private TrisNativePickerHandoff() {}

    static synchronized String arm(JSONObject context) {
        pendingToken = UUID.randomUUID().toString();
        pending = context;
        try { pending.put("token", pendingToken); } catch (org.json.JSONException error) { throw new IllegalArgumentException(error); }
        expiresAt = android.os.SystemClock.elapsedRealtime() + 30_000;
        return pendingToken;
    }

    // Called reflectively by the shared chooser: the release chooser has no
    // dependency on the experimental DEV background worker.
    public static synchronized JSONObject claim(String token, String page) {
        if (!TrisBackgroundMediaWorker.trustedControlPage(page)
            || pending == null || !token.equals(pendingToken)
            || android.os.SystemClock.elapsedRealtime() > expiresAt) return null;
        JSONObject context = pending;
        activeTokens.add(token);
        pending = null;
        pendingToken = null;
        return context;
    }

    static synchronized String status(String token) {
        if (activeTokens.contains(token)) return "active";
        if (token.equals(pendingToken) && android.os.SystemClock.elapsedRealtime() <= expiresAt) return "armed";
        return "finished";
    }

    public static synchronized void complete(String token) { activeTokens.remove(token); }

    public static boolean trustedPage(String page) {
        return TrisBackgroundMediaWorker.trustedControlPage(page);
    }

    private static String fileName(ContentResolver resolver, Uri uri) {
        try (Cursor cursor = resolver.query(uri, new String[]{OpenableColumns.DISPLAY_NAME}, null, null, null)) {
            if (cursor != null && cursor.moveToFirst() && !cursor.isNull(0)) {
                String name = cursor.getString(0);
                if (name != null && !name.trim().isEmpty()) return new File(name).getName();
            }
        } catch (RuntimeException ignored) {}
        String last = uri.getLastPathSegment();
        return last == null ? "" : new File(last).getName();
    }

    private static String mimeType(ContentResolver resolver, Uri uri, String name) {
        String mime = resolver.getType(uri);
        if (mime != null) mime = mime.toLowerCase(Locale.ROOT);
        if (mime == null || mime.equals("application/octet-stream")) {
            int dot = name.lastIndexOf('.');
            String ext = dot < 0 ? "" : name.substring(dot + 1).toLowerCase(Locale.ROOT);
            switch (ext) {
                case "jpg": case "jpeg": mime = "image/jpeg"; break;
                case "png": mime = "image/png"; break;
                case "webp": mime = "image/webp"; break;
                case "heic": mime = "image/heic"; break;
                case "heif": mime = "image/heif"; break;
                case "mp4": mime = "video/mp4"; break;
                case "mov": mime = "video/quicktime"; break;
                case "webm": mime = "video/webm"; break;
                default: return null;
            }
        }
        switch (mime) {
            case "image/jpeg": case "image/png": case "image/webp":
            case "image/heic": case "image/heif": case "video/mp4":
            case "video/quicktime": case "video/webm": return mime;
            default: return null;
        }
    }

    public static boolean persist(Context application, JSONObject selection, Uri uri) {
        File dir = null;
        boolean committed = false;
        try {
            if (uri == null || !"content".equals(uri.getScheme())) return false;
            ContentResolver resolver = application.getContentResolver();
            String name = fileName(resolver, uri);
            String mime = mimeType(resolver, uri, name);
            if (mime == null) return false;
            String id = UUID.randomUUID().toString();
            if (name.trim().isEmpty()) name = id;
            name = new File(name.replace('\\\\', '/')).getName().replaceAll("[\\\\p{Cntrl}]", "");
            if (name.trim().isEmpty()) name = id;
            if (name.codePointCount(0, name.length()) > 180) name = name.substring(0, name.offsetByCodePoints(0, 180));
            long limit = mime.startsWith("image/") ? 10L * 1024 * 1024 : TrisBackgroundMediaWorker.MAX_BYTES;
            dir = TrisBackgroundMediaWorker.folder(application, id);
            if (!dir.mkdirs()) throw new IOException("Cannot create private job");
            File temporary = new File(dir, "media.tmp");
            long size = 0;
            try (InputStream input = resolver.openInputStream(uri);
                 FileOutputStream output = new FileOutputStream(temporary)) {
                if (input == null) throw new IOException("Original unavailable");
                byte[] buffer = new byte[128 * 1024];
                for (int n; (n = input.read(buffer)) != -1;) {
                    size += n;
                    if (size > limit) throw new IOException("Original too large");
                    output.write(buffer, 0, n);
                }
                output.getFD().sync();
            }
            if (size == 0 || !temporary.renameTo(new File(dir, "media.bin"))) throw new IOException("Incomplete original");

            JSONObject registration = new JSONObject(selection.getJSONObject("registration").toString());
            registration.put("upload_id", id);
            registration.put("original_name", name);
            registration.put("mime", mime);
            registration.put("size", size);
            JSONObject job = new JSONObject();
            job.put("scope", selection.getString("scope"));
            job.put("csrf", selection.getString("csrf"));
            job.put("size", size);
            job.put("registration", registration);
            // Metadata is the commit marker. listStaged ignores partial copies.
            TrisBackgroundMediaWorker.writeAtomic(new File(dir, "job.json"), job.toString());
            committed = true;
            try {
                CookieManager.getInstance().flush();
                OneTimeWorkRequest request = new OneTimeWorkRequest.Builder(TrisBackgroundMediaWorker.class)
                    .setInputData(new Data.Builder().putString("uploadId", id).build())
                    .setConstraints(new Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                    .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 15, java.util.concurrent.TimeUnit.SECONDS)
                    .build();
                WorkManager.getInstance(application).enqueueUniqueWork(
                    TrisBackgroundMediaWorker.workName(id), ExistingWorkPolicy.KEEP, request);
            } catch (Exception ignored) {
                // Durable original is already committed. Reopening the control
                // schedules the same UUID, not a second copy of this file.
            }
            return true;
        } catch (Exception error) {
            return committed;
        } finally {
            if (!committed && dir != null) {
                new File(dir, "media.tmp").delete();
                new File(dir, "media.bin").delete();
                new File(dir, "job.json.tmp").delete();
                dir.delete();
            }
        }
    }
}
