<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('solvant_contexts', function (Blueprint $t): void {
            $t->unsignedBigInteger('household')->primary();
            $t->text('zone');
            $t->text('reference');
            $t->text('head')->nullable();
        });
        Schema::create('solvant_versions', function (Blueprint $t): void {
            $t->bigIncrements('sequence');
            $t->unsignedBigInteger('household');
            $t->string('collection', 64);
            $t->string('identity', 255);
            // Fixed width UTC, microseconds. These are storage clocks, not wire fields.
            $t->string('effective', 27);
            $t->text('body')->nullable();
            $t->index(['household', 'effective']);
        });
        Schema::create('solvant_evidence', function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('household');
            $t->string('kind', 32);
            $t->unsignedBigInteger('native_id');
            $t->text('body');
            $t->unique(['household', 'kind', 'native_id']);
        });
        Schema::create('solvant_exports', function (Blueprint $t): void {
            $t->unsignedBigInteger('household');
            $t->string('revision', 65);
            $t->text('body');
            $t->primary(['household', 'revision']);
        });
    }

    public function down(): void
    {
        // Explicit rollback only. Never touch the original ledger or its pins.
        Schema::dropIfExists('solvant_exports');
        Schema::dropIfExists('solvant_evidence');
        Schema::dropIfExists('solvant_versions');
        Schema::dropIfExists('solvant_contexts');
    }
};
