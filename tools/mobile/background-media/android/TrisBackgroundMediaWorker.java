package eu.trisservice.academy.dev;

import android.content.Context;
import android.webkit.CookieManager;
import androidx.annotation.NonNull;
import androidx.work.Worker;
import androidx.work.WorkerParameters;
import androidx.work.Data;
import java.io.*;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.HashSet;
import java.util.Set;
import org.json.JSONArray;
import org.json.JSONObject;

/**
 * DEV-only transport for a file staged with an immutable, server-owned draft identity.
 * Does not mutate draft answers/revision or bypass server ownership checks.
 */
public final class TrisBackgroundMediaWorker extends Worker {
    private static final String ORIGIN = "http://127.0.0.1:8765";
    private static final String PREFIX = "/checks/control/focus-v2/media/";
    static final int MAX_BYTES = 100 * 1024 * 1024;
    private static final String ID_PATTERN = "[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}";

    public TrisBackgroundMediaWorker(@NonNull Context context, @NonNull WorkerParameters parameters) {
        super(context, parameters);
    }

    static boolean validId(String id) { return id != null && id.matches(ID_PATTERN); }
    static String workName(String id) { return "tris-background-media:" + id; }
    static File folder(Context context, String id) {
        if (!validId(id)) throw new IllegalArgumentException("Invalid upload ID");
        return new File(new File(context.getNoBackupFilesDir(), "tris-background-media"), id);
    }
    static String endpoint(String id) {
        if (!validId(id)) throw new IllegalArgumentException("Invalid upload ID");
        return ORIGIN + PREFIX + id;
    }
    static boolean trustedControlPage(String url) {
        try {
            URL value = new URL(url);
            return "http".equals(value.getProtocol()) && "127.0.0.1".equals(value.getHost())
                && value.getPort() == 8765 && "/checks/control/focus-v2".equals(value.getPath())
                && value.getUserInfo() == null;
        } catch (Exception error) { return false; }
    }
    static void writeAtomic(File target, String value) throws IOException {
        File temporary = new File(target.getParentFile(), target.getName() + ".tmp");
        try (FileOutputStream stream = new FileOutputStream(temporary)) {
            stream.write(value.getBytes(StandardCharsets.UTF_8));
            stream.getFD().sync();
        }
        // On Android these paths are on one filesystem. Rename replaces the old file atomically.
        if (!temporary.renameTo(target)) throw new IOException("Cannot persist job metadata");
    }
    static String readText(File file) throws IOException {
        try (InputStream input = new FileInputStream(file);
             ByteArrayOutputStream output = new ByteArrayOutputStream()) {
            byte[] buffer = new byte[4096];
            for (int n; (n = input.read(buffer)) != -1;) {
                if (output.size() + n > 1024 * 1024) throw new IOException("Metadata too large");
                output.write(buffer, 0, n);
            }
            return output.toString("UTF-8");
        }
    }

    private static final class HttpError extends IOException {
        final int status;
        HttpError(int status) { super("HTTP " + status); this.status = status; }
    }
    private JSONObject request(File dir, String id, String suffix, String method, byte[] body, String type) throws Exception {
        if (isStopped() || new File(dir, "cancelled").exists()) throw new InterruptedIOException("Cancelled");
        // Use the active WebView cookie jar, not a copied login cookie or API secret.
        // Never follow redirects or send credentials to a different host.
        // The only non-upload-specific request is the idempotent reservation.
        String address = "@start".equals(suffix) ? ORIGIN + PREFIX.substring(0, PREFIX.length() - 1) : endpoint(id) + suffix;
        String cookie = CookieManager.getInstance().getCookie(address);
        if (cookie == null || cookie.isEmpty()) throw new HttpError(401);
        JSONObject meta = new JSONObject(readText(new File(dir, "job.json")));
        HttpURLConnection connection = (HttpURLConnection) new URL(address).openConnection();
        try {
            connection.setInstanceFollowRedirects(false);
            connection.setConnectTimeout(20_000);
            connection.setReadTimeout(90_000);
            connection.setRequestMethod(method);
            connection.setRequestProperty("Accept", "application/json");
            connection.setRequestProperty("Cookie", cookie);
            connection.setRequestProperty("X-CSRF-TOKEN", meta.getString("csrf"));
            connection.setUseCaches(false);
            if (body != null) {
                connection.setDoOutput(true);
                connection.setFixedLengthStreamingMode(body.length);
                connection.setRequestProperty("Content-Type", type);
                try (OutputStream out = connection.getOutputStream()) { out.write(body); }
            }
            int status = connection.getResponseCode();
            if (status < 200 || status >= 300) throw new HttpError(status);
            try (InputStream in = connection.getInputStream();
                 ByteArrayOutputStream out = new ByteArrayOutputStream()) {
                byte[] buffer = new byte[4096];
                for (int n; (n = in.read(buffer)) != -1;) {
                    if (out.size() + n > 1024 * 1024) throw new IOException("Response too large");
                    out.write(buffer, 0, n);
                }
                return new JSONObject(out.toString("UTF-8"));
            }
        } finally { connection.disconnect(); }
    }

