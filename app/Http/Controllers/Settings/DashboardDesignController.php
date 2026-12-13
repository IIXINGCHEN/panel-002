<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Audit\NotAudited;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DashboardDesignController extends Controller
{
    /** The classic dashboard, and the new one that matches the website. Classic is stored as null. */
    public const DESIGNS = ['classic', 'new'];

    #[NotAudited('Personal: which design your own dashboard uses')]
    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'design' => ['required', 'string', Rule::in(self::DESIGNS)],
        ]);

        $request->user()
            ->forceFill(['dashboard_design' => $validated['design'] === 'classic' ? null : $validated['design']])
            ->save();

        return back();
    }
}
