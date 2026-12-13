<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SignupController;
use App\Models\Department;
use App\Models\EmailCode;
use App\Models\PendingSignup;
use App\Models\Section;
use App\Models\User;
use App\Services\EmailSender;
use Illuminate\Database\QueryException;
use PDOException;
use Tests\TestCase;

/**
 * verify-email when MySQL picks its insert as a deadlock victim (review of #128).
 * The victim may be an unrelated signup, so it must be retried, not answered with
 * "This email already has an account".
 *
 * No outer test transaction here: inside one, DB::transaction is nested, and
 * Laravel never retries a nested transaction (it throws DeadlockException).
 * Instead each test starts from migrate:fresh and ends with it. On SQLite each
 * test has its own :memory: database anyway; on MySQL (CI) the database is
 * shared and these rows are committed, so the closing migrate:fresh leaves it
 * empty for the test classes that run after this one.
 */
class SignupVerifyRetryTest extends TestCase
{
    private const STUDENT = 'numl-f24-26789@numls.edu.pk';

    /** @var list<string> */
    public array $outbox = [];

    protected function connectionsToTransact(): array
    {
        return [];
    }

    /** Replaces RefreshDatabase's shared, transaction-wrapped connection. */
    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        $this->artisan('migrate:fresh');   // committed rows must not reach the next test class
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $test = $this;
        $this->instance(EmailSender::class, new class($test) extends EmailSender
        {
            public function __construct(private SignupVerifyRetryTest $test) {}

            public function send(string $to, string $subject, string $text): void
            {
                $this->test->outbox[] = $text;
            }
        });

        $se = Department::factory()->create(['code' => 'SE']);
        $sec = Section::factory()->create(['department_id' => $se->id]);
        $this->postJson('/api/auth/signup', ['email' => self::STUDENT, 'name' => 'Sara Ahmed', 'department_id' => $se->id,
            'section_id' => $sec->id, 'roll_number' => 'se-9244330', 'password' => 'long-enough-1'])->assertStatus(202);
    }

    public function test_a_deadlock_on_the_insert_is_retried_and_the_account_is_made(): void
    {
        $this->deadlockTheFirst(2);

        $this->verify()->assertOk()->assertJsonPath('user.identifier', 'numl-f24-26789');
        $this->assertSame(3, $this->inserts, 'two deadlocks, then the third attempt goes through');
        $this->assertSame(1, User::where('email', self::STUDENT)->count());
        $this->assertSame([0, 0], [PendingSignup::count(), EmailCode::count()], 'signup and code used up by the attempt that won');
    }

    public function test_a_deadlock_on_every_attempt_is_503_and_the_code_still_works(): void
    {
        $this->deadlockTheFirst(SignupController::VERIFY_ATTEMPTS);

        $this->verify()->assertStatus(503)
            ->assertExactJson(['detail' => 'The server is busy right now. Try the same code again in a moment.']);
        $this->assertSame(SignupController::VERIFY_ATTEMPTS, $this->inserts);
        $this->assertSame([0, 1, 1], [User::count(), PendingSignup::count(), EmailCode::count()], 'nothing saved, nothing used up');

        $this->verify()->assertOk();   // the same code, a moment later
        $this->assertSame(1, User::count());
    }

    public function test_a_real_duplicate_is_still_409(): void
    {
        $this->inserts = 0;
        User::creating(function (User $u) {
            if (++$this->inserts === 1) {   // someone else takes the email just before this insert
                User::withoutEvents(fn () => User::factory()->create(['email' => self::STUDENT]));
            }
        });

        $this->verify()->assertStatus(409)
            ->assertExactJson(['detail' => 'This email already has an account. Log in instead.']);
        $this->assertSame(1, $this->inserts, 'a unique clash is not retried');
    }

    private int $inserts = 0;

    /** The first $n inserts into users fail as MySQL's deadlock victim would. */
    private function deadlockTheFirst(int $n): void
    {
        $this->inserts = 0;
        User::creating(function () use ($n) {
            if (++$this->inserts <= $n) {
                throw new QueryException('sqlite', 'insert into "users" ...', [],
                    new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
            }
        });
    }

    private function verify(): \Illuminate\Testing\TestResponse
    {
        preg_match('/\b(\d{6})\b/', end($this->outbox), $m);

        return $this->postJson('/api/auth/verify-email', ['email' => self::STUDENT, 'code' => $m[1]]);
    }
}
