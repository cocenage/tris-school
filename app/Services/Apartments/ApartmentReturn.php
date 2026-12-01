<?php

namespace App\Services\Apartments;

use App\Models\Apartment;
use App\Services\RolePreviewContext;

final class ApartmentReturn
{
    // Only resolve an authorized apartment ID, never a caller-provided URL.
    public static function resolve(mixed $id): ?Apartment
    {
        if ((!is_string($id) && !is_int($id)) || !ctype_digit((string) $id)
            || !auth()->user()?->isApproved() || app(RolePreviewContext::class)->isActive()) {
            return null;
        }

        return app(ApartmentAccessService::class)->visibleQuery(auth()->user())->find((int) $id);
    }
}
