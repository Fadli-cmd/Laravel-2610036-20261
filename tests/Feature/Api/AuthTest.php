<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_returns_a_token_and_rejects_duplicate_email(): void
    {
        $payload = [
            'name' => 'Budi Santoso',
            'email' => 'budi@example.com',
            'no_hp' => '081234567890',
            'nim' => '2610036',
            'prodi' => 'Sistem Informasi',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
        ];

        $this->postJson('/api/register', $payload)
            ->assertCreated()
            ->assertJsonPath('user.email', $payload['email'])
            ->assertJsonPath('user.no_hp', $payload['no_hp'])
            ->assertJsonStructure(['token', 'user']);

        $this->postJson('/api/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_login_token_can_access_profile_and_logout(): void
    {
        User::factory()->create([
            'email' => 'budi@example.com',
            'password' => 'rahasia123',
        ]);

        $login = $this->postJson('/api/login', [
            'email' => 'budi@example.com',
            'password' => 'rahasia123',
        ])->assertOk()->assertJsonStructure(['token', 'user']);

        $token = $login->json('token');

        $this->withToken($token)
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('user.email', 'budi@example.com');

        $this->withToken($token)
            ->postJson('/api/logout')
            ->assertOk();

        Auth::forgetGuards();

        $this->withToken($token)
            ->getJson('/api/profile')
            ->assertUnauthorized();
    }

    public function test_profile_can_be_updated_but_email_must_remain_unique(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        Sanctum::actingAs($user);

        $this->putJson('/api/profile', [
            'name' => 'Nama Baru',
            'email' => 'updated@example.com',
            'no_hp' => '081234567890',
        ])
            ->assertOk()
            ->assertJsonPath('user.name', 'Nama Baru')
            ->assertJsonPath('user.email', 'updated@example.com');

        $this->putJson('/api/profile', [
            'name' => 'Nama Baru',
            'email' => $otherUser->email,
            'no_hp' => '081234567890',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_password_update_checks_the_current_password(): void
    {
        $user = User::factory()->create(['password' => 'current-password']);
        Sanctum::actingAs($user);

        $payload = [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ];

        $this->putJson('/api/profile/password', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Kata sandi saat ini yang Anda masukkan salah.');

        $payload['current_password'] = 'current-password';
        $this->putJson('/api/profile/password', $payload)->assertOk();

        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_profile_photo_is_optimized_and_replaces_the_old_file(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('profiles/old.webp', 'old photo');

        $user = User::factory()->create(['foto' => 'profiles/old.webp']);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/profile/photo', [
            'foto' => UploadedFile::fake()->image('avatar.png', 64, 64),
        ])->assertOk();

        $photoPath = $response->json('user.foto');
        $this->assertStringEndsWith('.webp', $photoPath);
        Storage::disk('public')->assertExists($photoPath);
        Storage::disk('public')->assertMissing('profiles/old.webp');

        $this->postJson('/api/profile/photo', [
            'foto' => UploadedFile::fake()->create('spoof.jpg', 10, 'text/plain'),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('foto');

        $this->postJson('/api/profile/photo', [
            'foto' => UploadedFile::fake()->image('large.jpg')->size(5121),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('foto');
    }
}
