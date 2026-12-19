<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Audit\NotAudited;
use App\Support\Theme\Appearance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AppearanceModeController extends Controller
{
    #[NotAudited('Personal: light, dark or system for your own dashboard')]
    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'string', Rule::in(Appearance::MODES)],
        ]);

        if (Appearance::viewingAs($request)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('You’re viewing as this person, so their appearance setting is left as it is.')]);

            return back();
        }

        Appearance::save($request->user(), $validated['mode']);

        return back();
    }
}
