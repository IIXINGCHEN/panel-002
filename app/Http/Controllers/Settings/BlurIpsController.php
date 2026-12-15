<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Audit\NotAudited;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class BlurIpsController extends Controller
{
    #[NotAudited('Personal: whether your own screen blurs IP addresses')]
    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'blur' => ['required', 'boolean'],
        ]);

        $request->user()->forceFill(['blur_ips' => (bool) $validated['blur']])->save();

        return back();
    }
}
