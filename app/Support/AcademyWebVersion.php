<?php

namespace App\Support;

final class AcademyWebVersion
{
    public static function current(): string
    {
        $parts = [];
        foreach (['BUILD_SHA', 'public/build/manifest.json'] as $file) {
            if (is_file(base_path($file))) {
                $parts[] = hash_file('sha256', base_path($file));
            }
        }

        return hash('sha256', implode(':', $parts));
    }
}
