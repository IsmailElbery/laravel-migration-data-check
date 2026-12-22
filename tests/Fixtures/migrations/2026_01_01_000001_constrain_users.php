<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unique('email');
            $table->string('phone', 30)->change();
            $table->string('nickname', 20)->nullable()->change();
        });
    }
};
