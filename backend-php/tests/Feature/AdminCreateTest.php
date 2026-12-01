<?php

namespace Tests\Feature;

use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** php artisan admin:create: the only way to make an Archive admin (no admin signup page). */
class AdminCreateTest extends TestCase
{
    private const PASSWORD = 'long-enough-1';

    public function test_creates_an_admin_who_can_log_in_with_the_email(): void
    {
        $this->artisan('admin:create', ['email' => '  Sara.Admin@Gmail.com ', 'name' => ' Sara '])
            ->expectsQuestion('Password (8+ characters, not shown)', self::PASSWORD)
            ->expectsQuestion('Type it again', self::PASSWORD)
            ->expectsOutputToContain('created: sara.admin@gmail.com')
            ->assertExitCode(0);

        $user = User::sole();
        $this->assertSame(['admin', 'sara.admin@gmail.com', 'sara.admin@gmail.com', 'Sara', true],
            [$user->role, $user->identifier, $user->email, $user->name, (bool) $user->is_active]);
        $this->assertStringNotContainsString(self::PASSWORD, $user->password_hash);   // only the hash

        $this->postJson('/api/auth/login', ['identifier' => 'sara.admin@gmail.com', 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('user.role', 'admin');
    }

    #[DataProvider('numlEmails')]
    public function test_a_numl_email_is_refused(string $email): void
    {
        $this->artisan('admin:create', ['email' => $email, 'name' => 'X'])
            ->expectsOutputToContain('not a NUML one')->assertExitCode(1);
        $this->assertSame(0, User::count());
    }

    public static function numlEmails(): array
    {
        return [['ali@numl.edu.pk'], ['numl-f24-26789@numls.edu.pk'], ['NUML-ISB-F25-1@numlit.edu.pk'], ['x@isb.numl.edu.pk']];
    }

    public function test_bad_input_saves_nothing(): void
    {
        $this->artisan('admin:create', ['email' => 'not-an-email', 'name' => 'X'])->assertExitCode(1);
        $this->artisan('admin:create', ['email' => 'a@gmail.com', 'name' => '  '])->assertExitCode(1);

        $this->artisan('admin:create', ['email' => 'a@gmail.com', 'name' => 'A'])
            ->expectsQuestion('Password (8+ characters, not shown)', 'short')
            ->assertExitCode(1);
        $this->artisan('admin:create', ['email' => 'a@gmail.com', 'name' => 'A'])
            ->expectsQuestion('Password (8+ characters, not shown)', self::PASSWORD)
            ->expectsQuestion('Type it again', 'something-else')
            ->expectsOutputToContain('not the same')
            ->assertExitCode(1);

        $this->assertSame(0, User::count());
    }

    public function test_an_email_with_an_account_is_refused(): void
    {
        User::factory()->role('teacher')->create(['identifier' => 'b@gmail.com', 'email' => 'b@gmail.com']);

        $this->artisan('admin:create', ['email' => 'B@gmail.com', 'name' => 'B'])
            ->expectsOutputToContain('already has an account')->assertExitCode(1);
        $this->assertSame('teacher', User::sole()->role);   // not promoted
    }
}
