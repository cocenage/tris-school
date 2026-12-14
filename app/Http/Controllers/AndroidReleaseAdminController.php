<?php

namespace App\Http\Controllers;

use App\Models\AndroidRelease;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;
use ZipArchive;

class AndroidReleaseAdminController extends Controller
{
    private const MAX_APK = 134217728;

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);

        return view('downloads.admin', ['releases' => AndroidRelease::orderByDesc('build')->paginate(20)]);
    }

    public function begin(Request $request)
    {
        $this->authorizeAdmin($request);
        $size = (int) $request->validate(['bytes' => ['required', 'integer', 'min:1', 'max:'.self::MAX_APK]])['bytes'];
        $disk = Storage::disk('local');
        $previous = $request->session()->get('android_release_upload');
        if ($previous) {
            $disk->delete('android-releases/incoming/'.$previous['key']);
        }
        $key = bin2hex(random_bytes(24));
        abort_unless($disk->put('android-releases/incoming/'.$key, ''), 507);
        $request->session()->put('android_release_upload', ['key' => $key, 'bytes' => $size]);

        return response()->noContent();
    }

    public function chunk(Request $request, int $offset)
    {
        $this->authorizeAdmin($request);
        $upload = $request->session()->get('android_release_upload');
        abort_unless($upload, 409);
        $length = (int) $request->header('Content-Length', 0);
        abort_unless($length > 0 && $length <= 1048576 && $offset + $length <= $upload['bytes'], 422);
        $input = $request->getContent(true);
        $chunk = stream_get_contents($input, 1048577);
        abort_unless(is_string($chunk) && strlen($chunk) === $length, 422);

        $path = Storage::disk('local')->path('android-releases/incoming/'.$upload['key']);
        $file = is_file($path) ? fopen($path, 'r+b') : false;
        abort_unless($file !== false, 409);
        try {
            abort_unless(flock($file, LOCK_EX), 503);
            abort_unless(fstat($file)['size'] === $offset && fseek($file, $offset) === 0, 409);
            if (fwrite($file, $chunk) !== $length || ! fflush($file)) {
                ftruncate($file, $offset);
                abort(507);
            }
        } finally {
            fclose($file);
        }

        return response()->noContent();
    }

    public function store(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'version' => ['required', 'regex:/\A[0-9][0-9A-Za-z.+-]{0,31}\z/'],
            'build' => ['required', 'integer', 'between:1,2100000000', 'unique:android_releases'],
            'released_on' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:12000'],
            'images' => ['nullable', 'array', 'max:5'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:1024'],
        ]);
        $disk = Storage::disk('local');
        $upload = $request->session()->get('android_release_upload');
        $incoming = $upload ? 'android-releases/incoming/'.$upload['key'] : null;
        $path = $incoming ? $disk->path($incoming) : null;
        abort_unless($path && is_file($path) && filesize($path) === $upload['bytes'], 409);

        $apk = new ZipArchive;
        if ($apk->open($path, ZipArchive::RDONLY) !== true) {
            throw ValidationException::withMessages(['apk' => 'Файл не является APK.']);
        }
        $valid = $apk->locateName('AndroidManifest.xml') !== false && $apk->locateName('classes.dex') !== false;
        $apk->close();
        if (! $valid) {
            throw ValidationException::withMessages(['apk' => 'В APK отсутствуют обязательные файлы.']);
        }

        $folder = 'android-releases/'.bin2hex(random_bytes(24));
        $target = $folder.'/academy.apk';
        $sha = hash_file('sha256', $path);
        abort_unless(is_string($sha), 507);
        $images = [];
        try {
            foreach ($request->file('images', []) as $image) {
                $saved = $image->store($folder, 'local');
                abort_unless(is_string($saved), 507);
                $images[] = $saved;
            }
            abort_unless($disk->move($incoming, $target), 507);
            AndroidRelease::create(array_replace($data, [
                'status' => 'draft', 'images' => $images, 'apk' => $target,
                'bytes' => $upload['bytes'], 'sha256' => $sha,
            ]));
        } catch (Throwable $exception) {
            if ($disk->exists($target) && ! $disk->exists($incoming)) {
                $disk->move($target, $incoming);
            }
            $disk->delete($images);
            throw $exception;
        }

        $request->session()->forget('android_release_upload');

        return redirect()->route('academy.releases.admin');
    }

    public function status(Request $request, AndroidRelease $release)
    {
        $this->authorizeAdmin($request);
        $status = $request->validate(['status' => ['required', Rule::in(['draft', 'published', 'archived'])]])['status'];
        if ($status === 'published') {
            $path = Storage::disk('local')->path($release->apk);
            abort_unless(is_file($path) && hash_file('sha256', $path) === $release->sha256, 409);
        }
        $release->update(['status' => $status]);

        return redirect()->route('academy.releases.admin');
    }

    public function download(Request $request, AndroidRelease $release)
    {
        $this->authorizeAdmin($request);

        return $release->apkResponse();
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isApproved() && $request->user()->isAdmin(), 403);
    }
}
