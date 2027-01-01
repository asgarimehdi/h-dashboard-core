<?php

namespace Tests\Feature;

use App\Imports\PersonImport;
use App\Jobs\ImportPersonsJob;
use App\Models\Person;
use App\Models\User;
use App\Support\ImportPreviewStore;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(PersonImport::class);

/**
 * Issue #1168: the parsed import preview lives in the server-side cache behind
 * a public preview token — never in the Livewire snapshot. These tests lock
 * the contract the expert comment pinned: status-derived defaults (never
 * `auto`), a sparse override map, page-scoped bulk actions and a light payload.
 */
class ImportLivewireComponentTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();

        ['user' => $user] = $this->createUserWithUnit([
            'manage_personnel',
            'kargozini',
        ]);

        $this->user = $user;
    }

    // ==================== helpers ====================

    /**
     * Put a synthetic preview in the same store `importPreview()` uses.
     *
     * @param  array<int, array<string, mixed>>  $preview
     * @param  array<string, mixed>  $overrides
     */
    private function storePreview(array $preview, array $overrides = [], ?int $ownerId = null): string
    {
        $token = (string) Str::uuid();

        ImportPreviewStore::put($token, array_merge([
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => [],
            'changes' => [],
            'preview' => $preview,
        ], $overrides), hash('sha256', $token), $ownerId ?? $this->user->id);

        return $token;
    }

    /**
     * The toast text is a JS effect, not rendered HTML — decode it.
     */
    private function toastTitles($component): array
    {
        $titles = [];

        foreach (array_column($component->effects['xjs'] ?? [], 'expression') as $expression) {
            $inner = json_decode(substr($expression, strlen('toast('), -1), true);

            if (is_array($inner) && isset($inner['toast']['title'])) {
                $titles[] = (string) $inner['toast']['title'];
            }
        }

        return $titles;
    }

    /**
     * @return array<string, string>
     */
    private function selectedActions($component): array
    {
        $method = new ReflectionMethod($component->instance(), 'getSelectedActions');
        $method->setAccessible(true);

        return $method->invoke($component->instance());
    }

    private function personsCsv(int $rows, int $unitId): UploadedFile
    {
        $tsv = "n_code\tf_name\tl_name\tt_id\te_id\ts_id\tr_id\tu_id\n";

        for ($i = 0; $i < $rows; $i++) {
            $tsv .= '90000'.str_pad((string) $i, 5, '0', STR_PAD_LEFT)
                ."\tنام\tخانواده\t1\t1\t1\t1\t{$unitId}\n";
        }

        return UploadedFile::fake()->createWithContent('persons.csv', $tsv);
    }

    // ==================== reset / cancel ====================

    public function test_persons_import_reset_form_clears_state(): void
    {
        Livewire::actingAs($this->user)
            ->test('kargozini.import-persons.import-persons')
            ->assertSet('showPreview', false)
            ->assertSet('previewToken', null)
            ->call('resetForm')
            ->assertSet('showPreview', false)
            ->assertSet('previewToken', null)
            ->assertSet('rowActions', []);
    }

    public function test_persons_import_cancel_import_forgets_the_cached_preview(): void
    {
        $token = $this->storePreview([['n_code' => '111', 'status' => 'create', 'data' => ['n_code' => '111', 'f_name' => 'X']]]);

        $component = Livewire::actingAs($this->user)
            ->test('kargozini.import-persons.import-persons')
            ->set('previewToken', $token)
            ->set('rowActions', ['row_2' => 'skip'])
            ->set('showPreview', true)
            ->call('cancelImport')
            ->assertSet('showPreview', false)
            ->assertSet('previewToken', null)
            ->assertSet('rowActions', []);

        $this->assertNull(ImportPreviewStore::get($token, $this->user->id));
        $this->assertArrayNotHasKey('previewData', $component->snapshot['data']);
    }

    public function test_persons_import_confirm_without_results_shows_error(): void
    {
        Livewire::actingAs($this->user)
            ->test('kargozini.import-persons.import-persons')
            ->call('confirmImport')
            ->assertSet('importResults', null);
    }

    // ==================== defaults + sparse overrides ====================

    public function test_persons_import_get_selected_actions_with_unchanged_row_defaults_to_skip(): void
    {
        $token = $this->storePreview([
            ['n_code' => '111', 'status' => 'create', 'data' => ['n_code' => '111', 'f_name' => 'X']],
            ['n_code' => '222', 'status' => 'update', 'data' => ['n_code' => '222', 'f_name' => 'Y']],
            ['n_code' => '333', 'status' => 'unchanged', 'data' => ['n_code' => '333', 'f_name' => 'Z']],
            ['status' => 'error', 'message' => 'missing unit'],
        ]);

        $component = Livewire::actingAs($this->user)
            ->test('kargozini.import-persons.import-persons')
            ->set('previewToken', $token)
            ->set('rowActions', ['row_3' => 'skip']);

        $actions = $this->selectedActions($component);

        $this->assertSame('create', $actions['row_2']);
        $this->assertSame('skip', $actions['row_3'], 'the sparse override must win over the status default');
        $this->assertSame('skip', $actions['row_4']);
        $this->assertArrayNotHasKey('row_5', $actions, 'an error row without keys must never receive an action');
    }

    public function test_persons_import_get_selected_actions_maps_statuses_and_merges_overrides(): void
    {
        $token = $this->storePreview([
            ['n_code' => '111', 'status' => 'create'],
            ['n_code' => '222', 'status' => 'update'],
            ['status' => 'error', 'message' => 'x', 'data' => ['n_code' => '333']],
        ]);

        $component = Livewire::actingAs($this->user)
            ->test('kargozini.import-persons.import-persons')
            ->set('previewToken', $token)
            ->set('rowActions', ['row_3' => 'skip']);

        $actions = $this->selectedActions($component);

        $this->assertSame('create', $actions['row_2']);
        $this->assertSame('skip', $actions['row_3']);
        $this->assertArrayNotHasKey('row_4', $actions);
    }

    public function test_persons_import_cancel_resets_and_forgets_the_cached_preview(): void
    {
        $token = $this->storePreview([['n_code' => '111', 'status' => 'create']]);

        Livewire::actingAs($this->user)
            ->test('kargozini.import-persons.import-persons')
            ->set('previewToken', $token)
            ->set('showPreview', true)
            ->call('cancelImport')
            ->assertSet('showPreview', false)
            ->assertSet('previewToken', null)
            ->assertSet('rowActions', []);

        $this->assertNull(ImportPreviewStore::get($token, $this->user->id));
    }

    // ==================== payload lock ====================

    public function test_persons_import_snapshot_window_is_paginated_to_first_page(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        $rows = [];

        for ($i = 0; $i < 200; $i++) {
            $rows[] = ['n_code' => '9000000'.$i, 'status' => 'update', 'data' => ['n_code' => '9000000'.$i, 'f_name' => 'PAYLOAD-'.$i]];
        }

        $component = Livewire::test('kargozini.import-persons.import-persons')
            ->set('previewToken', $this->storePreview($rows, [], $user->id))
            ->set('showPreview', true);

        $data = $component->snapshot['data'];
        $snapshotJson = (string) json_encode($component->snapshot);

        $this->assertArrayNotHasKey('previewData', $data);
        $this->assertStringNotContainsString('"previewData"', $snapshotJson);

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $this->assertLessThan(200, count($value), "snapshot key [{$key}] carries the whole preview");
            }
        }

        $html = $component->html();

        $this->assertSame(50, $component->instance()->previewPage->count());
        $this->assertSame(50, substr_count($html, 'PAYLOAD-'));

        $this->assertLessThan(4000, strlen($snapshotJson), 'the snapshot payload grew — preview rows slipped back into public state');
        // MaryUI emits verbose block markers per cell, so the absolute floor is
        // high; 50 rows render ~530KB while the old 200-row table rendered ~1.4MB.
        $this->assertLessThan(700000, strlen($html), 'the rendered page grew — the preview is no longer windowed');
    }

    public function test_persons_import_snapshot_carries_no_preview_rows(): void
    {
        $rows = [];

        for ($i = 0; $i < 200; $i++) {
            $rows[] = ['n_code' => '90000000'.$i, 'status' => 'create'];
        }

        $component = Livewire::actingAs($this->user)
            ->test('kargozini.import-persons.import-persons')
            ->set('previewToken', $this->storePreview($rows))
            ->set('showPreview', true);

        $this->assertArrayNotHasKey('previewData', $component->snapshot['data']);
        $this->assertLessThan(4000, strlen((string) json_encode($component->snapshot)));
    }

    // ==================== pagination + page-scoped actions ====================

    public function test_persons_import_preview_is_paginated(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        $component = Livewire::test('kargozini.import-persons.import-persons')
            ->set('file', $this->personsCsv(60, $unit->id))
            ->call('importPreview')
            ->assertSet('showPreview', true);

        $component->assertSee('9000000000')->assertDontSee('9000000050');

        $component->call('setPage', 2)
            ->assertSee('9000000050')
            ->assertSee('9000000059')
            ->assertDontSee('9000000000');
    }

    public function test_persons_import_preview_cells_render_the_nested_data_payload(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        $csv = "n_code\tf_name\tl_name\tt_id\te_id\ts_id\tr_id\tu_id\n"
            ."9000000099\tNESTED-CELL-ROW\tFAMILY-XYZ\t1\t1\t1\t1\t{$unit->id}\n";

        Livewire::test('kargozini.import-persons.import-persons')
            ->set('file', UploadedFile::fake()->createWithContent('persons.csv', $csv))
            ->call('importPreview')
            ->assertSee('9000000099')
            ->assertSee('NESTED-CELL-ROW')
            ->assertSee('FAMILY-XYZ');
    }

    public function test_persons_import_bulk_skip_on_first_page_leaves_second_page_rows(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        Livewire::test('kargozini.import-persons.import-persons')
            ->set('file', $this->personsCsv(60, $unit->id))
            ->call('importPreview')
            ->call('applyBulkAction', 'skip')
            ->call('confirmImport');

        $this->assertDatabaseMissing('persons', ['n_code' => '9000000000']);
        $this->assertDatabaseMissing('persons', ['n_code' => '9000000049']);
        $this->assertDatabaseHas('persons', ['n_code' => '9000000050']);
        $this->assertDatabaseHas('persons', ['n_code' => '9000000059']);
    }

    public function test_persons_import_row_override_on_page_two_is_applied_on_confirm(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        Livewire::test('kargozini.import-persons.import-persons')
            ->set('file', $this->personsCsv(60, $unit->id))
            ->call('importPreview')
            ->call('setPage', 2)
            // first data row is row_2; page two starts at row_52
            ->call('setRowAction', 52, 'skip')
            ->call('confirmImport');

        $this->assertDatabaseMissing('persons', ['n_code' => '9000000050']);
        $this->assertDatabaseHas('persons', ['n_code' => '9000000051']);
        $this->assertDatabaseHas('persons', ['n_code' => '9000000000']);
    }

    public function test_persons_import_unchanged_and_error_rows_are_not_rewritten_by_default(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        Person::create([
            'n_code' => '9000000011',
            'f_name' => 'ثابت',
            'l_name' => 'کاربر',
            'u_id' => $unit->id,
            't_id' => 1,
            'e_id' => 1,
            's_id' => 1,
            'r_id' => 1,
        ]);

        $tsv = "n_code\tf_name\tl_name\tt_id\te_id\ts_id\tr_id\tu_id\n";
        $tsv .= "9000000011\tثابت\tکاربر\t1\t1\t1\t1\t{$unit->id}\n"; // unchanged
        $tsv .= "9000000021\tتازه\tوارد\t1\t1\t1\t1\t{$unit->id}\n"; // create
        $tsv .= "9000000031\tخطا\tدار\t1\t1\t1\t1\t\n"; // error: empty u_id

        Livewire::test('kargozini.import-persons.import-persons')
            ->set('file', UploadedFile::fake()->createWithContent('persons.csv', $tsv))
            ->call('importPreview')
            ->call('confirmImport');

        $this->assertDatabaseHas('persons', ['n_code' => '9000000011', 'f_name' => 'ثابت']);
        $this->assertSame(1, Person::where('n_code', '9000000011')->count());
        $this->assertDatabaseHas('persons', ['n_code' => '9000000021']);
        // The error row defaults to skip — the regression an `auto` default would cause.
        $this->assertDatabaseMissing('persons', ['n_code' => '9000000031']);
    }

    public function test_persons_import_untouched_rows_keep_their_status_derived_defaults(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        Person::create([
            'n_code' => '9000000010',
            'f_name' => 'قدیمی',
            'l_name' => 'کاربر',
            'u_id' => $unit->id,
            't_id' => 1,
            'e_id' => 1,
            's_id' => 1,
            'r_id' => 1,
        ]);

        $tsv = "n_code\tf_name\tl_name\tt_id\te_id\ts_id\tr_id\tu_id\n";
        $tsv .= "9000000010\tجدید\tکاربر\t1\t1\t1\t1\t{$unit->id}\n"; // update
        $tsv .= "9000000020\tتازه\tوارد\t1\t1\t1\t1\t{$unit->id}\n"; // create
        $tsv .= "9000000030\tخطا\tدار\t1\t1\t1\t1\t\n"; // error: empty u_id

        Livewire::test('kargozini.import-persons.import-persons')
            ->set('file', UploadedFile::fake()->createWithContent('persons.csv', $tsv))
            ->call('importPreview')
            ->call('confirmImport');

        $this->assertDatabaseHas('persons', ['n_code' => '9000000010', 'f_name' => 'جدید']);
        $this->assertDatabaseHas('persons', ['n_code' => '9000000020']);
        $this->assertDatabaseMissing('persons', ['n_code' => '9000000030']);
    }

    public function test_persons_import_bulk_action_only_touches_the_current_page(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        Livewire::test('kargozini.import-persons.import-persons')
            ->set('file', $this->personsCsv(60, $unit->id))
            ->call('importPreview')
            ->assertSee('9000000000')
            ->assertDontSee('9000000050')
            ->call('setPage', 2)
            ->assertSee('9000000050')
            ->call('applyBulkAction', 'skip')
            ->call('confirmImport');

        $this->assertDatabaseHas('persons', ['n_code' => '9000000000']);
        $this->assertDatabaseHas('persons', ['n_code' => '9000000049']);
        $this->assertDatabaseMissing('persons', ['n_code' => '9000000050']);
        $this->assertDatabaseMissing('persons', ['n_code' => '9000000059']);
    }

    // ==================== #2290: preview token ownership ====================

    public function test_foreign_user_cannot_read_another_users_preview(): void
    {
        ['user' => $owner] = $this->createUserWithUnit(['manage_personnel']);
        ['user' => $intruder] = $this->createUserWithUnit(['manage_personnel']);
        $token = $this->storePreview([
            ['n_code' => '9000000098', 'status' => 'create', 'data' => ['n_code' => '9000000098', 'f_name' => 'OWNER-SECRET-ROW']],
        ], [], $owner->id);

        $component = Livewire::actingAs($intruder)
            ->test('kargozini.import-persons.import-persons')
            ->set('previewToken', $token)
            ->set('showPreview', true);

        $this->assertSame(0, $component->instance()->previewStats['total']);
        $this->assertSame([], $component->instance()->previewErrors);
        $component->assertDontSee('OWNER-SECRET-ROW');
        $this->assertNotNull(ImportPreviewStore::get($token, $owner->id));
    }

    public function test_foreign_user_cannot_delete_another_users_preview(): void
    {
        ['user' => $owner] = $this->createUserWithUnit(['manage_personnel']);
        ['user' => $intruder, 'unit' => $intruderUnit] = $this->createUserWithUnit(['manage_personnel']);
        $token = $this->storePreview([
            ['n_code' => '9000000098', 'status' => 'create', 'data' => ['n_code' => '9000000098', 'f_name' => 'OWNER-SECRET-ROW']],
        ], [], $owner->id);

        Livewire::actingAs($intruder)
            ->test('kargozini.import-persons.import-persons')
            ->set('previewToken', $token)
            ->set('showPreview', true)
            ->call('cancelImport');

        $this->assertNotNull(ImportPreviewStore::get($token, $owner->id));

        Livewire::actingAs($intruder)
            ->test('kargozini.import-persons.import-persons')
            ->set('previewToken', $token)
            ->set('showPreview', true)
            ->set('file', $this->personsCsv(1, $intruderUnit->id));

        $this->assertNotNull(ImportPreviewStore::get($token, $owner->id));
    }

    public function test_foreign_user_cannot_confirm_another_users_preview_even_with_the_same_file(): void
    {
        Queue::fake();
        Storage::fake('local');

        ['user' => $owner, 'unit' => $ownerUnit] = $this->createUserWithUnit(['manage_personnel']);
        ['user' => $intruder] = $this->createUserWithUnit(['manage_personnel']);

        $csv = "n_code\tf_name\tl_name\tt_id\te_id\ts_id\tr_id\tu_id\n"
            ."9000000097\tمالک\tردیف\t1\t1\t1\t1\t{$ownerUnit->id}\n";

        $ownerComponent = Livewire::actingAs($owner)
            ->test('kargozini.import-persons.import-persons')
            ->set('file', UploadedFile::fake()->createWithContent('persons.csv', $csv))
            ->call('importPreview')
            ->assertSet('showPreview', true);

        $token = (string) $ownerComponent->get('previewToken');
        $results = $ownerComponent->get('importResults');

        $this->assertNotNull(ImportPreviewStore::get($token, $owner->id));
        $this->assertNull(ImportPreviewStore::get($token, $intruder->id));

        $component = Livewire::actingAs($intruder)
            ->test('kargozini.import-persons.import-persons')
            ->set('file', UploadedFile::fake()->createWithContent('persons.csv', $csv))
            ->set('previewToken', $token)
            ->set('importResults', $results)
            ->set('showPreview', true)
            ->call('confirmImport');

        Queue::assertNotPushed(ImportPersonsJob::class);
        Storage::disk('local')->assertDirectoryEmpty('imports');
        $this->assertDatabaseMissing('persons', ['n_code' => '9000000097']);
        $this->assertStringContainsString('منقضی', implode(' | ', $this->toastTitles($component)));
        $this->assertNotNull(ImportPreviewStore::get($token, $owner->id));
    }

    // ==================== expired token ====================

    public function test_confirm_with_an_expired_preview_token_shows_a_friendly_error(): void
    {
        $component = Livewire::actingAs($this->user)
            ->test('kargozini.import-persons.import-persons')
            ->set('importResults', ['created' => 0, 'updated' => 0, 'skipped' => 0])
            ->set('previewToken', 'expired-token')
            ->set('showPreview', true)
            ->call('confirmImport')
            ->assertSet('showPreview', false);

        $this->assertStringContainsString('منقضی', implode(' | ', $this->toastTitles($component)));
    }

    // ==================== stats ====================

    public function test_preview_stats_read_from_the_cached_preview(): void
    {
        $token = $this->storePreview([
            ['n_code' => '111', 'status' => 'create', 'data' => ['n_code' => '111', 'f_name' => 'A']],
            ['n_code' => '222', 'status' => 'update', 'data' => ['n_code' => '222', 'f_name' => 'B']],
            ['n_code' => '333', 'status' => 'unchanged', 'data' => ['n_code' => '333', 'f_name' => 'C']],
            ['status' => 'error', 'message' => 'x'],
        ], ['errors' => [['row' => 5, 'error' => 'x']]]);

        $component = Livewire::actingAs($this->user)
            ->test('kargozini.import-persons.import-persons')
            ->set('previewToken', $token);

        $this->assertSame([
            'total' => 4,
            'new' => 1,
            'updated' => 1,
            'unchanged' => 1,
            'errors' => 1,
        ], $component->instance()->previewStats);
    }
}
