package eu.trisservice.academy.dev;

import android.util.Base64;
import android.webkit.CookieManager;
import androidx.work.*;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import java.io.*;
import java.util.List;
import java.util.concurrent.Executors;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.TimeUnit;
import org.json.JSONObject;

@CapacitorPlugin(name = "TrisBackgroundMedia")
public final class TrisBackgroundMediaPlugin extends Plugin {
    private final ExecutorService io = Executors.newSingleThreadExecutor();
    private interface Operation { void run() throws Exception; }
    private void run(PluginCall call, Operation operation) {
        getBridge().getWebView().post(() -> {
            if (!TrisBackgroundMediaWorker.trustedControlPage(getBridge().getWebView().getUrl())) {
                call.reject("Not an authorized DEV control page");
                return;
            }
            io.execute(() -> {
                try { operation.run(); }
                catch (Exception error) { call.reject("Background media operation failed"); }
            });
        });
    }
    private String id(PluginCall call) {
        String id = call.getString("uploadId");
        if (!TrisBackgroundMediaWorker.validId(id)) throw new IllegalArgumentException("Invalid upload ID");
        return id;
    }
    private File directory(PluginCall call) {
        return TrisBackgroundMediaWorker.folder(getContext(), id(call));
    }
    private List<WorkInfo> work(String id) throws Exception {
        return WorkManager.getInstance(getContext())
            .getWorkInfosForUniqueWork(TrisBackgroundMediaWorker.workName(id)).get(15, TimeUnit.SECONDS);
    }
    private boolean running(String id) throws Exception {
        for (WorkInfo info : work(id)) if (!info.getState().isFinished()) return true;
        return false;
    }

    /** Stage a previously registered file. Never accept arbitrary URLs or paths. */
    @PluginMethod public void prepare(PluginCall call) {
        run(call, () -> {
            String id = id(call);
            File dir = directory(call);
            Integer size = call.getInt("size");
            String csrf = call.getString("csrf");
            if (size == null || size < 1 || size > TrisBackgroundMediaWorker.MAX_BYTES
                || csrf == null || csrf.isEmpty() || csrf.length() > 512) throw new IllegalArgumentException();
            if ((!dir.isDirectory() && !dir.mkdirs()) || new File(dir, "cancelled").exists()) throw new IOException();
            File bytes = new File(dir, "media.bin");
            boolean active = running(id);
            if (active && bytes.length() != size) throw new IOException("Incomplete running job");
            if (bytes.exists() && bytes.length() != size) {
                if (!bytes.delete()) throw new IOException();
            }
            JSONObject meta = new JSONObject();
            meta.put("size", size);
            meta.put("csrf", csrf);
            TrisBackgroundMediaWorker.writeAtomic(new File(dir, "job.json"), meta.toString());
            JSObject result = new JSObject();
            result.put("offset", bytes.isFile() ? bytes.length() : 0);
            call.resolve(result);
        });
    }

    @PluginMethod public void append(PluginCall call) {
        run(call, () -> {
            String id = id(call);
            File dir = directory(call);
            File bytes = new File(dir, "media.bin");
            Integer offset = call.getInt("offset");
            String encoded = call.getString("data");
            if (offset == null || encoded == null || encoded.length() > 750_000
                || running(id) || new File(dir, "cancelled").exists()) throw new IllegalArgumentException();
            JSONObject meta = new JSONObject(TrisBackgroundMediaWorker.readText(new File(dir, "job.json")));
            byte[] data = Base64.decode(encoded, Base64.NO_WRAP);
            if (data.length < 1 || data.length > 512 * 1024 || bytes.length() != offset
                || (long) offset + data.length > meta.getLong("size")) throw new IOException();
            try (FileOutputStream stream = new FileOutputStream(bytes, true)) {
                stream.write(data);
                stream.getFD().sync();
            }
            call.resolve();
        });
    }

