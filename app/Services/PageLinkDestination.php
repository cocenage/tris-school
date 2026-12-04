<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class PageLinkDestination
{
    private const SESSION_KEY = 'tris_page_link_destination';

    // Only navigable screens. Never resume media, login callbacks, signed
    // endpoints, API requests or Telegram action grants as ordinary page links.
    private const ROUTES = [
        'page-home', 'page-menu', 'page-shift-plan', 'page-analytics',
        'page-home.instructions', 'page-home.instructions.category',
        'page-home.instructions.single', 'page-home.instructions.favorites',
        'knowledge.roadmap', 'knowledge.entities', 'knowledge.show',
        'learning.index', 'learning.show', 'learning.lesson',
        'page-checks', 'page-checks.control', 'page-checks.control.focus',
        'page-checks.control.focus-v2', 'page-checks.control.focus-v2.review',
        'page-coachings', 'page-coachings.history', 'page-coachings.create',
        'page-coachings.show', 'page-applications', 'page-applications.weekend',
        'page-applications.vacation', 'page-applications.inventory',
        'page-applications.salary', 'page-applications.schedule', 'page-applications.feedback',
        'page-profile', 'page-profile.checks', 'page-profile.checks.result',
        'page-profile.all-checks', 'page-profile.applications',
        'page-quality-department', 'page-users', 'page-users.show',
        'page-profile.staff-history', 'page-profile.employee-history',
        'page-apartments', 'page-apartments.show', 'apartment-access.review',
        'antigoccia.index', 'antigoccia.show', 'page-tasks', 'page-tasks.calendar',
        'page-tasks.rooms', 'page-tasks.room', 'page-tasks.board', 'page-tasks.show',
        'page-profile.calendar', 'page-profile.employee-calendars', 'employees.calendar',
    ];

    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || strlen($value) > 2048
            || preg_match('/[\x00-\x20\x7f\\\\]/', $value)) {
            return null;
        }
        $parts = parse_url($value);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        if (isset($parts['host']) || isset($parts['scheme'])) {
            $origin = parse_url(request()->getSchemeAndHttpHost());
            if (! isset($parts['scheme'], $parts['host'])
                || strtolower($parts['scheme']) !== strtolower($origin['scheme'])
                || strtolower($parts['host']) !== strtolower($origin['host'])
                || ($parts['port'] ?? null) !== ($origin['port'] ?? null)) {
                return null;
            }
        }
        $path = $parts['path'] ?? '';
        $decoded = rawurldecode($path);
        if (! str_starts_with($path, '/') || str_starts_with($path, '//')
            || str_contains($decoded, '//') || preg_match('/[\x00-\x20\x7f\\\\]/', $decoded)
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $decoded)
            || preg_match('~%(?:2f|5c)~i', $path)) {
            return null;
        }
        try {
            $route = Route::getRoutes()->match(Request::create(request()->getSchemeAndHttpHost().$path, 'GET'));
        } catch (HttpExceptionInterface) {
            return null;
        }

        return in_array($route->getName(), self::ROUTES, true) ? $path : null;
    }

    public static function remember(mixed $value): void
    {
        if ($path = self::normalize($value)) {
            session()->put(self::SESSION_KEY, $path);
        }
    }

    public static function pending(): ?string
    {
        return self::normalize(session()->get(self::SESSION_KEY))
            ?? self::normalize(session()->get('url.intended'));
    }

    public static function afterLogin(User $user, bool $absolute = true): string
    {
        $explicit = session()->pull(self::SESSION_KEY);
        $intended = session()->pull('url.intended');
        if ($user->isApproved()) {
            $path = self::normalize($explicit) ?? self::normalize($intended);
            if ($path !== null) {
                return $absolute ? url($path) : $path;
            }
        }

        return route($user->accessRouteName(), [], $absolute);
    }
}
