package eu.trisservice.academy.dev;

import android.Manifest;
import android.app.Activity;
import android.app.Dialog;
import android.app.AlertDialog;
import android.app.ProgressDialog;
import android.content.Context;
import org.json.JSONObject;
import android.animation.ValueAnimator;
import android.view.animation.DecelerateInterpolator;
import android.content.ContentUris;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.database.Cursor;
import android.graphics.Color;
import android.graphics.Bitmap;
import android.graphics.SurfaceTexture;
import android.hardware.Camera;
import android.view.TextureView;
import android.view.Surface;
import android.graphics.drawable.ColorDrawable;
import android.graphics.drawable.GradientDrawable;
import android.net.Uri;
import android.os.Build;
import android.provider.MediaStore;
import android.util.LruCache;
import android.util.Size;
import android.view.Gravity;
import android.view.MotionEvent;
import android.view.ViewConfiguration;
import android.graphics.Canvas;
import android.graphics.Paint;
import android.graphics.Path;
import android.graphics.RectF;
import android.view.View;
import android.view.ViewGroup;
import android.view.Window;
import android.view.WindowManager;
import android.webkit.ValueCallback;
import android.webkit.WebView;
import android.widget.BaseAdapter;
import android.widget.Button;
import android.widget.FrameLayout;
import android.widget.ListView;
import android.widget.ImageView;
import android.widget.LinearLayout;
import android.widget.TextView;
import android.widget.Toast;
import androidx.activity.result.ActivityResultLauncher;
import androidx.activity.result.contract.ActivityResultContracts;
import com.getcapacitor.Bridge;
import com.getcapacitor.BridgeWebChromeClient;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;
import java.lang.ref.WeakReference;

/** An opt-in file chooser for the Academy control's marked media input. */
public final class TrisMediaChromeClient extends BridgeWebChromeClient {
    private static final String PREFIX = "application/x-tris-gallery-";
    private static final String JOB_PREFIX = "application/x-tris-job-";
    private static final String[] MIME = {
        "image/jpeg", "image/png", "image/webp", "image/heic", "image/heif",
        "video/mp4", "video/quicktime", "video/webm"
    };
    private static final String[] PHOTO_MIME = {"image/jpeg", "image/png", "image/webp"};
    private final Activity activity;
    private final ActivityResultLauncher<String[]> permissionLauncher;
    private Session pending;
    private Session active;
    private boolean cameraPermissionAsked;

    public TrisMediaChromeClient(Bridge bridge) {
        super(bridge);
        activity = bridge.getActivity();
        permissionLauncher = bridge.registerForActivityResult(
            new ActivityResultContracts.RequestMultiplePermissions(), result -> {
                Session session = pending;
                pending = null;
                if (session == null || session.finished) return;
                if (canReadLibrary(session.photoOnly)) session.show();
                else session.systemPicker();
            });
    }

