<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\MorningSummary;
use App\Support\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/me/today: what needs the owner today; `enabled` = whether the app may open it by itself. */
class MorningSummaryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'enabled' => MorningSummary::enabled($request->user()),
            ...MorningSummary::for(Workspace::owner($request->user())),
        ]]);
    }
}
