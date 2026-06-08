<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscribers', function (Blueprint $table) {
            $table->string('status')->default('active')->after('secret');
            $table->unsignedInteger('consecutive_failures')->default(0)->after('status');
            $table->integer('last_response_code')->nullable()->after('consecutive_failures');
            $table->timestamp('last_success_at')->nullable()->after('last_response_code');
            $table->timestamp('last_failure_at')->nullable()->after('last_success_at');
            $table->timestamp('disabled_at')->nullable()->after('last_failure_at');
            $table->string('disabled_reason')->nullable()->after('disabled_at');

            $table->index(['creator_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('subscribers', function (Blueprint $table) {
            $table->dropIndex(['creator_id', 'status']);
            $table->dropColumn([
                'status',
                'consecutive_failures',
                'last_response_code',
                'last_success_at',
                'last_failure_at',
                'disabled_at',
                'disabled_reason',
            ]);
        });
    }
};