    @Override public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback,
                                               FileChooserParams params) {
        int limit = 0;
        String jobToken = null;
        for (String value : params.getAcceptTypes()) {
            for (String token : value.split(",")) {
                String type = token.trim();
                if (type.startsWith(JOB_PREFIX)) jobToken = type.substring(JOB_PREFIX.length());
                if (type.startsWith(PREFIX)) {
                    try { limit = Math.max(1, Math.min(12, Integer.parseInt(type.substring(PREFIX.length())))); }
                    catch (NumberFormatException ignored) {}
                }
            }
        }
        Uri page = Uri.parse(view.getUrl() == null ? "" : view.getUrl());
        boolean trusted = ("http".equals(page.getScheme()) && "127.0.0.1".equals(page.getHost()) && page.getPort() == 8765)
            || ("https".equals(page.getScheme()) && "academy.trisservice.eu".equals(page.getHost()));
        boolean photoOnly = "/antigoccia".equals(page.getPath());
        boolean control = "/checks/control/focus-v2".equals(page.getPath());
        if (limit == 0 || !trusted || (!photoOnly && !control)
            || (control && params.getMode() != FileChooserParams.MODE_OPEN_MULTIPLE)
            || (photoOnly && params.getMode() != FileChooserParams.MODE_OPEN && params.getMode() != FileChooserParams.MODE_OPEN_MULTIPLE)) {
            return super.onShowFileChooser(view, callback, params);
        }
        if (active != null && !active.finished) {
            if (active.persisting || active.awaitingRetry) {
                callback.onReceiveValue(null);
                return true;
            }
            active.finish(null);
        }
        JSONObject direct = null;
        if (control && jobToken != null) {
            try {
                direct = (JSONObject) handoffClass().getMethod("claim", String.class, String.class)
                    .invoke(null, jobToken, view.getUrl());
            } catch (Exception ignored) {}
            if (direct == null) {
                callback.onReceiveValue(null);
                notifyControlPicker(view, jobToken, true);
                return true;
            }
            limit = Math.min(limit, direct.optInt("limit", 0));
            if (limit < 1) {
                callback.onReceiveValue(null);
                notifyControlPicker(view, jobToken, true);
                return true;
            }
        }
        Session session = new Session(view, callback, photoOnly ? 1 : limit, photoOnly, direct);
        active = session;
        boolean askCamera = !granted(Manifest.permission.CAMERA) && !cameraPermissionAsked;
        if (canReadLibrary(photoOnly) && !askCamera) session.show();
        else {
            pending = session;
            List<String> permissions = new ArrayList<>();
            if (!canReadLibrary(photoOnly)) permissions.addAll(Arrays.asList(libraryPermissions(photoOnly)));
            if (askCamera) {
                cameraPermissionAsked = true;
                permissions.add(Manifest.permission.CAMERA);
            }
            try { permissionLauncher.launch(permissions.toArray(new String[0])); }
            catch (RuntimeException error) { pending = null; session.systemPicker(); }
        }
        return true;
    }

    // Optional DEV extension: a release or standalone gallery compiles and
    // runs unchanged without WorkManager or the experimental transfer plugin.
    private Class<?> handoffClass() throws ClassNotFoundException {
        return Class.forName(getClass().getPackage().getName() + ".TrisNativePickerHandoff");
    }

    private void notifyControlPicker(WebView view, String token, boolean failed) {
        try {
            if (!Boolean.TRUE.equals(handoffClass().getMethod("trustedPage", String.class).invoke(null, view.getUrl()))) return;
        } catch (Exception ignored) { return; }
        view.evaluateJavascript("window.dispatchEvent(new CustomEvent('tris-native-picker-finished', {detail:{token:"
            + JSONObject.quote(token) + ",failed:" + failed + "}}))", null);
    }

    private boolean granted(String permission) {
        return activity.checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED;
    }
    private boolean canReadLibrary(boolean photoOnly) {
        if (Build.VERSION.SDK_INT >= 34 && granted("android.permission.READ_MEDIA_VISUAL_USER_SELECTED")) return true;
        if (Build.VERSION.SDK_INT >= 33) return granted("android.permission.READ_MEDIA_IMAGES") || (!photoOnly && granted("android.permission.READ_MEDIA_VIDEO"));
        return granted(Manifest.permission.READ_EXTERNAL_STORAGE);
    }
    private String[] libraryPermissions(boolean photoOnly) {
        if (photoOnly && Build.VERSION.SDK_INT >= 34) return new String[]{"android.permission.READ_MEDIA_IMAGES", "android.permission.READ_MEDIA_VISUAL_USER_SELECTED"};
        if (photoOnly && Build.VERSION.SDK_INT >= 33) return new String[]{"android.permission.READ_MEDIA_IMAGES"};
        if (Build.VERSION.SDK_INT >= 34) return new String[]{"android.permission.READ_MEDIA_IMAGES",
            "android.permission.READ_MEDIA_VIDEO", "android.permission.READ_MEDIA_VISUAL_USER_SELECTED"};
        if (Build.VERSION.SDK_INT >= 33) return new String[]{"android.permission.READ_MEDIA_IMAGES", "android.permission.READ_MEDIA_VIDEO"};
        return new String[]{Manifest.permission.READ_EXTERNAL_STORAGE};
    }

    private int dp(float value) { return Math.round(value * activity.getResources().getDisplayMetrics().density); }
    private GradientDrawable shape(int color, int radius) {
        GradientDrawable result = new GradientDrawable();
        result.setColor(color);
        result.setCornerRadius(dp(radius));
        return result;
    }
    private TextView text(String value, int size, int color) {
        TextView view = new TextView(activity);
        view.setText(value);
        view.setTextSize(size);
        view.setTextColor(color);
        view.setGravity(Gravity.CENTER);
        return view;
    }
    private static final int INK = 0xff2a1f1a;
    private static final int GRAY = 0xff777777;
    private static final int SURFACE = 0xfff5f5f5;
    private static final int BLUE = 0xffb9dcfb;

    private static final class Item {
        final long id;
        final Uri uri;
        final boolean video;
        Item(long id, Uri uri, boolean video) { this.id = id; this.uri = uri; this.video = video; }
    }

    private final class Session {
        final WebView web;
        final ValueCallback<Uri[]> callback;
        final int limit;
        final boolean photoOnly;
        final JSONObject direct;
        boolean persisting;
        boolean awaitingRetry;
        final LinkedHashSet<Uri> selected = new LinkedHashSet<>();
        final List<Item> items = new ArrayList<>();
        final ExecutorService executor = Executors.newFixedThreadPool(3);
        final LruCache<Uri, Bitmap> thumbs = new LruCache<Uri, Bitmap>(8192) {
            @Override protected int sizeOf(Uri key, Bitmap value) { return Math.max(1, value.getByteCount() / 1024); }
        };
        Dialog dialog;
        ListView grid;
        Button confirm;
        TextView status;
        TextView other;
        BaseAdapter adapter;
        volatile boolean finished;
        boolean external;
        int cell;
        boolean expanded;
        ValueAnimator sheetAnimation;
        int libraryGeneration;
        LinearLayout sheetRoot;
        LinearLayout sheetContent;
        Camera liveCamera;
        TextureView cameraPreview;

        Session(WebView web, ValueCallback<Uri[]> callback, int limit, boolean photoOnly, JSONObject direct) {
            this.web = web; this.callback = callback; this.limit = limit; this.photoOnly = photoOnly; this.direct = direct;
        }

        void resizeSheet(boolean full) { resizeSheet(full, false); }

        void resizeSheet(boolean full, boolean animate) {
            expanded = full;
            if (dialog == null || dialog.getWindow() == null) return;
            Window window = dialog.getWindow();
            if (sheetRoot == null || sheetContent == null) return;
            int available = sheetRoot.getHeight();
            if (available <= 0) available = activity.getWindow().getDecorView().getHeight();
            if (available <= 0) available = activity.getResources().getDisplayMetrics().heightPixels;
            // Keep a full-size transparent window; size the actual content,
            // not the window (edge-to-edge Android may override dialog bounds).
            int height = full ? available : Math.max(1, Math.min(available, Math.round(available * .55f)));
            LinearLayout.LayoutParams params = (LinearLayout.LayoutParams) sheetContent.getLayoutParams();
            if (sheetAnimation != null) { sheetAnimation.cancel(); sheetAnimation = null; }
            int from = sheetContent.getHeight();
            if (animate && from > 0 && from != height) {
                sheetAnimation = ValueAnimator.ofInt(from, height);
                sheetAnimation.setDuration(220);
                sheetAnimation.setInterpolator(new DecelerateInterpolator());
                sheetAnimation.addUpdateListener(animation -> {
                    if (finished || sheetContent == null) return;
                    LinearLayout.LayoutParams next = (LinearLayout.LayoutParams) sheetContent.getLayoutParams();
                    next.height = (Integer) animation.getAnimatedValue();
                    sheetContent.setLayoutParams(next);
                });
                sheetAnimation.start();
            } else if (params.height != height) {
                params.height = height;
                sheetContent.setLayoutParams(params);
            }
            sheetRoot.setBackgroundColor(full ? Color.WHITE : 0x47000000);
            if (other != null) other.setVisibility(full ? View.VISIBLE : View.GONE);
        }

        void show() {
            if (finished || activity.isFinishing() || activity.isDestroyed()) { finish(null); return; }
            dialog = new Dialog(activity);
            dialog.requestWindowFeature(Window.FEATURE_NO_TITLE);
            LinearLayout root = new LinearLayout(activity) {
                float startX, startY;
                boolean beganAtTop, resizeGesture, outsideSheet;
                final int slop = ViewConfiguration.get(activity).getScaledTouchSlop();

                @Override public boolean dispatchTouchEvent(MotionEvent event) {
                    switch (event.getActionMasked()) {
                        case MotionEvent.ACTION_DOWN:
                            startX = event.getX();
                            startY = event.getY();
                            outsideSheet = sheetContent != null && startY < sheetContent.getTop();
                            beganAtTop = grid == null || !grid.canScrollVertically(-1)
                                || (sheetContent != null && startY - sheetContent.getTop() < dp(72));
                            resizeGesture = false;
                            if (outsideSheet) return true;
                            break;
                        case MotionEvent.ACTION_MOVE:
                            if (resizeGesture || outsideSheet) return true;
                            float dx = event.getX() - startX;
                            float dy = event.getY() - startY;
                            if (Math.abs(dy) > Math.max(slop * 2, dp(36)) && Math.abs(dy) > Math.abs(dx) * 1.4f
                                && ((!expanded && dy < 0) || (expanded && dy > 0 && beganAtTop))) {
                                MotionEvent cancel = MotionEvent.obtain(event);
                                cancel.setAction(MotionEvent.ACTION_CANCEL);
                                super.dispatchTouchEvent(cancel);
                                cancel.recycle();
                                resizeGesture = true;
                                if (expanded && grid != null) grid.setSelection(0);
                                resizeSheet(!expanded, true);
                                return true;
                            }
                            break;
                        case MotionEvent.ACTION_UP:
                        case MotionEvent.ACTION_CANCEL:
                            if (outsideSheet) {
                                outsideSheet = false;
                                if (event.getActionMasked() == MotionEvent.ACTION_UP
                                    && sheetContent != null && event.getY() < sheetContent.getTop()) finish(null);
                                return true;
                            }
                            if (resizeGesture) { resizeGesture = false; return true; }
                            break;
                    }
                    return super.dispatchTouchEvent(event);
                }
            };
            root.setOrientation(LinearLayout.VERTICAL);
            root.setGravity(Gravity.BOTTOM);
            sheetRoot = root;
            LinearLayout sheet = new LinearLayout(activity);
            sheetContent = sheet;
            sheet.setOrientation(LinearLayout.VERTICAL);
            sheet.setPadding(dp(16), dp(12), dp(16), dp(16));
            sheet.setBackgroundColor(Color.WHITE);
            root.addView(sheet, new LinearLayout.LayoutParams(-1, dp(300)));
            root.addOnLayoutChangeListener((v, left, top, right, bottom, oldLeft, oldTop, oldRight, oldBottom) -> {
                if (bottom - top != oldBottom - oldTop) resizeSheet(expanded);
            });

            LinearLayout header = new LinearLayout(activity);
            header.setGravity(Gravity.CENTER_VERTICAL);
            TextView title = text(photoOnly ? "Фото" : "Фото и видео", 22, INK);
            title.setGravity(Gravity.START | Gravity.CENTER_VERTICAL);
            title.setTypeface(android.graphics.Typeface.create("sans-serif-medium", android.graphics.Typeface.NORMAL));
            title.setOnClickListener(v -> resizeSheet(!expanded, true));
            title.setContentDescription((photoOnly ? "Фото" : "Фото и видео") + " — развернуть или свернуть");
            header.addView(title, new LinearLayout.LayoutParams(0, dp(52), 1));
            other = text("Все фото", 13, INK);
            other.setPadding(dp(12),0,dp(12),0);
            other.setBackground(shape(SURFACE, 22));
            other.setOnClickListener(v -> systemPicker());
            header.addView(other, new LinearLayout.LayoutParams(-2, dp(38)));
            sheet.addView(header);

            grid = new ListView(activity);
            grid.setDivider(null);
            grid.setDividerHeight(dp(5));
            grid.setPadding(0, dp(6), 0, dp(6));
            grid.setClipToPadding(false);
            grid.setSelector(new ColorDrawable(Color.TRANSPARENT));
            grid.setItemsCanFocus(true);
            cell = Math.max(dp(72), (activity.getResources().getDisplayMetrics().widthPixels - dp(42)) / 3);
            adapter = new BaseAdapter() {
                @Override public int getCount() { return 1 + (Math.max(0, items.size() - 4) + 2) / 3; }
                @Override public Object getItem(int position) { return position; }
                @Override public long getItemId(int position) { return position; }
                @Override public int getViewTypeCount() { return 2; }
                @Override public int getItemViewType(int position) { return position == 0 ? 0 : 1; }
                @Override public View getView(int position, View recycled, ViewGroup parent) {
                    // ListView can request the same visible row repeatedly during
                    // layout and sheet animation. Do not reopen the live camera
                    // or decode the same thumbnails again for an unchanged row.
                    String binding = libraryGeneration + ":" + position;
                    if (recycled instanceof LinearLayout && binding.equals(recycled.getTag())) {
                        refreshVisibleMarks(recycled);
                        return recycled;
                    }
                    if (position != 0 && recycled instanceof LinearLayout
                        && ((LinearLayout) recycled).getChildCount() == 3) {
                        LinearLayout row = (LinearLayout) recycled;
                        row.setTag(binding);
                        for (int col = 0; col < 3; col++) {
                            int index = 4 + (position - 1) * 3 + col;
                            bindMediaTile((FrameLayout) row.getChildAt(col), index < items.size() ? items.get(index) : null);
                        }
                        return row;
                    }
                    LinearLayout row = new LinearLayout(activity);
                    row.setTag(binding);
                    row.setOrientation(LinearLayout.HORIZONTAL);
                    int doubleHeight = cell * 2 + dp(5);
                    row.setLayoutParams(new android.widget.AbsListView.LayoutParams(-1, position == 0 ? doubleHeight : cell));
                    if (position == 0) {
                        LinearLayout.LayoutParams cameraParams = new LinearLayout.LayoutParams(0, doubleHeight, 1f);
                        cameraParams.rightMargin = dp(5);
                        row.addView(cameraTile(), cameraParams);
                        for (int col = 0; col < 2; col++) {
                            LinearLayout column = new LinearLayout(activity);
                            column.setOrientation(LinearLayout.VERTICAL);
                            LinearLayout.LayoutParams columnParams = new LinearLayout.LayoutParams(0, doubleHeight, 1f);
                            if (col == 0) columnParams.rightMargin = dp(5);
                            for (int line = 0; line < 2; line++) {
                                int index = line * 2 + col;
                                LinearLayout.LayoutParams tileParams = new LinearLayout.LayoutParams(-1, cell);
                                if (line == 0) tileParams.bottomMargin = dp(5);
                                column.addView(index < items.size() ? mediaTile(items.get(index)) : new View(activity), tileParams);
                            }
                            row.addView(column, columnParams);
                        }
                    } else {
                        for (int col = 0; col < 3; col++) {
                            int index = 4 + (position - 1) * 3 + col;
                            LinearLayout.LayoutParams params = new LinearLayout.LayoutParams(0, cell, 1f);
                            if (col < 2) params.rightMargin = dp(5);
                            row.addView(mediaTile(index < items.size() ? items.get(index) : null), params);
                        }
                    }
                    return row;
                }
            };
            grid.setAdapter(adapter);
            sheet.addView(grid, new LinearLayout.LayoutParams(-1,0,1));
            status = text("Загрузка галереи…", 12, GRAY);
            sheet.addView(status, new LinearLayout.LayoutParams(-1,dp(28)));
            confirm = new Button(activity);
            confirm.setAllCaps(false);
            confirm.setTextColor(INK);
            confirm.setTextSize(15);
            confirm.setTypeface(android.graphics.Typeface.create("sans-serif-medium", android.graphics.Typeface.NORMAL));
            confirm.setElevation(0);
            confirm.setStateListAnimator(null);
            confirm.setPadding(dp(16),0,dp(16),0);
            confirm.setOnClickListener(v -> finish(selected.toArray(new Uri[0])));
            sheet.addView(confirm,new LinearLayout.LayoutParams(-1,dp(48)));
            updateSelection();

            dialog.setContentView(root);
            resizeSheet(false);
            dialog.setCanceledOnTouchOutside(false);
            dialog.setOnDismissListener(d -> { if (!finished && !external) finish(null); });
            dialog.setOnCancelListener(d -> finish(null));
            dialog.show();
            Window window = dialog.getWindow();
            if (window != null) {
                window.addFlags(WindowManager.LayoutParams.FLAG_SECURE | WindowManager.LayoutParams.FLAG_DRAWS_SYSTEM_BAR_BACKGROUNDS);
                window.clearFlags(WindowManager.LayoutParams.FLAG_DIM_BEHIND);
                window.setBackgroundDrawable(new ColorDrawable(Color.TRANSPARENT));
                window.setGravity(Gravity.FILL);
                window.setLayout(-1, -1);
                window.setStatusBarColor(Color.TRANSPARENT);
                window.setNavigationBarColor(Color.WHITE);
                window.getDecorView().setSystemUiVisibility(View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR | View.SYSTEM_UI_FLAG_LIGHT_NAVIGATION_BAR);
                resizeSheet(false);
            }
            executor.execute(this::loadLibrary);
        }

        FrameLayout mediaTile(Item item) {
            FrameLayout tile = new FrameLayout(activity);
            tile.setBackground(shape(SURFACE, 12));
            tile.setClipToOutline(true);
            ImageView image = new ImageView(activity);
            image.setScaleType(ImageView.ScaleType.CENTER_CROP);
            tile.addView(image, new FrameLayout.LayoutParams(-1,-1));
            TextView video = text("▶", 17, Color.WHITE);
            video.setBackground(shape(0x88000000, 8));
            FrameLayout.LayoutParams vp = new FrameLayout.LayoutParams(dp(28),dp(25),Gravity.BOTTOM|Gravity.START);
            vp.setMargins(dp(4),0,0,dp(4)); tile.addView(video,vp);
            TextView mark = text("", 14, Color.WHITE);
            mark.setTag("selection-mark");
            mark.setTypeface(android.graphics.Typeface.create("sans-serif-medium", android.graphics.Typeface.NORMAL));
            FrameLayout.LayoutParams mp = new FrameLayout.LayoutParams(dp(26),dp(26),Gravity.TOP|Gravity.END);
            mp.setMargins(0,dp(5),dp(5),0); tile.addView(mark,mp);
            bindMediaTile(tile, item);
            return tile;
        }

        void bindMediaTile(FrameLayout tile, Item item) {
            ImageView image = (ImageView) tile.getChildAt(0);
            TextView video = (TextView) tile.getChildAt(1);
            // Cancel work for recycled cells. Do not hold dead views in the
            // thumbnail executor or paint another file into a reused cell.
            if (image.getTag() instanceof Future<?>) ((Future<?>) image.getTag()).cancel(false);
            image.setTag(null);
            image.setImageDrawable(null);
            tile.setTag(item);
            tile.setVisibility(item == null ? View.INVISIBLE : View.VISIBLE);
            tile.setOnClickListener(null);
            video.setVisibility(item != null && item.video ? View.VISIBLE : View.GONE);
            if (item == null) return;
            image.setContentDescription(item.video ? "Видео" : "Фото");
            Bitmap cached = thumbs.get(item.uri);
            if (cached != null) image.setImageBitmap(cached);
            else if (!finished) {
                WeakReference<FrameLayout> reference = new WeakReference<>(tile);
                image.setTag(executor.submit(() -> {
                    if (finished || reference.get() == null) return;
                    Bitmap bitmap = thumbnail(item);
                    if (bitmap == null || finished) return;
                    thumbs.put(item.uri, bitmap);
                    activity.runOnUiThread(() -> {
                        FrameLayout current = reference.get();
                        if (!finished && current != null && current.getTag() == item) {
                            ((ImageView) current.getChildAt(0)).setImageBitmap(bitmap);
                        }
                    });
                }));
            }
            updateTileMark(tile);
            tile.setOnClickListener(v -> {
                if (selected.contains(item.uri)) selected.remove(item.uri);
                else if (selected.size() < limit) selected.add(item.uri);
                else { Toast.makeText(activity,"Можно добавить ещё не более " + limit,Toast.LENGTH_SHORT).show(); return; }
                updateSelection();
            });
        }

        void updateTileMark(View tile) {
            if (!(tile.getTag() instanceof Item)) return;
            Item item = (Item) tile.getTag();
            TextView mark = tile.findViewWithTag("selection-mark");
            if (mark == null) return;
            int number = new ArrayList<>(selected).indexOf(item.uri) + 1;
            mark.setText(number > 0 ? String.valueOf(number) : "");
            mark.setTextColor(number > 0 ? INK : Color.WHITE);
            GradientDrawable circle = shape(number > 0 ? BLUE : 0x44000000, 20);
            circle.setStroke(dp(number > 0 ? 0 : 1.5f), Color.WHITE);
            mark.setBackground(circle);
            tile.setContentDescription((item.video ? "Видео" : "Фото") + (number > 0 ? ", выбрано " + number : ""));
        }

        View cameraTile() {
            releaseCamera();
            FrameLayout tile = new FrameLayout(activity);
            tile.setBackground(shape(0xff333333, 12));
            tile.setClipToOutline(true);
            TextureView preview = new TextureView(activity);
            cameraPreview = preview;
            tile.addView(preview,new FrameLayout.LayoutParams(-1,-1));
            preview.setSurfaceTextureListener(new TextureView.SurfaceTextureListener() {
                @Override public void onSurfaceTextureAvailable(SurfaceTexture surface,int width,int height) {
                    if (cameraPreview == preview) startCameraPreview();
                }
                @Override public void onSurfaceTextureSizeChanged(SurfaceTexture surface,int width,int height) {}
                @Override public boolean onSurfaceTextureDestroyed(SurfaceTexture surface) {
                    if (cameraPreview == preview) releaseCamera();
                    return true;
                }
                @Override public void onSurfaceTextureUpdated(SurfaceTexture surface) {}
            });
            LinearLayout actions = new LinearLayout(activity);
            actions.setGravity(Gravity.CENTER_VERTICAL);
            actions.setOrientation(LinearLayout.HORIZONTAL);
            actions.setBackground(shape(0x88000000, 20));
            FrameLayout.LayoutParams actionParams = new FrameLayout.LayoutParams(-2, dp(36), Gravity.TOP | Gravity.END);
            actionParams.setMargins(0, dp(6), dp(6), 0);
            tile.addView(actions, actionParams);
            actions.addView(captureIcon(false), new LinearLayout.LayoutParams(dp(36), dp(36)));
            if (!photoOnly) actions.addView(captureIcon(true), new LinearLayout.LayoutParams(dp(36), dp(36)));
            tile.setOnClickListener(v -> capture(false));
            return tile;
        }

        View captureIcon(boolean video) {
            View button = new View(activity) {
                final Paint paint = new Paint(Paint.ANTI_ALIAS_FLAG);
                @Override protected void onDraw(Canvas canvas) {
                    super.onDraw(canvas);
                    canvas.save();
                    float size = dp(21);
                    canvas.translate((getWidth() - size) / 2f, (getHeight() - size) / 2f);
                    canvas.scale(size / 24f, size / 24f);
                    paint.setColor(Color.WHITE);
                    paint.setStyle(Paint.Style.STROKE);
                    paint.setStrokeWidth(1.7f);
                    paint.setStrokeJoin(Paint.Join.ROUND);
                    paint.setStrokeCap(Paint.Cap.ROUND);
                    if (video) {
                        canvas.drawRoundRect(new RectF(2, 6, 16, 18), 3, 3, paint);
                        Path lens = new Path();
                        lens.moveTo(16, 10); lens.lineTo(22, 7); lens.lineTo(22, 17); lens.lineTo(16, 14);
                        canvas.drawPath(lens, paint);
                    } else {
                        Path body = new Path();
                        body.moveTo(3, 7); body.lineTo(7, 7); body.lineTo(9, 4); body.lineTo(15, 4);
                        body.lineTo(17, 7); body.lineTo(21, 7); body.quadTo(23, 7, 23, 9);
                        body.lineTo(23, 18); body.quadTo(23, 20, 21, 20); body.lineTo(3, 20);
                        body.quadTo(1, 20, 1, 18); body.lineTo(1, 9); body.quadTo(1, 7, 3, 7); body.close();
                        canvas.drawPath(body, paint);
                        canvas.drawCircle(12, 13, 4, paint);
                    }
                    canvas.restore();
                }
            };
            button.setContentDescription(video ? "Снять видео" : "Сделать фото");
            button.setOnClickListener(v -> capture(video));
            return button;
        }

        // Preview frames stay on the device. Never keep the camera open
        // while the sheet is dismissed or an external capture is active.
        void startCameraPreview() {
            if (finished || external || liveCamera != null || cameraPreview == null
                || !cameraPreview.isAvailable() || !granted(Manifest.permission.CAMERA)) return;
            try {
                int id = -1;
                Camera.CameraInfo info = new Camera.CameraInfo();
                for (int i = 0; i < Camera.getNumberOfCameras(); i++) {
                    Camera.getCameraInfo(i,info);
                    if (info.facing == Camera.CameraInfo.CAMERA_FACING_BACK) { id = i; break; }
                }
                if (id < 0) return;
                liveCamera = Camera.open(id);
                int rotation = activity.getWindowManager().getDefaultDisplay().getRotation();
                int degrees = rotation == Surface.ROTATION_90 ? 90 : rotation == Surface.ROTATION_180 ? 180 : rotation == Surface.ROTATION_270 ? 270 : 0;
                liveCamera.setDisplayOrientation((info.orientation - degrees + 360) % 360);
                liveCamera.setPreviewTexture(cameraPreview.getSurfaceTexture());
                liveCamera.startPreview();
            } catch (Exception ignored) { releaseCamera(); }
        }
        void releaseCamera() {
            Camera camera = liveCamera;
            liveCamera = null;
            if (camera == null) return;
            try { camera.stopPreview(); } catch (RuntimeException ignored) {}
            try { camera.release(); } catch (RuntimeException ignored) {}
        }

        Bitmap thumbnail(Item item) {
            try {
                if (Build.VERSION.SDK_INT >= 29) return activity.getContentResolver().loadThumbnail(item.uri, new Size(cell,cell), null);
                if (item.video) return MediaStore.Video.Thumbnails.getThumbnail(activity.getContentResolver(),item.id,MediaStore.Video.Thumbnails.MINI_KIND,null);
                return MediaStore.Images.Thumbnails.getThumbnail(activity.getContentResolver(),item.id,MediaStore.Images.Thumbnails.MINI_KIND,null);
            } catch (Exception ignored) { return null; }
        }
        void loadLibrary() {
            List<Item> result = new ArrayList<>();
            String type = MediaStore.Files.FileColumns.MEDIA_TYPE;
            String mime = MediaStore.MediaColumns.MIME_TYPE;
            String id = MediaStore.MediaColumns._ID;
            String date = MediaStore.MediaColumns.DATE_ADDED;
            String where = photoOnly ? type + "=1 AND " + mime + " IN (?,?,?)"
                : "(" + type + "=1 OR " + type + "=3) AND " + mime + " IN (?,?,?,?,?,?,?,?)";
            boolean failed = false;
            try (Cursor cursor = activity.getContentResolver().query(MediaStore.Files.getContentUri("external"),
                new String[]{id,type},where,photoOnly ? PHOTO_MIME : MIME,date+" DESC, "+id+" DESC")) {
                if (cursor != null) while (!Thread.currentThread().isInterrupted() && cursor.moveToNext()) {
                    long key = cursor.getLong(0); boolean video = cursor.getInt(1) == 3;
                    Uri uri = ContentUris.withAppendedId(video ? MediaStore.Video.Media.EXTERNAL_CONTENT_URI : MediaStore.Images.Media.EXTERNAL_CONTENT_URI,key);
                    result.add(new Item(key,uri,video));
                }
            } catch (RuntimeException error) { failed = true; }
            final boolean loadFailed = failed;
            activity.runOnUiThread(() -> {
                if (finished) return;
                items.clear(); items.addAll(result);
                libraryGeneration++;
                adapter.notifyDataSetChanged();
                    status.setText(loadFailed ? "Галерея недоступна" : items.isEmpty() ? "Нет доступных файлов" : "");
                status.setVisibility(loadFailed || items.isEmpty() ? View.VISIBLE : View.GONE);
                updateSelection();
            });
        }
        void refreshVisibleMarks(View view) {
            if (view.getTag() instanceof Item) {
                updateTileMark(view);
                return;
            }
            if (view instanceof ViewGroup) {
                ViewGroup group = (ViewGroup) view;
                for (int i = 0; i < group.getChildCount(); i++) refreshVisibleMarks(group.getChildAt(i));
            }
        }

        void updateSelection() {
            // Visit nested columns without rebuilding the camera preview.
            if (grid != null) refreshVisibleMarks(grid);
            if (confirm != null) {
                confirm.setText("Добавить");
                confirm.setEnabled(!selected.isEmpty());
                confirm.setTextColor(selected.isEmpty() ? GRAY : 0xff183c61);
                GradientDrawable background = selected.isEmpty() ? shape(0xffe4e4e4,24)
                    : new GradientDrawable(GradientDrawable.Orientation.TOP_BOTTOM, new int[]{0xff78b3f5, BLUE, 0xffe6f4ff});
                background.setCornerRadius(dp(24));
                confirm.setBackground(background);
                int videos = 0;
                for (Item item : items) if (item.video && selected.contains(item.uri)) videos++;
                int photos = selected.size() - videos;
                confirm.setContentDescription(selected.isEmpty() ? "Добавить" : "Добавить: фото " + photos + (photoOnly ? "" : ", видео " + videos));
            }
        }
        void capture(boolean video) {
            if (selected.size() >= limit) { Toast.makeText(activity,"Лимит вложений",Toast.LENGTH_SHORT).show(); return; }
            if (photoOnly && video) return;
            launchExternal(new PickerParams(true,video,photoOnly));
        }
        void systemPicker() { launchExternal(new PickerParams(false,false,photoOnly)); }
        void launchExternal(FileChooserParams params) {
            if (finished || external) return;
            external = true;
            releaseCamera();
            if (dialog != null) dialog.hide();
            try {
                TrisMediaChromeClient.super.onShowFileChooser(web, result -> {
                    external = false;
                    if (finished) return;
                    if (result == null || result.length == 0) {
                        if (dialog != null) { dialog.show(); startCameraPreview(); } else finish(null);
                        return;
                    }
                    boolean truncated = false;
                    for (Uri uri : result) {
                        if (uri == null || selected.contains(uri)) continue;
                        if (photoOnly) {
                            String mime = null;
                            try { mime = activity.getContentResolver().getType(uri); } catch (RuntimeException ignored) {}
                            // Some camera/document providers do not supply a MIME type.
                            // The server still validates the actual image bytes and size.
                            if (mime != null && !mime.equals("application/octet-stream") && !Arrays.asList(PHOTO_MIME).contains(mime)) {
                                Toast.makeText(activity,"Выберите фото JPG, PNG или WebP",Toast.LENGTH_SHORT).show();
                                continue;
                            }
                        }
                        if (selected.size() >= limit) { truncated = true; continue; }
                        selected.add(uri);
                    }
                    if (truncated) Toast.makeText(activity,"Добавлены только доступные " + limit + " файлов",Toast.LENGTH_SHORT).show();
                    if (photoOnly && selected.isEmpty()) {
                        if (dialog != null) { dialog.show(); startCameraPreview(); } else finish(null);
                        return;
                    }
                    finish(selected.toArray(new Uri[0]));
                }, params);
            } catch (RuntimeException error) {
                external = false;
                if (dialog != null) { dialog.show(); startCameraPreview(); } else finish(null);
            }
        }
        void persistDirect(Uri[] files) {
            if (finished || persisting) return;
            persisting = true;
            awaitingRetry = false;
            releaseCamera();
            if (dialog != null) dialog.hide();
            ProgressDialog progress = new ProgressDialog(activity);
            progress.setTitle("Сохраняем материалы");
            progress.setMessage("0 / " + files.length);
            progress.setCancelable(false);
            progress.show();
            Context application = activity.getApplicationContext();
            // The thread owns the selected URIs, not the WebView, and never
            // returns original bytes to JavaScript. The sheet stays unconfirmed
            // until the private copies have been durably written.
            new Thread(() -> {
                List<Uri> failed = new ArrayList<>();
                int count = 0;
                for (Uri uri : files) {
                    boolean saved = false;
                    try {
                        saved = Boolean.TRUE.equals(handoffClass()
                            .getMethod("persist", Context.class, JSONObject.class, Uri.class)
                            .invoke(null, application, direct, uri));
                    } catch (Exception ignored) {}
                    if (!saved) failed.add(uri);
                    final int completed = ++count;
                    activity.runOnUiThread(() -> {
                        if (!activity.isDestroyed()) progress.setMessage(completed + " / " + files.length);
                    });
                }
                activity.runOnUiThread(() -> {
                    persisting = false;
                    if (activity.isFinishing() || activity.isDestroyed()) {
                        completeDirect();
                        return;
                    }
                    progress.dismiss();
                    if (failed.isEmpty()) {
                        finish(null);
                    } else {
                        // Successfully committed files are never selected again.
                        awaitingRetry = true;
                        new AlertDialog.Builder(activity)
                            .setTitle("Не все материалы сохранены")
                            .setMessage("Сохранено: " + (files.length - failed.size()) + ". Не удалось сохранить: " + failed.size() + ". Проверьте свободное место и доступ к файлам.")
                            .setCancelable(false)
                            .setPositiveButton("Повторить", (d, which) -> persistDirect(failed.toArray(new Uri[0])))
                            .setNegativeButton("Не добавлять оставшиеся", (d, which) -> {
                                awaitingRetry = false;
                                finish(null);
                            })
                            .show();
                    }
                });
            }, "tris-native-picker-copy").start();
        }

        void completeDirect() {
            if (direct == null) return;
            String token = direct.optString("token");
            try { handoffClass().getMethod("complete", String.class).invoke(null, token); }
            catch (Exception ignored) {}
        }

        void finish(Uri[] result) {
            if (finished || persisting || awaitingRetry) return;
            if (direct != null && result != null && result.length > 0) {
                persistDirect(result);
                return;
            }
            finished = true;
            if (sheetAnimation != null) { sheetAnimation.cancel(); sheetAnimation = null; }
            releaseCamera();
            if (pending == this) pending = null;
            if (active == this) active = null;
            if (dialog != null) dialog.dismiss();
            executor.shutdownNow();
            thumbs.evictAll();
            callback.onReceiveValue(result);
            if (direct != null) {
                completeDirect();
                notifyControlPicker(web, direct.optString("token"), false);
            }
        }
    }

    private static final class PickerParams extends FileChooserParams {
        final boolean capture;
        final boolean video;
        final boolean photoOnly;
        PickerParams(boolean capture, boolean video, boolean photoOnly) { this.capture=capture; this.video=video; this.photoOnly=photoOnly; }
        @Override public int getMode() { return capture || photoOnly ? MODE_OPEN : MODE_OPEN_MULTIPLE; }
        @Override public String[] getAcceptTypes() { return capture ? new String[]{video ? "video/*" : "image/*"} : photoOnly ? Arrays.copyOf(PHOTO_MIME,PHOTO_MIME.length) : Arrays.copyOf(MIME,MIME.length); }
        @Override public boolean isCaptureEnabled() { return capture; }
        @Override public CharSequence getTitle() { return null; }
        @Override public String getFilenameHint() { return null; }
        @Override public Intent createIntent() {
            Intent intent = new Intent(Intent.ACTION_GET_CONTENT).addCategory(Intent.CATEGORY_OPENABLE);
            intent.setType(capture ? (video ? "video/*" : "image/*") : photoOnly ? "image/*" : "*/*");
            if (!capture) intent.putExtra(Intent.EXTRA_MIME_TYPES,photoOnly ? PHOTO_MIME : MIME);
            return intent;
        }
    }
}
