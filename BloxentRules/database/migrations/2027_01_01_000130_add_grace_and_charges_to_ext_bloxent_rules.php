<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ext_bloxent_rules_rules', function (Blueprint $table): void {
            $table->unsignedInteger('every')->default(0)->after('days');
            $table->unsignedSmallInteger('times')->default(1)->after('every');
        });
        Schema::create('ext_bloxent_rules_graces', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->nullable()->unique()->constrained('products')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->unique()->constrained('categories')->cascadeOnDelete();
            $table->unsignedSmallInteger('off')->nullable();
            $table->unsignedSmallInteger('end')->nullable();
            $table->timestamps();
        });
        Schema::create('ext_bloxent_rules_fees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rule_id')->nullable()->constrained('ext_bloxent_rules_rules')->nullOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('note_id')->constrained('adjustment_notes')->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_bloxent_rules_fees');
        Schema::dropIfExists('ext_bloxent_rules_graces');
        Schema::table('ext_bloxent_rules_rules', fn (Blueprint $table) => $table->dropColumn(['every', 'times']));
    }
};