    private Result failure(String message) {
        return Result.failure(new Data.Builder().putString("error", message).build());
    }

    @NonNull @Override public Result doWork() {
        String id = getInputData().getString("uploadId");
        if (!validId(id)) return failure("Invalid upload ID");
        File dir = folder(getApplicationContext(), id);
        File bytes = new File(dir, "media.bin");
        try {
            if (new File(dir, "cancelled").exists()) return failure("Cancelled");
            long started = android.os.SystemClock.elapsedRealtime();
            JSONObject meta = new JSONObject(readText(new File(dir, "job.json")));
            JSONObject registration = meta.optJSONObject("registration");
            JSONObject info;
            if (registration != null) {
                if (!id.equals(registration.optString("upload_id"))
                    || registration.optLong("draft_id") < 1
                    || !validId(registration.optString("run_id"))
                    || registration.optLong("size") != meta.optLong("size")) {
                    return failure("Invalid draft reservation");
                }
                // A background job can reserve its own upload, including after
                // network recovery. The server validates owner/run/schema and
                // replays the same upload UUID instead of creating duplicates.
                info = request(dir, id, "@start", "POST",
                    registration.toString().getBytes(StandardCharsets.UTF_8), "application/json");
            } else {
                info = request(dir, id, "", "GET", null, null);
            }
            if (!id.equals(info.optString("upload_id"))) return failure("Invalid server receipt");
            String status = info.getString("status");
            if ("ready".equals(status) || "attached".equals(status)) {
                // A ready but unattached server upload can still be pruned.
                // Keep our original until the server confirms attachment.
                if ("attached".equals(status)) {
                    bytes.delete(); new File(dir, "job.json").delete();
                }
                return Result.success();
            }
            if (!"pending".equals(status) || !bytes.isFile()) return failure("Upload unavailable");
            long size = meta.getLong("size");
            int chunk = info.getInt("chunk_bytes"), total = info.getInt("total_chunks");
            if (!id.equals(info.getString("upload_id")) || size < 1 || size > MAX_BYTES
                || bytes.length() != size || chunk < 1 || chunk > 2 * 1024 * 1024
                || total != (size + chunk - 1) / chunk) return failure("Invalid upload state");
            Set<Integer> received = new HashSet<>();
            JSONArray indices = info.optJSONArray("received");
            if (indices != null) for (int i = 0; i < indices.length(); i++) {
                int index = indices.getInt(i);
                if (index >= 0 && index < total) received.add(index);
            }
            try (RandomAccessFile file = new RandomAccessFile(bytes, "r")) {
                for (int index = 0; index < total; index++) {
                    if (received.contains(index)) continue;
                    if (isStopped() || new File(dir, "cancelled").exists()) return failure("Cancelled");
                    // WorkManager may stop normal workers after roughly 10 minutes.
                    // Yield sooner, resuming from the server's received indices.
                    if (android.os.SystemClock.elapsedRealtime() - started > 6 * 60_000) return Result.retry();
                    long offset = (long) index * chunk;
                    byte[] body = new byte[(int) Math.min(chunk, size - offset)];
                    file.seek(offset); file.readFully(body);
                    request(dir, id, "/chunks/" + index, "PUT", body, "application/octet-stream");
                    received.add(index);
                    setProgressAsync(new Data.Builder().putInt("progress", 85 * received.size() / total).build());
                }
            }
            JSONObject result = request(dir, id, "/complete", "POST", "{}".getBytes(StandardCharsets.UTF_8), "application/json");
            String completed = result.getString("status");
            if (!id.equals(result.optString("upload_id"))) return failure("Invalid server receipt");
            if (!"ready".equals(completed) && !"attached".equals(completed)) return Result.retry();
            // Ready is not final acknowledgement. Keep the private copy and
            // immutable registration until the revision-safe attachment completes.
            if ("attached".equals(completed)) {
                bytes.delete(); new File(dir, "job.json").delete();
            }
            return Result.success();
        } catch (HttpError error) {
            if (error.status == 408 || error.status == 425 || error.status == 429 || error.status >= 500) return Result.retry();
            // 401/403/419 require the current session to be restored; do not spin.
            return failure("HTTP " + error.status);
        } catch (InterruptedIOException error) {
            return isStopped() || new File(dir, "cancelled").exists() ? failure("Cancelled") : Result.retry();
        } catch (IOException error) {
            return Result.retry();
        } catch (Exception error) {
            return failure("Invalid upload state");
        }
    }
}
