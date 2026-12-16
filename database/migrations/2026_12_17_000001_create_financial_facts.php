<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sf_facts', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_group_id')->constrained()->cascadeOnDelete();
            $table->string('kind');
            $table->string('ref');
            $table->text('data');
            $table->unique(['user_group_id', 'ref']);
        });
        Schema::create('sf_receipts', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_group_id')->constrained()->cascadeOnDelete();
            $table->string('request_id', 100);
            $table->string('digest', 64);
            $table->text('response');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['user_group_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sf_receipts');
        Schema::dropIfExists('sf_facts');
    }
};
