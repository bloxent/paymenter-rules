<?php

use App\Models\NotificationTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the owner writes comes in as a value. It is never run as a template.
        NotificationTemplate::firstOrNew(['key' => 'bxrules_letter'])->forceFill(['subject' => '{!! $title !!}', 'body' => '{!! $inside !!}', 'enabled' => true, 'mail_enabled' => 'choice_on', 'in_app_enabled' => 'never', 'edit_preference_message' => 'Write to me about my orders, bills and tickets'])->save();
        Schema::create('ext_bloxent_rules_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('event', 30);
            $table->unsignedInteger('days')->default(0);
            $table->unsignedInteger('wait')->default(0);
            $table->boolean('all')->default(true);
            $table->json('ifs')->nullable();
            // Sealed: keys for signing stand in here.
            $table->longText('thens');
            $table->boolean('is_active')->default(false);
            $table->dateTime('since')->nullable();
            $table->timestamps();
            $table->index(['event', 'is_active']);
        });
        Schema::create('ext_bloxent_rules_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rule_id')->constrained('ext_bloxent_rules_rules')->cascadeOnDelete();
            $table->string('mark', 60);
            $table->unsignedBigInteger('subject');
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('state', 10)->default('waiting');
            $table->dateTime('due_at');
            $table->json('said')->nullable();
            $table->timestamps();
            $table->unique(['rule_id', 'mark']);
            $table->index(['state', 'due_at']);
        });
        Schema::create('ext_bloxent_rules_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rule_id')->nullable()->constrained('ext_bloxent_rules_rules')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            $table->text('url');
            $table->text('secret');
            $table->longText('body');
            $table->string('state', 10)->default('waiting');
            $table->unsignedTinyInteger('tries')->default(0);
            $table->dateTime('next_at');
            $table->unsignedSmallInteger('code')->nullable();
            $table->string('error', 200)->nullable();
            $table->timestamps();
            $table->index(['state', 'next_at']);
        });
    }

    public function down(): void
    {
        foreach (['posts', 'runs', 'rules'] as $one) {
            Schema::dropIfExists("ext_bloxent_rules_$one");
        }
        NotificationTemplate::where('key', 'bxrules_letter')->delete();
    }
};
