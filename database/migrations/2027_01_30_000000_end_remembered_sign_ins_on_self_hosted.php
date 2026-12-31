<?php

use App\Support\Edition;
use App\Support\Workspaces\Dashboard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** "Remember me" cookies from when apps under the panel's address were sent them (see PanelCookies). */
    public function up(): void
    {
        if (Edition::selfHosted() && Dashboard::host() === strtolower((string) config('app.domain'))) {
            DB::table('users')->whereNotNull('remember_token')->update(['remember_token' => null]);
        }
    }

    public function down(): void {}
};
