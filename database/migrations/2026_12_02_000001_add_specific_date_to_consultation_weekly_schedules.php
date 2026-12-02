<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('consultation_weekly_schedules', function (Blueprint $table) {
            $table->date('specific_date')->nullable()->after('day_of_week')->index();
            $table->string('specific_date_jalali', 12)->nullable()->after('specific_date');
        });
    }

    public function down(): void
    {
        Schema::table('consultation_weekly_schedules', function (Blueprint $table) {
            $table->dropColumn(['specific_date', 'specific_date_jalali']);
        });
    }
};