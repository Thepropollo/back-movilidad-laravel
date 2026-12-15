<?php

namespace App\Http\Controllers\Request;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\AuditRequestLog;

class AuditRequestLogShowController extends Controller
{
    public function __invoke(int $id)
    {
        return response()->json(AuditRequestLog::findOrFail($id));
    }
}
