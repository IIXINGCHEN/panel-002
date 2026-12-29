<?php

namespace App\Http\Controllers;

use App\Models\Workspace;
use App\Support\SupportBundle\WorkspaceReport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The workspace's support report: to read in the dashboard, save, or send to support. */
class SupportReportController extends Controller
{
    public function __invoke(Request $request, Workspace $workspace): Response
    {
        return response((new WorkspaceReport($workspace))->text($request->user(), $request->userAgent()), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.WorkspaceReport::filename().'"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
