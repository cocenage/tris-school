<?php

use App\Http\Controllers\ApartmentAttachmentController;
use App\Http\Controllers\AntigocciaPhotoController;
use App\Http\Controllers\ControlMediaController;
use App\Http\Controllers\FocusMediaUploadController;
use App\Http\Controllers\FocusV2BootstrapController;
use App\Http\Controllers\FocusV2DraftController;
use App\Http\Controllers\FocusV2ResetController;
use App\Http\Controllers\FocusV2MediaController;
use App\Http\Controllers\FocusV2MediaReviewController;
use App\Http\Controllers\FocusV2SubmitController;
use App\Http\Controllers\FormGuideController;
use App\Http\Controllers\KnowledgeController;
use App\Http\Controllers\LogoutController;
use App\Http\Controllers\RolePreviewController;
use App\Http\Controllers\TelegramAnalyticsWebhookController;
use App\Http\Controllers\TelegramAuthController;
use App\Http\Controllers\TelegramLoginWidgetController;
use App\Http\Controllers\TelegramOksCardController;
use App\Http\Controllers\TelegramOksResponseController;
use App\Http\Controllers\TelegramSalaryDecisionController;
use App\Http\Controllers\TelegramWorkWebhookController;
use App\Http\Controllers\TelegramWriteAccessController;
use App\Http\Middleware\BlockRolePreviewWrites;
use App\Http\Middleware\SafeguardRolePreviewData;
use App\Models\Instruction;
use App\Services\RolePreviewContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/mobile/screenshot-permission', function () {
    return response()->json(['allowed' => auth()->user()?->isAdmin() === true])
        ->header('Cache-Control', 'private, no-store');
})->middleware(['auth', 'approved']);

Route::get('/__version', function () {
    return response()->json(['version' => \App\Support\AcademyWebVersion::current()])
        ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private')
        ->header('Pragma', 'no-cache');
})->name('academy.web-version');

Route::get('/download', [\App\Http\Controllers\AndroidDownloadController::class, 'show'])->name('academy.download');
Route::get('/download/android', [\App\Http\Controllers\AndroidDownloadController::class, 'download'])->name('academy.download.android');
Route::get('/download/android/image/{index}', [\App\Http\Controllers\AndroidDownloadController::class, 'image'])
    ->whereNumber('index')->name('academy.download.image');
Route::middleware('auth')->prefix('admin/app-releases')->name('academy.releases.')
    ->controller(\App\Http\Controllers\AndroidReleaseAdminController::class)->group(function () {
        Route::get('/', 'index')->name('admin');
        Route::post('/upload', 'begin')->block()->name('begin');
        Route::post('/upload/{offset}', 'chunk')->whereNumber('offset')->block()->name('chunk');
        Route::post('/', 'store')->block()->name('store');
        Route::get('/{release}/file', 'download')->name('file');
        Route::post('/{release}/status', 'status')->name('status');
    });

Route::get('/.well-known/assetlinks.json', \App\Http\Controllers\AndroidAssetLinksController::class)
    ->name('android.asset-links');

Route::get('/', function () {
    $previewParameters = request()->query('loader_preview') === '1'
        ? ['loader_preview' => '1']
        : [];

    $telegramStart = request()->query('tgWebAppStartParam');
    if (! auth()->check() || (is_string($telegramStart) && (str_starts_with($telegramStart, 'oks_') || str_starts_with($telegramStart, 'salary_') || str_starts_with($telegramStart, 'schedule_') || str_starts_with($telegramStart, 'feedback_') || str_starts_with($telegramStart, 'review_') || $telegramStart === 'antigoccia'))) {
        return redirect()->route('landing.page', $previewParameters);
    }

    return redirect()->route(auth()->user()->accessRouteName(), $previewParameters);
})->name('landing');

if (app()->environment('mobiledev')) {
    // Loopback DEV diagnostics only: no user data, credentials or filesystem paths.
    Route::get('/__dev-build', function () {
        $sha = env('TRIS_DEV_BUILD_SHA');
        $sha = is_string($sha) && preg_match('/^[a-f0-9]{40}$/D', $sha) ? $sha : null;
        $marker = storage_path('app/mobile-dev/web-build.json');
        $webBuild = is_file($marker) ? json_decode((string) file_get_contents($marker), true) : null;
        $webSha = $webBuild['web_commit'] ?? null;
        return response()->json([
            'environment' => 'mobiledev',
            'commit' => $sha,
            'web_commit' => $sha && ($webBuild['launch_commit'] ?? null) === $sha
                && is_string($webSha) && preg_match('/^[a-f0-9]{40}$/D', $webSha) ? $webSha : $sha,
        ])->header('Cache-Control', 'no-store');
    });
    Route::get('/__dev-avatar/{user}', function (\App\Models\User $user) {
        $path = $user->profile_avatar_path;
        $prefix = 'profile-avatars/'.$user->id.'/';
        abort_unless(is_string($path) && str_starts_with($path, $prefix)
            && preg_match('/\A[a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|webp)\z/i', substr($path, strlen($prefix))), 404);
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        abort_unless($disk->exists($path), 404);
        return $disk->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    })->middleware(['auth', 'approved'])->name('dev.profile-avatar');
    Route::get('/login', [\App\Http\Controllers\MobileAuthSceneController::class, 'welcome'])->name('landing.page');
} else {
    Route::livewire('/login', 'landing')->name('landing.page');
}

