<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EmployeeDossier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class EmployeeDossierPhotoController extends Controller
{
    public function __invoke(User $employee, int $photo, EmployeeDossier $dossier)
    {
        $dossier->authorize($employee);
        $path = DB::table('employee_dossier_photos as photos')
            ->join('employee_dossier_records as records', 'records.id', '=', 'photos.record_id')
            ->where('records.employee_id', $employee->id)->where('photos.id', $photo)
            ->value('photos.path');
        abort_unless(is_string($path) && str_starts_with($path, 'employee-dossier/'.$employee->id.'/'), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        return response()->file($disk->path($path), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
