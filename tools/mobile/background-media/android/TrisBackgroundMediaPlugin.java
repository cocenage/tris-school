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
import org.json.JSONArray;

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

    /** Authorize exactly one native picker for this immutable control/question. */
    @PluginMethod public void armPicker(PluginCall call) {
        run(call, () -> {
            String scope = call.getString("scope");
            String runId = call.getString("runId");
            String schema = call.getString("schemaVersion");
            Integer control = call.getInt("controlId");
            Integer draft = call.getInt("draftId");
            Integer room = call.getInt("room");
            Integer question = call.getInt("question");
            Integer limit = call.getInt("limit");
            String csrf = call.getString("csrf");
            boolean testMode = Boolean.TRUE.equals(call.getBoolean("testMode", false));
            if (scope == null || !scope.matches("focus-v2:[1-9][0-9]*:[1-9][0-9]*:[a-fA-F0-9]{64}(:sandbox)?")
                || !TrisBackgroundMediaWorker.validId(runId) || control == null || control < 1
                || draft == null || draft < 1 || room == null || room < 0 || question == null || question < 0
                || limit == null || limit < 1 || limit > 12 || csrf == null || csrf.isEmpty() || csrf.length() > 512
                || !scope.split(":")[2].equals(String.valueOf(control))
                || !scope.split(":")[3].equals(schema) || scope.endsWith(":sandbox") != testMode) {
                throw new IllegalArgumentException("Invalid control identity");
            }
            JSONObject registration = new JSONObject();
            registration.put("control_id", control);
            registration.put("draft_id", draft);
            registration.put("run_id", runId);
            registration.put("schema_version", schema);
            registration.put("room_index", room);
            registration.put("question_index", question);
            registration.put("test_mode", testMode);
            JSONObject selection = new JSONObject();
            selection.put("scope", scope);
            selection.put("registration", registration);
            selection.put("limit", limit);
            selection.put("csrf", csrf);
            JSObject result = new JSObject();
            result.put("token", TrisNativePickerHandoff.arm(selection));
            call.resolve(result);
        });
    }

    @PluginMethod public void pickerStatus(PluginCall call) {
        run(call, () -> {
            String token = call.getString("token");
            if (!TrisBackgroundMediaWorker.validId(token)) throw new IllegalArgumentException();
            JSObject result = new JSObject();
            result.put("state", TrisNativePickerHandoff.status(token));
            call.resolve(result);
        });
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
            File metaFile = new File(dir, "job.json");
            JSONObject meta = metaFile.isFile()
                ? new JSONObject(TrisBackgroundMediaWorker.readText(metaFile)) : new JSONObject();
            if (meta.has("size") && meta.getLong("size") != size) throw new IOException("Changed file identity");
            if (bytes.length() > size) throw new IOException("Invalid staged bytes");
            String registrationJson = call.getString("registration");
            if (registrationJson != null) {
                JSONObject registration = new JSONObject(registrationJson);
                String scope = call.getString("scope");
                if (scope == null || !scope.matches("focus-v2:[1-9][0-9]*:[1-9][0-9]*:[a-fA-F0-9]{64}(:sandbox)?")
                    || !id.equals(registration.optString("upload_id"))
                    || !TrisBackgroundMediaWorker.validId(registration.optString("run_id"))
                    || registration.optLong("draft_id") < 1
                    || registration.optLong("size") != size
                    || registration.optLong("control_id") < 1
                    || registration.optInt("room_index", -1) < 0 || registration.optInt("question_index", -1) < 0
                    || !scope.split(":")[2].equals(String.valueOf(registration.optLong("control_id")))
                    || !scope.split(":")[3].equals(registration.optString("schema_version"))
                    || scope.endsWith(":sandbox") != registration.optBoolean("test_mode")) throw new IOException("Invalid draft identity");
                JSONObject previous = meta.optJSONObject("registration");
                if (previous != null && (!scope.equals(meta.optString("scope"))
                    || !previous.toString().equals(registration.toString()))) throw new IOException("Changed draft identity");
                meta.put("scope", scope);
                meta.put("registration", registration);
            }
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

    /** List metadata only, for the current authorized control run. Never expose file bytes. */
    @PluginMethod public void listStaged(PluginCall call) {
        run(call, () -> {
            String scope = call.getString("scope");
            String runId = call.getString("runId");
            if (scope == null || !TrisBackgroundMediaWorker.validId(runId)) throw new IllegalArgumentException();
            File root = new File(getContext().getNoBackupFilesDir(), "tris-background-media");
            JSONArray records = new JSONArray();
            File[] directories = root.listFiles();
            if (directories != null) for (File dir : directories) {
                if (!TrisBackgroundMediaWorker.validId(dir.getName()) || !dir.isDirectory()) continue;
                File metaFile = new File(dir, "job.json");
                if (!metaFile.isFile() || new File(dir, "cancelled").exists()) continue;
                try {
                    JSONObject meta = new JSONObject(TrisBackgroundMediaWorker.readText(metaFile));
                    JSONObject registration = meta.optJSONObject("registration");
                    if (registration == null || !scope.equals(meta.optString("scope"))
                        || !runId.equals(registration.optString("run_id"))) continue;
                    JSONObject record = new JSONObject(registration.toString());
                    record.put("local_complete", completeLocalFile(dir, meta));
                    records.put(record);
                } catch (Exception ignored) { /* Another worker may have removed an acknowledged job. */ }
            }
            JSObject result = new JSObject();
            result.put("records", records);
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
            if (!dir.isDirectory() && !dir.mkdirs()) throw new IOException("Cannot persist cancellation");
            TrisBackgroundMediaWorker.writeAtomic(new File(dir, "cancelled"), "1");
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