Route::controller(\App\Http\Controllers\DeviceLinkController::class)->group(function () {
    Route::get('/access/connect', 'show')->name('access.connect');
    Route::post('/access/connect', 'start')->middleware('throttle:5,1')->name('access.connect.start');
    Route::post('/access/connect/claim', 'claim')->middleware('throttle:30,1')->name('access.connect.claim');
    Route::middleware(['auth', 'approved', SafeguardRolePreviewData::class])->group(function () {
        Route::get('/profile/devices', 'requests')->name('profile.devices');
        Route::get('/profile/devices/pending', 'pending')->middleware('throttle:30,1')->name('profile.devices.pending');
        Route::post('/profile/devices/{link}/decision', 'decide')->middleware('throttle:15,1')->name('profile.devices.decision');
    });
});

Route::middleware(['auth'])->controller(\App\Http\Controllers\MobilePushController::class)->group(function () {
    Route::get('/profile/push', 'index')->name('mobile.push');
    Route::post('/profile/push/register', 'register')->middleware('throttle:30,1')->name('mobile.push.register');
    Route::post('/profile/push/revoke', 'revoke')->middleware('throttle:15,1')->name('mobile.push.revoke');
    Route::post('/profile/push/event', 'event')->middleware('throttle:60,1')->name('mobile.push.event');
    Route::get('/admin/mobile-push', 'admin')->name('mobile.push.admin');
    Route::post('/admin/mobile-push', 'send')->middleware('throttle:5,1')->name('mobile.push.send');
});

Route::controller(\App\Http\Controllers\NativeTelegramLoginController::class)->group(function () {
    Route::post('/telegram/native/start', 'start')->middleware('throttle:5,1')->name('telegram.native.start');
    Route::post('/telegram/native/complete', 'complete')->middleware('throttle:5,1')->name('telegram.native.complete');
});

Route::redirect('/mobile-preview/login', '/login')->name('mobile-preview.login');

Route::controller(\App\Http\Controllers\TelegramBrowserLoginController::class)
    ->prefix('telegram/oauth')->name('telegram.oauth.')
    ->group(function () {
        Route::post('/start', 'start')->middleware('throttle:10,1')->name('start');
        Route::get('/callback', 'callback')->middleware('throttle:20,1')->name('callback');
        Route::post('/poll', 'poll')->middleware('throttle:60,1')->name('poll');
    });

Route::controller(\App\Http\Controllers\PreviewTelegramLoginController::class)->group(function () {
    Route::post('/telegram/preview/start', 'start')->middleware('throttle:5,1')->name('telegram.preview.start');
    Route::post('/telegram/preview/complete', 'complete')->middleware('throttle:5,1')->name('telegram.preview.complete');
});

Route::post('/telegram/auth', TelegramAuthController::class)
    ->name('telegram.auth');

Route::get('/telegram/login', TelegramLoginWidgetController::class)
    ->name('telegram.login.widget');

Route::post('/telegram/write-access', TelegramWriteAccessController::class)
    ->middleware('auth')
    ->name('telegram.write-access');

Route::post('/logout', LogoutController::class)
    ->middleware('auth')
    ->name('logout');

Route::middleware(['auth'])->group(function () {
    Route::get('/access/registration', [\App\Http\Controllers\AccessRegistrationController::class, 'show'])
        ->name('access.registration');
    Route::post('/access/registration', [\App\Http\Controllers\AccessRegistrationController::class, 'store'])
        ->middleware('throttle:5,1')->name('access.registration.store');
});

if (app()->environment('mobiledev')) {
    Route::get('/access/pending', [\App\Http\Controllers\MobileAuthSceneController::class, 'pending'])
        ->middleware('auth')->name('access.pending');
    Route::get('/access/rejected', [\App\Http\Controllers\MobileAuthSceneController::class, 'rejected'])
        ->middleware('auth')->name('access.rejected');
} else {
    Route::livewire('/access/pending', 'access.pending')->middleware('auth')->name('access.pending');
    Route::livewire('/access/rejected', 'access.rejected')->middleware('auth')->name('access.rejected');
}

Route::get('/instruction/obiazatelnye-foto', function () {
    $instruction = Instruction::query()
        ->where('slug', 'novyi-spisok-obiazatelnyx-foto')
        ->where('status', 'published')
        ->where('is_public', true)
        ->firstOrFail();

    return redirect()->route('page-home.instructions.single', $instruction->slug, 301);
});

Route::match(['GET', 'HEAD'], '/admin/education/{path?}', function (?string $path = null) {
    $panel = Filament::getPanel('education');
    abort_unless($panel, 404);

    $user = Auth::user();
    if (! $user) {
        return redirect()->to($panel->getLoginUrl() ?? '/admin/supervisor/login');
    }

    abort_unless($user->canAccessPanel($panel), 403);

    $target = '/admin/supervisor'.($path === null || $path === '' ? '' : '/'.ltrim($path, '/'));
    $query = request()->getQueryString();

    return redirect()->to($target.($query ? '?'.$query : ''));
})->where('path', '.*')->name('education.legacy-redirect');

