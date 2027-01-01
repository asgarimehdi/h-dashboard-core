<?php

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportLifecycleHooks\DirectlyCallingLifecycleHooksNotAllowedException;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(User::class);

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->seedLookupTables();

    $this->unit = Unit::create(['name' => 'واحد تست']);
    $this->person = Person::create([
        'n_code' => '1234567890',
        'f_name' => 'تست',
        'l_name' => 'کاربر',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);

    $this->user = User::factory()->create([
        'n_code' => '1234567890',
        'password' => Hash::make('password'),
    ]);
    $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
});

test('guest is redirected from profile page', function () {
    $this->get('/profile')->assertRedirect('/login');
});

test('authenticated user can load profile page', function () {
    $this->actingAs($this->user);
    $this->get('/profile')->assertStatus(200);
});

test('profile page shows user name and activities tab', function () {
    $this->actingAs($this->user);

    Livewire::test('profile.index')
        ->assertSee('پروفایل من')
        ->assertSee('تست کاربر')
        ->assertSee('فعالیت‌ها');
});

test('profile change-password CTA renders as a link to /users/changepassword with wire:navigate', function () {
    $this->actingAs($this->user);

    $html = Livewire::test('profile.index')->html();

    // The CTA must be a real anchor with a href (regression guard for #1031,
    // where the button rendered as a destination-less <button wire:navigate>).
    expect($html)->toContain('href="/users/changepassword"')
        ->and($html)->toContain('wire:navigate');
});

/**
 * #2048 behavioural ratchet. profile.index is a read-only surface: it persists
 * nothing and dispatches no event, so the server-side outcome it owns is
 * `mount()` — the entry point that resolves the viewer. Livewire refuses
 * lifecycle hooks as remote actions, so a delegated client action cannot re-run `mount()` to reset that
 * state. Mirrors the guard on maps.map / maps.route / maps.route2.
 */
test('profile mount cannot be called as a client action', function () {
    $this->actingAs($this->user);

    $page = Livewire::test('profile.index')
        ->assertSet('showHelpModal', false);

    $this->expectException(DirectlyCallingLifecycleHooksNotAllowedException::class);

    $page->call('mount');
});
