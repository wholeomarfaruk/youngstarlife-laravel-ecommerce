<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One issue, several reasons (damaged + wrong item…): types = all of them; type stays the main one. Older issues have types = null → [type]. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ops_issues', fn (Blueprint $t) => $t->json('types')->nullable()->after('type'));
    }

    public function down(): void
    {
        Schema::table('ops_issues', fn (Blueprint $t) => $t->dropColumn('types'));
    }
};
