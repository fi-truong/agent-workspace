<?php

use App\Mail\SupportTicketFollowUpNotification;
use App\Mail\SupportTicketNotification;
use App\Mail\SupportTicketReceipt;
use App\Models\SupportTicket;
use App\Models\SupportTicketAttachment;
use App\Models\SupportTicketReply;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

test('submitting support creates a ticket and sends formatted notification emails', function () {
    Mail::fake();
    config(['support.notification_recipient' => 'support@example.test']);
    $user = User::factory()->create(['name' => 'Support User', 'email' => 'support.user@example.test']);

    $this->actingAs($user)
        ->postJson(route('ai-plus.support.store'), [
            'name' => 'Support User',
            'email' => 'support.user@example.test',
            'type' => 'Technical Issue / Bug Report',
            'subject' => 'Unable to upload a PDF',
            'details' => 'The upload fails after selecting a PDF document.',
            'priority' => 'high',
        ])
        ->assertOk()
        ->assertJsonPath('success', true);

    $ticket = SupportTicket::firstOrFail();
    expect($ticket->user_id)->toBe($user->id);
    expect($ticket->attachments)->toHaveCount(0);
    expect($ticket->name)->toBe('Support User')
        ->and($ticket->email)->toBe('support.user@example.test');

    Mail::assertSent(SupportTicketNotification::class, function (SupportTicketNotification $mail) use ($ticket) {
        return $mail->ticket->is($ticket)
            && $mail->hasTo('support@example.test')
            && str_contains($mail->envelope()->subject, "#{$ticket->id}");
    });
    Mail::assertNotSent(SupportTicketReceipt::class);

    expect((new SupportTicketNotification($ticket))->render())
        ->toContain('New AI+ Support Ticket')
        ->toContain('Unable to upload a PDF')
        ->toContain(route('admin.tickets.show', $ticket));
});

test('support requests accept private attachments and restrict downloads to the requester and admins', function () {
    Mail::fake();
    Storage::fake('support-attachments');
    config(['support.notification_recipient' => 'support@example.test']);
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

    $this->actingAs($user)
        ->postJson(route('ai-plus.support.store'), [
            'type' => 'Technical Issue / Bug Report',
            'subject' => 'The page shows an upload error',
            'details' => 'The page shows an upload error after selecting a document.',
            'attachments' => [
                UploadedFile::fake()->image('screenshot.png', 120, 80),
                UploadedFile::fake()->createWithContent('browser.log', 'A sanitized diagnostic line.'),
            ],
        ])
        ->assertOk()
        ->assertJsonPath('attachments_count', 2);

    $ticket = SupportTicket::with('attachments')->firstOrFail();
    $attachment = $ticket->attachments->firstWhere('original_name', 'screenshot.png');
    expect($ticket->attachments)->toHaveCount(2)
        ->and($attachment)->not->toBeNull();
    Storage::disk('support-attachments')->assertExists($attachment->path);
    $notification = new SupportTicketNotification($ticket);
    expect($notification->render())->toContain('2 file(s) are available securely in AI+ Admin')
        ->not->toContain('screenshot.png');

    $this->get(route('ai-plus.support.requests.show', $ticket))
        ->assertOk()
        ->assertSee('screenshot.png');

    $this->get(route('ai-plus.support.requests.attachments.download', [$ticket, $attachment]))
        ->assertOk()
        ->assertDownload('screenshot.png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->actingAs($otherUser)
        ->get(route('ai-plus.support.requests.attachments.download', [$ticket, $attachment]))
        ->assertForbidden();

    $this->actingAs($admin)
        ->get(route('admin.tickets.show', $ticket))
        ->assertOk()
        ->assertSee('screenshot.png');

    $this->actingAs($admin)
        ->get(route('admin.tickets.attachments.download', [$ticket, $attachment]))
        ->assertOk()
        ->assertDownload('screenshot.png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->delete(route('admin.tickets.destroy', $ticket))->assertRedirect(route('admin.tickets.index'));
    expect(SupportTicketAttachment::count())->toBe(0);
    Storage::disk('support-attachments')->assertMissing($attachment->path);
});

test('the support request form marks attachments as optional and explains upload limits', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('ai-plus.support.index'))
        ->assertOk()
        ->assertSee('Attachments')
        ->assertSee('optional')
        ->assertSee('15 MB total');
});

