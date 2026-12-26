<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\MorningSummary;
use App\Support\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/me/today: what needs the owner today; `enabled` = whether the app may open it by itself. `tz` = the zone of the phone or browser. */
class MorningSummaryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['tz' => ['sometimes', 'nullable', 'string', 'timezone:all']]);
        MorningSummary::seenTimezone($request->user(), $data['tz'] ?? null);

        return response()->json(['data' => [
            'enabled' => MorningSummary::enabled($request->user()),
            'important_days' => (bool) (Workspace::owner($request->user())->social_settings['important_days'] ?? true),
            ...MorningSummary::for(Workspace::owner($request->user())),
        ]]);
    }
}
