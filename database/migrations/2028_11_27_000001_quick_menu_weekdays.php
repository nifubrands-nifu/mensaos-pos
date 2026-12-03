<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Days of the week a quick menu tab is shown on (MON..SUN). Empty = every day.
        Schema::hasColumn('quick_menus', 'weekdays') || Schema::table('quick_menus', fn (Blueprint $t) => $t->json('weekdays')->nullable());
    }

    public function down(): void
    {
        Schema::hasColumn('quick_menus', 'weekdays') && Schema::table('quick_menus', fn (Blueprint $t) => $t->dropColumn('weekdays'));
    }
};