    private void enqueueWork(String id) throws Exception {
        CookieManager.getInstance().flush();
        OneTimeWorkRequest request = new OneTimeWorkRequest.Builder(TrisBackgroundMediaWorker.class)
            .setInputData(new Data.Builder().putString("uploadId", id).build())
            .setConstraints(new Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 15, TimeUnit.SECONDS)
            .build();
        WorkManager.getInstance(getContext())
            .enqueueUniqueWork(TrisBackgroundMediaWorker.workName(id), ExistingWorkPolicy.KEEP, request)
            .getResult().get(15, TimeUnit.SECONDS);
    }
    private boolean completeLocalFile(File dir, JSONObject meta) throws Exception {
        long size = meta.getLong("size");
        return size > 0 && size <= TrisBackgroundMediaWorker.MAX_BYTES
            && !new File(dir, "cancelled").exists()
            && new File(dir, "media.bin").isFile()
            && new File(dir, "media.bin").length() == size;
    }
    @PluginMethod public void enqueue(PluginCall call) {
        run(call, () -> {
            String id = id(call);
            File dir = directory(call);
            JSONObject meta = new JSONObject(TrisBackgroundMediaWorker.readText(new File(dir, "job.json")));
            if (!completeLocalFile(dir, meta)) throw new IOException();
            enqueueWork(id);
            call.resolve();
        });
    }

    /** Reuse already staged bytes when the authorized control opens again. */
    @PluginMethod public void resume(PluginCall call) {
        run(call, () -> {
            String id = id(call);
            File dir = directory(call);
            File metaFile = new File(dir, "job.json");
            String csrf = call.getString("csrf");
            if (csrf == null || csrf.isEmpty() || csrf.length() > 512) throw new IllegalArgumentException();
            JSObject result = new JSObject();
            if (!metaFile.isFile()) {
                result.put("resumed", false); call.resolve(result); return;
            }
            JSONObject meta = new JSONObject(TrisBackgroundMediaWorker.readText(metaFile));
            if (!completeLocalFile(dir, meta)) {
                result.put("resumed", false); call.resolve(result); return;
            }
            meta.put("csrf", csrf);
            TrisBackgroundMediaWorker.writeAtomic(metaFile, meta.toString());
            enqueueWork(id);
            result.put("resumed", true);
            call.resolve(result);
        });
    }

    @PluginMethod public void status(PluginCall call) {
        run(call, () -> {
            String id = id(call);
            JSObject result = new JSObject();
            boolean active = false, succeeded = false, failed = false;
            for (WorkInfo info : work(id)) {
                active |= !info.getState().isFinished();
                succeeded |= info.getState() == WorkInfo.State.SUCCEEDED;
                failed |= info.getState() == WorkInfo.State.FAILED || info.getState() == WorkInfo.State.CANCELLED;
            }
            result.put("state", active ? "active" : succeeded ? "ready" : failed ? "failed" : "missing");
            call.resolve(result);
        });
    }

    @PluginMethod public void cancel(PluginCall call) {
        run(call, () -> {
            String id = id(call);
            File dir = directory(call);
            if (dir.isDirectory()) {
                TrisBackgroundMediaWorker.writeAtomic(new File(dir, "cancelled"), "1");
            }
            WorkManager.getInstance(getContext()).cancelUniqueWork(TrisBackgroundMediaWorker.workName(id))
                .getResult().get(15, TimeUnit.SECONDS);
            call.resolve();
        });
    }

    @PluginMethod public void discardCancelled(PluginCall call) {
        run(call, () -> {
            String id = id(call);
            File dir = directory(call);
            if (running(id)) throw new IOException();
            if (new File(dir, "cancelled").isFile()) {
                new File(dir, "media.bin").delete();
                new File(dir, "job.json").delete();
                // Keep the tombstone: a stale WebView must not enqueue this UUID again.
            }
            call.resolve();
        });
    }
}
