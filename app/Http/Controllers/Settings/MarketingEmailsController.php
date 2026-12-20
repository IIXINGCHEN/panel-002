<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Mail\MarketingEmails;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MarketingEmailsController extends Controller
{
    #[Audited]
    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless(MarketingEmails::offered(), 404);

        $validated = $request->validate([
            'on' => ['required', 'boolean'],
        ]);

        if (! MarketingEmails::set($request->user(), (bool) $validated['on'], 'settings')) {
            AuditContext::nothingChanged();
        }

        return back();
    }
}
