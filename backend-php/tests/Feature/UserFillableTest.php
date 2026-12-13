<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Tests\TestCase;

/**
 * role, is_active, token_version and password_hash can't be mass assigned
 * (promised in Wajiha's review of #97, 23 Nov). A request array passed to
 * create/update/fill by mistake must not make someone an admin, switch an
 * account back on, keep old tokens working or set a password.
 */
class UserFillableTest extends TestCase
{
    public function test_the_four_account_fields_are_not_fillable(): void
    {
        $user = new User;

        foreach (['role', 'is_active', 'token_version', 'password_hash', 'department_id', 'section_id', 'email_verified_at'] as $field) {
            $this->assertFalse($user->isFillable($field), "$field should not be fillable");
        }
        foreach (['name', 'identifier', 'email', 'roll_number', 'sys_id'] as $field) {
            $this->assertTrue($user->isFillable($field), "$field should stay fillable");
        }
    }

    public function test_a_guarded_key_throws_outside_production(): void
    {
        $user = User::factory()->student()->create(['name' => 'Ali Hassan']);

        $this->expectException(MassAssignmentException::class);
        $user->update(['name' => 'Ali', 'role' => 'admin']);
    }

    public function test_mass_assignment_leaves_them_alone_in_production(): void
    {
        $user = User::factory()->student()->create(['name' => 'Ali Hassan']);
        $hash = $user->password_hash;
        $dept = $user->department_id;

        Model::preventSilentlyDiscardingAttributes(false);   // as in production
        try {
            $user->update([
                'name' => 'Ali Hassan Khan',
                'role' => 'admin', 'is_active' => false, 'token_version' => 9, 'password_hash' => 'x',
                'department_id' => 999, 'email_verified_at' => now(),
            ]);
        } finally {
            Model::preventSilentlyDiscardingAttributes(true);
        }
        $user->refresh();
        $this->assertSame($dept, $user->department_id);

        $this->assertSame('Ali Hassan Khan', $user->name);   // a fillable field still changes
        $this->assertSame('student', $user->role);
        $this->assertTrue($user->is_active);
        $this->assertSame(0, $user->token_version);
        $this->assertSame($hash, $user->password_hash);
    }

    public function test_force_fill_still_sets_them(): void
    {
        $user = User::factory()->student()->create();

        $user->forceFill(['role' => 'teacher', 'is_active' => false, 'token_version' => 2, 'password_hash' => 'new-hash'])->save();
        $user->refresh();

        $this->assertSame('teacher', $user->role);
        $this->assertFalse($user->is_active);
        $this->assertSame(2, $user->token_version);
        $this->assertSame('new-hash', $user->password_hash);
    }
}
