<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LabelBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AuthAndHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_login_and_register_pages_render_for_guests(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('id="auth-app"', false)
            ->assertSee('auth-config', false);

        $this->get(route('register'))
            ->assertOk()
            ->assertSee('id="auth-app"', false)
            ->assertSee('"initialMode":"register"', false);
    }

    public function test_user_can_register_login_and_logout(): void
    {
        $registerResponse = $this->postJson(route('register.store'), [
            'name' => 'Warehouse Ops',
            'email' => 'ops@example.com',
            'password' => 'StrongPass123',
            'password_confirmation' => 'StrongPass123',
        ]);

        $registerResponse->assertCreated()->assertJson([
            'redirect' => route('labels.index'),
            'user' => [
                'name' => 'Warehouse Ops',
                'email' => 'ops@example.com',
            ],
        ]);
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['email' => 'ops@example.com']);

        $this->postJson(route('logout'))
            ->assertOk()
            ->assertJson(['redirect' => route('login')]);
        $this->assertGuest();

        $this->postJson(route('login.store'), [
            'email' => 'ops@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(422);
        $this->assertGuest();

        $this->postJson(route('login.store'), [
            'email' => 'ops@example.com',
            'password' => 'StrongPass123',
        ])->assertOk()->assertJson([
            'redirect' => route('labels.index'),
        ]);
        $this->assertAuthenticated();
    }

    public function test_history_is_scoped_per_user_and_deletes_record_and_file(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();

        $batchId = (string) Str::uuid();
        $relativePath = "label-cropper/batches/{$batchId}/merged.pdf";
        Storage::disk('local')->put($relativePath, '%PDF-1.4 sample');

        $batch = LabelBatch::query()->create([
            'id' => $batchId,
            'user_id' => $owner->id,
            'output_filename' => 'owner-labels.pdf',
            'output_path' => $relativePath,
            'output_size_bytes' => 15,
            'total_labels' => 2,
            'pages_removed' => 2,
        ]);

        $batch->files()->create([
            'original_name' => 'order-a.pdf',
            'position' => 0,
            'size_bytes' => 1024,
            'page_count' => 2,
            'label_width_pt' => 595.0,
            'label_height_pt' => 842.0,
            'orientation' => 'P',
            'normalized' => false,
        ]);

        // Owner sees history without leaking internal output_path.
        $historyResponse = $this->actingAs($owner)->getJson(route('labels.history.index'));
        $historyResponse->assertOk();
        $historyResponse->assertJsonPath('meta.total', 1);
        $historyResponse->assertJsonPath('data.0.batch_id', $batchId);
        $historyResponse->assertJsonPath('data.0.files.0.original_name', 'order-a.pdf');
        $historyResponse->assertJsonMissingPath('data.0.output_path');

        // Other user cannot see, download, or delete owner's history.
        $this->actingAs($otherUser)->getJson(route('labels.history.index'))
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->actingAs($otherUser)->get(route('labels.batches.download', ['batchId' => $batchId]))
            ->assertStatus(403);

        $this->actingAs($otherUser)->deleteJson(route('labels.history.destroy', ['batchId' => $batchId]))
            ->assertStatus(403);

        // Owner deletes history entry and file is removed from disk.
        $this->actingAs($owner)->deleteJson(route('labels.history.destroy', ['batchId' => $batchId]))
            ->assertOk()
            ->assertJson(['deleted' => true]);

        $this->assertDatabaseMissing('label_batches', ['id' => $batchId]);
        $this->assertDatabaseMissing('label_batch_files', ['label_batch_id' => $batchId]);
        $this->assertFalse(Storage::disk('local')->exists($relativePath));
    }
}
