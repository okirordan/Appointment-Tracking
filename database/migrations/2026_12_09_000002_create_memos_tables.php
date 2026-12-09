<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Memos, their parties, clocks, thread, history and registry records
 * (docs/ememo/IMPLEMENTATION_PLAN.md, section 2.2). Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memo_disposal_lists', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('status', 20)->default('draft');
            $table->string('authority_reference')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('memos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('type', 30);
            $table->foreignId('category_id')->nullable()->constrained('memo_categories')->nullOnDelete();
            $table->string('action_required', 30);
            $table->string('priority', 20)->default('normal');
            $table->boolean('confidential')->default(false);
            $table->boolean('allow_cc_comment')->default(false);
            $table->boolean('require_acknowledgement')->default(false);
            $table->string('routing_mode', 20)->default('parallel');
            $table->string('subject', 250);
            $table->longText('body_html')->nullable();
            $table->longText('body_text')->nullable();
            $table->string('status', 30)->default('draft');
            $table->unsignedInteger('lock_version')->default(0);
            $table->unsignedInteger('history_count')->default(0);

            $table->foreignId('origin_position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->foreignId('origin_unit_id')->nullable()->constrained('organizational_units')->nullOnDelete();
            $table->foreignId('origin_department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('origin_label')->nullable();
            $table->foreignId('letterhead_id')->nullable()->constrained('memo_letterheads')->nullOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('memo_templates')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_on_behalf_of_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('signatory_position_id')->nullable()->constrained('positions')->nullOnDelete();

            $table->foreignId('signed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('signed_for_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('signature_id')->nullable()->constrained('memo_signatures')->nullOnDelete();
            $table->string('signature_mode', 10)->nullable();
            $table->string('signature_method', 20)->nullable();
            $table->timestamp('signed_at')->nullable();

            $table->foreignId('reference_series_id')->nullable()->constrained('memo_reference_series')->nullOnDelete();
            $table->string('reference', 150)->nullable()->unique();
            $table->unsignedInteger('reference_number')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->string('current_tag', 10)->default('grey');
            $table->timestamp('tag_changed_at')->nullable();

            $table->foreignId('subject_file_id')->nullable()->constrained('subject_files')->nullOnDelete();
            $table->unsignedInteger('folio_number')->nullable();
            $table->timestamp('filed_at')->nullable();
            $table->foreignId('filed_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by_position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->string('closing_note', 1000)->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->unsignedSmallInteger('reopen_count')->default(0);

            $table->boolean('paper_origin')->default(false);
            $table->string('original_reference', 150)->nullable();
            $table->date('original_date')->nullable();
            $table->string('original_from_label')->nullable();
            $table->foreignId('parent_memo_id')->nullable()->constrained('memos')->nullOnDelete();
            $table->foreignId('source_mail_record_id')->nullable()->constrained('mail_records')->nullOnDelete();

            $table->foreignId('retention_class_id')->nullable()->constrained('retention_classes')->nullOnDelete();
            $table->foreignId('disposal_list_id')->nullable()->constrained('memo_disposal_lists')->nullOnDelete();
            $table->timestamp('disposed_at')->nullable();

            $table->longText('search_text')->nullable();
            $table->timestamps();
            // Soft delete is only for discarding drafts that were never dispatched.
            $table->softDeletes();

            $table->index(['status', 'current_tag'], 'memos_status_tag_idx');
            $table->index(['origin_position_id', 'status', 'dispatched_at'], 'memos_origin_status_idx');
            $table->index(['confidential', 'status'], 'memos_confidential_status_idx');
            $table->index(['dispatched_at', 'id'], 'memos_dispatched_cursor_idx');
            $table->index(['created_by_user_id', 'status'], 'memos_creator_status_idx');
            $table->unique(['subject_file_id', 'folio_number'], 'memos_subject_file_folio_unique');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE memos ADD FULLTEXT memos_search_text_fulltext (search_text)');
        }

        Schema::create('memo_parties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
            $table->string('role', 20);
            $table->unsignedSmallInteger('sequence')->default(0);
            $table->foreignId('position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('state', 20)->default('pending');
            $table->string('label_snapshot');
            $table->string('unit_snapshot')->nullable();
            $table->unsignedBigInteger('added_by_event_id')->nullable();
            $table->string('skip_reason', 1000)->nullable();
            $table->foreignId('skipped_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('first_opened_at')->nullable();
            $table->foreignId('first_opened_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('acknowledged_on_behalf_of_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['position_id', 'role', 'state'], 'memo_parties_position_role_idx');
            $table->index(['user_id', 'role', 'state'], 'memo_parties_user_role_idx');
            $table->index(['memo_id', 'role', 'sequence'], 'memo_parties_memo_role_idx');
        });

        Schema::create('memo_clocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
            $table->foreignId('party_id')->nullable()->constrained('memo_parties')->nullOnDelete();
            $table->string('kind', 20);
            $table->foreignId('position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // The gateway unit for gateway clocks (for example the Office of the PS).
            $table->foreignId('organizational_unit_id')->nullable()->constrained('organizational_units')->nullOnDelete();
            $table->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->timestamp('started_at');
            $table->unsignedInteger('budget_minutes');
            $table->timestamp('due_at');
            $table->timestamp('paused_at')->nullable();
            $table->unsignedInteger('paused_minutes')->default(0);
            $table->string('pause_reason', 30)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('outcome', 40)->nullable();
            $table->string('tag', 10)->default('green');
            $table->timestamp('orange_at')->nullable();
            $table->timestamp('red_at')->nullable();
            $table->timestamp('escalated_at')->nullable();
            $table->foreignId('escalated_to_position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->timestamp('second_escalated_at')->nullable();
            $table->timestamp('last_reminded_at')->nullable();
            $table->timestamps();
            $table->index(['completed_at', 'due_at'], 'memo_clocks_open_due_idx');
            $table->index(['position_id', 'completed_at'], 'memo_clocks_position_open_idx');
            $table->index(['user_id', 'completed_at'], 'memo_clocks_user_open_idx');
            $table->index(['organizational_unit_id', 'kind', 'completed_at'], 'memo_clocks_unit_open_idx');
            $table->index('memo_id', 'memo_clocks_memo_idx');
        });

        Schema::create('memo_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('audience', 10)->default('all');
            $table->foreignId('direct_position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->foreignId('author_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name_snapshot');
            $table->foreignId('on_behalf_of_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('author_position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->string('author_label_snapshot')->nullable();
            $table->string('acting_label')->nullable();
            $table->text('body');
            $table->foreignId('quoted_message_id')->nullable()->constrained('memo_messages')->nullOnDelete();
            $table->text('quoted_text')->nullable();
            $table->foreignId('corrects_message_id')->nullable()->constrained('memo_messages')->nullOnDelete();
            $table->foreignId('answers_message_id')->nullable()->constrained('memo_messages')->nullOnDelete();
            $table->timestamp('created_at');
            $table->index(['memo_id', 'id'], 'memo_messages_memo_idx');
        });

        Schema::create('memo_minutes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->unique()->constrained('memo_messages')->restrictOnDelete();
            $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
            $table->foreignId('phrase_id')->nullable()->constrained('memo_minute_phrases')->nullOnDelete();
            $table->string('action_type', 30);
            $table->timestamp('requested_due_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->boolean('create_task')->default(false);
            $table->timestamp('created_at');
        });

        Schema::create('memo_minute_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('minute_id')->constrained('memo_minutes')->restrictOnDelete();
            $table->foreignId('position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('clock_id')->nullable()->constrained('memo_clocks')->nullOnDelete();
            $table->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->timestamps();
        });

        // Two-way link to ATS assignments without altering the tasks table.
        Schema::create('memo_task_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
            $table->foreignId('task_id')->unique()->constrained('tasks')->restrictOnDelete();
            $table->foreignId('minute_id')->nullable()->constrained('memo_minutes')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('last_synced_history_id')->nullable();
            $table->timestamps();
            $table->index('memo_id', 'memo_task_links_memo_idx');
        });

        Schema::create('memo_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('memo_messages')->nullOnDelete();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('on_behalf_of_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 20)->default('attachment');
            $table->string('original_name');
            $table->string('disk', 40);
            $table->string('path');
            $table->string('mime', 150);
            $table->unsignedBigInteger('size_bytes');
            $table->string('sha256', 64);
            $table->foreignId('forwarded_from_attachment_id')->nullable()->constrained('memo_attachments')->nullOnDelete();
            $table->timestamp('created_at');
            $table->softDeletes();
            $table->index(['memo_id', 'kind'], 'memo_attachments_memo_kind_idx');
        });

        // Append-only memo history. sequence is unique per memo and the hash
        // chains each entry to the previous one, so tampering is detectable.
        Schema::create('memo_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('event', 40);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name_snapshot');
            $table->foreignId('on_behalf_of_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('on_behalf_of_name_snapshot')->nullable();
            $table->foreignId('acting_position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->string('acting_label')->nullable();
            $table->foreignId('position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at');
            $table->string('prev_hash', 64)->nullable();
            $table->string('hash', 64);
            $table->unique(['memo_id', 'sequence'], 'memo_events_memo_sequence_unique');
            $table->index(['event', 'created_at'], 'memo_events_event_idx');
        });

        Schema::create('memo_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('first_read_at')->nullable();
            $table->timestamp('last_read_at')->nullable();
            $table->timestamp('flagged_at')->nullable();
            $table->timestamps();
            $table->unique(['memo_id', 'user_id'], 'memo_reads_memo_user_unique');
            $table->index(['user_id', 'flagged_at'], 'memo_reads_user_flagged_idx');
        });

        Schema::create('memo_bring_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->date('bring_up_on');
            $table->string('reason', 30);
            $table->boolean('pauses_clock')->default(false);
            $table->string('note', 500)->nullable();
            $table->foreignId('clock_id')->nullable()->constrained('memo_clocks')->nullOnDelete();
            $table->timestamp('fired_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['bring_up_on', 'fired_at'], 'memo_bring_ups_due_idx');
            $table->index(['user_id', 'fired_at'], 'memo_bring_ups_user_idx');
        });

        Schema::create('memo_clock_pauses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clock_id')->constrained('memo_clocks')->restrictOnDelete();
            $table->timestamp('paused_at');
            $table->timestamp('resumed_at')->nullable();
            $table->string('reason', 30);
            $table->foreignId('message_id')->nullable()->constrained('memo_messages')->nullOnDelete();
            $table->foreignId('bring_up_id')->nullable()->constrained('memo_bring_ups')->nullOnDelete();
            $table->timestamps();
            $table->index(['clock_id', 'resumed_at'], 'memo_clock_pauses_clock_idx');
        });

        Schema::create('memo_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
            $table->string('decision_for', 20)->default('addressee');
            $table->string('outcome', 30);
            $table->text('note')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decided_by_name_snapshot');
            $table->foreignId('decided_by_position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at');
            $table->unique(['memo_id', 'decision_for'], 'memo_decisions_memo_for_unique');
        });

        Schema::create('memo_saved_filters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 80);
            $table->string('folder', 30);
            $table->json('filters');
            $table->timestamps();
            $table->index(['user_id', 'folder'], 'memo_saved_filters_user_idx');
        });

        Schema::create('memo_disposal_list_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('disposal_list_id')->constrained('memo_disposal_lists')->restrictOnDelete();
            $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->unique(['disposal_list_id', 'memo_id'], 'memo_disposal_items_unique');
        });
    }

    public function down(): void
    {
        foreach ([
            'memo_disposal_list_items', 'memo_saved_filters', 'memo_decisions', 'memo_clock_pauses',
            'memo_bring_ups', 'memo_reads', 'memo_events', 'memo_attachments', 'memo_task_links',
            'memo_minute_targets', 'memo_minutes', 'memo_messages', 'memo_clocks', 'memo_parties',
            'memos', 'memo_disposal_lists',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