test('support attachments enforce the combined upload size limit', function () {
    Storage::fake('support-attachments');
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('ai-plus.support.store'), [
            'type' => 'Technical Issue / Bug Report',
            'subject' => 'The page shows an upload error',
            'details' => 'The page shows an upload error after selecting a document.',
            'attachments' => [
                UploadedFile::fake()->create('first.txt', 8192, 'text/plain'),
                UploadedFile::fake()->create('second.txt', 8192, 'text/plain'),
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('attachments');

    expect(SupportTicket::count())->toBe(0)
        ->and(SupportTicketAttachment::count())->toBe(0);
});

test('support messages containing sensitive personal information are not stored or emailed', function () {
    Mail::fake();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('ai-plus.support.store'), [
            'type' => 'Technical Issue / Bug Report',
            'subject' => 'Upload issue',
            'details' => 'Please call me on 0901234567 about this upload issue.',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('details');

    expect(SupportTicket::count())->toBe(0);
    Mail::assertNothingSent();
});

test('support follow-ups and staff replies containing sensitive information are not stored', function () {
    Mail::fake();
    $requester = User::factory()->create();
    $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    $ticket = SupportTicket::create([
        'user_id' => $requester->id,
        'name' => $requester->name,
        'email' => $requester->email,
        'type' => 'Other',
        'priority' => 'low',
        'subject' => 'Need support',
        'details' => 'I need help with a feature.',
    ]);

    $this->actingAs($requester)
        ->post(route('ai-plus.support.requests.replies.store', $ticket), ['body' => 'My national ID is 123456789012'])
        ->assertSessionHasErrors('body');

    $this->actingAs($admin)
        ->post(route('admin.tickets.replies.store', $ticket), ['body' => 'Call me at 0901234567'])
        ->assertSessionHasErrors('body');

    expect(SupportTicketReply::count())->toBe(0);
    Mail::assertNothingSent();
});

test('admin notes containing sensitive information are not stored', function () {
    $requester = User::factory()->create();
    $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    $ticket = SupportTicket::create([
        'user_id' => $requester->id,
        'name' => $requester->name,
        'email' => $requester->email,
        'type' => 'Other',
        'priority' => 'low',
        'subject' => 'Need support',
        'details' => 'I need help with a feature.',
    ]);

    $this->actingAs($admin)
        ->patch(route('admin.tickets.notes', $ticket), ['admin_notes' => 'Personal number: 0901234567'])
        ->assertSessionHasErrors('admin_notes');

    expect($ticket->fresh()->admin_notes)->toBeNull();
});

test('users can view only their own support request history and replies', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $ticket = SupportTicket::create([
        'user_id' => $user->id,
        'name' => $user->name,
        'email' => $user->email,
        'type' => 'Question / How-To',
        'priority' => 'medium',
        'subject' => 'Need help with Agent Workspace',
        'details' => 'I need help with this workspace.',
        'status' => 'in_progress',
    ]);
    $otherTicket = SupportTicket::create([
        'user_id' => $otherUser->id,
        'name' => $otherUser->name,
        'email' => $otherUser->email,
        'type' => 'Other',
        'priority' => 'low',
        'subject' => 'Private request',
        'details' => 'This request belongs to another user.',
    ]);
    $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    $reply = SupportTicketReply::create([
        'support_ticket_id' => $ticket->id,
        'author_id' => $admin->id,
        'body' => 'Please refresh the page and try again.',
        'sent_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('ai-plus.support.requests.index'))
        ->assertOk()
        ->assertSee('Need help with Agent Workspace')
        ->assertDontSee('Private request')
        ->assertSee('1 new');

    $this->get(route('ai-plus.support.requests.show', $ticket))
        ->assertOk()
        ->assertSee('Please refresh the page and try again.');
    expect($reply->fresh()->read_at)->not->toBeNull();

    $this->get(route('ai-plus.support.requests.show', $otherTicket))->assertForbidden();
});

test('support conversations show the original request and replies in chronological order for users and admins', function () {
    $requester = User::factory()->create();
    $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    $ticket = SupportTicket::create([
        'user_id' => $requester->id,
        'name' => $requester->name,
        'email' => $requester->email,
        'type' => 'Question / How-To',
        'priority' => 'medium',
        'subject' => 'Chronological conversation',
        'details' => 'Original request details',
        'status' => 'in_progress',
    ]);

    SupportTicketReply::forceCreate([
        'support_ticket_id' => $ticket->id,
        'author_id' => $admin->id,
        'body' => 'Later support reply',
        'created_at' => now()->addMinutes(2),
        'updated_at' => now()->addMinutes(2),
    ]);
    SupportTicketReply::forceCreate([
        'support_ticket_id' => $ticket->id,
        'author_id' => $requester->id,
        'body' => 'Earlier requester follow-up',
        'created_at' => now()->addMinute(),
        'updated_at' => now()->addMinute(),
    ]);

    $this->actingAs($requester)
        ->get(route('ai-plus.support.requests.show', $ticket))
        ->assertOk()
        ->assertSeeInOrder([
            'Original request details',
            'Earlier requester follow-up',
            'Later support reply',
        ]);

    $this->actingAs($admin)
        ->get(route('admin.tickets.show', $ticket))
        ->assertOk()
        ->assertSeeInOrder([
            'Original request details',
            'Earlier requester follow-up',
            'Later support reply',
        ]);
});

test('support reply history survives deletion of the replying staff account', function () {
    $requester = User::factory()->create();
    $staff = User::factory()->create(['role' => 'staff']);
    $ticket = SupportTicket::create([
        'user_id' => $requester->id,
        'name' => $requester->name,
        'email' => $requester->email,
        'type' => 'Other',
        'priority' => 'low',
        'subject' => 'Historical reply',
        'details' => 'Keep this reply available after staff changes.',
    ]);
    $reply = SupportTicketReply::create([
        'support_ticket_id' => $ticket->id,
        'author_id' => $staff->id,
        'body' => 'This response should remain visible.',
    ]);

    $staff->delete();

    expect($reply->fresh()->author_id)->toBeNull();
    $this->actingAs($requester)
        ->get(route('ai-plus.support.requests.show', $ticket))
        ->assertOk()
        ->assertSee('This response should remain visible.');
});

test('users can follow up on their own resolved ticket and reopen it', function () {
    Mail::fake();
    config(['support.notification_recipient' => 'support@example.test']);
    $user = User::factory()->create();
    $ticket = SupportTicket::create([
        'user_id' => $user->id,
        'name' => $user->name,
        'email' => $user->email,
        'type' => 'Technical Issue / Bug Report',
        'priority' => 'medium',
        'subject' => 'Still unable to upload',
        'details' => 'The upload did not work.',
        'status' => 'resolved',
        'resolved_at' => now(),
    ]);

    $this->actingAs($user)
        ->post(route('ai-plus.support.requests.replies.store', $ticket), [
            'body' => 'I tried again today and the issue is still happening.',
        ])
        ->assertRedirect();

    $reply = SupportTicketReply::firstOrFail();
    expect($reply->author_id)->toBe($user->id)
        ->and($reply->body)->toContain('still happening');
    $this->assertDatabaseHas('support_tickets', ['id' => $ticket->id, 'status' => 'pending', 'resolved_at' => null]);
    Mail::assertSent(SupportTicketFollowUpNotification::class, fn (SupportTicketFollowUpNotification $mail) => $mail->reply->is($reply)
        && $mail->hasTo('support@example.test'));
});

test('users cannot add a follow-up to another user ticket', function () {
    $ticket = SupportTicket::create([
        'user_id' => User::factory()->create()->id,
        'name' => 'Another User',
        'email' => 'another@example.test',
        'type' => 'Other',
        'priority' => 'low',
        'subject' => 'Private ticket',
        'details' => 'This ticket must not be changed by others.',
    ]);

    $this->actingAs(User::factory()->create())
        ->post(route('ai-plus.support.requests.replies.store', $ticket), ['body' => 'Not allowed'])
        ->assertForbidden();
});
