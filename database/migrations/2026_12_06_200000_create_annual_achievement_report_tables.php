<?php

use App\Support\SchemaTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('annual_achievement_reminder_configs')) {
            Schema::create('annual_achievement_reminder_configs', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->unsignedSmallInteger('year');
                $table->date('starts_on');
                $table->boolean('is_active')->default(false);
                $table->timestamps();

                $table->unique('year');
                $table->index(['is_active', 'starts_on']);
            });
        }

        if (! Schema::hasTable('annual_achievement_report_responses')) {
            Schema::create('annual_achievement_report_responses', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedSmallInteger('year');
                $table->string('status', 32);
                $table->timestamps();

                $table->unique(['user_id', 'year']);
                $table->index('year');
            });
        }

        SchemaTables::forgetMany([
            'annual_achievement_reminder_configs',
            'annual_achievement_report_responses',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('annual_achievement_report_responses');
        Schema::dropIfExists('annual_achievement_reminder_configs');

        SchemaTables::forgetMany([
            'annual_achievement_reminder_configs',
            'annual_achievement_report_responses',
        ]);
    }
};
