<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A fixed lockout after the 5th wrong code (review of #128). Before this the
// hour was counted from the last code sent, and anyone can make a new code for
// someone else's email, so the lock could be pushed forward for ever. Now it
// ends an hour after the 5th wrong try, and no code is sent while it lasts
// (App\Services\EmailCodes).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_codes', function (Blueprint $table) {
            $table->dateTime('locked_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('email_codes', function (Blueprint $table) {
            $table->dropColumn('locked_until');
        });
    }
};
