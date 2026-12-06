<?php

namespace Tests\Feature;

use App\Models\EmailCode;
use App\Models\User;
use App\Services\EmailCodes;
use App\Services\EmailSender;
use App\Services\Security;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * php artisan admin:create (the only way to make an Archive admin: there is no
 * admin signup page) and admin:reset-password (the server-side fallback when
 * Forgot password's email doesn't arrive).
 */
class AdminCreateTest extends TestCase
{
    private const PASSWORD = 'long-enough-1';

    private const ASK_PASSWORD = 'Password (12+ characters, not shown)';

    /** admin:create up to (not including) the password prompts, answered "yes". */
    private function create(string $email, string $name, ?string $retype = null): PendingCommand
    {
        return $this->artisan('admin:create', ['email' => $email, 'name' => $name])
            ->expectsQuestion('Type the email again', $retype ?? $email)
            ->expectsConfirmation('Write to this database?', 'yes');
    }

    public function test_creates_an_admin_who_can_log_in_with_the_email(): void
    {
        $this->create('  Sara.Admin@Gmail.com ', ' Sara ', 'sara.admin@gmail.com')
            ->expectsOutputToContain('Database: '.DB::connection()->getDriverName())   // sqlite here, mysql in CI's MySQL job
            ->expectsQuestion(self::ASK_PASSWORD, self::PASSWORD)
            ->expectsQuestion('Type it again', self::PASSWORD)
            ->expectsOutputToContain('created: sara.admin@gmail.com')
            ->assertExitCode(0);

        $user = User::sole();
        $this->assertSame(['admin', 'sara.admin@gmail.com', 'sara.admin@gmail.com', 'Sara', true],
            [$user->role, $user->identifier, $user->email, $user->name, (bool) $user->is_active]);
        $this->assertNull($user->email_verified_at);   // typed, not proved by a code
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
        $this->artisan('admin:create', ['email' => 'a@gmail.com', 'name' => str_repeat('n', 101)])
            ->expectsOutputToContain('1 to 100 characters')->assertExitCode(1);
        $this->artisan('admin:create', ['email' => 'a@gmail.com', 'name' => "A\0B"])->assertExitCode(1);
        $this->artisan('admin:create', ['email' => str_repeat('a', 141).'@gmail.com', 'name' => 'A'])   // 151 characters
            ->expectsOutputToContain('150 characters at most')->assertExitCode(1);

        $this->create('a@gmail.com', 'A')->expectsQuestion(self::ASK_PASSWORD, 'short')->assertExitCode(1);
        $this->create('a@gmail.com', 'A')
            ->expectsQuestion(self::ASK_PASSWORD, self::PASSWORD)
            ->expectsQuestion('Type it again', 'something-else')
            ->expectsOutputToContain('not the same')
            ->assertExitCode(1);

        $this->assertSame(0, User::count());
    }

    public function test_a_mistyped_email_or_a_no_saves_nothing(): void
    {
        $this->artisan('admin:create', ['email' => 'sara@gmail.com', 'name' => 'Sara'])
            ->expectsQuestion('Type the email again', 'sarah@gmail.com')
            ->expectsOutputToContain('The two emails are not the same')
            ->assertExitCode(1);
        $this->artisan('admin:create', ['email' => 'sara@gmail.com', 'name' => 'Sara'])
            ->expectsQuestion('Type the email again', 'sara@gmail.com')
            ->expectsConfirmation('Write to this database?', 'no')
            ->expectsOutputToContain('Nothing was saved')
            ->assertExitCode(1);

        $this->assertSame(0, User::count());
    }

