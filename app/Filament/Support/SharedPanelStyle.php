<?php

namespace App\Filament\Support;

use Filament\Panel;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;

final class SharedPanelStyle
{
    public static function configure(Panel $panel): Panel
    {
        return $panel
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->colors([
                'primary' => Color::Zinc,
                'gray' => Color::Zinc,
                'success' => Color::Emerald,
                'warning' => Color::Amber,
                'danger' => Color::Rose,
                'info' => Color::Sky,
            ])
            ->topbar(fn (Panel $panel): bool => $panel->getId() !== 'admin')
            ->renderHook(
                PanelsRenderHook::PAGE_HEADER_HEADING_AFTER,
                fn () => view('filament.shared.heading-actions'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.shared.workspace-runtime'),
            )
            ->renderHook(
                PanelsRenderHook::PAGE_START,
                fn (array $scopes) => view('filament.shared.resource-back', ['scopes' => $scopes]),
            );
    }
}
