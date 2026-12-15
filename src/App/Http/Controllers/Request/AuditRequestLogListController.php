<?php

namespace App\Http\Controllers\Request;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\AuditRequestLog;
use Illuminate\Http\Request;

class AuditRequestLogListController extends Controller
{
    public function __invoke(Request $request)
    {
        $filters = $request->validate([
            'method' => 'nullable|in:POST,PUT,PATCH,DELETE',
            'user' => 'nullable|string|max:150',
            'path' => 'nullable|string|max:255',
            'status' => ['nullable', 'regex:/^([245]xx|[1-5][0-9]{2})$/'],
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);

        $logs = AuditRequestLog::query()
            ->filter($filters)
            ->orderByDesc('id')
            ->paginate($this->resolvePerPage($request));

        return response()->json($logs);
    }
}
