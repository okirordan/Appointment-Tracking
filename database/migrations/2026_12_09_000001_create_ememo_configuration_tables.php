<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * e-Memo configuration, calendar and registry tables (E8, E9, E12).
 * Additive only: no existing table is touched. public_holidays,
 * retention_classes and subject_files are generic so the mail registry can
 * adopt them later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('name', 120);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('retention_classes', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->unsignedSmallInteger('retention_years')->nullable();
            $table->string('disposal_action', 30)->default('review');
            $table->string('description', 500)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('subject_files', function (Blueprint $table) {
            $table->id();
            $table->string('code', 60)->unique();
            $table->string('title');
            $table->foreignId('organizational_unit_id')->nullable()->constrained('organizational_units')->nullOnDelete();
            $table->foreignId('retention_class_id')->nullable()->constrained('retention_classes')->nullOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('subject_files')->nullOnDelete();
            $table->unsignedInteger('next_folio')->default(1);
            $table->boolean('confidential')->default(false);
            $table->string('status', 20)->default('open');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['organizational_unit_id', 'status'], 'subject_files_unit_status_idx');
        });

        Schema::create('memo_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->json('extra_thru_position_ids')->nullable();
            $table->boolean('funds_check')->default(false);
            $table->foreignId('funds_check_position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->string('default_action', 30)->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('memo_letterheads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organizational_unit_id')->nullable()->constrained('organizational_units')->nullOnDelete();
            $table->string('line_1');
            $table->string('line_2')->nullable();
            $table->string('address', 500)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['organizational_unit_id', 'active'], 'memo_letterheads_unit_active_idx');
        });

        Schema::create('memo_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('type', 30)->nullable();
            $table->foreignId('category_id')->nullable()->constrained('memo_categories')->nullOnDelete();
            $table->longText('body_html');
            $table->foreignId('owner_position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('memo_signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('disk', 40);
            $table->string('path');
            $table->string('mime', 100);
            $table->string('sha256', 64);
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'active'], 'memo_signatures_user_active_idx');
        });

        Schema::create('memo_signature_delegates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('signature_id')->constrained('memo_signatures')->restrictOnDelete();
            $table->foreignId('delegate_user_id')->constrained('users')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['delegate_user_id', 'starts_on'], 'memo_signature_delegates_delegate_idx');
        });

        Schema::create('memo_minute_phrases', function (Blueprint $table) {
            $table->id();
            $table->string('text', 255);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('memo_gateways', function (Blueprint $table) {
            $table->id();
            $table->foreignId('principal_position_id')->unique()->constrained('positions')->restrictOnDelete();
            $table->foreignId('gateway_unit_id')->constrained('organizational_units')->restrictOnDelete();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['gateway_unit_id', 'active'], 'memo_gateways_unit_active_idx');
        });

        // One counter row per series. Issuing increments the row in place, so
        // concurrent dispatches queue on the row lock: no gaps, no duplicates.
        Schema::create('memo_reference_series', function (Blueprint $table) {
            $table->id();
            $table->string('scope_key', 120)->unique();
            $table->string('memo_type', 30);
            $table->string('office_code', 40);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamp('last_issued_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach ([
            'memo_reference_series', 'memo_gateways', 'memo_minute_phrases', 'memo_signature_delegates',
            'memo_signatures', 'memo_templates', 'memo_letterheads', 'memo_categories', 'subject_files',
            'retention_classes', 'public_holidays',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
