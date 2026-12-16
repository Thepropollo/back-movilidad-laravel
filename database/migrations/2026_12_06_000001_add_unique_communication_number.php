<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobilization_requests', function (Blueprint $table) {
            $table->unique('communication_number');
        });
    }

    public function down(): void
    {
        Schema::table('mobilization_requests', function (Blueprint $table) {
            $table->dropUnique(['communication_number']);
        });
    }
};
