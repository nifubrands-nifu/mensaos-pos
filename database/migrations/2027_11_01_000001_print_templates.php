<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per template kind; a missing row means the programmed default. Settings are the lines and switches the Templates screen edits.
        Schema::create('print_templates', function (Blueprint $t) {
            $t->string('kind', 30)->primary();
            $t->json('settings');
            $t->foreignId('updated_by_staff_id')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_templates');
    }
};
