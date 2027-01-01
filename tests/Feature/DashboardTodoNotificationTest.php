<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\NotificationService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(Notification::class);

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

    $this->user = User::factory()->create(['n_code' => $this->person->n_code]);
    $this->user->givePermissionTo('manage_users');
    $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

    Session::put('current_unit_id', $this->unit->id);
});

test('dashboard renders correctly for authenticated user', function () {
    Livewire::actingAs($this->user)
        ->test('dashboard')
        ->assertOk()
        ->assertSee('داشبورد مدیریت اطلاعات سلامت')
        ->assertSee('پرسنل');
});

test('notification bell shows unread count and marks as read', function () {
    NotificationService::send($this->user->id, 'info', 'عنوان تست', 'متن تست');

    Livewire::actingAs($this->user)
        ->test('notifications.bell')
        ->assertOk()
        ->assertSee('1'); // Unread count

    Livewire::actingAs($this->user)
        ->test('notifications.bell')
        ->call('markAllAsRead');

    $this->assertDatabaseHas('notifications', [
        'user_id' => $this->user->id,
        'is_read' => true,
    ]);
});

test('activity log page renders and respects manage_users permission', function () {
    $this->actingAs($this->user);
    ActivityLogService::login();

    Livewire::actingAs($this->user)
        ->test('activity-log.index')
        ->assertOk()
        ->assertSee('ورود');
});

test('route protection for activity-log page', function () {
    $noPermUser = User::factory()->create();
    $noPermUser->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

    // Activity log requires 'manage_users'
    $this->actingAs($noPermUser)
        ->get('/activity-log')
        ->assertStatus(403);
});
