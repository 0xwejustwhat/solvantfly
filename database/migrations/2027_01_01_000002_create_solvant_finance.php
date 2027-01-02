<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('solvant_finance', function (Blueprint $t): void {
            $t->bigIncrements('sequence');
            $t->unsignedBigInteger('household');
            $t->string('record_key',96);
            $t->unsignedInteger('version');
            $t->text('body');
            $t->unique(['household','record_key','version']);
        });
    }
    public function down(): void { Schema::dropIfExists('solvant_finance'); }
};
