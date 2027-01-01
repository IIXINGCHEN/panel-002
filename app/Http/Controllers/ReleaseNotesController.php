<?php

namespace App\Http\Controllers;

use App\Models\Workspace;
use App\Support\Updates\DaemonNotes;
use App\Support\Updates\PanelUpdates;
use Illuminate\Http\JsonResponse;

/** Every change in the newest releases, for What's new. Asked for when it opens, so pages don't carry it. */
class ReleaseNotesController extends Controller
{
    public function __invoke(Workspace $workspace): JsonResponse
    {
        $releases = [
            ...array_map(fn (array $note) => ['part' => 'panel', ...$note], PanelUpdates::releaseNotes(10)),
            ...array_map(fn (array $note) => ['part' => 'daemon', ...$note], DaemonNotes::latest(6)),
        ];
        usort($releases, fn (array $a, array $b) => strcmp((string) $b['publishedAt'], (string) $a['publishedAt']));

        return response()->json(['releases' => $releases]);
    }
}
