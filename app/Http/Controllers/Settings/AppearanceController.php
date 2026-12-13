<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Extensions\Extensions;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AppearanceController extends Controller
{
    /** Settings › Appearance. A package can add to the page through its `settings/Appearance/end` slot. */
    public function __invoke(Request $request, Extensions $extensions): Response
    {
        return Inertia::render('settings/Appearance', $extensions->pagePropsFor('settings/Appearance', $request));
    }
}