Route::get('/focus/notifications/summary', [\App\Http\Controllers\JournalController::class, 'summary'])
    ->middleware(['auth', 'throttle:60,1'])->name('focus.notifications.summary');
Route::get('/focus/journal', [\App\Http\Controllers\JournalController::class, 'index'])
    ->middleware(['auth', 'throttle:60,1'])->name('focus.journal');
Route::post('/focus/journal/{event}/read', [\App\Http\Controllers\JournalController::class, 'read'])
    ->whereNumber('event')->middleware(['auth', 'throttle:60,1'])->name('focus.journal.read');
Route::post('/admin/journal/publish', [\App\Http\Controllers\JournalController::class, 'publish'])
    ->middleware(['auth', 'throttle:10,1'])->name('focus.journal.publish');

// Launcher shortcuts are navigation hints only; the server always rechecks the actual role.
Route::get('/mobile/quick-action/{action}', function (string $action) {
    abort_unless(app()->environment('mobiledev'), 404);
    $user = auth()->user();
    $role = $user?->role;
    abort_unless($user?->isApproved() && !app(\App\Services\RolePreviewContext::class)->isActive(), 403);
    $destination = match ($action) {
        'search' => in_array($role, ['admin', 'supervisor', 'cleaner'], true) ? route('page-menu') : null,
        'control' => $role === 'supervisor' ? route(config('focus-v2.enabled') ? 'page-checks.control.focus-v2' : 'page-checks.control.focus') : null,
        'coaching' => $role === 'supervisor' ? route('page-coachings.create') : null,
        'supervisor' => $role === 'supervisor' ? url('/admin/supervisor') : null,
        'admin' => $role === 'admin' ? url('/admin') : null,
        default => null,
    };
    abort_unless($destination !== null, 403);
    return redirect()->to($destination);
})->where('action', 'search|control|coaching|supervisor|admin')->middleware(['auth', 'approved'])->name('mobile.quick-action');

Route::get('/menu/atmosphere', \App\Http\Controllers\MenuAtmosphereController::class)
    ->middleware(['auth', 'throttle:20,1'])->name('menu.atmosphere');

Route::get('/focus/pulse', \App\Http\Controllers\PulseController::class)
    ->middleware(['auth', 'throttle:60,1'])->name('focus.pulse');
Route::post('/focus/employees/{employee}/day', [\App\Http\Controllers\PulseController::class, 'changeDay'])
    ->whereNumber('employee')->middleware(['auth', 'throttle:60,1'])->name('focus.employee.day');
Route::post('/focus/daily-form/skip', [\App\Http\Controllers\PulseController::class, 'skipDailyForm'])
    ->middleware(['auth', 'throttle:60,1'])->name('focus.daily-form.skip');
Route::post('/focus/tasks/{task}/subtasks/{item}', [\App\Http\Controllers\PulseController::class, 'subtask'])
    ->whereNumber(['task', 'item'])->middleware(['auth', 'throttle:60,1'])->name('focus.task.subtask');

Route::post('/focus/tasks/quick', [\App\Http\Controllers\PulseController::class, 'quickTask'])
    ->middleware(['auth', 'approved', 'throttle:20,1'])->name('focus.task.quick');

Route::post('/focus/tasks/{task}/completion', [\App\Http\Controllers\PulseController::class, 'complete'])
    ->whereNumber('task')->middleware(['auth', 'throttle:60,1'])->name('focus.task.completion');

