<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobilization_requests', function (Blueprint $table) {
            $table->timestamp('fund_declaration_accepted_at')->nullable();
            $table->foreignId('fund_declaration_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('fund_declaration_amount', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mobilization_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fund_declaration_user_id');
            $table->dropColumn(['fund_declaration_accepted_at', 'fund_declaration_amount']);
        });
    }
};