    public function test_it_refuses_to_run_without_a_terminal(): void
    {
        $this->artisan('admin:create', ['email' => 'sara@gmail.com', 'name' => 'Sara', '--no-interaction' => true])
            ->expectsOutputToContain('Run this in a terminal')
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

    public function test_an_account_made_between_the_check_and_the_save_is_refused(): void
    {
        // Someone else's admin:create (or a signup) saves the same email first.
        User::creating(function (User $user) {
            DB::table('users')->insert(['name' => 'First', 'identifier' => $user->identifier, 'email' => $user->email,
                'password_hash' => 'x', 'role' => 'teacher', 'is_active' => true, 'token_version' => 0]);
        });

        $this->create('race@gmail.com', 'Race')
            ->expectsQuestion(self::ASK_PASSWORD, self::PASSWORD)
            ->expectsQuestion('Type it again', self::PASSWORD)
            ->expectsOutputToContain('already has an account')
            ->assertExitCode(1);
        $this->assertSame(['First'], User::pluck('name')->all());
    }

    public function test_the_prompt_refuses_11_characters_and_takes_12(): void
    {
        $this->create('a@gmail.com', 'A')->expectsQuestion(self::ASK_PASSWORD, 'eleven-char')
            ->expectsOutputToContain('at least 12 characters')->assertExitCode(1);
        $this->assertSame(0, User::count());

        $this->create('a@gmail.com', 'A')->expectsQuestion(self::ASK_PASSWORD, 'twelve-chars')
            ->expectsQuestion('Type it again', 'twelve-chars')->assertExitCode(0);
        $this->postJson('/api/auth/login', ['identifier' => 'a@gmail.com', 'password' => 'twelve-chars'])->assertOk();
    }

    public function test_admin_create_writes_a_log_line_without_the_password(): void
    {
        Log::spy();
        $this->create('a@gmail.com', 'A')->expectsQuestion(self::ASK_PASSWORD, self::PASSWORD)
            ->expectsQuestion('Type it again', self::PASSWORD)->assertExitCode(0);

        Log::shouldHaveReceived('info')->withArgs(fn ($msg, $ctx) => $msg === 'Admin created from the command line'
            && $ctx === ['user_id' => User::sole()->id, 'email' => 'a@gmail.com'])->once();
    }

    // ------------------------------------------------------------ admin:reset-password

    public function test_reset_password_sets_a_new_one_and_ends_old_sessions(): void
    {
        $admin = User::factory()->role('admin')->create(['identifier' => 'sara@gmail.com', 'email' => 'sara@gmail.com']);
        $tokenVersion = (int) $admin->token_version;
        $old = Security::createAccessToken($admin->id, 'admin', $tokenVersion);   // a session from before
        $this->withToken($old)->getJson('/api/auth/me')->assertOk();

        $this->artisan('admin:reset-password', ['email' => ' Sara@Gmail.com '])
            ->expectsConfirmation('Write to this database?', 'yes')
            ->expectsQuestion(self::ASK_PASSWORD, 'brand-new-pass-1')
            ->expectsQuestion('Type it again', 'brand-new-pass-1')
            ->expectsOutputToContain('Older sessions are logged out')
            ->assertExitCode(0);

        $this->assertSame($tokenVersion + 1, (int) $admin->fresh()->token_version);
        $this->postJson('/api/auth/login', ['identifier' => 'sara@gmail.com', 'password' => 'brand-new-pass-1'])->assertOk();
        $this->withToken($old)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_reset_password_refuses_a_short_one_and_changes_nothing(): void
    {
        $admin = User::factory()->role('admin')->create(['identifier' => 'sara@gmail.com', 'email' => 'sara@gmail.com']);
        $hash = $admin->password_hash;

        $this->artisan('admin:reset-password', ['email' => 'sara@gmail.com'])
            ->expectsConfirmation('Write to this database?', 'yes')
            ->expectsQuestion(self::ASK_PASSWORD, 'eleven-char')
            ->expectsOutputToContain('at least 12 characters')
            ->assertExitCode(1);

        $this->assertSame($hash, $admin->fresh()->password_hash);
    }

    public function test_reset_password_voids_an_unused_forgot_password_code(): void
    {
        $admin = User::factory()->role('admin')->create(['identifier' => 'sara@gmail.com', 'email' => 'sara@gmail.com']);
        $code = EmailCodes::issue('sara@gmail.com', 'reset');   // asked for earlier, never used
        EmailCodes::issue('sara@gmail.com', 'signup');          // another purpose: not touched
        Log::spy();

        $this->artisan('admin:reset-password', ['email' => 'sara@gmail.com'])
            ->expectsConfirmation('Write to this database?', 'yes')
            ->expectsQuestion(self::ASK_PASSWORD, 'brand-new-pass-1')
            ->expectsQuestion('Type it again', 'brand-new-pass-1')
            ->assertExitCode(0);

        $this->assertSame(['signup'], EmailCode::pluck('purpose')->all());
        $this->postJson('/api/auth/reset-password', ['identifier' => 'sara@gmail.com', 'code' => $code, 'new_password' => 'someone-elses-1'])
            ->assertStatus(400);
        $this->postJson('/api/auth/login', ['identifier' => 'sara@gmail.com', 'password' => 'brand-new-pass-1'])->assertOk();
        Log::shouldHaveReceived('info')->withArgs(fn ($msg, $ctx) => $msg === 'Admin password reset from the command line'
            && $ctx === ['user_id' => $admin->id])->once();
    }

    public function test_reset_password_is_for_admins_only(): void
    {
        User::factory()->role('teacher')->create(['identifier' => 't@gmail.com', 'email' => 't@gmail.com']);

        $this->artisan('admin:reset-password', ['email' => 't@gmail.com'])->expectsOutputToContain('is not an admin account')->assertExitCode(1);
        $this->artisan('admin:reset-password', ['email' => 'nobody@gmail.com'])->expectsOutputToContain('is not an admin account')->assertExitCode(1);
        $this->artisan('admin:reset-password', ['email' => 't@gmail.com', '--no-interaction' => true])->assertExitCode(1);
    }

    public function test_forgot_password_reaches_an_admin_account(): void
    {
        // The usual way back for an admin: the code goes to their personal email.
        User::factory()->role('admin')->create(['identifier' => 'sara@gmail.com', 'email' => 'sara@gmail.com']);
        $sent = [];
        $this->instance(EmailSender::class, new class($sent) extends EmailSender
        {
            public function __construct(private array &$sent) {}

            public function send(string $to, string $subject, string $text): void
            {
                $this->sent[] = $to;
            }
        });

        $this->postJson('/api/auth/forgot-password', ['identifier' => 'sara@gmail.com'])->assertStatus(202);
        $this->assertSame(['sara@gmail.com'], $sent);
    }
}
