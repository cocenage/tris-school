<?php

use App\Models\User;
use App\Services\AcademyUi;
use App\Services\MobilePreview;
use Illuminate\Http\Request;

it('enables the shared UI for approved web accounts without granting mobile login', function () {
    config(['academy_ui.v1_enabled' => true, 'mobile_preview.enabled' => false]);
    $request = Request::create('/home');

    foreach (['admin', 'supervisor', 'cleaner'] as $role) {
        $user = (new User)->forceFill(['id' => 42, 'role' => $role, 'status' => 'approved', 'is_active' => true]);
        $request->setUserResolver(fn () => $user);
        expect(AcademyUi::enabled($request))->toBeTrue()
            ->and(MobilePreview::allowed($user))->toBeFalse();
    }

    $request->setUserResolver(fn () => null);
    expect(AcademyUi::enabled($request))->toBeFalse();

    foreach ([['pending', true], ['approved', false], ['rejected', true]] as [$status, $active]) {
        $user = (new User)->forceFill(['id' => 42, 'status' => $status, 'is_active' => $active]);
        $request->setUserResolver(fn () => $user);
        expect(AcademyUi::enabled($request))->toBeFalse();
    }
});

it('can disable the web rollout without disabling an existing allowed pilot session', function () {
    config(['academy_ui.v1_enabled' => false, 'mobile_preview.enabled' => true, 'mobile_preview.user_ids' => '42']);
    $user = (new User)->forceFill(['id' => 42, 'status' => 'approved', 'is_active' => true]);
    $request = Request::create('/home');
    $request->setUserResolver(fn () => $user);
    $request->setLaravelSession(app('session')->driver());
    expect(AcademyUi::enabled($request))->toBeFalse();
    $request->session()->put(MobilePreview::SESSION_KEY, 42);
    expect(AcademyUi::enabled($request))->toBeTrue();
    $request->session()->put(MobilePreview::SESSION_KEY, 99);
    expect(AcademyUi::enabled($request))->toBeFalse();
});
