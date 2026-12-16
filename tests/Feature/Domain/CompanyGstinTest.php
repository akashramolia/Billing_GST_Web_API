<?php

declare(strict_types=1);

use App\Actions\Masters\CompanyActions;
use App\Domain\Exceptions\DomainException;
use Laravel\Sanctum\Sanctum;

/** Module 03: a GST registered (regular) company needs a valid GSTIN. */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->actions = app(CompanyActions::class);
    $this->base = ['name' => 'Pune Traders', 'state_id' => $this->state('27'), 'books_begin_date' => '2026-04-01'];
});

it('rejects a regular company without a GSTIN', function () {
    $this->actions->create($this->user->account, $this->base + ['gst_registration_type' => 'regular', 'gstin' => '']);
})->throws(DomainException::class, 'Enter the GSTIN');

it('rejects a regular company with a malformed GSTIN', function () {
    $this->actions->create($this->user->account, $this->base + ['gst_registration_type' => 'regular', 'gstin' => '27ABC']);
})->throws(DomainException::class, 'GSTIN format is invalid');

it('creates a regular company with a valid GSTIN and an unregistered one without', function () {
    $regular = $this->actions->create($this->user->account, $this->base + ['gst_registration_type' => 'regular', 'gstin' => '27aapfu0939f1zv']);
    $unregistered = $this->actions->create($this->user->account, ['name' => 'Small Shop'] + $this->base + ['gst_registration_type' => 'unregistered']);

    expect($regular->gstin)->toBe('27AAPFU0939F1ZV')
        ->and($regular->pan)->toBe('AAPFU0939F')
        ->and($unregistered->gst_registration_type)->toBe('unregistered')
        ->and($unregistered->gstin)->toBeNull();
});

it('blocks switching to regular or removing the GSTIN, but still lets older companies be edited', function () {
    $unregistered = $this->actions->create($this->user->account, $this->base + ['gst_registration_type' => 'unregistered']);
    expect(fn () => $this->actions->update($unregistered, ['gst_registration_type' => 'regular']))
        ->toThrow(DomainException::class, 'Enter the GSTIN');

    $regular = $this->actions->create($this->user->account, $this->base + ['gst_registration_type' => 'regular', 'gstin' => '27AAPFU0939F1ZV']);
    expect(fn () => $this->actions->update($regular, ['gstin' => '']))
        ->toThrow(DomainException::class, 'Enter the GSTIN');

    // Saved as regular with no GSTIN before this rule: other edits still go through.
    $older = $this->makeCompany($this->user, '27');
    expect($older->gst_registration_type)->toBe('regular')
        ->and($this->actions->update($older, ['city' => 'Pune'])->city)->toBe('Pune');
});

it('returns a 422 on the API for a regular company without a GSTIN', function () {
    Sanctum::actingAs($this->user);

    $this->postJson('/api/v1/companies', $this->base + ['gst_registration_type' => 'regular'])
        ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
});
