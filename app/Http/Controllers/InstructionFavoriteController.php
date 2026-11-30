<?php

namespace App\Http\Controllers;

use App\Models\Instruction;
use App\Services\AcademySearch;
use App\Services\RolePreviewContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InstructionFavoriteController extends Controller
{
    public function __invoke(Request $request, Instruction $instruction): JsonResponse
    {
        app(RolePreviewContext::class)->assertWritable();
        abort_unless($request->user()?->isApproved(), 403);
        abort_unless(app(AcademySearch::class)->instructions()->whereKey($instruction->id)->exists(), 404);

        $data = $request->validate(['saved' => ['required', 'boolean']]);
        $saved = (bool) $data['saved'];
        $key = ['user_id' => $request->user()->id, 'instruction_id' => $instruction->id];

        if ($saved) {
            DB::table('instruction_favorites')->insertOrIgnore($key + ['created_at' => now(), 'updated_at' => now()]);
        } else {
            DB::table('instruction_favorites')->where($key)->delete();
        }
        return response()->json(['saved' => $saved]);
    }
}
