<?php

use App\Models\LeadEntry;
use App\Models\LeadIntegration;
use App\Models\LeadSource;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** Webhook and embedded-form leads go through the one capture path (spec 05 §3). */
function integration(string $token, string $driver = 'webhook', bool $active = true): LeadIntegration
{
    $source = LeadSource::create(['name' => 'فرم بلاگ '.$token, 'slug' => 'blog-'.$token]);

    return LeadIntegration::create(['lead_source_id' => $source->id, 'driver' => $driver, 'token' => hash('sha256', $token), 'is_active' => $active]);
}

it('stores a webhook lead as an entry of the integration source', function () {
    $integration = integration('test-token-123');

    $this->postJson('/api/leads', ['name' => 'Ali', 'phone' => '09121234567', 'email' => 'ali@example.com', 'notes' => 'تماس عصر'], ['X-Integration-Token' => 'test-token-123'])
        ->assertStatus(201);

    $entry = LeadEntry::query()->firstOrFail();
    expect($entry->source_id)->toBe($integration->lead_source_id)
        ->and($entry->name)->toBe('Ali')
        ->and($entry->contact()->first()->phone)->toBe('9121234567')
        ->and($entry->payload)->toMatchArray(['email' => 'ali@example.com', 'comment' => 'تماس عصر', 'driver' => 'webhook']);
});

it('rejects an invalid or inactive integration', function () {
    integration('off', active: false);

    $this->postJson('/api/leads', ['name' => 'x', 'phone' => '09121234567'], ['X-Integration-Token' => 'nope'])->assertStatus(404);
    $this->postJson('/api/leads', ['name' => 'x', 'phone' => '09121234567'], ['X-Integration-Token' => 'off'])->assertStatus(404);
});

it('records a returning number as a new entry of the same contact', function () {
    integration('dup-token');

    $this->postJson('/api/leads', ['name' => 'John', 'phone' => '09121110000'], ['X-Integration-Token' => 'dup-token'])->assertStatus(201);
    $this->postJson('/api/leads', ['name' => 'John', 'phone' => '+989121110000'], ['X-Integration-Token' => 'dup-token'])->assertStatus(200);

    expect(LeadEntry::query()->count())->toBe(2)
        ->and(LeadEntry::query()->distinct()->count('contact_id'))->toBe(1);
});

it('keeps an invalid phone flagged and tells the sender', function () {
    integration('bad-phone');

    $this->postJson('/api/leads', ['name' => 'x', 'phone' => '021-555'], ['X-Integration-Token' => 'bad-phone'])->assertStatus(422);

    expect(LeadEntry::query()->where('invalid_phone', true)->count())->toBe(1);
});

it('validates required fields', function () {
    integration('val-token');

    $this->postJson('/api/leads', ['phone' => '09121234567'], ['X-Integration-Token' => 'val-token'])
        ->assertStatus(422)->assertJsonValidationErrors(['name']);
});

it('serves the embeddable form page', function () {
    $integration = integration('embed-token', 'form_embed');

    $this->get("/embed/leads/{$integration->id}")
        ->assertOk()
        ->assertSee('درخواست تماس')
        ->assertSee('name="integration_id" value="'.$integration->id.'"', false);
});
