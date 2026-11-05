<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the user confirmed being 18 or older at registration (DPDP Act: no child accounts without verifiable parental
 * consent; docs/privacy-policy-draft.md). Null for accounts created before the confirmation existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('adult_confirmed_at')->nullable()->after('email_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('adult_confirmed_at');
        });
    }
};
