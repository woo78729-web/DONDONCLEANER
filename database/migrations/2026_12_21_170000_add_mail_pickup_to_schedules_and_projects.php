<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_schedules', function (Blueprint $table) {
            $table->boolean('mail_pickup')->default(false)->after('needs_mail');
        });

        Schema::table('cleaning_projects', function (Blueprint $table) {
            $table->boolean('mail_pickup')->default(false)->after('needs_mail');
        });
    }

    public function down(): void
    {
        Schema::table('daily_schedules', function (Blueprint $table) {
            $table->dropColumn('mail_pickup');
        });

        Schema::table('cleaning_projects', function (Blueprint $table) {
            $table->dropColumn('mail_pickup');
        });
    }
};
