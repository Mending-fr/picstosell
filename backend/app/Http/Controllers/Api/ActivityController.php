<?php

namespace App\Http\Controllers\Api;

use App\Models\ActivityLog;
use Illuminate\Http\Request;

/** Journal du garage : tout ce qui a changé, par qui et quand. */
class ActivityController extends Controller
{
    public function index(Request $request)
    {
        $q = ActivityLog::where('garage_id', $this->garage()->id)->with('user')->latest('id');
        if ($t = $request->query('subject_type')) {
            $q->where('subject_type', $t);
        }
        if ($id = $request->query('subject_id')) {
            $q->where('subject_id', (int) $id);
        }
        if ($a = $request->query('action')) {
            $q->where('action', 'like', $a.'%');
        }

        return ['data' => $q->limit(min(500, (int) $request->query('limit', 200)))->get()->map->toApi()->values()];
    }
}
