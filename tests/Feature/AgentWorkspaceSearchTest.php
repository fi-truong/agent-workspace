<?php

use App\Models\Conversation;
use App\Models\User;

it('finds an owned quick chat by its exact title even when no message matches', function () {
    $user = User::factory()->create();
    $title = 'Kế hoạch khảo sát';
    $chat = $user->conversations()->create(['title' => $title, 'type' => Conversation::TYPE_CHAT]);
    $user->conversations()->create(['title' => $title, 'type' => Conversation::TYPE_IMAGE]);
    User::factory()->create()->conversations()->create(['title' => $title, 'type' => Conversation::TYPE_CHAT]);

    $this->withoutExceptionHandling()->actingAs($user)
        ->getJson(route('ai-plus.agent-workspace.conversations.search', ['q' => $title]))
        ->assertOk()
        ->assertJsonCount(1, 'results')
        ->assertJsonPath('results.0.id', $chat->id)
        ->assertJsonPath('results.0.context', 'Quick Chat')
        ->assertJsonPath('results.0.excerpt', null);
});

it('returns the latest matching message excerpt for each matching chat', function () {
    $user = User::factory()->create();
    $first = $user->conversations()->create(['title' => 'First discussion', 'type' => Conversation::TYPE_CHAT]);
    $second = $user->conversations()->create(['title' => 'Second discussion', 'type' => Conversation::TYPE_CHAT]);
    $first->messages()->create(['role' => 'user', 'content' => 'Earlier rubric example']);
    $first->messages()->create(['role' => 'assistant', 'content' => 'Updated rubric example']);
    $first->messages()->create(['role' => 'user', 'content' => 'Thanks for the update']);
    $second->messages()->create(['role' => 'user', 'content' => 'Draft rubric for oral presentations']);
    $second->update(['updated_at' => now()->subMinute()]);

    $this->actingAs($user)
        ->getJson(route('ai-plus.agent-workspace.conversations.search', ['q' => 'rubric']))
        ->assertOk()
        ->assertJsonCount(2, 'results')
        ->assertJsonPath('results.0.excerpt', 'Updated rubric example')
        ->assertJsonPath('results.1.excerpt', 'Draft rubric for oral presentations');
});

it('matches the name of a shared agent only while the user can use it', function () {
    $user = User::factory()->create();
    $agent = User::factory()->create()->agents()->create([
        'title' => 'Budget Planner',
        'is_shared' => true,
        'sharing_scope' => 'users',
    ]);
    $agent->sharedRecipients()->attach($user->id);
    $chat = $user->conversations()->create([
        'title' => 'Workshop next month',
        'type' => Conversation::TYPE_CHAT,
        'agent_id' => $agent->id,
    ]);
    $agentSearch = route('ai-plus.agent-workspace.conversations.search', ['q' => 'Budget Planner']);

    $this->actingAs($user)->getJson($agentSearch)
        ->assertOk()
        ->assertJsonCount(1, 'results')
        ->assertJsonPath('results.0.id', $chat->id)
        ->assertJsonPath('results.0.context', 'Budget Planner');

    $agent->sharedRecipients()->detach($user->id);

    $this->getJson($agentSearch)->assertOk()->assertJsonCount(0, 'results');
    $this->getJson(route('ai-plus.agent-workspace.conversations.search', ['q' => $chat->title]))
        ->assertOk()
        ->assertJsonCount(1, 'results')
        ->assertJsonPath('results.0.id', $chat->id)
        ->assertJsonPath('results.0.context', 'Agent chat');
});
