package eu.trisservice.academy.dev;

import android.Manifest;
import android.app.Activity;
import android.app.Dialog;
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
import android.graphics.Rect;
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

/** An opt-in file chooser for the Academy control's marked media input. */
public final class TrisMediaChromeClient extends BridgeWebChromeClient {
    private static final String PREFIX = "application/x-tris-gallery-";
    private static final String[] MIME = {
        "image/jpeg", "image/png", "image/webp", "image/heic", "image/heif",
        "video/mp4", "video/quicktime", "video/webm"
    };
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
                if (canReadLibrary()) session.show();
                else session.systemPicker();
            });
    }

    @Override public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback,
                                               FileChooserParams params) {
        int limit = 0;
        for (String value : params.getAcceptTypes()) {
            for (String token : value.split(",")) {
                String type = token.trim();
                if (type.startsWith(PREFIX)) {
                    try { limit = Math.max(1, Math.min(12, Integer.parseInt(type.substring(PREFIX.length())))); }
                    catch (NumberFormatException ignored) {}
                }
            }
        }
        Uri page = Uri.parse(view.getUrl() == null ? "" : view.getUrl());
        boolean trusted = ("http".equals(page.getScheme()) && "127.0.0.1".equals(page.getHost()) && page.getPort() == 8765)
            || ("https".equals(page.getScheme()) && "academy.trisservice.eu".equals(page.getHost()));
        if (limit == 0 || !trusted || !"/checks/control/focus-v2".equals(page.getPath())
            || params.getMode() != FileChooserParams.MODE_OPEN_MULTIPLE) {
            return super.onShowFileChooser(view, callback, params);
        }
        if (active != null && !active.finished) active.finish(null);
        Session session = new Session(view, callback, limit);
        active = session;
        boolean askCamera = !granted(Manifest.permission.CAMERA) && !cameraPermissionAsked;
        if (canReadLibrary() && !askCamera) session.show();
        else {
            pending = session;
            List<String> permissions = new ArrayList<>();
            if (!canReadLibrary()) permissions.addAll(Arrays.asList(libraryPermissions()));
            if (askCamera) {
                cameraPermissionAsked = true;
                permissions.add(Manifest.permission.CAMERA);
            }
            try { permissionLauncher.launch(permissions.toArray(new String[0])); }
            catch (RuntimeException error) { pending = null; session.systemPicker(); }
        }
        return true;
    }

    private boolean granted(String permission) {
        return activity.checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED;
    }
    private boolean canReadLibrary() {
        if (Build.VERSION.SDK_INT >= 34 && granted("android.permission.READ_MEDIA_VISUAL_USER_SELECTED")) return true;
        if (Build.VERSION.SDK_INT >= 33) return granted("android.permission.READ_MEDIA_IMAGES") || granted("android.permission.READ_MEDIA_VIDEO");
        return granted(Manifest.permission.READ_EXTERNAL_STORAGE);
    }
    private String[] libraryPermissions() {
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
        boolean expanded;
        BaseAdapter adapter;
        volatile boolean finished;
        boolean external;
        int cell;
        Camera liveCamera;
        TextureView cameraPreview;

        Session(WebView web, ValueCallback<Uri[]> callback, int limit) {
            this.web = web; this.callback = callback; this.limit = limit;
        }

        void show() {
            if (finished || activity.isFinishing() || activity.isDestroyed()) { finish(null); return; }
            dialog = new Dialog(activity);
            dialog.requestWindowFeature(Window.FEATURE_NO_TITLE);
            LinearLayout root = new LinearLayout(activity);
            root.setOrientation(LinearLayout.VERTICAL);
            FrameLayout handle = new FrameLayout(activity);
            View grip = new View(activity);
            grip.setBackground(shape(0xffeeeeee, 4));
            handle.addView(grip, new FrameLayout.LayoutParams(dp(36), dp(4), Gravity.CENTER));
            handle.setContentDescription("Раскрыть или свернуть галерею");
            handle.setOnClickListener(v -> setExpanded(!expanded));
            handle.setOnTouchListener(sheetGesture(false));
            root.addView(handle, new LinearLayout.LayoutParams(-1, dp(22)));

            LinearLayout sheet = new LinearLayout(activity);
            sheet.setOrientation(LinearLayout.VERTICAL);
            sheet.setPadding(dp(16), dp(6), dp(16), dp(16));
            sheet.setBackground(shape(Color.WHITE, 28));
            sheet.setClipToOutline(true);
            root.addView(sheet, new LinearLayout.LayoutParams(-1, 0, 1));

            LinearLayout header = new LinearLayout(activity);
            header.setGravity(Gravity.CENTER_VERTICAL);
            TextView title = text("Фото и видео", 22, INK);
            title.setGravity(Gravity.START | Gravity.CENTER_VERTICAL);
            title.setTypeface(android.graphics.Typeface.create("sans-serif-medium", android.graphics.Typeface.NORMAL));
            header.addView(title, new LinearLayout.LayoutParams(0, dp(52), 1));
            other = text("Все фото", 13, INK);
            other.setPadding(dp(12),0,dp(12),0);
            other.setBackground(shape(SURFACE, 22));
            other.setOnClickListener(v -> systemPicker());
            header.addView(other, new LinearLayout.LayoutParams(-2, dp(38)));
            other.setVisibility(View.GONE);
            title.setOnClickListener(v -> setExpanded(!expanded));
            title.setOnTouchListener(sheetGesture(false));
            header.setOnTouchListener(sheetGesture(false));
            sheet.addView(header);

            grid = new ListView(activity) {
                float downX, downY;
                boolean atTop, handled;
                @Override public boolean dispatchTouchEvent(MotionEvent event) {
                    int action = event.getActionMasked();
                    if (action == MotionEvent.ACTION_DOWN) {
                        downX = event.getRawX();
                        downY = event.getRawY();
                        atTop = !canScrollVertically(-1);
                        handled = false;
                    } else if (action == MotionEvent.ACTION_MOVE && atTop && !handled) {
                        float delta = event.getRawY() - downY;
                        if (Math.abs(delta) >= dp(48) && Math.abs(delta) > Math.abs(event.getRawX() - downX)
                            && (delta > 0 || !expanded)) {
                            handled = true;
                            MotionEvent cancel = MotionEvent.obtain(event);
                            cancel.setAction(MotionEvent.ACTION_CANCEL);
                            super.dispatchTouchEvent(cancel);
                            cancel.recycle();
                            if (delta < 0) setExpanded(true);
                            else if (expanded) setExpanded(false);
                            else finish(null);
                            return true;
                        }
                    }
                    if (handled) {
                        if (action == MotionEvent.ACTION_UP || action == MotionEvent.ACTION_CANCEL) handled = false;
                        return true;
                    }
                    return super.dispatchTouchEvent(event);
                }
            };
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
                @Override public View getView(int position, View recycled, ViewGroup parent) {
                    LinearLayout row = new LinearLayout(activity);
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
                            row.addView(index < items.size() ? mediaTile(items.get(index)) : new View(activity), params);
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
            dialog.setCanceledOnTouchOutside(true);
            dialog.setOnKeyListener((d, key, event) -> {
                if (key == android.view.KeyEvent.KEYCODE_BACK && expanded) {
                    if (event.getAction() == android.view.KeyEvent.ACTION_UP) setExpanded(false);
                    return true;
                }
                return false;
            });
            dialog.setOnDismissListener(d -> { if (!finished && !external) finish(null); });
            dialog.setOnCancelListener(d -> finish(null));
            dialog.show();
            Window window = dialog.getWindow();
            if (window != null) {
                window.addFlags(WindowManager.LayoutParams.FLAG_SECURE | WindowManager.LayoutParams.FLAG_DIM_BEHIND);
                window.setBackgroundDrawable(new ColorDrawable(Color.TRANSPARENT));
                window.setDimAmount(.3f);
                window.setGravity(Gravity.BOTTOM);
                resizeSheet();
            }
            executor.execute(this::loadLibrary);
        }

        void resizeSheet() {
            if (dialog == null || dialog.getWindow() == null) return;
            Rect visible = new Rect();
            activity.getWindow().getDecorView().getWindowVisibleDisplayFrame(visible);
            int available = visible.height() > 0 ? visible.height() : activity.getResources().getDisplayMetrics().heightPixels;
            dialog.getWindow().setLayout(-1, expanded ? -1 : (int)(available * .72f));
        }

        void setExpanded(boolean value) {
            if (finished || expanded == value) return;
            expanded = value;
            if (other != null) other.setVisibility(value ? View.VISIBLE : View.GONE);
            resizeSheet();
        }

        View.OnTouchListener sheetGesture(boolean list) {
            return new View.OnTouchListener() {
                float startY, startX;
                boolean consumed, atTop;
                @Override public boolean onTouch(View view, MotionEvent event) {
                    switch (event.getActionMasked()) {
                        case MotionEvent.ACTION_DOWN:
                            startY = event.getRawY();
                            startX = event.getRawX();
                            consumed = false;
                            atTop = !list || (grid != null && !grid.canScrollVertically(-1));
                            return false;
                        case MotionEvent.ACTION_MOVE:
                            if (consumed) return true;
                            float delta = event.getRawY() - startY;
                            if (!atTop || Math.abs(delta) < dp(48) || Math.abs(delta) < Math.abs(event.getRawX() - startX)) return false;
                            if (delta < 0 && expanded) return false;
                            consumed = true;
                            if (list) {
                                MotionEvent cancel = MotionEvent.obtain(event);
                                cancel.setAction(MotionEvent.ACTION_CANCEL);
                                view.onTouchEvent(cancel);
                                cancel.recycle();
                            }
                            if (delta < 0) setExpanded(true);
                            else if (expanded) setExpanded(false);
                            else finish(null);
                            return true;
                        case MotionEvent.ACTION_UP:
                        case MotionEvent.ACTION_CANCEL:
                            boolean handled = consumed;
                            consumed = false;
                            return handled;
                        default: return consumed;
                    }
                }
            };
        }

        View mediaTile(Item item) {
            FrameLayout tile = new FrameLayout(activity);
            tile.setBackground(shape(SURFACE, 12));
            tile.setClipToOutline(true);
            ImageView image = new ImageView(activity);
            image.setScaleType(ImageView.ScaleType.CENTER_CROP);
            image.setContentDescription(item.video ? "Видео" : "Фото");
            tile.addView(image, new FrameLayout.LayoutParams(-1,-1));
            Bitmap cached = thumbs.get(item.uri);
            if (cached != null) image.setImageBitmap(cached);
            else if (!finished) executor.execute(() -> {
                Bitmap bitmap = thumbnail(item);
                if (bitmap == null) return;
                thumbs.put(item.uri, bitmap);
                activity.runOnUiThread(() -> { if (!finished) image.setImageBitmap(bitmap); });
            });
            if (item.video) {
                TextView video = text("▶", 17, Color.WHITE);
                video.setBackground(shape(0x88000000, 8));
                FrameLayout.LayoutParams vp = new FrameLayout.LayoutParams(dp(28),dp(25),Gravity.BOTTOM|Gravity.START);
                vp.setMargins(dp(4),0,0,dp(4)); tile.addView(video,vp);
            }
            tile.setTag(item);
            TextView mark = text("", 14, Color.WHITE);
            mark.setTag("selection-mark");
            mark.setTypeface(android.graphics.Typeface.create("sans-serif-medium", android.graphics.Typeface.NORMAL));
            FrameLayout.LayoutParams mp = new FrameLayout.LayoutParams(dp(26),dp(26),Gravity.TOP|Gravity.END);
            mp.setMargins(0,dp(5),dp(5),0); tile.addView(mark,mp);
            updateTileMark(tile);
            tile.setOnClickListener(v -> {
                if (selected.contains(item.uri)) selected.remove(item.uri);
                else if (selected.size() < limit) selected.add(item.uri);
                else { Toast.makeText(activity,"Можно добавить ещё не более " + limit,Toast.LENGTH_SHORT).show(); return; }
                updateSelection();
            });
            return tile;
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
            actions.setOrientation(LinearLayout.VERTICAL);
            tile.addView(actions,new FrameLayout.LayoutParams(-1,-1));
            LinearLayout camera = new LinearLayout(activity);
            camera.setGravity(Gravity.CENTER);
            ImageView icon = new ImageView(activity);
            icon.setImageResource(android.R.drawable.ic_menu_camera);
            icon.setColorFilter(Color.WHITE);
            icon.setBackground(shape(0x88000000,24));
            icon.setPadding(dp(9),dp(9),dp(9),dp(9));
            camera.addView(icon,new LinearLayout.LayoutParams(dp(42),dp(42)));
            camera.setContentDescription("Сделать фото");
            camera.setOnClickListener(v -> capture(false));
            actions.addView(camera,new LinearLayout.LayoutParams(-1,0,1));
            TextView video = text("Видео", 12, Color.WHITE);
            video.setContentDescription("Снять видео");
            video.setBackgroundColor(0x77000000);
            video.setOnClickListener(v -> capture(true));
            actions.addView(video,new LinearLayout.LayoutParams(-1,dp(30)));
            return tile;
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
            String where = "(" + type + "=1 OR " + type + "=3) AND " + mime + " IN (?,?,?,?,?,?,?,?)";
            boolean failed = false;
            try (Cursor cursor = activity.getContentResolver().query(MediaStore.Files.getContentUri("external"),
                new String[]{id,type},where,MIME,date+" DESC, "+id+" DESC")) {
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
                confirm.setText(selected.isEmpty() ? "Добавить" : "Добавить · " + selected.size());
                confirm.setEnabled(!selected.isEmpty());
                confirm.setTextColor(selected.isEmpty() ? GRAY : 0xff183c61);
                GradientDrawable background = selected.isEmpty() ? shape(0xffe4e4e4,24)
                    : new GradientDrawable(GradientDrawable.Orientation.TOP_BOTTOM, new int[]{0xff78b3f5, BLUE, 0xffe6f4ff});
                background.setCornerRadius(dp(24));
                confirm.setBackground(background);
                int videos = 0;
                for (Item item : items) if (item.video && selected.contains(item.uri)) videos++;
                int photos = selected.size() - videos;
                confirm.setContentDescription(selected.isEmpty() ? "Добавить" : "Добавить: фото " + photos + ", видео " + videos);
            }
        }
        void capture(boolean video) {
            if (selected.size() >= limit) { Toast.makeText(activity,"Лимит вложений",Toast.LENGTH_SHORT).show(); return; }
            launchExternal(new PickerParams(true,video));
        }
        void systemPicker() { launchExternal(new PickerParams(false,false)); }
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
                        if (selected.size() >= limit) { truncated = true; continue; }
                        selected.add(uri);
                    }
                    if (truncated) Toast.makeText(activity,"Добавлены только доступные " + limit + " файлов",Toast.LENGTH_SHORT).show();
                    finish(selected.toArray(new Uri[0]));
                }, params);
            } catch (RuntimeException error) {
                external = false;
                if (dialog != null) { dialog.show(); startCameraPreview(); } else finish(null);
            }
        }
        void finish(Uri[] result) {
            if (finished) return;
            finished = true;
            releaseCamera();
            if (pending == this) pending = null;
            if (active == this) active = null;
            if (dialog != null) dialog.dismiss();
            executor.shutdownNow();
            thumbs.evictAll();
            callback.onReceiveValue(result);
        }
    }

    private static final class PickerParams extends FileChooserParams {
        final boolean capture;
        final boolean video;
        PickerParams(boolean capture, boolean video) { this.capture=capture; this.video=video; }
        @Override public int getMode() { return capture ? MODE_OPEN : MODE_OPEN_MULTIPLE; }
        @Override public String[] getAcceptTypes() { return capture ? new String[]{video ? "video/*" : "image/*"} : Arrays.copyOf(MIME,MIME.length); }
        @Override public boolean isCaptureEnabled() { return capture; }
        @Override public CharSequence getTitle() { return null; }
        @Override public String getFilenameHint() { return null; }
        @Override public Intent createIntent() {
            Intent intent = new Intent(Intent.ACTION_GET_CONTENT).addCategory(Intent.CATEGORY_OPENABLE);
            intent.setType(capture ? (video ? "video/*" : "image/*") : "*/*");
            if (!capture) intent.putExtra(Intent.EXTRA_MIME_TYPES,MIME);
            return intent;
        }
    }
}
