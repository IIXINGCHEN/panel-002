<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Audit\NotAudited;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DashboardDesignController extends Controller
{
    /** The new dashboard, the one before it, and the original from before ServerOS 4, which is stored as null. */
    public const DESIGNS = ['new', 'classic', 'original'];

    #[NotAudited('Personal: which design your own dashboard uses')]
    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'design' => ['required', 'string', Rule::in(self::DESIGNS)],
        ]);

        $request->user()
            ->forceFill(['dashboard_design' => $validated['design'] === 'original' ? null : $validated['design']])
            ->save();

        return back();
    }
}