Route::middleware(['auth', 'approved'])->group(function () {
    Route::get('/requests/staff-attachments/{kind}/{questionId}/{index}', \App\Http\Controllers\StaffFormAttachmentController::class)
        ->whereIn('kind', ['salary', 'schedule', 'feedback'])->whereNumber('questionId')->whereNumber('index')
        ->name('staff-form.attachment');
    Route::get('/requests/salary/{salaryQuestion}/{action}', [TelegramSalaryDecisionController::class, 'show'])
        ->whereNumber('salaryQuestion')->where('action', 'approve|reject|work|review')->name('salary.decision.show');
    Route::post('/requests/salary/{salaryQuestion}/{action}', [TelegramSalaryDecisionController::class, 'store'])
        ->whereNumber('salaryQuestion')->where('action', 'approve|reject|work')->middleware('throttle:20,1')->name('salary.decision.store');
    Route::get('/requests/text/{kind}/{questionId}/{action}', [\App\Http\Controllers\TelegramStaffTextDecisionController::class, 'show'])
        ->whereIn('kind', ['schedule', 'feedback'])->whereNumber('questionId')->where('action', 'approve|reject|work|reply|review')->name('staff-text.decision.show');
    Route::post('/requests/text/{kind}/{questionId}/{action}', [\App\Http\Controllers\TelegramStaffTextDecisionController::class, 'store'])
        ->whereIn('kind', ['schedule', 'feedback'])->whereNumber('questionId')->where('action', 'approve|reject|work|reply')->middleware('throttle:20,1')->name('staff-text.decision.store');
    Route::get('/requests/structured/{kind}/{requestId}', [\App\Http\Controllers\TelegramStructuredDecisionController::class, 'show'])
        ->whereIn('kind', ['day_off', 'vacation', 'inventory'])->whereNumber('requestId')->name('structured.decision.show');
    Route::post('/requests/structured/{kind}/{requestId}', [\App\Http\Controllers\TelegramStructuredDecisionController::class, 'store'])
        ->whereIn('kind', ['day_off', 'vacation', 'inventory'])->whereNumber('requestId')->middleware('throttle:20,1')->name('structured.decision.store');
    Route::get('/requests/structured/{kind}/{requestId}/admin', [\App\Http\Controllers\TelegramStructuredDecisionController::class, 'show'])
        ->whereIn('kind', ['day_off', 'vacation', 'inventory'])->whereNumber('requestId')->name('structured.admin.show');
    Route::post('/requests/structured/{kind}/{requestId}/admin', [\App\Http\Controllers\TelegramStructuredDecisionController::class, 'store'])
        ->whereIn('kind', ['day_off', 'vacation', 'inventory'])->whereNumber('requestId')->middleware('throttle:20,1')->name('structured.admin.store');
    Route::get('/oks/opening/today', [TelegramOksCardController::class, 'today'])->name('oks.opening.today');
    Route::get('/oks/control/{delivery}/{district?}', [TelegramOksCardController::class, 'show'])->whereNumber('delivery')->name('oks.card.show');
    Route::post('/oks/control/{delivery}/{district}', [TelegramOksCardController::class, 'store'])->whereNumber('delivery')->name('oks.card.save');
    Route::get('/oks/respond/{delivery}/{question}/{district}', [TelegramOksResponseController::class, 'show'])->name('oks.response.show');
    Route::post('/oks/respond/{delivery}/{question}/{district}', [TelegramOksResponseController::class, 'store'])->name('oks.response.save');

    Route::post('/ui/role-preview', [RolePreviewController::class, 'store'])
        ->middleware(BlockRolePreviewWrites::class)->name('role-preview.store');
    Route::post('/ui/role-preview/exit', [RolePreviewController::class, 'clear'])
        ->name('role-preview.clear');

    Route::get('/knowledge', [KnowledgeController::class, 'roadmap'])->name('knowledge.roadmap');
    Route::get('/knowledge/entities', [KnowledgeController::class, 'catalog'])->name('knowledge.entities');
    Route::get('/knowledge/entities/{entity}', [KnowledgeController::class, 'show'])->name('knowledge.show');

    Route::livewire('/home', 'page-home')->name('page-home');
    Route::livewire('/menu', 'page-menu')->name('page-menu');
    Route::livewire('/shift-plan', 'tasks.page-shift-plan')->name('page-shift-plan');
    Route::livewire('/shift-close/{date}', 'tasks.page-shift-close')->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('page-shift-close');

    Route::livewire('/analytics', 'page-analytics')
        ->can('view-academy-analytics')
        ->name('page-analytics');

    Route::livewire('/home/instructions', 'home.page-instructions')
        ->name('page-home.instructions');

    Route::get('/home/instructions/collections/favorites', fn () => redirect()->route('page-home.instructions'))
        ->name('page-home.instructions.favorites');

    Route::livewire('/home/instructions/category/{categorySlug}', 'home.page-instructions')
        ->name('page-home.instructions.category');

    Route::livewire('/home/instructions/{instruction:slug}', 'home.page-instructions-single')
        ->name('page-home.instructions.single');

    Route::livewire('/checks', 'page-checks')->middleware(SafeguardRolePreviewData::class)->name('page-checks');
    Route::middleware(SafeguardRolePreviewData::class)->group(function () {
        Route::livewire('/tea/plan', 'forms.page-tea')->name('tea.plan');
        Route::livewire('/tea/create', 'forms.page-tea')->name('tea.create');
        Route::livewire('/tea/{meeting}', 'forms.page-tea')->whereNumber('meeting')->name('tea.show');
        Route::post('/tea/{meeting}/done', \App\Http\Controllers\TeaAttendanceController::class)->whereNumber('meeting')->name('tea.done');
    });
    Route::get('/coachings', function () {
        $uiRole = app(RolePreviewContext::class)->effectiveUiRole();

        return redirect()->route(in_array($uiRole, ['admin', 'supervisor'], true)
            ? 'page-coachings.create'
            : 'page-coachings.history');
    })->name('page-coachings');
    Route::livewire('/coachings/history', 'page-coachings')->middleware(SafeguardRolePreviewData::class)->name('page-coachings.history');
    Route::livewire('/coachings/create', 'forms.page-coaching-create')->middleware(SafeguardRolePreviewData::class)->name('page-coachings.create');
    Route::get('/coachings/media-drafts/{batch}', [\App\Http\Controllers\CoachingMediaController::class, 'index'])
        ->whereUuid('batch')->middleware(SafeguardRolePreviewData::class)->name('coaching-media.draft.index');
    Route::put('/coachings/media-drafts/{batch}/chunks/{upload}/{index}', [\App\Http\Controllers\CoachingMediaController::class, 'chunk'])
        ->whereUuid('batch')->whereUuid('upload')->whereNumber('index')
        ->middleware([SafeguardRolePreviewData::class, 'throttle:600,1,coaching-media:'])->name('coaching-media.draft.chunk');
    Route::get('/coachings/media-drafts/{batch}/{media}', [\App\Http\Controllers\CoachingMediaController::class, 'draftShow'])
        ->whereUuid('batch')->whereNumber('media')->middleware(SafeguardRolePreviewData::class)->name('coaching-media.draft.show');
    Route::delete('/coachings/media-drafts/{batch}/{media}', [\App\Http\Controllers\CoachingMediaController::class, 'destroy'])
        ->whereUuid('batch')->whereNumber('media')->middleware(SafeguardRolePreviewData::class)->name('coaching-media.draft.destroy');
    Route::get('/coachings/{coaching}/media/{media}', [\App\Http\Controllers\CoachingMediaController::class, 'show'])
        ->whereNumber(['coaching','media'])->middleware(SafeguardRolePreviewData::class)->name('coaching-media.show');
    Route::livewire('/coachings/{coaching}', 'profile.page-coaching-result')->middleware(SafeguardRolePreviewData::class)->whereNumber('coaching')->name('page-coachings.show');
    Route::post('/checks/control/focus/upload', FocusMediaUploadController::class)
        ->middleware(['signed', 'throttle:60,1'])
        ->name('page-checks.control.focus-upload');
    Route::get('/checks/control/draft-media/{control}/{room}/{question}/{media}', [ControlMediaController::class, 'draft'])
        ->middleware(SafeguardRolePreviewData::class)
        ->whereNumber(['room', 'question', 'media'])
        ->name('page-checks.control.draft-media');
    Route::get('/checks/control/result-media/{controlResponse}/{room}/{question}/{media}', [ControlMediaController::class, 'result'])
        ->middleware(SafeguardRolePreviewData::class)
        ->whereNumber(['room', 'question', 'media'])
        ->name('page-checks.control.result-media');
    Route::livewire('/checks/control', 'forms.page-control')->middleware(SafeguardRolePreviewData::class)->name('page-checks.control');
    Route::livewire('/checks/control/focus', 'forms.page-control-focus')->middleware(SafeguardRolePreviewData::class)->name('page-checks.control.focus');
    // Vue Focus rollout for active admins/supervisors; emergency rollback
    // remains available via FOCUS_V2_ENABLED=false.
    Route::middleware(\App\Http\Middleware\EnsureFocusV2PreviewEnabled::class)->group(function () {
    // Primary Focus card links here. Classic Focus stays available as a fallback.
    Route::get('/checks/control/focus-v2', function () {
        $user = Auth::user();
        abort_unless($user?->is_active && in_array($user->role, ['admin', 'supervisor'], true), 403);

        return response()->view('focus-v2')->header('Cache-Control', 'private, no-store');
    })->middleware(SafeguardRolePreviewData::class)->name('page-checks.control.focus-v2');

    Route::get('/checks/control/focus-v2/session', function (\Illuminate\Http\Request $request, \App\Services\RolePreviewContext $preview) {
        $preview->assertWritable();
        $user = $request->user();
        abort_unless($user?->is_active && $user->isApproved() && in_array($user->role, ['admin', 'supervisor'], true), 403);

        return response()->json([
            'viewer_id' => (int) $user->getKey(),
            'csrf_token' => $request->session()->token(),
        ])->header('Cache-Control', 'private, no-store');
    })->middleware('throttle:60,1')->name('page-checks.control.focus-v2.session');

    Route::get('/checks/control/focus-v2/bootstrap', FocusV2BootstrapController::class)
        ->middleware(SafeguardRolePreviewData::class)
        ->name('page-checks.control.focus-v2.bootstrap');
    Route::post('/checks/control/focus-v2/draft', FocusV2DraftController::class)
        ->middleware([SafeguardRolePreviewData::class, 'throttle:120,1,focus-v2-draft:'])
        ->name('page-checks.control.focus-v2.draft');
    Route::post('/checks/control/focus-v2/draft/reset', FocusV2ResetController::class)
        ->middleware([SafeguardRolePreviewData::class, 'throttle:20,1,focus-v2-draft-reset:'])
        ->name('page-checks.control.focus-v2.reset');
    Route::get('/checks/control/focus-v2/drafts/{draft}/recommendation-media', [\App\Http\Controllers\ControlDraftRecommendationMediaController::class, 'index'])
        ->middleware(SafeguardRolePreviewData::class)->whereNumber('draft')->name('control-draft-recommendations.media.index');
    Route::put('/checks/control/focus-v2/drafts/{draft}/recommendation-media/chunks/{upload}/{index}', [\App\Http\Controllers\ControlDraftRecommendationMediaController::class, 'chunk'])
        ->middleware([SafeguardRolePreviewData::class, 'throttle:600,1,control-draft-recommendations-chunks:'])->whereNumber(['draft','index'])->whereUuid('upload')->name('control-draft-recommendations.media.chunk');
    Route::delete('/checks/control/focus-v2/drafts/{draft}/recommendation-media/partial', [\App\Http\Controllers\ControlDraftRecommendationMediaController::class, 'discardPartial'])
        ->middleware(SafeguardRolePreviewData::class)->whereNumber('draft')->name('control-draft-recommendations.media.discard');
    Route::get('/checks/control/focus-v2/drafts/{draft}/recommendation-media/{media}', [\App\Http\Controllers\ControlDraftRecommendationMediaController::class, 'show'])
        ->middleware(SafeguardRolePreviewData::class)->whereNumber(['draft','media'])->name('control-draft-recommendations.media.show');
    Route::delete('/checks/control/focus-v2/drafts/{draft}/recommendation-media/{media}', [\App\Http\Controllers\ControlDraftRecommendationMediaController::class, 'destroy'])
        ->middleware(SafeguardRolePreviewData::class)->whereNumber(['draft','media'])->name('control-draft-recommendations.media.destroy');
    Route::post('/checks/control/focus-v2/submit', FocusV2SubmitController::class)
        ->middleware([SafeguardRolePreviewData::class, 'throttle:20,1,focus-v2-submit:'])
        ->name('page-checks.control.focus-v2.submit');
    Route::get('/checks/control/focus-v2/results/{controlResponse}/media', FocusV2MediaReviewController::class)
        ->middleware(SafeguardRolePreviewData::class)
        ->whereNumber('controlResponse')
        ->name('page-checks.control.focus-v2.result-media-status');
    Route::get('/checks/control/focus-v2/review/{controlResponse}', function (\App\Models\ControlResponse $controlResponse) {
        $user = Auth::user();
        abort_unless($user?->is_active && in_array($user->role, ['admin', 'supervisor'], true), 403);
        abort_unless($user->role === 'admin' || (int) $controlResponse->supervisor_id === (int) $user->getKey(), 403);

        return response()->view('focus-v2', ['reviewResponse' => $controlResponse])
            ->header('Cache-Control', 'private, no-store');
    })->middleware(SafeguardRolePreviewData::class)->whereNumber('controlResponse')
        ->name('page-checks.control.focus-v2.review');
    Route::post('/checks/control/focus-v2/media', [FocusV2MediaController::class, 'start'])
        ->middleware([SafeguardRolePreviewData::class, 'throttle:400,1,focus-v2-media:'])
        ->name('page-checks.control.focus-v2.media.start');
    Route::get('/checks/control/focus-v2/media/{upload}', [FocusV2MediaController::class, 'status'])
        ->middleware(SafeguardRolePreviewData::class)
        ->name('page-checks.control.focus-v2.media.status');
    Route::put('/checks/control/focus-v2/media/{upload}/chunks/{index}', [FocusV2MediaController::class, 'chunk'])
        ->middleware([SafeguardRolePreviewData::class, 'throttle:1500,1,focus-v2-media-chunks-{index}:'])
        ->whereNumber('index')
        ->name('page-checks.control.focus-v2.media.chunk');
    Route::post('/checks/control/focus-v2/media/{upload}/complete', [FocusV2MediaController::class, 'complete'])
        ->middleware([SafeguardRolePreviewData::class, 'throttle:300,1,focus-v2-media-complete:'])
        ->name('page-checks.control.focus-v2.media.complete');
    Route::post('/checks/control/focus-v2/media/{upload}/attach', [FocusV2MediaController::class, 'attach'])
        ->middleware([SafeguardRolePreviewData::class, 'throttle:300,1,focus-v2-media-attach:'])
        ->name('page-checks.control.focus-v2.media.attach');
    Route::delete('/checks/control/focus-v2/media/{upload}', [FocusV2MediaController::class, 'cancel'])
        ->middleware(SafeguardRolePreviewData::class)
        ->name('page-checks.control.focus-v2.media.cancel');
    Route::delete('/checks/control/focus-v2/media/{upload}/attached', [FocusV2MediaController::class, 'removeAttached'])
        ->middleware([SafeguardRolePreviewData::class, 'throttle:120,1,focus-v2-media-attached:'])
        ->name('page-checks.control.focus-v2.media.remove-attached');
    });

    Route::get('/applications/workflows/{workflow?}', function (?int $workflow = null) {
        if (!$workflow) return redirect()->route('page-applications');
        abort_unless(\App\Services\Forms\RequestWorkflowService::available(), 404);
        $flow = \App\Models\RequestWorkflow::findOrFail($workflow);
        abort_unless(app(\App\Services\Forms\RequestWorkflowService::class)->canView($flow, auth()->user()), 403);
        return redirect()->route('page-applications', ['request' => $flow->kind.':'.$flow->request_id]);
    })->middleware(SafeguardRolePreviewData::class)->whereNumber('workflow')->name('page-applications.workflows');
    Route::livewire('/applications', 'profile.page-applications')->middleware(SafeguardRolePreviewData::class)->name('page-applications');
    Route::livewire('/applications/weekend', 'forms.page-weekend')->name('page-applications.weekend');
    Route::livewire('/applications/vacation', 'forms.page-vacation')->name('page-applications.vacation');
    Route::livewire('/applications/inventory', 'forms.page-inventory')->name('page-applications.inventory');
    Route::livewire('/applications/salary', 'forms.page-salary')->name('page-applications.salary');
    Route::livewire('/applications/schedule', 'forms.page-schedule')->name('page-applications.schedule');
    Route::livewire('/applications/feedback', 'forms.page-feedback')->name('page-applications.feedback');

    Route::post('/form-guides/academy', [FormGuideController::class, 'academy'])->middleware('throttle:30,1')->name('form-guides.academy');

    Route::post('/form-guides/seen', [FormGuideController::class, 'store'])
        ->name('form-guides.seen');

    Route::livewire('/profile', 'page-profile')->name('page-profile');
    // Old bookmarks, notifications and result back links use the unified list.
    Route::get('/profile/checks', function (\Illuminate\Http\Request $request) {
        $user = $request->user();
        $filters = ['fromProfile' => (string) $user->id];
        if ($user->canViewAllStaffActivity()) {
            if ($request->query('tab') === 'conducted') {
                $filters += ['type' => 'control', 'checkerId' => (string) $user->id];
            } else {
                $filters['employeeId'] = (string) $user->id;
            }
        }
        if (is_string($request->query('search')) && filled($request->query('search'))) {
            $filters['search'] = \Illuminate\Support\Str::limit($request->query('search'), 160, '');
        }

        return redirect()->route('page-checks', $filters);
    })->middleware(SafeguardRolePreviewData::class)->name('page-profile.checks');
    Route::get('/recommendations/pending', function () {
        abort_unless(in_array(auth()->user()->role, ['supervisor', 'admin'], true), 403);

        return redirect()->route('page-home', ['recommendations' => 1]);
    })->middleware(SafeguardRolePreviewData::class)->name('page-control-recommendations');
    Route::post('/controls/{controlResponse}/recommendations', function (\Illuminate\Http\Request $request, \App\Models\ControlResponse $controlResponse, \App\Services\Controls\ControlRecommendations $service) {
        abort_unless($service->canEdit($request->user(), $controlResponse), 403);
        $data = $request->validate(['body' => ['nullable', 'string', 'max:2000'], 'publish' => ['required', 'boolean']]);
        $service->save($request->user(), $controlResponse, (string) ($data['body'] ?? ''), (bool) $data['publish']);

        return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
    })->middleware([SafeguardRolePreviewData::class, 'throttle:120,1,control-recommendations-save:'])->name('control-recommendations.save');
    Route::get('/controls/{controlResponse}/recommendations/media', [\App\Http\Controllers\ControlRecommendationMediaController::class, 'index'])
        ->middleware(SafeguardRolePreviewData::class)->name('control-recommendations.media.index');
    Route::post('/controls/{controlResponse}/recommendations/media', [\App\Http\Controllers\ControlRecommendationMediaController::class, 'store'])
        ->middleware([SafeguardRolePreviewData::class, 'throttle:30,1'])->name('control-recommendations.media.store');
    Route::put('/controls/{controlResponse}/recommendations/media/chunks/{upload}/{index}', [\App\Http\Controllers\ControlRecommendationMediaController::class, 'chunk'])
        ->whereUuid('upload')->whereNumber('index')
        ->middleware([SafeguardRolePreviewData::class, 'throttle:600,1,control-recommendations-chunks:'])->name('control-recommendations.media.chunk');
    Route::get('/controls/{controlResponse}/recommendations/media/{media}', [\App\Http\Controllers\ControlRecommendationMediaController::class, 'show'])
        ->middleware(SafeguardRolePreviewData::class)->name('control-recommendations.media.show');
    Route::delete('/controls/{controlResponse}/recommendations/media/{media}', [\App\Http\Controllers\ControlRecommendationMediaController::class, 'destroy'])
        ->middleware(SafeguardRolePreviewData::class)->name('control-recommendations.media.destroy');
    Route::livewire('/profile/checks/{controlResponse}', 'profile.page-check-result')->middleware(SafeguardRolePreviewData::class)->name('page-profile.checks.result');
    Route::get('/profile/all-checks', function (\Illuminate\Http\Request $request) {
        abort_unless($request->user()->canViewAllStaffActivity(), 403);
        $filters = ['type' => 'control', 'fromProfile' => (string) $request->user()->id];
        if (in_array($request->query('zone'), ['green', 'yellow', 'red'], true)) {
            $filters['zone'] = $request->query('zone');
        }
        if (is_string($request->query('search')) && filled($request->query('search'))) {
            $filters['search'] = \Illuminate\Support\Str::limit($request->query('search'), 160, '');
        }

        return redirect()->route('page-checks', $filters);
    })->middleware(SafeguardRolePreviewData::class)->name('page-profile.all-checks');
    Route::livewire('/quality-department', 'profile.page-quality-department')->middleware(SafeguardRolePreviewData::class)->name('page-quality-department');
    Route::livewire('/users', 'profile.page-users')->middleware(SafeguardRolePreviewData::class)->name('page-users');
    Route::livewire('/users/{employee}', 'profile.page-user')->middleware(SafeguardRolePreviewData::class)->whereNumber('employee')->name('page-users.show');
    Route::get('/users/{employee}/dossier/photos/{photo}', \App\Http\Controllers\EmployeeDossierPhotoController::class)
        ->middleware(SafeguardRolePreviewData::class)->whereNumber(['employee', 'photo'])->name('page-users.dossier.photo');
    Route::livewire('/profile/employees/history', 'profile.page-staff-history')->middleware(SafeguardRolePreviewData::class)->name('page-profile.staff-history');
    Route::get('/profile/employees/{employee}/history', function (\App\Models\User $employee) {
        abort_unless(auth()->user()->canViewAllStaffActivity(), 403);
        return redirect()->route('page-checks', ['employeeId' => (string) $employee->id]);
    })->middleware(SafeguardRolePreviewData::class)->whereNumber('employee')->name('page-profile.employee-history');
    Route::get('/profile/applications', fn () => redirect()->route('page-applications'))->middleware(SafeguardRolePreviewData::class)->name('page-profile.applications');
    Route::get('/profile/applications/{kind}/{requestId}/attachments/{index}', \App\Http\Controllers\StaffRequestAttachmentController::class)
        ->whereIn('kind', ['salary', 'schedule', 'feedback'])->whereNumber(['requestId', 'index'])
        ->name('staff-request.attachment');

    Route::livewire('/apartments', 'apartments.page-apartments')->middleware(SafeguardRolePreviewData::class)->name('page-apartments');
    Route::livewire('/apartments/access-requests', 'apartments.page-access-review')->middleware(SafeguardRolePreviewData::class)->name('apartment-access.review');
    Route::livewire('/antigoccia', 'antigoccia.page-antigoccia')->middleware(SafeguardRolePreviewData::class)->name('antigoccia.index');
    Route::livewire('/antigoccia/result/{report}', 'antigoccia.page-antigoccia-result')->middleware(SafeguardRolePreviewData::class)->whereNumber('report')->name('antigoccia.show');
    Route::get('/antigoccia/photo/{report}/{surface}', AntigocciaPhotoController::class)->middleware(SafeguardRolePreviewData::class)->name('antigoccia.photo');
    Route::livewire('/apartments/{apartment}', 'apartments.page-apartment')->name('page-apartments.show');
    Route::get('/apartments/{apartment}/attachments/{attachment}', ApartmentAttachmentController::class)
        ->name('page-apartments.attachment');

    Route::livewire('/tasks', 'tasks.page-tasks')
        ->middleware(SafeguardRolePreviewData::class)
        ->name('page-tasks');

    Route::livewire('/planner/work-week', 'tasks.page-work-week')
        ->middleware(SafeguardRolePreviewData::class)
        ->name('planner.work-week');

    Route::livewire('/tasks/calendar', 'tasks.page-calendar')
        ->middleware(SafeguardRolePreviewData::class)
        ->name('page-tasks.calendar');

    Route::livewire('/tasks/rooms', 'tasks.page-rooms')
        ->middleware(SafeguardRolePreviewData::class)
        ->name('page-tasks.rooms');

    Route::livewire('/tasks/rooms/{taskRoom}', 'tasks.page-room')
        ->middleware(SafeguardRolePreviewData::class)
        ->name('page-tasks.room');

    Route::livewire('/tasks/boards/{taskBoard}', 'tasks.page-board')
        ->middleware(SafeguardRolePreviewData::class)
        ->name('page-tasks.board');

    Route::livewire('/tasks/{task}', 'tasks.page-task')
        ->middleware(SafeguardRolePreviewData::class)
        ->name('page-tasks.show');

    Route::livewire('/profile/calendar', 'profile.page-calendar')->middleware(SafeguardRolePreviewData::class)->name('page-profile.calendar');
    Route::livewire('/profile/employee-calendars', 'profile.page-employee-calendars')->middleware(SafeguardRolePreviewData::class)->name('page-profile.employee-calendars');
    Route::livewire('/profile/employees/{employee}/calendar', 'profile.page-calendar')
        ->whereNumber('employee')
        ->middleware(SafeguardRolePreviewData::class)
        ->name('employees.calendar');
});

Route::post('/telegram/analytics-webhook/{secret}', TelegramAnalyticsWebhookController::class)
    ->withoutMiddleware([
        VerifyCsrfToken::class,
    ])
    ->name('telegram.analytics-webhook');

Route::post('/telegram/work-webhook/{secret}', TelegramWorkWebhookController::class)
    ->withoutMiddleware([
        VerifyCsrfToken::class,
    ])
    ->name('telegram.work-webhook');

Route::fallback(function () {
    if (! Auth::check()) {
        return redirect()->route('landing.page');
    }

    return redirect()->route(Auth::user()->accessRouteName());

});
