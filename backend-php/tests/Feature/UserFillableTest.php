<?php

namespace Tests\Feature;

use App\Models\User;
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

        foreach (['role', 'is_active', 'token_version', 'password_hash'] as $field) {
            $this->assertFalse($user->isFillable($field), "$field should not be fillable");
        }
        foreach (['name', 'identifier', 'email', 'department_id', 'section_id'] as $field) {
            $this->assertTrue($user->isFillable($field), "$field should stay fillable");
        }
    }

    public function test_mass_assignment_leaves_them_alone(): void
    {
        $user = User::factory()->student()->create(['name' => 'Ali Hassan']);
        $hash = $user->password_hash;

        $user->update([
            'name' => 'Ali Hassan Khan',
            'role' => 'admin', 'is_active' => false, 'token_version' => 9, 'password_hash' => 'x',
        ]);
        $user->refresh();

        $this->assertSame('Ali Hassan Khan', $user->name);   // a fillable field still changes
        $this->assertSame('student', $user->role);
        $this->assertTrue($user->is_active);
        $this->assertSame(0, $user->token_version);
        $this->assertSame($hash, $user->password_hash);
    }

    public function test_force_fill_still_sets_them(): void
    {
        $user = User::factory()->student()->create();

        $user->forceFill(['role' => 'teacher', 'is_active' => false, 'token_version' => 2])->save();
        $user->refresh();

        $this->assertSame('teacher', $user->role);
        $this->assertFalse($user->is_active);
        $this->assertSame(2, $user->token_version);
    }
}
