<?php

namespace Tests\Feature;

use App\Enums\AssignmentLevel;
use App\Enums\Role;
use App\Enums\TaskStatus;
use App\Models\AnnotationTitle;
use App\Models\AuditLog;
use App\Models\CorrespondenceForward;
use App\Models\Department;
use App\Models\MailAttachment;
use App\Models\MailRecord;
use App\Models\Notification;
use App\Models\RecipientAlias;
use App\Models\SecretaryOfficeAttachment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MailRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_registry_team_can_access_mail_registers_but_officers_cannot(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        $officer = User::factory()->role(Role::Officer)->create();

        $this->actingAs($clerk)->get(route('mail.incoming.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('mail/index')
                ->where('direction', 'incoming')
                ->where('canManageRegister', true));

        $this->actingAs($clerk)->get(route('mail.outgoing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('direction', 'outgoing'));

        $this->actingAs($officer)->get(route('mail.incoming.index'))->assertForbidden();
    }

    public function test_ps_and_attached_secretary_accounts_can_search_scoped_incoming_and_outgoing_mail(): void
    {
        $psRecorder = User::factory()->role(Role::Ps)->create();
        $incoming = MailRecord::factory()->incoming()->create([
            'captured_by_user_id' => $psRecorder->id,
            'sender_name' => 'Georgia Gorreti Nakalyowa',
            'recipient_name' => 'Permanent Secretary',
        ]);
        $outgoing = MailRecord::factory()->outgoing()->create([
            'captured_by_user_id' => $psRecorder->id,
            'recipient_name' => 'Office of the Auditor General',
            'sender_name' => 'Permanent Secretary',
        ]);

        foreach ([Role::Ps, Role::Secretary] as $role) {
            $viewer = User::factory()->role($role)->create();
            if ($role === Role::Secretary) {
                $ps = User::factory()->role(Role::Ps)->create([
                    'full_name' => 'Kedrace Turyagyenda',
                    'title' => 'Permanent Secretary',
                ]);
                SecretaryOfficeAttachment::create([
                    'secretary_user_id' => $viewer->id,
                    'supervisor_user_id' => $ps->id,
                    'official_job_title' => 'Senior Personal Secretary to the Permanent Secretary',
                    'starts_at' => now()->subMinute(),
                    'delegated_actions_permitted' => false,
                    'delegated_permissions' => [],
                    'active' => true,
                ]);
            }

            $this->actingAs($viewer)->get(route('mail.incoming.index', ['q' => 'Georgia Gorreti Nakalyowa']))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->has('mails.data', 1)
                    ->where('mails.data.0.id', $incoming->id)
                    ->where('canManageRegister', true));

            $this->actingAs($viewer)->get(route('mail.outgoing.index', ['q' => 'Office Auditor General']))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->has('mails.data', 1)
                    ->where('mails.data.0.id', $outgoing->id)
                    ->where('canManageRegister', true));
        }
    }

    public function test_outgoing_register_search_finds_imported_mail_by_every_supported_field(): void
    {
        $viewer = User::factory()->role(Role::Ps)->create();
        $outgoing = MailRecord::factory()->outgoing()->create([
            'external_id' => 'Book1 Outgoing Register:outgoing_mail:row:000041',
            'register_number' => 'OM-2026-00041',
            'sender_name' => 'Agnes Nakyoni',
            'sender_organisation' => 'International Schools Directorate',
            'recipient_name' => 'AC/GSE - Moses',
            'subject' => 'International academic competition travel permission',
            'details' => 'Students and teachers travelling for the competition',
            'correspondence_reference' => 'ISD/COMP/041',
            'registry_file_number' => 'TVET/OUT/2025/041',
            'letter_date' => '2025-10-07',
            'sent_date' => '2025-07-10',
        ]);

        foreach ([
            'outgoing',
            'OM-2026-00041',
            'Book1 Outgoing Register',
            'Agnes Nakyoni',
            'International Schools',
            'AC/GSE Moses',
            'academic competition',
            'Students teachers travelling',
            'ISD/COMP/041',
            'TVET/OUT/2025/041',
            '2025-10-07',
            '2025-07-10',
        ] as $term) {
            $this->actingAs($viewer)
                ->get(route('mail.outgoing.index', ['q' => $term]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->has('mails.data', 1)
                    ->where('mails.data.0.id', $outgoing->id)
                    ->where('mails.data.0.direction', 'outgoing'));
        }
    }

    public function test_secretary_mail_access_is_read_only(): void
    {
        $secretary = User::factory()->role(Role::Secretary)->create();
        $mail = MailRecord::factory()->incoming()->create();

        $this->actingAs($secretary)->post(route('mail.incoming.store'), [])->assertForbidden();
        $this->actingAs($secretary)->post(route('mail.outgoing.store'), [])->assertForbidden();
        $this->actingAs($secretary)->put(route('mail.incoming.update', $mail), [])->assertForbidden();
    }

    public function test_registry_team_can_edit_incoming_mail_and_the_before_after_trail_is_visible(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create(['full_name' => 'Registry Officer']);
        $mail = MailRecord::factory()->incoming()->create([
            'captured_by_user_id' => $clerk->id,
            'sender_name' => 'Georgia Nakalyowa',
            'sender_organisation' => null,
            'recipient_name' => 'Permanent Secretary',
            'subject' => 'Original subject',
            'details' => 'Original details',
            'correspondence_reference' => 'REF-001',
            'letter_date' => '2026-07-14',
            'received_date' => '2026-07-15',
            'receipt_method' => 'hand',
            'confidentiality' => 'normal',
            'registry_file_number' => null,
        ]);
        $originalRegisterNumber = $mail->register_number;

        $response = $this->actingAs($clerk)->put(route('mail.incoming.update', $mail), [
            'sender_name' => 'Georgia Gorreti Nakalyowa',
            'sender_organisation' => 'Education Service Commission',
            'recipient_name' => 'PS/ES',
            'subject' => 'Corrected subject',
            'details' => 'Original details',
            'correspondence_reference' => 'REF-001',
            'letter_date' => '2026-07-14',
            'received_date' => '2026-07-16',
            'receipt_method' => 'email',
            'confidentiality' => 'normal',
            'registry_file_number' => 'FILE-42',
        ]);

        $response->assertSessionHasNoErrors()->assertRedirect(route('mail.show', $mail, absolute: false));
        $mail->refresh();
        $this->assertSame('Georgia Gorreti Nakalyowa', $mail->sender_name);
        $this->assertSame('Corrected subject', $mail->subject);
        $this->assertSame($originalRegisterNumber, $mail->register_number);

        $audit = AuditLog::query()
            ->where('target_type', 'MailRecord')
            ->where('target_id', $mail->id)
            ->where('action', 'like', 'Edited incoming mail%')
            ->firstOrFail();
        $this->assertSame($clerk->id, $audit->actor_user_id);
        $this->assertSame('Original subject', $audit->metadata_json['changes']['subject']['before']);
        $this->assertSame('Corrected subject', $audit->metadata_json['changes']['subject']['after']);

        $this->actingAs($clerk)->get(route('mail.show', $mail))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selectedMail.can_edit', true)
                ->has('selectedMail.activity_history', 0));
    }

    public function test_outgoing_mail_cannot_be_changed_through_the_incoming_edit_route(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        $mail = MailRecord::factory()->outgoing()->create(['captured_by_user_id' => $clerk->id]);

        $this->actingAs($clerk)->put(route('mail.incoming.update', $mail), [])->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['category' => 'failed_action', 'outcome' => 'failure']);
        $this->assertSame(0, AuditLog::where('category', 'mail')->count());
    }

    public function test_forwarded_action_and_active_follow_up_filters_are_distinct(): void
    {
        $viewer = User::factory()->role(Role::Ps)->create();
        $activeTask = Task::factory()->create(['workflow_status' => TaskStatus::InProgress]);
        $completedTask = Task::factory()->create(['workflow_status' => TaskStatus::Completed]);
        $activeMail = MailRecord::factory()->incoming()->create([
            'task_id' => $activeTask->id, 'captured_by_user_id' => $viewer->id,
        ]);
        $completedMail = MailRecord::factory()->incoming()->create([
            'task_id' => $completedTask->id, 'captured_by_user_id' => $viewer->id,
        ]);
        foreach ([$activeMail, $completedMail] as $mail) {
            CorrespondenceForward::create([
                'correspondence_id' => $mail->correspondence_id,
                'forwarded_by_user_id' => $viewer->id,
                'status' => 'sent',
                'forwarded_at' => now(),
            ]);
        }

        $this->actingAs($viewer)->withHeader('X-Inertia-Partial-Component', 'mail/index')->get(route('mail.outgoing.index', ['status' => 'assigned_any']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.status', 'assigned_any')
                ->has('mails.data', 2)
                ->where('stats.assigned_total', 2)
                ->where('stats.active_assignments', 1));

        $this->actingAs($viewer)->get(route('mail.outgoing.index', ['status' => 'assigned']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.status', 'assigned')
                ->has('mails.data', 1)
                ->where('mails.data.0.id', $activeMail->id));
    }

    public function test_incoming_mail_is_recorded_with_details_reference_and_private_attachment(): void
    {
        Storage::fake('mail');
        $clerk = User::factory()->role(Role::Clerk)->create();

        $response = $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            'sender_name' => 'Georgia Nakalyowa',
            'sender_organisation' => 'Parent Teachers Association',
            'recipient_name' => 'Permanent Secretary',
            'subject' => 'Request for action on teacher housing',
            'details' => 'The writer requests an update on the teacher housing programme and a formal response.',
            'correspondence_reference' => 'PTA/2026/114',
            'letter_date' => today()->subDay()->toDateString(),
            'received_date' => today()->toDateString(),
            'receipt_method' => 'hand',
            'confidentiality' => 'normal',
            'attachments' => [UploadedFile::fake()->create('teacher-housing.pdf', 120, 'application/pdf')],
        ]);

        $mail = MailRecord::firstOrFail();
        $response->assertSessionHasNoErrors()->assertRedirect(route('mail.incoming.index', absolute: false));
        $this->assertSame('IM-'.now()->year.'-00001', $mail->register_number);
        $this->assertStringContainsString('formal response', $mail->details);
        $this->assertDatabaseHas('audit_logs', ['category' => 'mail', 'target_type' => 'MailRecord', 'target_id' => $mail->id]);

        $attachment = MailAttachment::firstOrFail();
        Storage::disk('mail')->assertExists($attachment->storage_key);

        $this->actingAs($clerk)->get(route('mail.incoming.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('mails.data.0.status', 'Incoming')
                ->where('mails.data.0.status_class', 'st-received'));
    }

    public function test_incoming_mail_can_link_to_a_reusable_internal_source(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        $source = AnnotationTitle::query()->where('normalized_shorthand', 'chrm')->firstOrFail();

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            'source_type' => 'internal',
            'annotation_title_id' => $source->id,
            'recipient_name' => 'Permanent Secretary',
            'subject' => 'Internal staffing submission',
            'received_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ])->assertSessionHasNoErrors();

        $mail = MailRecord::firstOrFail();
        $this->assertSame('internal', $mail->source_type);
        $this->assertSame($source->id, $mail->annotation_title_id);
        $this->assertNull($mail->external_source);
        $this->assertSame('C/HRM — Commissioner Human Resource Management', $mail->sender_name);
        $this->assertTrue($mail->annotationTitle->is($source));
    }

    public function test_copied_incoming_mail_is_recorded_and_filed_without_creating_an_action(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            'source_type' => 'external',
            'external_source' => 'Office of the Auditor General',
            'recipient_name' => 'Permanent Secretary',
            'subject' => 'Copied audit correspondence for information',
            'received_date' => today()->toDateString(),
            'confidentiality' => 'normal',
            'copied_for_information' => true,
        ])->assertSessionHasNoErrors()
            ->assertRedirect(route('mail.filed.index', absolute: false));

        $mail = MailRecord::query()->sole()->refresh();
        $this->assertSame('filed', $mail->status->value);
        $this->assertNull($mail->task_id);
        $this->assertSame('filed', $mail->correspondence->current_status->value);
        $this->assertSame('Copied correspondence', $mail->correspondence->filing_category);
        $this->assertNotNull($mail->correspondence->filed_at);
        $this->assertDatabaseHas('correspondence_updates', [
            'correspondence_id' => $mail->correspondence_id,
            'type' => 'filed',
            'status_to' => 'filed',
        ]);
        $this->assertDatabaseCount('tasks', 0);

        $this->actingAs($clerk)->withHeader('X-Inertia-Partial-Component', 'mail/index')->get(route('mail.incoming.index'))
            ->assertInertia(fn (Assert $page) => $page->where('stats.incoming_total', 0));
        $this->actingAs($clerk)->get(route('mail.filed.index'))
            ->assertInertia(fn (Assert $page) => $page->where('stats.filed_total', 1));
    }

    public function test_new_shared_source_can_be_created_and_immediately_attached_to_incoming_mail(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();

        $source = $this->actingAs($clerk)->postJson(route('annotation-titles.store'), [
            'shorthand' => 'D/BSE',
            'full_title' => 'Director Basic and Secondary Education',
        ])->assertCreated()
            ->assertJsonPath('existing', false)
            ->json('title');

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            'source_type' => 'internal',
            'annotation_title_id' => $source['id'],
            'recipient_name' => 'Permanent Secretary',
            'subject' => 'Newly created source is selected immediately',
            'received_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('annotation_titles', [
            'id' => $source['id'],
            'normalized_shorthand' => 'dbse',
            'active' => true,
        ]);
        $this->assertDatabaseHas('mail_records', [
            'source_type' => 'internal',
            'annotation_title_id' => $source['id'],
            'sender_name' => $source['label'],
        ]);

        $this->actingAs($clerk)->getJson(route('annotation-titles.index', ['q' => 'D/BSE']))
            ->assertOk()
            ->assertJsonPath('titles.0.id', $source['id']);
    }

    public function test_custom_external_source_is_saved_only_on_the_mail_record(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            'source_type' => 'external',
            'external_source' => 'World Bank Uganda Office',
            'recipient_name' => 'Permanent Secretary',
            'subject' => 'Education programme review',
            'received_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ])->assertSessionHasNoErrors();

        $mail = MailRecord::firstOrFail();
        $this->assertSame('external', $mail->source_type);
        $this->assertNull($mail->annotation_title_id);
        $this->assertSame('World Bank Uganda Office', $mail->external_source);
        $this->assertSame('World Bank Uganda Office', $mail->sender_name);
        $this->assertDatabaseMissing('annotation_titles', [
            'normalized_full_title' => AnnotationTitle::normalize('World Bank Uganda Office'),
        ]);

        $this->actingAs($clerk)->getJson(route('annotation-titles.index', ['q' => 'World Bank']))
            ->assertOk()
            ->assertExactJson(['titles' => []]);
    }

    public function test_incoming_mail_accepts_an_individual_origin_and_links_to_a_shared_shorthand_destination(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        $destination = $this->actingAs($clerk)->postJson(route('annotation-titles.store'), [
            'shorthand' => 'C/LEIT',
            'full_title' => 'Commissioner Library, E-learning and Information Technology',
        ])->assertCreated()->json('title');

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            'source_type' => 'external',
            'external_source' => 'Sarah Nakato',
            'destination_type' => 'internal',
            'recipient_annotation_title_id' => $destination['id'],
            'recipient_name' => 'This stale display value must not be trusted',
            'subject' => 'Individual sender addressed to an internal office',
            'received_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ])->assertSessionHasNoErrors();

        $mail = MailRecord::firstOrFail();
        $this->assertSame('Sarah Nakato', $mail->sender_name);
        $this->assertSame('Sarah Nakato', $mail->external_source);
        $this->assertSame('internal', $mail->destination_type);
        $this->assertSame($destination['id'], $mail->recipient_annotation_title_id);
        $this->assertSame($destination['label'], $mail->recipient_name);
        $this->assertTrue($mail->recipientAnnotationTitle->is(AnnotationTitle::findOrFail($destination['id'])));
    }

    public function test_outgoing_mail_can_link_its_destination_to_the_shared_shorthand_directory(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        $destination = AnnotationTitle::query()->where('normalized_shorthand', 'cbe')->firstOrFail();

        $this->actingAs($clerk)->post(route('mail.outgoing.store'), [
            'sender_name' => 'Permanent Secretary',
            'destination_type' => 'internal',
            'recipient_annotation_title_id' => $destination->id,
            'subject' => 'Internal outgoing destination',
            'sent_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ])->assertSessionHasNoErrors();

        $mail = MailRecord::firstOrFail();
        $this->assertSame('internal', $mail->destination_type);
        $this->assertSame($destination->id, $mail->recipient_annotation_title_id);
        $this->assertSame('C/BE — Commissioner Basic Education', $mail->recipient_name);
    }

    public function test_register_and_details_use_short_titles_only_for_internal_from_and_to_parties(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        $leit = AnnotationTitle::create([
            'shorthand' => 'C/LEIT',
            'full_title' => 'Commissioner Library, E-learning and Information Technology',
            'active' => true,
        ]);
        AnnotationTitle::query()->firstOrCreate([
            'normalized_shorthand' => 'pses',
        ], [
            'shorthand' => 'PS/ES',
            'full_title' => 'Permanent Secretary / Education and Sports',
            'active' => true,
        ]);

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            'source_type' => 'external',
            'external_source' => 'World Bank Uganda Office',
            'destination_type' => 'internal',
            'recipient_annotation_title_id' => $leit->id,
            'subject' => 'External programme correspondence',
            'received_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ])->assertSessionHasNoErrors();
        $incoming = MailRecord::query()->latest('id')->firstOrFail();

        $this->actingAs($clerk)->get(route('mail.show', [$incoming, 'mode' => 'full']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('mails.data', 1)
                ->where('mails.data.0.sender_display', 'World Bank Uganda Office')
                ->where('mails.data.0.recipient_display', 'C/LEIT')
                ->where('selectedMail.sender_display', 'World Bank Uganda Office')
                ->where('selectedMail.addressee_display', 'C/LEIT'));

        $this->actingAs($clerk)->post(route('mail.outgoing.store'), [
            'sender_name' => 'Office of the Permanent Secretary',
            'destination_type' => 'external',
            'recipient_name' => 'Embassy of Japan in Uganda',
            'subject' => 'External diplomatic correspondence',
            'sent_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ])->assertSessionHasNoErrors();
        $outgoing = MailRecord::query()->latest('id')->firstOrFail();

        $this->actingAs($clerk)->get(route('mail.show', $outgoing))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('mails.data.0.sender_display', 'PS/ES')
                ->where('mails.data.0.recipient_display', 'Embassy of Japan in Uganda')
                ->where('selectedMail.sender_display', 'PS/ES')
                ->where('selectedMail.addressee_display', 'Embassy of Japan in Uganda'));
    }

    public function test_internal_individuals_on_from_and_to_are_linked_to_staff_directory_users(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        $sender = User::factory()->role(Role::Officer)->create([
            'full_name' => 'Sarah Nakato',
            'title' => 'Senior Librarian',
        ]);
        $recipient = User::factory()->role(Role::Commissioner)->create([
            'full_name' => 'John Okello',
            'title' => 'Commissioner Library Services',
        ]);
        RecipientAlias::create([
            'alias' => 'SL/LEIT',
            'target_type' => User::class,
            'target_id' => $sender->id,
            'active' => true,
        ]);
        RecipientAlias::create([
            'alias' => 'C/LEIT',
            'target_type' => User::class,
            'target_id' => $recipient->id,
            'active' => true,
        ]);

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            'source_type' => 'internal',
            'source_directory_type' => 'staff',
            'source_staff_user_id' => $sender->id,
            'destination_type' => 'internal',
            'destination_directory_type' => 'staff',
            'recipient_staff_user_id' => $recipient->id,
            'subject' => 'Staff-linked internal correspondence',
            'received_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ])->assertSessionHasNoErrors();

        $mail = MailRecord::firstOrFail();
        $this->assertSame($sender->id, $mail->source_staff_user_id);
        $this->assertSame('Sarah Nakato — Senior Librarian', $mail->sender_name);
        $this->assertSame($recipient->id, $mail->recipient_staff_user_id);
        $this->assertSame('John Okello — Commissioner Library Services', $mail->recipient_name);
        $this->assertTrue($mail->sourceStaffUser->is($sender));
        $this->assertTrue($mail->recipientStaffUser->is($recipient));

        $this->actingAs($clerk)->get(route('mail.show', $mail))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selectedMail.sender_display', 'SL/LEIT')
                ->where('selectedMail.addressee_display', 'C/LEIT'));
    }

    public function test_destination_validation_requires_exactly_one_destination_kind(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        $destination = AnnotationTitle::create([
            'shorthand' => 'D/HE',
            'full_title' => 'Director Higher Education',
            'active' => true,
        ]);
        $base = [
            'source_type' => 'external',
            'external_source' => 'Individual Sender',
            'subject' => 'Destination validation',
            'received_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ];

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            ...$base,
            'destination_type' => 'internal',
        ])->assertSessionHasErrors('recipient_annotation_title_id');

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            ...$base,
            'destination_type' => 'external',
            'recipient_name' => 'External Destination',
            'recipient_annotation_title_id' => $destination->id,
        ])->assertSessionHasErrors('recipient_annotation_title_id');

        $this->assertDatabaseCount('mail_records', 0);
    }

    public function test_incoming_source_validation_requires_exactly_one_source_kind(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        $source = AnnotationTitle::create([
            'shorthand' => 'D/FIN',
            'full_title' => 'Director Finance',
            'active' => true,
        ]);
        $base = [
            'recipient_name' => 'Permanent Secretary',
            'subject' => 'Source validation',
            'received_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ];

        $this->actingAs($clerk)->post(route('mail.incoming.store'), $base)
            ->assertSessionHasErrors('source_type');

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            ...$base,
            'source_type' => 'internal',
        ])->assertSessionHasErrors('annotation_title_id');

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            ...$base,
            'source_type' => 'internal',
            'annotation_title_id' => $source->id,
            'external_source' => 'Conflicting external sender',
        ])->assertSessionHasErrors('external_source');

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            ...$base,
            'source_type' => 'external',
            'external_source' => 'External sender',
            'annotation_title_id' => $source->id,
        ])->assertSessionHasErrors('annotation_title_id');

        $this->assertDatabaseCount('mail_records', 0);
    }

    public function test_outgoing_mail_has_its_own_register_and_details_field(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();

        $this->actingAs($clerk)->post(route('mail.outgoing.store'), [
            'sender_name' => 'Permanent Secretary',
            'recipient_name' => 'Commissioner Education Planning',
            'subject' => 'Response on the school expansion proposal',
            'details' => 'Provides the approved next steps and reporting requirements.',
            'correspondence_reference' => 'PS/OUT/2026/18',
            'sent_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ])->assertSessionHasNoErrors();

        $mail = MailRecord::firstOrFail();
        $this->assertSame('outgoing', $mail->direction);
        $this->assertSame('OM-'.now()->year.'-00001', $mail->register_number);
        $this->assertStringContainsString('reporting requirements', $mail->details);
        $this->actingAs($clerk)->post(route('mail.assign', $mail), [])->assertForbidden();
    }

    public function test_possible_duplicates_require_an_explicit_override_reason(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        MailRecord::factory()->incoming()->create([
            'captured_by_user_id' => $clerk->id,
            'sender_name' => 'Sender',
            'recipient_name' => 'Permanent Secretary',
            'subject' => 'Repeated letter',
            'details' => 'The same correspondence content.',
            'correspondence_reference' => 'REF-001',
            'received_date' => today()->toDateString(),
        ]);

        $payload = [
            'sender_name' => 'Sender',
            'recipient_name' => 'Permanent Secretary',
            'subject' => 'Repeated letter',
            'details' => 'The same correspondence content.',
            'correspondence_reference' => 'REF-001',
            'received_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ];

        $this->actingAs($clerk)->post(route('mail.incoming.store'), $payload)
            ->assertSessionHasErrors('duplicate_override');
        $this->assertSame(1, MailRecord::count());

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            ...$payload,
            'duplicate_override' => true,
            'duplicate_reason' => '',
        ])->assertSessionHasErrors([
            'duplicate_reason' => 'Please briefly explain why this mail is not a duplicate before saving.',
        ]);
        $this->assertSame(1, MailRecord::count());

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            ...$payload,
            'duplicate_override' => true,
            'duplicate_reason' => 'A separately delivered signed original.',
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, MailRecord::count());
    }

    public function test_similar_source_or_reference_is_not_a_duplicate_when_content_or_date_differs(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        MailRecord::factory()->incoming()->create([
            'captured_by_user_id' => $clerk->id,
            'sender_name' => 'Georgia Gorreti Nakalyowa',
            'subject' => 'Request for teacher housing information',
            'details' => 'The sender requests the current implementation status.',
            'correspondence_reference' => 'REF-REUSED',
            'received_date' => today()->subDay()->toDateString(),
        ]);

        $this->actingAs($clerk)->post(route('mail.incoming.store'), [
            'sender_name' => 'Georgia Gorreti Nakalyowa',
            'recipient_name' => 'PS/ES',
            'subject' => 'Invitation to the annual education conference',
            'details' => 'The sender invites the Ministry to nominate two delegates.',
            'correspondence_reference' => 'REF-REUSED',
            'received_date' => today()->toDateString(),
            'confidentiality' => 'normal',
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, MailRecord::count());
    }

    public function test_incoming_mail_assignment_atomically_creates_a_linked_task(): void
    {
        $department = Department::factory()->create();
        $clerk = User::factory()->role(Role::Clerk)->create();
        $officer = User::factory()->role(Role::Officer)->create(['department_id' => $department->id]);
        $mail = MailRecord::factory()->incoming()->create([
            'captured_by_user_id' => $clerk->id,
            'subject' => 'Teacher housing response',
            'details' => 'Prepare a detailed response covering the implementation status and outstanding gaps.',
        ]);

        $response = $this->actingAs($clerk)->post(route('mail.assign', $mail), [
            'department_id' => $department->id,
            'assigned_to_user_id' => $officer->id,
            'priority' => 'high',
            'due_date' => today()->addDays(7)->toDateString(),
            'instructions' => 'Submit the draft for PS review.',
        ]);

        $task = Task::firstOrFail();
        $response->assertSessionHasNoErrors()->assertRedirect(route('mail.show', $mail, absolute: false));
        $this->assertSame(AssignmentLevel::Ps, $task->assignment_level);
        $this->assertSame($officer->id, $task->assigned_to_user_id);
        $this->assertStringContainsString('implementation status', $task->description);
        $this->assertSame($task->id, $mail->refresh()->task_id);
        $this->assertSame(1, Notification::where('user_id', $officer->id)->count());

        $this->actingAs($officer)->get(route('tasks.show', $task))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selectedTask.mail_origin.register_number', $mail->register_number)
                ->where('selectedTask.mail_origin.details', $mail->details));

        $this->actingAs($clerk)->post(route('mail.assign', $mail), [
            'department_id' => $department->id,
            'assigned_to_user_id' => $officer->id,
            'priority' => 'medium',
        ])->assertSessionHasErrors('assigned_to_user_ids');
        $this->assertSame(1, Task::count());
    }

    public function test_task_only_viewer_does_not_receive_linked_source_mail_details(): void
    {
        Storage::fake('mail');

        $ps = User::factory()->role(Role::Ps)->create();
        $clerk = User::factory()->role(Role::Clerk)->create();
        $manager = User::factory()->role(Role::Officer)->create([
            'full_name' => 'Task Only Supervisor',
        ]);
        $assignee = User::factory()->role(Role::Officer)->create([
            'full_name' => 'Mail Authorized Assignee',
            'supervisor_user_id' => $manager->id,
        ]);
        $task = Task::factory()->level(AssignmentLevel::Ps)->create([
            'title' => 'Task safe copied brief',
            'assigned_by_user_id' => $ps->id,
            'assigned_to_user_id' => $assignee->id,
        ]);
        $mail = MailRecord::factory()->incoming()->create([
            'captured_by_user_id' => $clerk->id,
            'office_supervisor_user_id' => $ps->id,
            'task_id' => $task->id,
            'subject' => 'Restricted live source subject',
            'details' => 'Restricted live source body marker.',
        ]);
        Storage::disk('mail')->put('restricted/task-source.pdf', 'restricted');
        $attachment = MailAttachment::create([
            'mail_record_id' => $mail->id,
            'original_filename' => 'restricted-task-source.pdf',
            'storage_key' => 'restricted/task-source.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 10,
            'checksum' => hash('sha256', 'restricted'),
            'uploaded_by_user_id' => $clerk->id,
            'uploaded_at' => now(),
        ]);

        $this->assertTrue($manager->can('view', $task));
        $this->assertFalse($manager->can('view', $mail));
        $this->actingAs($manager)->get(route('mail.show', $mail))->assertForbidden();
        $this->actingAs($manager)->get(route('mail.attachments.download', $attachment))->assertForbidden();
        $this->actingAs($manager)->get(route('tasks.show', $task))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selectedTask.title', 'Task safe copied brief')
                ->where('selectedTask.mail_origin', null));

        $this->actingAs($assignee)->get(route('mail.show', $mail))->assertOk();
        $this->actingAs($assignee)->get(route('mail.attachments.download', $attachment))->assertOk();
        $this->actingAs($assignee)->get(route('tasks.show', $task))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selectedTask.mail_origin.register_number', $mail->register_number)
                ->where('selectedTask.mail_origin.details', 'Restricted live source body marker.')
                ->where('selectedTask.mail_origin.attachments.0.filename', 'restricted-task-source.pdf'));
    }

    public function test_department_commissioner_and_registry_staff_can_access_authorised_original_correspondence(): void
    {
        Storage::fake('mail');
        $department = Department::factory()->create();
        $clerk = User::factory()->role(Role::Clerk)->create();
        $commissioner = User::factory()->role(Role::Commissioner)->create(['department_id' => $department->id]);
        $unrelated = User::factory()->role(Role::Officer)->create();
        $task = Task::factory()->level(AssignmentLevel::Ps)->create([
            'assigned_by_user_id' => $clerk->id,
            'assigned_to_user_id' => $commissioner->id,
            'department_id' => $department->id,
        ]);
        $mail = MailRecord::factory()->incoming()->create([
            'captured_by_user_id' => $clerk->id,
            'task_id' => $task->id,
        ]);
        Storage::disk('mail')->put('1/source.pdf', 'test');
        $attachment = MailAttachment::create([
            'mail_record_id' => $mail->id,
            'original_filename' => 'source.pdf',
            'storage_key' => '1/source.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 4,
            'checksum' => hash('sha256', 'test'),
            'uploaded_by_user_id' => $clerk->id,
            'uploaded_at' => now(),
        ]);

        // Department ownership grants the current Commissioner access to
        // the correspondence and its original attachments.
        $this->actingAs($commissioner)->get(route('mail.show', $mail))->assertOk();
        $this->actingAs($commissioner)->get(route('mail.attachments.preview', $attachment))->assertOk();
        $this->actingAs($commissioner)->get(route('mail.attachments.download', $attachment))->assertOk();
        // Unrelated officers never inherit correspondence access from a task.
        $this->actingAs($unrelated)->get(route('mail.show', $mail))->assertForbidden();
        $this->actingAs($unrelated)->get(route('mail.attachments.download', $attachment))->assertForbidden();

        // Members of the owning PS Office retain access to their own office
        // record; this does not grant either account department-wide access.
        $ps = User::factory()->role(Role::Ps)->create();
        $secretary = User::factory()->role(Role::Secretary)->create();
        SecretaryOfficeAttachment::create([
            'secretary_user_id' => $secretary->id,
            'supervisor_user_id' => $ps->id,
            'official_job_title' => 'Senior Personal Secretary to the Permanent Secretary',
            'starts_at' => now()->subMinute(),
            'delegated_actions_permitted' => false,
            'delegated_permissions' => [],
            'active' => true,
        ]);
        $this->actingAs($ps)->get(route('mail.show', $mail))->assertOk();
        $this->actingAs($ps)->get(route('mail.attachments.preview', $attachment))->assertOk();
        $this->actingAs($secretary)->get(route('mail.show', $mail))->assertForbidden();
    }

    public function test_task_detail_offers_the_original_correspondence_link_to_the_department_commissioner(): void
    {
        $department = Department::factory()->create();
        $clerk = User::factory()->role(Role::Clerk)->create();
        $commissioner = User::factory()->role(Role::Commissioner)->create(['department_id' => $department->id]);
        $task = Task::factory()->level(AssignmentLevel::Ps)->create([
            'assigned_by_user_id' => $clerk->id,
            'assigned_to_user_id' => $commissioner->id,
            'department_id' => $department->id,
        ]);
        $mail = MailRecord::factory()->incoming()->create([
            'captured_by_user_id' => $clerk->id,
            'task_id' => $task->id,
        ]);

        // The current department Commissioner receives a working link.
        $this->actingAs($commissioner)->get(route('tasks.show', $task))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selectedTask.mail_origin.register_number', $mail->register_number)
                ->where('selectedTask.mail_origin.mail_url', route('mail.show', $mail)));

        // The owning PS Office gets the working link.
        $ps = User::factory()->role(Role::Ps)->create();
        $this->actingAs($ps)->get(route('tasks.show', $task))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selectedTask.mail_origin.mail_url', route('mail.show', $mail)));
    }

    public function test_denied_correspondence_access_renders_a_friendly_in_app_message(): void
    {
        config(['app.debug' => false]);

        $clerk = User::factory()->role(Role::Clerk)->create();
        $commissioner = User::factory()->role(Role::Commissioner)->create();
        $mail = MailRecord::factory()->incoming()->create(['captured_by_user_id' => $clerk->id]);

        $this->actingAs($commissioner)->get(route('mail.show', $mail))
            ->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page
                ->component('errors/error')
                ->where('status', 403)
                ->where('message', 'You do not have permission to view this correspondence.'));
    }

    public function test_register_page_reports_view_capability_for_safe_close_navigation(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        $mail = MailRecord::factory()->incoming()->create(['captured_by_user_id' => $clerk->id]);

        // Registry users close back to the register they came from; the
        // page needs to know the capability to avoid navigating anyone
        // to a URL that would 403.
        $this->actingAs($clerk)->get(route('mail.show', $mail))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('mail/index')
                ->where('canViewRegister', true)
                ->where('selectedMail.id', $mail->id));
    }
}
